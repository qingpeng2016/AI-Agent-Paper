package llmrouter

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"

	"github.com/qingpeng2016/ai-agent-paper/common/billing"
	"gorm.io/gorm"
)

// StreamWithModelID performs real SSE token streaming for OpenAI / DeepSeek / Compatible / Ollama / Anthropic
// models, invoking onChunk on every delta token. Falls back gracefully with UsedLiveLLM=false if no live key.
func StreamWithModelID(ctx context.Context, db *gorm.DB, modelConfigID uint64, req CompleteRequest, onChunk func(chunk string)) CompleteResult {
	var cfg *ModelConfig
	if modelConfigID > 0 && db != nil {
		var explicit ModelConfig
		if err := db.Table("paper_llm_model_config").
			Where("id = ? AND status = 'active'", modelConfigID).
			First(&explicit).Error; err == nil && isCallable(&explicit) {
			cfg = &explicit
		}
	}
	if cfg == nil {
		resolvedCfg, routing, err := resolveModelAndRouting(db, req.SceneCode)
		if err != nil || resolvedCfg == nil {
			note := "当前未配置可用大模型 API Key，已使用本地学术引擎流式兜底"
			if err != nil && !errors.Is(err, ErrNoLiveModel) {
				note = err.Error()
			}
			return CompleteResult{UsedLiveLLM: false, FallbackNote: note}
		}
		cfg = resolvedCfg
		if routing != nil && strings.TrimSpace(routing.SystemPrompt) != "" && req.SystemPrompt == "" {
			req.SystemPrompt = strings.TrimSpace(routing.SystemPrompt)
		}
	}

	temp := req.Temperature
	if temp <= 0 {
		temp = 0.3
	}
	maxTok := req.MaxTokens
	if maxTok <= 0 {
		maxTok = 2400
	}

	if req.UserID > 0 {
		if err := billing.CheckTokenPrecondition(db, req.UserID, 100); err != nil {
			return CompleteResult{UsedLiveLLM: false, InsufficientTokens: true, FallbackNote: err.Error()}
		}
	}

	res, err := invokeModelStream(ctx, cfg, strings.TrimSpace(req.SystemPrompt), req.UserPrompt, temp, maxTok, onChunk)
	if err == nil {
		ensureUsageTokens(strings.TrimSpace(req.SystemPrompt), req.UserPrompt, &res)
	}
	recordCallLog(db, req.ManuscriptID, req.SceneCode, cfg, req.SystemPrompt, req.UserPrompt, res, err)
	if err != nil {
		return CompleteResult{
			ModelName:     cfg.ModelName,
			ModelLabel:    cfg.Label,
			ProviderCode:  cfg.ProviderCode,
			ModelConfigID: cfg.ID,
			LatencyMs:     res.LatencyMs,
			UsedLiveLLM:   false,
			FallbackNote:  fmt.Sprintf("流式模型 %s 调用失败（%s），已自动降级", cfg.ModelName, err.Error()),
		}
	}
	res.UsedLiveLLM = true
	settleUnifiedTokens(db, cfg, req, &res)
	return res
}

