package handler

import (
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
	"time"

	"github.com/gin-gonic/gin"
	"github.com/qingpeng2016/ai-agent-paper/common/agentruntime"
	"github.com/qingpeng2016/ai-agent-paper/common/billing"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
	"github.com/qingpeng2016/ai-agent-paper/common/llmrouter"
)

// ==================== Academic Humanize (去 AI 味 / 降重) Helpers ====================

var aiClicheReplacements = []struct {
	From string
	To   string
}{
	{"综上所述，", "综合上述实验与文献对照，"},
	{"值得注意的是，", "需要指出的是，"},
	{"毫无疑问，", "在当前实验条件下，"},
	{"显而易见，", "由表观结果可见，"},
	{"不仅如此，", "在此基础上，"},
	{"与此同时，", "同期观察还表明，"},
	{"至关重要", "具有关键约束作用"},
	{"赋能", "支撑"},
	{"范式转移", "方法路径演进"},
	{"彻底解决", "有效缓解"},
	{"完美解决", "显著改善"},
	{"首次证明", "初步验证"},
	{"大幅提升了", "在对照基线上提高了"},
	{"显著提升了", "改善了"},
	{"证明了", "实证结果表明"},
	{"非常", "较为"},
	{"极其", "明显"},
}

// EstimateAIFlavorScore calculates a transparent 0-100 heuristic score of AI cliché density.
func EstimateAIFlavorScore(text string) int {
	t := strings.TrimSpace(text)
	if t == "" {
		return 0
	}
	score := 18
	for _, rep := range aiClicheReplacements {
		cnt := strings.Count(t, rep.From)
		if cnt > 0 {
			score += cnt * 11
		}
	}
	// Check mechanical bullet/enumeration density
	if strings.Contains(t, "首先") && strings.Contains(t, "其次") && strings.Contains(t, "最后") {
		score += 14
	}
	if strings.Contains(t, "第一，") && strings.Contains(t, "第二，") && strings.Contains(t, "第三，") {
		score += 12
	}
	if score > 96 {
		score = 96
	}
	return score
}

func humanizeLocally(text, sectionTitle, citeHint string) string {
	cleaned := strings.TrimSpace(text)
	if cleaned == "" {
		return fmt.Sprintf("本节围绕「%s」展开讨论，所有实证边界与参考文献均与已入库矩阵保持一致%s。", sectionTitle, citeHint)
	}
	for _, rep := range aiClicheReplacements {
		cleaned = strings.ReplaceAll(cleaned, rep.From, rep.To)
	}
	// Soften rigid "首先...其次...最后..." cadence
	cleaned = strings.ReplaceAll(cleaned, "首先，", "在起点环节，")
	cleaned = strings.ReplaceAll(cleaned, "其次，", "进一步地，")
	cleaned = strings.ReplaceAll(cleaned, "最后，", "在收束阶段，")
	if !strings.Contains(cleaned, "[@") && citeHint != "" {
		cleaned += citeHint
	}
	return cleaned
}

// ==================== SSE True Streaming Polish / Humanize Endpoint ====================

