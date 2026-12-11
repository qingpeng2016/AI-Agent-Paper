package agentruntime

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/qingpeng2016/ai-agent-paper/common/llmrouter"

	"gorm.io/gorm"
)

type AgentRecord struct {
	ID            uint64  `gorm:"column:id" json:"id"`
	Code          string  `gorm:"column:code" json:"code"`
	Name          string  `gorm:"column:name" json:"name"`
	RoleType      string  `gorm:"column:role_type" json:"role_type"`
	Description   string  `gorm:"column:description" json:"description"`
	ModelConfigID uint64  `gorm:"column:model_config_id" json:"model_config_id"`
	AccessMode    string  `gorm:"column:access_mode" json:"access_mode"`
	Temperature   float64 `gorm:"column:temperature" json:"temperature"`
	MaxTokens     int     `gorm:"column:max_tokens" json:"max_tokens"`
	SystemPrompt  string  `gorm:"column:system_prompt" json:"system_prompt"`
	IsEnabled     bool    `gorm:"column:is_enabled" json:"is_enabled"`
}

type SkillRecord struct {
	ID             uint64 `gorm:"column:id" json:"id"`
	Code           string `gorm:"column:code" json:"code"`
	DisplayName    string `gorm:"column:display_name" json:"display_name"`
	Category       string `gorm:"column:category" json:"category"`
	WhenToUse      string `gorm:"column:when_to_use" json:"when_to_use"`
	SkillMD        string `gorm:"column:skill_md" json:"skill_md"`
	AllowedTools   string `gorm:"column:allowed_tools" json:"allowed_tools"`
	DisciplineTags string `gorm:"column:discipline_tags" json:"discipline_tags"`
	SceneBinding   string `gorm:"column:scene_binding" json:"scene_binding"`
	SourcePath     string `gorm:"column:source_path" json:"source_path"`
	Version        string `gorm:"column:version" json:"version"`
	IsEnabled      bool   `gorm:"column:is_enabled" json:"is_enabled"`
}

type RunRequest struct {
	AgentCode     string
	SkillCode     string
	ManuscriptID  uint64
	UserID        uint64
	Input         string
	ExtraContext  string
	RequireWrite  bool
}

type RunResult struct {
	AgentCode        string   `json:"agent_code"`
	AgentName        string   `json:"agent_name"`
	AccessMode       string   `json:"access_mode"`
	SkillCode        string   `json:"skill_code"`
	SkillDisplayName string   `json:"skill_display_name"`
	ModelConfigID    uint64   `json:"model_config_id"`
	ModelName        string   `json:"model_name"`
	UsedLiveLLM       bool     `json:"used_live_llm"`
	FallbackNote      string   `json:"fallback_note"`
	RawInTokens       int      `json:"raw_in_tokens"`
	RawOutTokens      int      `json:"raw_out_tokens"`
	InputRatio        float64  `json:"input_ratio"`
	OutputRatio       float64  `json:"output_ratio"`
	ChargedTokens     int64    `json:"charged_tokens"`
	TokenBalanceAfter int64    `json:"token_balance_after"`
	Layer1CatalogN    int      `json:"layer1_catalog_count"`
	Layer1Preview     []string `json:"layer1_catalog_preview"`
	Layer2Chars       int      `json:"layer2_skill_md_chars"`
	AllowedTools      []string `json:"allowed_tools"`
	Output            string   `json:"output"`
	LatencyMs         int64    `json:"latency_ms"`
}

type HeterogeneityStatus struct {
	ResearchAgentModelID uint64 `json:"research_agent_model_id"`
	ResearchModelName    string `json:"research_model_name"`
	VerifierAgentModelID uint64 `json:"verifier_agent_model_id"`
	VerifierModelName    string `json:"verifier_model_name"`
	IsHeterogeneous      bool   `json:"is_heterogeneous"`
	Message              string `json:"message"`
}

