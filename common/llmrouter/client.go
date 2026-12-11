package llmrouter

import (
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

type ModelConfig struct {
	ID           uint64 `gorm:"column:id"`
	Label        string `gorm:"column:label"`
	ProviderCode string `gorm:"column:provider_code"`
	ModelName    string `gorm:"column:model_name"`
	APIBaseURL   string `gorm:"column:api_base_url"`
	APIKey       string `gorm:"column:api_key"`
	TimeoutMs    uint   `gorm:"column:timeout_ms"`
	Status       string `gorm:"column:status"`
}

type SceneRouting struct {
	ID            uint64  `gorm:"column:id"`
	SceneCode     string  `gorm:"column:scene_code"`
	SceneName     string  `gorm:"column:scene_name"`
	ModelConfigID uint64  `gorm:"column:model_config_id"`
	Temperature   float64 `gorm:"column:temperature"`
	MaxTokens     int     `gorm:"column:max_tokens"`
	SystemPrompt  string  `gorm:"column:system_prompt"`
	IsEnabled     bool    `gorm:"column:is_enabled"`
}

type CompleteRequest struct {
	UserID       uint64
	SceneCode    string
	ManuscriptID uint64
	SystemPrompt string
	UserPrompt   string
	Temperature  float64
	MaxTokens    int
}

type CompleteResult struct {
	Text               string
	ModelName          string
	ModelLabel         string
	ProviderCode       string
	ModelConfigID      uint64
	InTokens           int
	OutTokens          int
	InputRatio         float64
	OutputRatio        float64
	ChargedTokens      int64
	TokenBalanceAfter  int64
	InsufficientTokens bool
	LatencyMs          int64
	UsedLiveLLM        bool
	FallbackNote       string
}

var ErrNoLiveModel = errors.New("no active llm model with api_key configured")

func resolveModelAndRouting(db *gorm.DB, sceneCode string) (*ModelConfig, *SceneRouting, error) {
	var routing SceneRouting
	hasRouting := db.Table("admin_llm_scene_routing").Where("scene_code = ?", sceneCode).First(&routing).Error == nil
	if hasRouting && !routing.IsEnabled {
		return nil, &routing, errors.New("scene llm routing is disabled by admin")
	}

	var cfg ModelConfig
	if hasRouting && routing.ModelConfigID > 0 {
		if err := db.Table("paper_llm_model_config").
			Where("id = ? AND status = 'active'", routing.ModelConfigID).
			First(&cfg).Error; err == nil && isCallable(&cfg) {
			return &cfg, &routing, nil
		}
	}

	// Fallback: pick first active model that has an api_key (or is ollama local)
	var candidates []ModelConfig
	_ = db.Table("paper_llm_model_config").
		Where("status = 'active'").
		Order("id DESC").
		Find(&candidates).Error
	for i := range candidates {
		if isCallable(&candidates[i]) {
			return &candidates[i], &routing, nil
		}
	}
	return nil, &routing, ErrNoLiveModel
}

func isCallable(cfg *ModelConfig) bool {
	if cfg == nil || strings.TrimSpace(cfg.APIBaseURL) == "" || strings.TrimSpace(cfg.ModelName) == "" {
		return false
	}
	if strings.EqualFold(cfg.ProviderCode, "ollama") {
		return true
	}
	key := strings.TrimSpace(cfg.APIKey)
	if key == "" || strings.HasPrefix(key, "sk-placeholder") || strings.Contains(key, "YOUR_") {
		return false
	}
	return true
}

// Complete invokes the configured LLM for the given scene, records paper_llm_call_logs,
// and updates token usage counters. If no live model is configured, returns UsedLiveLLM=false
// so callers can gracefully fall back without breaking the user experience.
func Complete(ctx context.Context, db *gorm.DB, req CompleteRequest) CompleteResult {
	cfg, routing, err := resolveModelAndRouting(db, req.SceneCode)
	if err != nil || cfg == nil {
		note := "当前未在超管后台配置可用大模型 API Key，已自动使用本地学术引擎兜底（在超管后台「模型与路由」填入 Key 后即时切换为真大模型）"
		if err != nil && !errors.Is(err, ErrNoLiveModel) {
			note = err.Error()
		}
		return CompleteResult{UsedLiveLLM: false, FallbackNote: note}
	}

	sysPrompt := strings.TrimSpace(req.SystemPrompt)
	if routing != nil && strings.TrimSpace(routing.SystemPrompt) != "" {
		if sysPrompt == "" {
			sysPrompt = strings.TrimSpace(routing.SystemPrompt)
		} else {
			sysPrompt = strings.TrimSpace(routing.SystemPrompt) + "\n\n" + sysPrompt
		}
	}
	temp := req.Temperature
	if temp <= 0 {
		if routing != nil && routing.Temperature > 0 {
			temp = routing.Temperature
		} else {
			temp = 0.3
		}
	}
	maxTok := req.MaxTokens
	if maxTok <= 0 {
		if routing != nil && routing.MaxTokens > 0 {
			maxTok = routing.MaxTokens
		} else {
			maxTok = 2048
		}
	}

	if req.UserID > 0 {
		if err := billing.CheckTokenPrecondition(db, req.UserID, 100); err != nil {
			return CompleteResult{UsedLiveLLM: false, InsufficientTokens: true, FallbackNote: err.Error()}
		}
	}

	res, callErr := invokeModel(ctx, cfg, sysPrompt, req.UserPrompt, temp, maxTok)
	if callErr == nil {
		ensureUsageTokens(sysPrompt, req.UserPrompt, &res)
	}
	recordCallLog(db, req.ManuscriptID, req.SceneCode, cfg, sysPrompt, req.UserPrompt, res, callErr)
	if callErr != nil {
		return CompleteResult{
			ModelName:     cfg.ModelName,
			ModelLabel:    cfg.Label,
			ProviderCode:  cfg.ProviderCode,
			ModelConfigID: cfg.ID,
			LatencyMs:     res.LatencyMs,
			UsedLiveLLM:   false,
			FallbackNote:  fmt.Sprintf("模型 %s 调用失败（%s），已自动降级本地引擎", cfg.ModelName, callErr.Error()),
		}
	}
	res.UsedLiveLLM = true
	settleUnifiedTokens(db, cfg, req, &res)
	return res
}

// CompleteWithModelID invokes an explicitly bound model_config_id (e.g. from a hot-plugged Agent),
// falling back to scene routing / first active model when modelConfigID == 0.
func CompleteWithModelID(ctx context.Context, db *gorm.DB, modelConfigID uint64, req CompleteRequest) CompleteResult {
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
		return Complete(ctx, db, req)
	}
	if req.UserID > 0 {
		if err := billing.CheckTokenPrecondition(db, req.UserID, 100); err != nil {
			return CompleteResult{UsedLiveLLM: false, InsufficientTokens: true, FallbackNote: err.Error()}
		}
	}
	temp := req.Temperature
	if temp <= 0 {
		temp = 0.3
	}
	maxTok := req.MaxTokens
	if maxTok <= 0 {
		maxTok = 2048
	}
	sysPrompt := strings.TrimSpace(req.SystemPrompt)
	res, callErr := invokeModel(ctx, cfg, sysPrompt, req.UserPrompt, temp, maxTok)
	if callErr == nil {
		ensureUsageTokens(sysPrompt, req.UserPrompt, &res)
	}
	recordCallLog(db, req.ManuscriptID, req.SceneCode, cfg, sysPrompt, req.UserPrompt, res, callErr)
	if callErr != nil {
		return CompleteResult{
			ModelName:     cfg.ModelName,
			ModelLabel:    cfg.Label,
			ProviderCode:  cfg.ProviderCode,
			ModelConfigID: cfg.ID,
			LatencyMs:     res.LatencyMs,
			UsedLiveLLM:   false,
			FallbackNote:  fmt.Sprintf("Agent 绑定模型 %s 调用失败（%s），已自动降级", cfg.ModelName, callErr.Error()),
		}
	}
	res.UsedLiveLLM = true
	settleUnifiedTokens(db, cfg, req, &res)
	return res
}