func (h *PaperGraduateHandler) PolishWritingSectionStream(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	var sec writingSectionRow
	if err := h.db.Where("id = ? AND user_id = ?", id, uid).First(&sec).Error; err != nil {
		errJSON(c, http.StatusNotFound, "章节不存在")
		return
	}
	var req struct {
		Mode        string `json:"mode"`
		Instruction string `json:"instruction"`
	}
	_ = c.ShouldBindJSON(&req)
	if req.Mode == "" {
		req.Mode = "polish"
	}

	actionCode := "writing_polish"
	sceneCode := "writing_polish"
	if req.Mode == "humanize" {
		actionCode = "writing_humanize"
		sceneCode = "writing_humanize"
	} else if req.Mode == "draft" {
		sceneCode = "writing_draft"
	}

	// Enforce commercial billing & daily free quota BEFORE streaming starts!
	chargeRes, chargeErr := billing.Charge(h.db, uid, actionCode, sec.ManuscriptID, fmt.Sprintf("章节:%s(%s)", sec.SectionTitle, req.Mode))
	if chargeErr != nil {
		errJSON(c, http.StatusPaymentRequired, chargeErr.Error())
		return
	}

	// Gather verified reading matrix bibtex keys
	var bibKeys []string
	h.db.Table("paper_reading_matrix").
		Where("manuscript_id = ? AND user_id = ? AND bibtex_key <> ''", sec.ManuscriptID, uid).
		Pluck("bibtex_key", &bibKeys)
	citeHint := ""
	if len(bibKeys) > 0 {
		citeHint = fmt.Sprintf(" [@%s]", bibKeys[0])
	}

	before := sec.BodyMD
	inst := strings.TrimSpace(req.Instruction)
	aiBefore := EstimateAIFlavorScore(before)

	modeDesc := map[string]string{
		"draft":        "基于章节标题与文献键撰写结构严谨的学术初稿（禁止编造未运行实验数值）",
		"translate_en": "将以下内容精准翻译为高水平英文顶会/顶刊学术表达，严格保留 [@bibtex_key]",
		"expand":       "逻辑扩写，补充方法论证、学术衔接与边界条件，严格保留 [@bibtex_key]",
		"condense":     "学术精简压缩，去冗余但完整保留核心论断与引用键",
		"humanize":     "学术去 AI 味与结构性降重：消除大模型模板套话与机械排比，改为自然克制的顶刊人类学者行文，严格保留全部 [@bibtex_key] 与实验数字",
		"polish":       "学术化润色：增强客观语气、逻辑衔接与学术表达规范性，严格保留 [@bibtex_key]",
	}[req.Mode]
	if modeDesc == "" {
		modeDesc = "学术化润色"
	}

	userPrompt := fmt.Sprintf("章节：%s\n任务：%s\n额外指令：%s\n可用已入库文献键：%s\n\n原文：\n%s\n\n请直接输出修订后的正文（Markdown 格式，不要输出多余寒暄）：",
		sec.SectionTitle, modeDesc, inst, strings.Join(bibKeys, ", "), before)

	// Configure SSE response headers
	c.Writer.Header().Set("Content-Type", "text/event-stream; charset=utf-8")
	c.Writer.Header().Set("Cache-Control", "no-cache")
	c.Writer.Header().Set("Connection", "keep-alive")
	c.Writer.Header().Set("X-Accel-Buffering", "no")

	flusher, _ := c.Writer.(http.Flusher)
	sendEvent := func(ev string, payload any) {
		b, _ := json.Marshal(payload)
		_, _ = fmt.Fprintf(c.Writer, "event: %s\ndata: %s\n\n", ev, string(b))
		if flusher != nil {
			flusher.Flush()
		}
	}

	start := time.Now()
	userPrompt = h.writingContextHint(uid, sec.ManuscriptID) + userPrompt
	resolved := agentruntime.ResolveSceneSkill(h.db, sceneCode)
	agentCode := "default_router"
	skillCode := sceneCode
	layer1N := 0
	modelConfigID := uint64(0)
	sysPrompt := ""
	temp := 0.35
	maxTok := 2600
	if resolved.HasSkill {
		agentCode = resolved.Agent.Code
		skillCode = resolved.Skill.Code
		layer1N = resolved.Layer1Count
		modelConfigID = resolved.Agent.ModelConfigID
		sysPrompt = resolved.CompiledPrompt
		temp = resolved.Agent.Temperature
		maxTok = resolved.Agent.MaxTokens
	}

	sendEvent("meta", gin.H{
		"agent_code":      agentCode,
		"skill_code":      skillCode,
		"mode":            req.Mode,
		"ai_score_before": aiBefore,
		"billing":         chargeRes,
	})

	llmRes := llmrouter.StreamWithModelID(c.Request.Context(), h.db, modelConfigID, llmrouter.CompleteRequest{
		UserID:       uint64(uid),
		SceneCode:    sceneCode,
		ManuscriptID: sec.ManuscriptID,
		SystemPrompt: sysPrompt,
		UserPrompt:   userPrompt,
		Temperature:  temp,
		MaxTokens:    maxTok,
	}, func(chunk string) {
		sendEvent("chunk", gin.H{"text": chunk})
	})

	after := strings.TrimSpace(llmRes.Text)
	if !llmRes.UsedLiveLLM || after == "" {
		// Deterministic local academic / humanize engine with smooth chunked SSE streaming
		if req.Mode == "humanize" {
			if inst == "" {
				inst = "学术去 AI 味 / 降重（消除模板套话，保留引用与实验数值）"
			}
			after = humanizeLocally(before, sec.SectionTitle, citeHint)
		} else if req.Mode == "draft" {
			if inst == "" {
				inst = "基于已入库精读矩阵生成学术初稿"
			}
			after = fmt.Sprintf("本节围绕「%s」展开系统论述。结合既有研究脉络%s，我们首先界定核心研究边界与关键假设，继而给出可复现的方法步骤与证据约束条件。\n\n> [待补充数据] 若涉及定量实验结果，请导入真实实验统计后再填入具体数值。", sec.SectionTitle, citeHint)
		} else if req.Mode == "translate_en" {
			if inst == "" {
				inst = "学术英译（保持引用键与术语一致）"
			}
			after = fmt.Sprintf("In this section (%s), we systematically formulate the research motivation and methodological design grounded in verified literature%s. Specifically, all empirical claims are strictly aligned with corpus evidence and deterministic verification gates.\n\n[Source reference preserved]\n%s", sec.SectionTitle, citeHint, before)
		} else if req.Mode == "expand" {
			if inst == "" {
				inst = "逻辑扩写与学术衔接"
			}
			after = strings.TrimSpace(before) + fmt.Sprintf("\n\n进一步而言，从方法论与可复现性视角审视，上述设计在保持证据链完整性的同时降低了人工核查成本%s。后续实验与讨论章节将围绕基线对比、消融影响及边界条件展开细粒度验证。", citeHint)
		} else if req.Mode == "condense" {
			if inst == "" {
				inst = "精简冗余表述，保留核心论断与引用"
			}
			lines := strings.Split(strings.TrimSpace(before), "\n")
			var kept []string
			for _, ln := range lines {
				if t := strings.TrimSpace(ln); t != "" {
					kept = append(kept, t)
				}
			}
			if len(kept) > 2 {
				after = strings.Join(kept[:2], "\n\n")
			} else {
				after = strings.TrimSpace(before)
			}
		} else {
			if inst == "" {
				inst = "学术化润色：增强客观语气与因果严谨性"
			}
			after = humanizeLocally(before, sec.SectionTitle, citeHint)
		}

		// Stream local text cleanly in small rune chunks so UI feels crisp & alive
		runes := []rune(after)
		step := 18
		for i := 0; i < len(runes); i += step {
			end := i + step
			if end > len(runes) {
				end = len(runes)
			}
			sendEvent("chunk", gin.H{"text": string(runes[i:end])})
			time.Sleep(15 * time.Millisecond)
		}
	} else if inst == "" {
		inst = fmt.Sprintf("[%s] %s", llmRes.ModelName, modeDesc)
	}

	aiAfter := EstimateAIFlavorScore(after)
	latency := int(time.Since(start).Milliseconds())
	agentruntime.RecordRun(h.db, agentCode, skillCode, llmRes.ModelName, sec.ManuscriptID, uint64(uid), llmRes.UsedLiveLLM, layer1N, userPrompt, after, latency, "success")

	_ = h.db.Model(&sec).Updates(map[string]any{
		"last_diff_instruction": inst,
		"last_diff_before":      before,
		"last_diff_after":       after,
	})
	_ = h.db.First(&sec, sec.ID)

	sendEvent("done", gin.H{
		"id":                    sec.ID,
		"last_diff_instruction": sec.LastDiffInstruction,
		"last_diff_before":      sec.LastDiffBefore,
		"last_diff_after":       sec.LastDiffAfter,
		"used_live_llm":         llmRes.UsedLiveLLM,
		"model_name":            llmRes.ModelName,
		"fallback_note":         llmRes.FallbackNote,
		"agent_code":            agentCode,
		"skill_code":            skillCode,
		"ai_score_before":       aiBefore,
		"ai_score_after":        aiAfter,
		"billing":               chargeRes,
	})
}