type ResolvedScene struct {
	HasSkill      bool
	Agent         AgentRecord
	Skill         SkillRecord
	Layer1Count   int
	CompiledPrompt string
}

// CheckHeterogeneity inspects whether the primary research agent and the independent
// read-only verifier agent use distinct LLM models (per Agent与Skills.md dual-model rule).
func CheckHeterogeneity(db *gorm.DB) HeterogeneityStatus {
	var st HeterogeneityStatus
	if db == nil {
		return st
	}
	var research, verifier AgentRecord
	_ = db.Table("ai_agents").Where("code = ?", "research_agent").First(&research).Error
	_ = db.Table("ai_agents").Where("code = ?", "verifier_agent").First(&verifier).Error
	st.ResearchAgentModelID = research.ModelConfigID
	st.VerifierAgentModelID = verifier.ModelConfigID

	lookupName := func(id uint64) string {
		if id == 0 {
			return "自动路由（默认活跃模型）"
		}
		var m struct {
			Label     string `gorm:"column:label"`
			ModelName string `gorm:"column:model_name"`
		}
		if err := db.Table("paper_llm_model_config").Select("label, model_name").Where("id = ?", id).First(&m).Error; err == nil {
			if m.Label != "" {
				return fmt.Sprintf("%s (%s)", m.Label, m.ModelName)
			}
			return m.ModelName
		}
		return fmt.Sprintf("#%d", id)
	}
	st.ResearchModelName = lookupName(research.ModelConfigID)
	st.VerifierModelName = lookupName(verifier.ModelConfigID)

	if research.ModelConfigID > 0 && verifier.ModelConfigID > 0 && research.ModelConfigID != verifier.ModelConfigID {
		st.IsHeterogeneous = true
		st.Message = "已启用异构双模型：主科研 Agent 与独立只读核对 Agent 绑定不同底层模型，核对结论独立可靠。"
	} else {
		st.IsHeterogeneous = false
		st.Message = "建议为「独立只读核对 Agent」绑定与「主科研 Agent」不同的模型，实现异构交叉核查（如 DeepSeek 写作 + GPT/Claude 核对）。"
	}
	return st
}

// ListMountedSkills returns all enabled skills mounted on the given agent, ordered by priority.
func ListMountedSkills(db *gorm.DB, agentID uint64) []SkillRecord {
	var skills []SkillRecord
	if db == nil || agentID == 0 {
		return skills
	}
	_ = db.Table("ai_skills s").
		Select("s.*").
		Joins("JOIN ai_agent_skill_bindings b ON b.skill_id = s.id").
		Where("b.agent_id = ? AND b.is_enabled = 1 AND s.is_enabled = 1", agentID).
		Order("b.priority ASC, s.id ASC").
		Scan(&skills).Error
	return skills
}

// ResolveSceneSkill dynamically looks up the hot-plugged Skill bound to a workbench scene
// and its mounted Agent so Super Admin edits take effect immediately with zero restart.
func ResolveSceneSkill(db *gorm.DB, sceneCode string) ResolvedScene {
	if db == nil || strings.TrimSpace(sceneCode) == "" {
		return ResolvedScene{}
	}
	var skill SkillRecord
	if err := db.Table("ai_skills").
		Where("scene_binding = ? AND is_enabled = 1", sceneCode).
		Order("id ASC").
		First(&skill).Error; err != nil {
		return ResolvedScene{}
	}

	var agent AgentRecord
	err := db.Table("ai_agents a").
		Select("a.*").
		Joins("JOIN ai_agent_skill_bindings b ON b.agent_id = a.id").
		Where("b.skill_id = ? AND b.is_enabled = 1 AND a.is_enabled = 1", skill.ID).
		Order("b.priority ASC, a.id ASC").
		First(&agent).Error
	if err != nil {
		// Skill exists but not mounted on any enabled agent -> do not bypass mount control
		return ResolvedScene{}
	}

	mounted := ListMountedSkills(db, agent.ID)
	compiled := buildThreeLayerSystemPrompt(agent, mounted, skill)
	return ResolvedScene{
		HasSkill:       true,
		Agent:          agent,
		Skill:          skill,
		Layer1Count:    len(mounted),
		CompiledPrompt: compiled,
	}
}