func ensureUsageTokens(sysPrompt, userPrompt string, res *CompleteResult) {
	if res == nil {
		return
	}
	if res.InTokens <= 0 {
		res.InTokens = billing.EstimateTokens(sysPrompt + "\n" + userPrompt)
	}
	if res.OutTokens <= 0 && strings.TrimSpace(res.Text) != "" {
		res.OutTokens = billing.EstimateTokens(res.Text)
	}
}

func settleUnifiedTokens(db *gorm.DB, cfg *ModelConfig, req CompleteRequest, res *CompleteResult) {
	if db == nil || cfg == nil || res == nil || req.UserID == 0 {
		return
	}
	settled, err := billing.SettleTokenUsage(db, billing.TokenSettleInput{
		UserID:       req.UserID,
		ManuscriptID: req.ManuscriptID,
		SceneCode:    req.SceneCode,
		ActionName:   fmt.Sprintf("AI 推理 · %s", cfg.ModelName),
		ModelName:    cfg.ModelName,
		ProviderCode: cfg.ProviderCode,
		RawInTokens:  res.InTokens,
		RawOutTokens: res.OutTokens,
	})
	if err == nil {
		res.InputRatio = settled.InputRatio
		res.OutputRatio = settled.OutputRatio
		res.ChargedTokens = settled.ChargedTokens
		res.TokenBalanceAfter = settled.TokenBalanceAfter
	}
}