func invokeModelStream(ctx context.Context, cfg *ModelConfig, systemPrompt, userPrompt string, temp float64, maxTokens int, onChunk func(string)) (CompleteResult, error) {
	timeout := time.Duration(cfg.TimeoutMs) * time.Millisecond
	if timeout < 15*time.Second || timeout > 240*time.Second {
		timeout = 90 * time.Second
	}
	client := &http.Client{Timeout: timeout}
	start := time.Now()

	base := strings.TrimRight(strings.TrimSpace(cfg.APIBaseURL), "/")
	prov := strings.ToLower(strings.TrimSpace(cfg.ProviderCode))

	var (
		endpoint string
		bodyObj  map[string]any
		headers  = map[string]string{
			"Content-Type": "application/json",
			"Accept":       "text/event-stream",
		}
	)

	if prov == "anthropic" {
		if strings.HasSuffix(base, "/v1") {
			endpoint = base + "/messages"
		} else {
			endpoint = base + "/v1/messages"
		}
		headers["x-api-key"] = strings.TrimSpace(cfg.APIKey)
		headers["anthropic-version"] = "2023-06-01"
		bodyObj = map[string]any{
			"model":      cfg.ModelName,
			"max_tokens": maxTokens,
			"stream":     true,
			"system":     systemPrompt,
			"messages":   []map[string]string{{"role": "user", "content": userPrompt}},
		}
	} else {
		if strings.HasSuffix(base, "/chat/completions") {
			endpoint = base
		} else if strings.HasSuffix(base, "/v1") {
			endpoint = base + "/chat/completions"
		} else {
			endpoint = base + "/v1/chat/completions"
		}
		if k := strings.TrimSpace(cfg.APIKey); k != "" {
			headers["Authorization"] = "Bearer " + k
		}
		msgs := make([]map[string]string, 0, 2)
		if systemPrompt != "" {
			msgs = append(msgs, map[string]string{"role": "system", "content": systemPrompt})
		}
		msgs = append(msgs, map[string]string{"role": "user", "content": userPrompt})
		bodyObj = map[string]any{
			"model":          cfg.ModelName,
			"temperature":    temp,
			"max_tokens":     maxTokens,
			"stream":         true,
			"stream_options": map[string]any{"include_usage": true},
			"messages":       msgs,
		}
	}

	rawBody, _ := json.Marshal(bodyObj)
	httpReq, err := http.NewRequestWithContext(ctx, http.MethodPost, endpoint, bytes.NewReader(rawBody))
	if err != nil {
		return CompleteResult{LatencyMs: time.Since(start).Milliseconds()}, err
	}
	for k, v := range headers {
		httpReq.Header.Set(k, v)
	}

	resp, err := client.Do(httpReq)
	res := CompleteResult{
		ModelName:     cfg.ModelName,
		ModelLabel:    cfg.Label,
		ProviderCode:  cfg.ProviderCode,
		ModelConfigID: cfg.ID,
	}
	if err != nil {
		res.LatencyMs = time.Since(start).Milliseconds()
		return res, err
	}
	defer resp.Body.Close()

	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		respBytes, _ := io.ReadAll(io.LimitReader(resp.Body, 2048))
		res.LatencyMs = time.Since(start).Milliseconds()
		return res, fmt.Errorf("HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(respBytes)))
	}

	var full strings.Builder
	scanner := bufio.NewScanner(resp.Body)
	scanner.Buffer(make([]byte, 0, 64*1024), 1024*1024)
	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		if !strings.HasPrefix(line, "data:") {
			continue
		}
		payload := strings.TrimSpace(strings.TrimPrefix(line, "data:"))
		if payload == "" || payload == "[DONE]" {
			continue
		}
		if prov == "anthropic" {
			var ev struct {
				Type    string `json:"type"`
				Message struct {
					Usage struct {
						InputTokens int `json:"input_tokens"`
					} `json:"usage"`
				} `json:"message"`
				Usage struct {
					OutputTokens int `json:"output_tokens"`
				} `json:"usage"`
				Delta struct {
					Text string `json:"text"`
				} `json:"delta"`
			}
			if json.Unmarshal([]byte(payload), &ev) == nil {
				if ev.Message.Usage.InputTokens > 0 {
					res.InTokens = ev.Message.Usage.InputTokens
				}
				if ev.Usage.OutputTokens > 0 {
					res.OutTokens = ev.Usage.OutputTokens
				}
				if ev.Delta.Text != "" {
					full.WriteString(ev.Delta.Text)
					if onChunk != nil {
						onChunk(ev.Delta.Text)
					}
				}
			}
		} else {
			var ev struct {
				Choices []struct {
					Delta struct {
						Content string `json:"content"`
					} `json:"delta"`
				} `json:"choices"`
				Usage *struct {
					PromptTokens     int `json:"prompt_tokens"`
					CompletionTokens int `json:"completion_tokens"`
				} `json:"usage"`
			}
			if json.Unmarshal([]byte(payload), &ev) == nil {
				if ev.Usage != nil {
					if ev.Usage.PromptTokens > 0 {
						res.InTokens = ev.Usage.PromptTokens
					}
					if ev.Usage.CompletionTokens > 0 {
						res.OutTokens = ev.Usage.CompletionTokens
					}
				}
				if len(ev.Choices) > 0 && ev.Choices[0].Delta.Content != "" {
					delta := ev.Choices[0].Delta.Content
					full.WriteString(delta)
					if onChunk != nil {
						onChunk(delta)
					}
				}
			}
		}
	}

	res.LatencyMs = time.Since(start).Milliseconds()
	res.Text = strings.TrimSpace(full.String())
	if res.Text == "" {
		return res, errors.New("流式模型返回为空")
	}
	return res, nil
}