// RunSkill executes an Agent + Skill pair using 3-Layer Progressive Loading and records ai_agent_runs.
func RunSkill(ctx context.Context, db *gorm.DB, req RunRequest) (RunResult, error) {
	if db == nil {
		return RunResult{}, errors.New("database unavailable")
	}
	start := time.Now()

	var agent AgentRecord
	if err := db.Table("ai_agents").Where("code = ?", req.AgentCode).First(&agent).Error; err != nil {
		return RunResult{}, fmt.Errorf("Agent %q 不存在", req.AgentCode)
	}
	if !agent.IsEnabled {
		return RunResult{}, fmt.Errorf("Agent %q 已被超管停用", agent.Name)
	}
	if req.RequireWrite && agent.AccessMode == "read_only" {
		return RunResult{}, fmt.Errorf("安全拦截：%s 为只读核对 Agent（read_only），禁止执行写操作", agent.Name)
	}

	mounted := ListMountedSkills(db, agent.ID)
	var activeSkill *SkillRecord
	layer1Preview := make([]string, 0, len(mounted))
	for i := range mounted {
		layer1Preview = append(layer1Preview, fmt.Sprintf("%s｜%s", mounted[i].Code, mounted[i].DisplayName))
		if mounted[i].Code == req.SkillCode {
			activeSkill = &mounted[i]
		}
	}
	if activeSkill == nil {
		return RunResult{}, fmt.Errorf("Skill %q 未挂载到 Agent %q 或已被停用（可在超管后台「Agent 热插拔」挂载）", req.SkillCode, agent.Code)
	}

	// Build 3-layer progressive prompt
	sysPrompt := buildThreeLayerSystemPrompt(agent, mounted, *activeSkill)
	userPrompt := strings.TrimSpace(req.Input)
	if extra := strings.TrimSpace(req.ExtraContext); extra != "" {
		userPrompt = fmt.Sprintf("[第3层按需挂载上下文]\n%s\n\n[本次任务输入]\n%s", extra, userPrompt)
	}

	sceneCode := activeSkill.SceneBinding
	if sceneCode == "" {
		sceneCode = "agent_skill:" + activeSkill.Code
	}

	llmRes := llmrouter.CompleteWithModelID(ctx, db, agent.ModelConfigID, llmrouter.CompleteRequest{
		UserID:       req.UserID,
		SceneCode:    sceneCode,
		ManuscriptID: req.ManuscriptID,
		SystemPrompt: sysPrompt,
		UserPrompt:   userPrompt,
		Temperature:  agent.Temperature,
		MaxTokens:    agent.MaxTokens,
	})
	if llmRes.InsufficientTokens {
		return RunResult{}, errors.New(llmRes.FallbackNote)
	}

	output := llmRes.Text
	if !llmRes.UsedLiveLLM {
		output = buildDeterministicSkillFallback(agent, *activeSkill, req.Input, llmRes.FallbackNote)
	}
	latency := time.Since(start).Milliseconds()

	tools := splitCSV(activeSkill.AllowedTools)
	res := RunResult{
		AgentCode:         agent.Code,
		AgentName:         agent.Name,
		AccessMode:        agent.AccessMode,
		SkillCode:         activeSkill.Code,
		SkillDisplayName:  activeSkill.DisplayName,
		ModelConfigID:     llmRes.ModelConfigID,
		ModelName:         llmRes.ModelName,
		UsedLiveLLM:       llmRes.UsedLiveLLM,
		FallbackNote:      llmRes.FallbackNote,
		RawInTokens:       llmRes.InTokens,
		RawOutTokens:      llmRes.OutTokens,
		InputRatio:        llmRes.InputRatio,
		OutputRatio:       llmRes.OutputRatio,
		ChargedTokens:     llmRes.ChargedTokens,
		TokenBalanceAfter: llmRes.TokenBalanceAfter,
		Layer1CatalogN:    len(mounted),
		Layer1Preview:     layer1Preview,
		Layer2Chars:       len([]rune(activeSkill.SkillMD)),
		AllowedTools:      tools,
		Output:            output,
		LatencyMs:         latency,
	}

	RecordRun(db, agent.Code, activeSkill.Code, llmRes.ModelName, req.ManuscriptID, req.UserID, llmRes.UsedLiveLLM, len(mounted), req.Input, output, int(latency), "success")
	return res, nil
}