// TestModel tests connectivity against a specific paper_llm_model_config row.
func TestModel(ctx context.Context, db *gorm.DB, modelConfigID uint64) (CompleteResult, error) {
	var cfg ModelConfig
	if err := db.Table("paper_llm_model_config").Where("id = ?", modelConfigID).First(&cfg).Error; err != nil {
		return CompleteResult{}, errors.New("模型配置不存在")
	}
	if !isCallable(&cfg) {
		return CompleteResult{}, errors.New("请先填写有效的 API Base URL、模型名与 API Key（Ollama 本地服务可不填 Key）")
	}
	res, err := invokeModel(ctx, &cfg, "You are a concise connectivity check bot.", "Reply with exactly: AIRS_LLM_OK", 0.1, 32)
	recordCallLog(db, 0, "admin_connectivity_test", &cfg, "connectivity test", "Reply with AIRS_LLM_OK", res, err)
	if err != nil {
		return res, err
	}
	res.UsedLiveLLM = true
	return res, nil
}

func invokeModel(ctx context.Context, cfg *ModelConfig, systemPrompt, userPrompt string, temp float64, maxTokens int) (CompleteResult, error) {
	timeout := time.Duration(cfg.TimeoutMs) * time.Millisecond
	if timeout < 5*time.Second || timeout > 180*time.Second {
		timeout = 45 * time.Second
	}
	client := &http.Client{Timeout: timeout}
	start := time.Now()

	base := strings.TrimRight(strings.TrimSpace(cfg.APIBaseURL), "/")
	prov := strings.ToLower(strings.TrimSpace(cfg.ProviderCode))

	var (
		endpoint string
		bodyObj  map[string]any
		headers  = map[string]string{"Content-Type": "application/json"}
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
			"system":     systemPrompt,
			"messages":   []map[string]string{{"role": "user", "content": userPrompt}},
		}
	} else {
		// OpenAI / DeepSeek / OpenAI-Compatible / Gateway / Ollama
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
			"model":       cfg.ModelName,
			"temperature": temp,
			"max_tokens":  maxTokens,
			"messages":    msgs,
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
	latency := time.Since(start).Milliseconds()
	res := CompleteResult{
		ModelName:     cfg.ModelName,
		ModelLabel:    cfg.Label,
		ProviderCode:  cfg.ProviderCode,
		ModelConfigID: cfg.ID,
		LatencyMs:     latency,
	}
	if err != nil {
		return res, err
	}
	defer resp.Body.Close()
	respBytes, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		snippet := string(respBytes)
		if len(snippet) > 240 {
			snippet = snippet[:240]
		}
		return res, fmt.Errorf("HTTP %d: %s", resp.StatusCode, snippet)
	}

	if prov == "anthropic" {
		var parsed struct {
			Content []struct {
				Text string `json:"text"`
			} `json:"content"`
			Usage struct {
				InputTokens  int `json:"input_tokens"`
				OutputTokens int `json:"output_tokens"`
			} `json:"usage"`
		}
		if err := json.Unmarshal(respBytes, &parsed); err != nil {
			return res, err
		}
		if len(parsed.Content) > 0 {
			res.Text = strings.TrimSpace(parsed.Content[0].Text)
		}
		res.InTokens = parsed.Usage.InputTokens
		res.OutTokens = parsed.Usage.OutputTokens
	} else {
		var parsed struct {
			Choices []struct {
				Message struct {
					Content string `json:"content"`
				} `json:"message"`
			} `json:"choices"`
			Usage struct {
				PromptTokens     int `json:"prompt_tokens"`
				CompletionTokens int `json:"completion_tokens"`
			} `json:"usage"`
		}
		if err := json.Unmarshal(respBytes, &parsed); err != nil {
			return res, err
		}
		if len(parsed.Choices) > 0 {
			res.Text = strings.TrimSpace(parsed.Choices[0].Message.Content)
		}
		res.InTokens = parsed.Usage.PromptTokens
		res.OutTokens = parsed.Usage.CompletionTokens
	}
	if res.Text == "" {
		return res, errors.New("模型返回内容为空")
	}
	return res, nil
}