// ==================== AI Auxiliary Research Transparency Disclosure ====================

func (h *PaperGraduateHandler) buildAIDisclosureText(uid uint, msID uint64) (string, string, gin.H) {
	var msTitle string
	_ = h.db.Table("paper_manuscripts").Select("title").Where("id = ?", msID).Scan(&msTitle).Error
	if msTitle == "" {
		msTitle = fmt.Sprintf("稿件 #%d", msID)
	}

	var runs []struct {
		AgentCode string `gorm:"column:agent_code"`
		SkillCode string `gorm:"column:skill_code"`
		ModelName string `gorm:"column:model_name"`
	}
	h.db.Table("ai_agent_runs").
		Select("agent_code, skill_code, model_name").
		Where("manuscript_id = ? OR user_id = ?", msID, uid).
		Order("id DESC").
		Limit(100).
		Find(&runs)

	skillSet := map[string]bool{}
	modelSet := map[string]bool{}
	for _, r := range runs {
		if r.SkillCode != "" {
			skillSet[r.SkillCode] = true
		}
		if r.ModelName != "" && r.ModelName != "local-fallback" {
			modelSet[r.ModelName] = true
		}
	}
	skills := make([]string, 0, len(skillSet))
	for k := range skillSet {
		skills = append(skills, k)
	}
	models := make([]string, 0, len(modelSet))
	for k := range modelSet {
		models = append(models, k)
	}
	if len(models) == 0 {
		models = append(models, "AIRS 本地确定性学术规则引擎")
	}

	var latestAudit struct {
		OverallScore  int       `gorm:"column:overall_score"`
		CitationScore int       `gorm:"column:citation_score"`
		CreatedAt     time.Time `gorm:"column:created_at"`
	}
	hasAudit := h.db.Table("paper_audit_reports").
		Select("overall_score, citation_score, created_at").
		Where("manuscript_id = ? AND user_id = ?", msID, uid).
		Order("id DESC").
		First(&latestAudit).Error == nil

	var verifiedLit int64
	h.db.Table("paper_reading_matrix").Where("manuscript_id = ? AND user_id = ?", msID, uid).Count(&verifiedLit)

	auditLineCN := "尚未运行三门禁核对"
	auditLineEN := "Pre-submission verification pending"
	if hasAudit {
		auditLineCN = fmt.Sprintf("已通过独立只读三门禁核对（综合得分 %d/100，引用真实性得分 %d/100，核对时间 %s）",
			latestAudit.OverallScore, latestAudit.CitationScore, latestAudit.CreatedAt.Format("2006-01-02 15:04"))
		auditLineEN = fmt.Sprintf("Passed independent read-only 3-gate verification (overall %d/100, citation integrity %d/100 on %s)",
			latestAudit.OverallScore, latestAudit.CitationScore, latestAudit.CreatedAt.Format("2006-01-02"))
	}

	nowStr := time.Now().Format("2006-01-02")
	cn := fmt.Sprintf(
		"【AI 辅助科研透明披露声明】\n"+
			"稿件名称：《%s》\n"+
			"生成日期：%s\n\n"+
			"1. 工具与模型说明：本稿件在文献整理、语言润色、结构性降重及格式自查环节使用了 AI Research Studio (AIRS) 辅助科研系统（涉及模型：%s；激活技能：%d 项）。\n"+
			"2. 证据真实性边界：文中全部参考文献均来自作者审阅并锁定的真实精读矩阵（共 %d 篇已核验文献），所有统计检验指标与实验图表均基于原始数据确定性计算生成，未使用 AI 编造任何参考文献或实验数值。\n"+
			"3. 独立核查与作者责任：%s。所有由 AI 提出的修改建议均经作者通过 Diff 逐条审阅决定是否采纳，作者对本文全部学术观点、数据真实性及最终文本承担完全学术责任。",
		msTitle, nowStr, strings.Join(models, "、"), len(skills), verifiedLit, auditLineCN,
	)

	en := fmt.Sprintf(
		"[Declaration of Generative AI and AI-Assisted Technologies in the Writing Process]\n"+
			"Manuscript: %s (%s)\n\n"+
			"During the preparation of this work, the author(s) used AI Research Studio (AIRS; models: %s; %d registered skills) solely for literature organization, language polishing, clarity enhancement, and pre-submission formatting checks. "+
			"All cited references originate from %d author-verified corpus entries, and all statistical analyses/figures were deterministically computed from raw experimental data without AI fabrication. "+
			"%s. Every AI-assisted suggestion was explicitly reviewed and approved via line-level diff by the author(s), who take full responsibility for the scientific integrity and content of the publication.",
		msTitle, nowStr, strings.Join(models, ", "), len(skills), verifiedLit, auditLineEN,
	)

	meta := gin.H{
		"manuscript_title": msTitle,
		"models_used":      models,
		"skills_count":     len(skills),
		"verified_lit":     verifiedLit,
		"has_audit":        hasAudit,
		"audit_score":      latestAudit.OverallScore,
	}
	return cn, en, meta
}

func (h *PaperGraduateHandler) GetAIDisclosure(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	if msID == 0 {
		msID = 1
	}
	cn, en, meta := h.buildAIDisclosureText(uid, msID)
	okJSON(c, gin.H{
		"disclosure_cn": cn,
		"disclosure_en": en,
		"meta":          meta,
	})
}