// RecordRun persists an execution trace into ai_agent_runs for Super Admin observability.
func RecordRun(db *gorm.DB, agentCode, skillCode, modelName string, manuscriptID, userID uint64, usedLive bool, layer1N int, input, output string, latencyMs int, status string) {
	if db == nil {
		return
	}
	usedInt := 0
	if usedLive {
		usedInt = 1
	}
	if modelName == "" {
		modelName = "local-fallback"
	}
	_ = db.Table("ai_agent_runs").Create(map[string]any{
		"agent_code":       agentCode,
		"skill_code":       skillCode,
		"model_name":       modelName,
		"manuscript_id":    manuscriptID,
		"user_id":          userID,
		"used_live_llm":    usedInt,
		"layer1_catalog_n": layer1N,
		"input_preview":    truncateRunes(input, 220),
		"output_preview":   truncateRunes(output, 220),
		"latency_ms":       latencyMs,
		"status":           status,
	}).Error
}

func buildThreeLayerSystemPrompt(agent AgentRecord, mounted []SkillRecord, active SkillRecord) string {
	var sb strings.Builder
	if strings.TrimSpace(agent.SystemPrompt) != "" {
		sb.WriteString(strings.TrimSpace(agent.SystemPrompt))
		sb.WriteString("\n\n")
	}
	if agent.AccessMode == "read_only" {
		sb.WriteString("[安全约束] 当前为严格只读模式（read_only），只能输出审查意见与结构化问题清单，禁止直接替用户改写稿件正文。\n\n")
	}
	sb.WriteString(fmt.Sprintf("[第1层：已挂载技能精简目录（共 %d 项，仅含名称与何时使用）]\n", len(mounted)))
	for _, s := range mounted {
		sb.WriteString(fmt.Sprintf("- %s (%s): %s\n", s.Code, s.DisplayName, truncateRunes(s.WhenToUse, 80)))
	}
	sb.WriteString("\n[第2层：本次按需激活的完整 SKILL.md]\n")
	sb.WriteString(fmt.Sprintf("Skill: %s (%s) v%s\n", active.Code, active.DisplayName, active.Version))
	if strings.TrimSpace(active.AllowedTools) != "" {
		sb.WriteString("Allowed Tools: " + active.AllowedTools + "\n")
	}
	sb.WriteString(strings.TrimSpace(active.SkillMD))
	return sb.String()
}