func recordCallLog(db *gorm.DB, manuscriptID uint64, sceneCode string, cfg *ModelConfig, sysPrompt, userPrompt string, res CompleteResult, callErr error) {
	if db == nil || cfg == nil {
		return
	}
	reqSnap, _ := json.Marshal(map[string]any{
		"stage_code":    sceneCode,
		"system_prompt": truncateStr(sysPrompt, 600),
		"user_prompt":   truncateStr(userPrompt, 1200),
	})
	respMap := map[string]any{"text": truncateStr(res.Text, 1200)}
	status := 200
	if callErr != nil {
		status = 500
		respMap["error"] = callErr.Error()
	}
	respSnap, _ := json.Marshal(respMap)

	_ = db.Table("paper_llm_call_logs").Create(map[string]any{
		"manuscript_id":   manuscriptID,
		"stage_code":      sceneCode,
		"model_config_id": cfg.ID,
		"model_name":      cfg.ModelName,
		"request_json":    string(reqSnap),
		"response_json":   string(respSnap),
		"use_in_tokens":   res.InTokens,
		"use_out_tokens":  res.OutTokens,
		"latency_ms":      int(res.LatencyMs),
		"status":          status,
	}).Error

	if callErr == nil && (res.InTokens > 0 || res.OutTokens > 0) {
		_ = db.Table("paper_llm_model_config").Where("id = ?", cfg.ID).Updates(map[string]any{
			"use_in_tokens":  gorm.Expr("use_in_tokens + ?", res.InTokens),
			"use_out_tokens": gorm.Expr("use_out_tokens + ?", res.OutTokens),
		}).Error
	}
}

func truncateStr(s string, max int) string {
	r := []rune(s)
	if len(r) <= max {
		return s
	}
	return string(r[:max]) + "…"
}