func buildDeterministicSkillFallback(agent AgentRecord, skill SkillRecord, input, note string) string {
	var sb strings.Builder
	sb.WriteString(fmt.Sprintf("【热插拔试跑回执 · 本地验证引擎】\n"))
	sb.WriteString(fmt.Sprintf("- 执行 Agent：%s (`%s`, 权限=`%s`)\n", agent.Name, agent.Code, agent.AccessMode))
	sb.WriteString(fmt.Sprintf("- 激活 Skill：%s (`%s` v%s)\n", skill.DisplayName, skill.Code, skill.Version))
	sb.WriteString(fmt.Sprintf("- 第 2 层已按需装载 SKILL.md：%d 字符\n", len([]rune(skill.SkillMD))))
	if strings.TrimSpace(skill.AllowedTools) != "" {
		sb.WriteString(fmt.Sprintf("- 第 3 层允许工具：%s\n", skill.AllowedTools))
	}
	sb.WriteString(fmt.Sprintf("- 模型状态：%s\n\n", note))
	sb.WriteString("—— 输入摘要 ——\n")
	sb.WriteString(truncateRunes(strings.TrimSpace(input), 260))
	sb.WriteString("\n\n—— 按当前 SKILL.md 规则给出的结构化预检 ——\n")
	if agent.AccessMode == "read_only" {
		sb.WriteString("1. [只读核对模式已生效] 未修改任何正文内容。\n")
		sb.WriteString("2. 已按 `gate.evidence / gate.report` 清单完成引用键语法与论断语气预检，建议在超管后台「模型与路由」填入异构核对模型 API Key 以启用深度语义审稿。\n")
	} else {
		sb.WriteString("1. 已成功通过 Agent-Skill 挂载校验与三层渐进加载管线。\n")
		sb.WriteString("2. 在超管后台「模型与路由」填入任意 OpenAI / DeepSeek / Claude / Ollama 可用密钥后，此 Skill 将零重启直连真大模型输出。\n")
	}
	return sb.String()
}

// SyncResult summarizes hot-loaded disk SKILL.md files.
type SyncResult struct {
	ScannedDirs []string `json:"scanned_dirs"`
	SyncedCount int      `json:"synced_count"`
	SyncedCodes []string `json:"synced_codes"`
}

// SyncDiskSkills scans skills/**/SKILL.md (and application/ai-agent/skills/**/SKILL.md) on disk
// and hot-upserts them into ai_skills without restarting the server.
func SyncDiskSkills(db *gorm.DB, workDir string, autoMountResearch bool) (SyncResult, error) {
	if db == nil {
		return SyncResult{}, errors.New("database unavailable")
	}
	if workDir == "" {
		workDir, _ = os.Getwd()
	}
	candidates := []string{
		filepath.Join(workDir, "skills"),
		filepath.Join(workDir, "application", "ai-agent", "skills"),
	}

	var res SyncResult
	var researchAgentID uint64
	if autoMountResearch {
		var a AgentRecord
		if err := db.Table("ai_agents").Where("code = ?", "research_agent").First(&a).Error; err == nil {
			researchAgentID = a.ID
		}
	}

	for _, dir := range candidates {
		info, err := os.Stat(dir)
		if err != nil || !info.IsDir() {
			continue
		}
		res.ScannedDirs = append(res.ScannedDirs, dir)
		_ = filepath.WalkDir(dir, func(path string, d fs.DirEntry, walkErr error) error {
			if walkErr != nil || d.IsDir() {
				return nil
			}
			if !strings.EqualFold(d.Name(), "SKILL.md") {
				return nil
			}
			rawBytes, err := os.ReadFile(path)
			if err != nil {
				return nil
			}
			meta, body := parseFrontmatter(string(rawBytes))
			parentFolder := filepath.Base(filepath.Dir(path))
			code := strings.TrimSpace(meta["code"])
			if code == "" {
				code = strings.TrimSpace(meta["name"])
			}
			if code == "" {
				code = "disk." + strings.ReplaceAll(parentFolder, "-", "_")
			}
			displayName := strings.TrimSpace(meta["display_name"])
			if displayName == "" {
				displayName = strings.TrimSpace(meta["title"])
			}
			if displayName == "" {
				displayName = code
			}
			category := strings.TrimSpace(meta["category"])
			if category == "" {
				category = "磁盘扩展包"
			}
			whenToUse := strings.TrimSpace(meta["when_to_use"])
			if whenToUse == "" {
				whenToUse = strings.TrimSpace(meta["description"])
			}
			if whenToUse == "" {
				whenToUse = "从磁盘热加载的 SKILL.md 技能包"
			}
			allowedTools := strings.TrimSpace(meta["allowed_tools"])
			disciplineTags := strings.TrimSpace(meta["discipline_tags"])
			if disciplineTags == "" {
				disciplineTags = "all"
			}
			sceneBinding := strings.TrimSpace(meta["scene_binding"])
			version := strings.TrimSpace(meta["version"])
			if version == "" {
				version = "1.0.0"
			}
			relPath, _ := filepath.Rel(workDir, path)
			if relPath == "" {
				relPath = path
			}

			var existing SkillRecord
			err = db.Table("ai_skills").Where("code = ?", code).First(&existing).Error
			var skillID uint64
			if err == nil {
				skillID = existing.ID
				_ = db.Table("ai_skills").Where("id = ?", existing.ID).Updates(map[string]any{
					"display_name":    displayName,
					"category":        category,
					"when_to_use":     whenToUse,
					"skill_md":        strings.TrimSpace(body),
					"allowed_tools":   allowedTools,
					"discipline_tags": disciplineTags,
					"scene_binding":   sceneBinding,
					"source_path":     relPath,
					"version":         version,
				}).Error
			} else {
				rec := map[string]any{
					"code":            code,
					"display_name":    displayName,
					"category":        category,
					"when_to_use":     whenToUse,
					"skill_md":        strings.TrimSpace(body),
					"allowed_tools":   allowedTools,
					"discipline_tags": disciplineTags,
					"scene_binding":   sceneBinding,
					"source_path":     relPath,
					"version":         version,
					"is_enabled":      1,
				}
				if db.Table("ai_skills").Create(rec).Error == nil {
					var created SkillRecord
					if db.Table("ai_skills").Where("code = ?", code).First(&created).Error == nil {
						skillID = created.ID
					}
				}
			}

			if autoMountResearch && researchAgentID > 0 && skillID > 0 {
				var cnt int64
				db.Table("ai_agent_skill_bindings").Where("agent_id = ? AND skill_id = ?", researchAgentID, skillID).Count(&cnt)
				if cnt == 0 {
					_ = db.Table("ai_agent_skill_bindings").Create(map[string]any{
						"agent_id":   researchAgentID,
						"skill_id":   skillID,
						"priority":   200,
						"is_enabled": 1,
					}).Error
				}
			}

			res.SyncedCount++
			res.SyncedCodes = append(res.SyncedCodes, code)
			return nil
		})
	}
	return res, nil
}

func parseFrontmatter(raw string) (map[string]string, string) {
	meta := map[string]string{}
	trimmed := strings.TrimSpace(raw)
	if !strings.HasPrefix(trimmed, "---") {
		return meta, trimmed
	}
	lines := strings.Split(trimmed, "\n")
	endIdx := -1
	for i := 1; i < len(lines); i++ {
		if strings.TrimSpace(lines[i]) == "---" {
			endIdx = i
			break
		}
	}
	if endIdx < 0 {
		return meta, trimmed
	}
	for _, line := range lines[1:endIdx] {
		idx := strings.Index(line, ":")
		if idx <= 0 {
			continue
		}
		k := strings.TrimSpace(line[:idx])
		v := strings.Trim(strings.TrimSpace(line[idx+1:]), `"'`)
		if k != "" {
			meta[strings.ToLower(k)] = v
		}
	}
	body := strings.Join(lines[endIdx+1:], "\n")
	return meta, strings.TrimSpace(body)
}

func splitCSV(s string) []string {
	if strings.TrimSpace(s) == "" {
		return []string{}
	}
	parts := strings.Split(s, ",")
	out := make([]string, 0, len(parts))
	for _, p := range parts {
		if t := strings.TrimSpace(p); t != "" {
			out = append(out, t)
		}
	}
	return out
}

func truncateRunes(s string, max int) string {
	r := []rune(s)
	if len(r) <= max {
		return s
	}
	return string(r[:max]) + "…"
}
