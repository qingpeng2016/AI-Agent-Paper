package handler

import (
	"net/http"
	"os"
	"strconv"
	"strings"
	"time"

	"github.com/gin-gonic/gin"
	"github.com/qingpeng2016/ai-agent-paper/common/agentruntime"
)

// ==================== Hot-Pluggable Agents ====================

func (h *AdminHandler) ListAgents(c *gin.Context) {
	type agentRow struct {
		ID            uint64    `gorm:"column:id" json:"id"`
		Code          string    `gorm:"column:code" json:"code"`
		Name          string    `gorm:"column:name" json:"name"`
		RoleType      string    `gorm:"column:role_type" json:"role_type"`
		Description   string    `gorm:"column:description" json:"description"`
		ModelConfigID uint64    `gorm:"column:model_config_id" json:"model_config_id"`
		AccessMode    string    `gorm:"column:access_mode" json:"access_mode"`
		Temperature   float64   `gorm:"column:temperature" json:"temperature"`
		MaxTokens     int       `gorm:"column:max_tokens" json:"max_tokens"`
		SystemPrompt  string    `gorm:"column:system_prompt" json:"system_prompt"`
		IsEnabled     bool      `gorm:"column:is_enabled" json:"is_enabled"`
		UpdatedAt     time.Time `gorm:"column:updated_at" json:"updated_at"`
	}
	var agents []agentRow
	h.db.Table("ai_agents").Order("id ASC").Find(&agents)

	// Load model names map
	type modelRow struct {
		ID        uint64 `gorm:"column:id"`
		Label     string `gorm:"column:label"`
		ModelName string `gorm:"column:model_name"`
	}
	var models []modelRow
	h.db.Table("paper_llm_model_config").Select("id, label, model_name").Find(&models)
	modelMap := map[uint64]string{}
	for _, m := range models {
		if m.Label != "" {
			modelMap[m.ID] = m.Label + " (" + m.ModelName + ")"
		} else {
			modelMap[m.ID] = m.ModelName
		}
	}

	// Load bindings + skills
	type bindRow struct {
		AgentID     uint64 `gorm:"column:agent_id"`
		SkillID     uint64 `gorm:"column:skill_id"`
		SkillCode   string `gorm:"column:code"`
		DisplayName string `gorm:"column:display_name"`
		Category    string `gorm:"column:category"`
		IsEnabled   bool   `gorm:"column:is_enabled"`
	}
	var binds []bindRow
	h.db.Table("ai_agent_skill_bindings b").
		Select("b.agent_id, b.skill_id, s.code, s.display_name, s.category, s.is_enabled").
		Joins("JOIN ai_skills s ON s.id = b.skill_id").
		Where("b.is_enabled = 1").
		Order("b.priority ASC, b.id ASC").
		Scan(&binds)

	bindMap := map[uint64][]gin.H{}
	bindIDsMap := map[uint64][]uint64{}
	for _, b := range binds {
		bindMap[b.AgentID] = append(bindMap[b.AgentID], gin.H{
			"id":           b.SkillID,
			"code":         b.SkillCode,
			"display_name": b.DisplayName,
			"category":     b.Category,
			"is_enabled":   b.IsEnabled,
		})
		bindIDsMap[b.AgentID] = append(bindIDsMap[b.AgentID], b.SkillID)
	}

	items := make([]gin.H, 0, len(agents))
	for _, a := range agents {
		modelDisplay := "自动路由（默认活跃模型）"
		if a.ModelConfigID > 0 {
			if name, ok := modelMap[a.ModelConfigID]; ok {
				modelDisplay = name
			}
		}
		mounted := bindMap[a.ID]
		if mounted == nil {
			mounted = []gin.H{}
		}
		mountedIDs := bindIDsMap[a.ID]
		if mountedIDs == nil {
			mountedIDs = []uint64{}
		}
		items = append(items, gin.H{
			"id":               a.ID,
			"code":             a.Code,
			"name":             a.Name,
			"role_type":        a.RoleType,
			"description":      a.Description,
			"model_config_id":  a.ModelConfigID,
			"model_label":      modelDisplay,
			"access_mode":      a.AccessMode,
			"temperature":      a.Temperature,
			"max_tokens":       a.MaxTokens,
			"system_prompt":    a.SystemPrompt,
			"is_enabled":       a.IsEnabled,
			"updated_at":       a.UpdatedAt,
			"mounted_skills":   mounted,
			"mounted_skill_ids": mountedIDs,
		})
	}

	okJSON(c, gin.H{
		"items":         items,
		"heterogeneity": agentruntime.CheckHeterogeneity(h.db),
	})
}

func (h *AdminHandler) SaveAgent(c *gin.Context) {
	var req struct {
		ID            uint64  `json:"id"`
		Code          string  `json:"code"`
		Name          string  `json:"name"`
		RoleType      string  `json:"role_type"`
		Description   string  `json:"description"`
		ModelConfigID uint64  `json:"model_config_id"`
		AccessMode    string  `json:"access_mode"`
		Temperature   float64 `json:"temperature"`
		MaxTokens     int     `json:"max_tokens"`
		SystemPrompt  string  `json:"system_prompt"`
		IsEnabled     *bool   `json:"is_enabled"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数格式错误")
		return
	}
	req.Code = strings.TrimSpace(req.Code)
	req.Name = strings.TrimSpace(req.Name)
	if req.Code == "" || req.Name == "" {
		errJSON(c, http.StatusBadRequest, "请填写 Agent 唯一编码与名称")
		return
	}
	if req.RoleType == "" {
		req.RoleType = "specialist"
	}
	if req.AccessMode != "read_only" && req.AccessMode != "read_write" {
		req.AccessMode = "read_write"
	}
	// Enforce read_only safety on verifier_agent
	if req.Code == "verifier_agent" || req.RoleType == "readonly_verifier" {
		req.AccessMode = "read_only"
	}
	if req.Temperature <= 0 || req.Temperature > 2 {
		req.Temperature = 0.30
	}
	if req.MaxTokens <= 0 {
		req.MaxTokens = 2400
	}
	enabled := 1
	if req.IsEnabled != nil && !*req.IsEnabled {
		enabled = 0
	}

	payload := map[string]any{
		"code":            req.Code,
		"name":            req.Name,
		"role_type":       req.RoleType,
		"description":     strings.TrimSpace(req.Description),
		"model_config_id": req.ModelConfigID,
		"access_mode":     req.AccessMode,
		"temperature":     req.Temperature,
		"max_tokens":      req.MaxTokens,
		"system_prompt":   strings.TrimSpace(req.SystemPrompt),
		"is_enabled":      enabled,
	}

	if req.ID > 0 {
		if err := h.db.Table("ai_agents").Where("id = ?", req.ID).Updates(payload).Error; err != nil {
			errJSON(c, http.StatusBadRequest, "更新 Agent 失败："+err.Error())
			return
		}
		okJSON(c, gin.H{"id": req.ID, "heterogeneity": agentruntime.CheckHeterogeneity(h.db)})
		return
	}

	if err := h.db.Table("ai_agents").Create(payload).Error; err != nil {
		errJSON(c, http.StatusBadRequest, "新增 Agent 失败（编码可能已存在）："+err.Error())
		return
	}
	var created struct {
		ID uint64 `gorm:"column:id"`
	}
	h.db.Table("ai_agents").Select("id").Where("code = ?", req.Code).First(&created)
	okJSON(c, gin.H{"id": created.ID, "heterogeneity": agentruntime.CheckHeterogeneity(h.db)})
}

func (h *AdminHandler) DeleteAgent(c *gin.Context) {
	id, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || id == 0 {
		errJSON(c, http.StatusBadRequest, "无效 Agent ID")
		return
	}
	var row struct {
		Code string `gorm:"column:code"`
	}
	if err := h.db.Table("ai_agents").Select("code").Where("id = ?", id).First(&row).Error; err != nil {
		errJSON(c, http.StatusNotFound, "Agent 不存在")
		return
	}
	if row.Code == "research_agent" || row.Code == "verifier_agent" {
		errJSON(c, http.StatusBadRequest, "核心系统 Agent（research_agent / verifier_agent）不可删除，可直接编辑、切换模型或停用")
		return
	}
	h.db.Table("ai_agent_skill_bindings").Where("agent_id = ?", id).Delete(nil)
	h.db.Table("ai_agents").Where("id = ?", id).Delete(nil)
	okJSON(c, gin.H{"deleted": true})
}

func (h *AdminHandler) UpdateAgentSkills(c *gin.Context) {
	agentID, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || agentID == 0 {
		errJSON(c, http.StatusBadRequest, "无效 Agent ID")
		return
	}
	var req struct {
		SkillIDs []uint64 `json:"skill_ids"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}

	tx := h.db.Begin()
	if err := tx.Table("ai_agent_skill_bindings").Where("agent_id = ?", agentID).Delete(nil).Error; err != nil {
		tx.Rollback()
		errJSON(c, http.StatusInternalServerError, "清理旧挂载失败")
		return
	}
	seen := map[uint64]bool{}
	for idx, sid := range req.SkillIDs {
		if sid == 0 || seen[sid] {
			continue
		}
		seen[sid] = true
		if err := tx.Table("ai_agent_skill_bindings").Create(map[string]any{
			"agent_id":   agentID,
			"skill_id":   sid,
			"priority":   (idx + 1) * 10,
			"is_enabled": 1,
		}).Error; err != nil {
			tx.Rollback()
			errJSON(c, http.StatusInternalServerError, "保存挂载关系失败："+err.Error())
			return
		}
	}
	tx.Commit()
	okJSON(c, gin.H{"agent_id": agentID, "mounted_count": len(seen)})
}

func (h *AdminHandler) TestAgentSkill(c *gin.Context) {
	agentID, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || agentID == 0 {
		errJSON(c, http.StatusBadRequest, "无效 Agent ID")
		return
	}
	var agent struct {
		Code string `gorm:"column:code"`
	}
	if err := h.db.Table("ai_agents").Select("code").Where("id = ?", agentID).First(&agent).Error; err != nil {
		errJSON(c, http.StatusNotFound, "Agent 不存在")
		return
	}
	var req struct {
		SkillCode    string `json:"skill_code"`
		Input        string `json:"input"`
		ExtraContext string `json:"extra_context"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if strings.TrimSpace(req.SkillCode) == "" {
		errJSON(c, http.StatusBadRequest, "请选择要试跑的已挂载 Skill")
		return
	}
	if strings.TrimSpace(req.Input) == "" {
		req.Input = "请按当前 SKILL.md 规则，对以下摘要段落进行学术自查并给出改进建议：本文提出一种基于多智能体的检索增强方法，彻底解决了大模型幻觉问题。"
	}

	res, runErr := agentruntime.RunSkill(c.Request.Context(), h.db, agentruntime.RunRequest{
		AgentCode:    agent.Code,
		SkillCode:    strings.TrimSpace(req.SkillCode),
		Input:        req.Input,
		ExtraContext: req.ExtraContext,
	})
	if runErr != nil {
		errJSON(c, http.StatusBadRequest, runErr.Error())
		return
	}
	okJSON(c, res)
}

// ==================== Hot-Pluggable Skills ====================

func (h *AdminHandler) ListSkills(c *gin.Context) {
	category := strings.TrimSpace(c.Query("category"))
	keyword := strings.TrimSpace(c.Query("keyword"))

	type skillRow struct {
		ID             uint64    `gorm:"column:id" json:"id"`
		Code           string    `gorm:"column:code" json:"code"`
		DisplayName    string    `gorm:"column:display_name" json:"display_name"`
		Category       string    `gorm:"column:category" json:"category"`
		WhenToUse      string    `gorm:"column:when_to_use" json:"when_to_use"`
		SkillMD        string    `gorm:"column:skill_md" json:"skill_md"`
		AllowedTools   string    `gorm:"column:allowed_tools" json:"allowed_tools"`
		DisciplineTags string    `gorm:"column:discipline_tags" json:"discipline_tags"`
		SceneBinding   string    `gorm:"column:scene_binding" json:"scene_binding"`
		SourcePath     string    `gorm:"column:source_path" json:"source_path"`
		Version        string    `gorm:"column:version" json:"version"`
		IsEnabled      bool      `gorm:"column:is_enabled" json:"is_enabled"`
		UpdatedAt      time.Time `gorm:"column:updated_at" json:"updated_at"`
	}
	q := h.db.Table("ai_skills")
	if category != "" && category != "all" {
		q = q.Where("category = ?", category)
	}
	if keyword != "" {
		like := "%" + keyword + "%"
		q = q.Where("code LIKE ? OR display_name LIKE ? OR when_to_use LIKE ? OR scene_binding LIKE ?", like, like, like, like)
	}
	var rows []skillRow
	q.Order("id ASC").Find(&rows)

	type mountRow struct {
		SkillID   uint64 `gorm:"column:skill_id"`
		AgentCode string `gorm:"column:code"`
		AgentName string `gorm:"column:name"`
	}
	var mounts []mountRow
	h.db.Table("ai_agent_skill_bindings b").
		Select("b.skill_id, a.code, a.name").
		Joins("JOIN ai_agents a ON a.id = b.agent_id").
		Where("b.is_enabled = 1").
		Scan(&mounts)
	mountMap := map[uint64][]string{}
	for _, m := range mounts {
		mountMap[m.SkillID] = append(mountMap[m.SkillID], m.AgentCode)
	}

	items := make([]gin.H, 0, len(rows))
	for _, r := range rows {
		agents := mountMap[r.ID]
		if agents == nil {
			agents = []string{}
		}
		items = append(items, gin.H{
			"id":              r.ID,
			"code":            r.Code,
			"display_name":    r.DisplayName,
			"category":        r.Category,
			"when_to_use":     r.WhenToUse,
			"skill_md":        r.SkillMD,
			"allowed_tools":   r.AllowedTools,
			"discipline_tags": r.DisciplineTags,
			"scene_binding":   r.SceneBinding,
			"source_path":     r.SourcePath,
			"version":         r.Version,
			"is_enabled":      r.IsEnabled,
			"updated_at":      r.UpdatedAt,
			"mounted_agents":  agents,
		})
	}
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) SaveSkill(c *gin.Context) {
	var req struct {
		ID             uint64 `json:"id"`
		Code           string `json:"code"`
		DisplayName    string `json:"display_name"`
		Category       string `json:"category"`
		WhenToUse      string `json:"when_to_use"`
		SkillMD        string `json:"skill_md"`
		AllowedTools   string `json:"allowed_tools"`
		DisciplineTags string `json:"discipline_tags"`
		SceneBinding   string `json:"scene_binding"`
		Version        string `json:"version"`
		IsEnabled      *bool  `json:"is_enabled"`
		AutoMountAgent string `json:"auto_mount_agent"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	req.Code = strings.TrimSpace(req.Code)
	req.DisplayName = strings.TrimSpace(req.DisplayName)
	if req.Code == "" || req.DisplayName == "" {
		errJSON(c, http.StatusBadRequest, "请填写 Skill 编码（如 write.revise）与展示名称")
		return
	}
	if strings.TrimSpace(req.Category) == "" {
		req.Category = "自定义扩展"
	}
	if strings.TrimSpace(req.DisciplineTags) == "" {
		req.DisciplineTags = "all"
	}
	if strings.TrimSpace(req.Version) == "" {
		req.Version = "1.0.0"
	}
	enabled := 1
	if req.IsEnabled != nil && !*req.IsEnabled {
		enabled = 0
	}
	payload := map[string]any{
		"code":            req.Code,
		"display_name":    req.DisplayName,
		"category":        strings.TrimSpace(req.Category),
		"when_to_use":     strings.TrimSpace(req.WhenToUse),
		"skill_md":        strings.TrimSpace(req.SkillMD),
		"allowed_tools":   strings.TrimSpace(req.AllowedTools),
		"discipline_tags": strings.TrimSpace(req.DisciplineTags),
		"scene_binding":   strings.TrimSpace(req.SceneBinding),
		"version":         strings.TrimSpace(req.Version),
		"is_enabled":      enabled,
	}

	if req.ID > 0 {
		if err := h.db.Table("ai_skills").Where("id = ?", req.ID).Updates(payload).Error; err != nil {
			errJSON(c, http.StatusBadRequest, "更新 Skill 失败："+err.Error())
			return
		}
		okJSON(c, gin.H{"id": req.ID, "hot_reloaded": true})
		return
	}

	if err := h.db.Table("ai_skills").Create(payload).Error; err != nil {
		errJSON(c, http.StatusBadRequest, "新增 Skill 失败（编码可能已存在）："+err.Error())
		return
	}
	var created struct {
		ID uint64 `gorm:"column:id"`
	}
	h.db.Table("ai_skills").Select("id").Where("code = ?", req.Code).First(&created)

	// Optional instant auto-mount to specified agent (e.g. research_agent)
	mountCode := strings.TrimSpace(req.AutoMountAgent)
	if mountCode != "" && created.ID > 0 {
		var a struct {
			ID uint64 `gorm:"column:id"`
		}
		if err := h.db.Table("ai_agents").Select("id").Where("code = ?", mountCode).First(&a).Error; err == nil && a.ID > 0 {
			_ = h.db.Table("ai_agent_skill_bindings").Create(map[string]any{
				"agent_id":   a.ID,
				"skill_id":   created.ID,
				"priority":   200,
				"is_enabled": 1,
			}).Error
		}
	}
	okJSON(c, gin.H{"id": created.ID, "hot_reloaded": true})
}

func (h *AdminHandler) DeleteSkill(c *gin.Context) {
	id, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || id == 0 {
		errJSON(c, http.StatusBadRequest, "无效 Skill ID")
		return
	}
	h.db.Table("ai_agent_skill_bindings").Where("skill_id = ?", id).Delete(nil)
	h.db.Table("ai_skills").Where("id = ?", id).Delete(nil)
	okJSON(c, gin.H{"deleted": true})
}

func (h *AdminHandler) SyncDiskSkills(c *gin.Context) {
	var req struct {
		AutoMountResearch *bool `json:"auto_mount_research"`
	}
	_ = c.ShouldBindJSON(&req)
	autoMount := true
	if req.AutoMountResearch != nil {
		autoMount = *req.AutoMountResearch
	}
	wd, _ := os.Getwd()
	res, err := agentruntime.SyncDiskSkills(h.db, wd, autoMount)
	if err != nil {
		errJSON(c, http.StatusInternalServerError, "扫描磁盘 SKILL.md 失败："+err.Error())
		return
	}
	okJSON(c, res)
}

func (h *AdminHandler) ListAgentRuns(c *gin.Context) {
	type runRow struct {
		ID             uint64    `gorm:"column:id" json:"id"`
		AgentCode      string    `gorm:"column:agent_code" json:"agent_code"`
		SkillCode      string    `gorm:"column:skill_code" json:"skill_code"`
		ModelName      string    `gorm:"column:model_name" json:"model_name"`
		ManuscriptID   uint64    `gorm:"column:manuscript_id" json:"manuscript_id"`
		UserID         uint64    `gorm:"column:user_id" json:"user_id"`
		UsedLiveLLM    bool      `gorm:"column:used_live_llm" json:"used_live_llm"`
		Layer1CatalogN int       `gorm:"column:layer1_catalog_n" json:"layer1_catalog_n"`
		InputPreview   string    `gorm:"column:input_preview" json:"input_preview"`
		OutputPreview  string    `gorm:"column:output_preview" json:"output_preview"`
		LatencyMs      int       `gorm:"column:latency_ms" json:"latency_ms"`
		Status         string    `gorm:"column:status" json:"status"`
		CreatedAt      time.Time `gorm:"column:created_at" json:"created_at"`
	}
	var rows []runRow
	h.db.Table("ai_agent_runs").Order("id DESC").Limit(50).Find(&rows)
	okJSON(c, gin.H{"items": rows})
}

// ==================== Unified Legacy Strategy Routes ====================

func (h *AdminHandler) ListStrategyRoutes(c *gin.Context) {
	type routeRow struct {
		ID            uint64    `gorm:"column:id" json:"id"`
		StageCode     string    `gorm:"column:stage_code" json:"stage_code"`
		ModelConfigID uint64    `gorm:"column:model_config_id" json:"model_config_id"`
		Priority      int       `gorm:"column:priority" json:"priority"`
		Enabled       bool      `gorm:"column:enabled" json:"enabled"`
		UpdatedAt     time.Time `gorm:"column:updated_at" json:"updated_at"`
	}
	var rows []routeRow
	h.db.Table("paper_llm_strategy_route").Order("priority ASC, id ASC").Find(&rows)
	okJSON(c, gin.H{"items": rows})
}

func (h *AdminHandler) SaveStrategyRoute(c *gin.Context) {
	var req struct {
		ID            uint64 `json:"id"`
		StageCode     string `json:"stage_code"`
		ModelConfigID uint64 `json:"model_config_id"`
		Priority      int    `json:"priority"`
		Enabled       *bool  `json:"enabled"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	enabled := 1
	if req.Enabled != nil && !*req.Enabled {
		enabled = 0
	}
	if req.Priority <= 0 {
		req.Priority = 10
	}
	if req.ID > 0 {
		h.db.Table("paper_llm_strategy_route").Where("id = ?", req.ID).Updates(map[string]any{
			"model_config_id": req.ModelConfigID,
			"priority":        req.Priority,
			"enabled":         enabled,
		})
		okJSON(c, gin.H{"id": req.ID})
		return
	}
	if strings.TrimSpace(req.StageCode) == "" {
		errJSON(c, http.StatusBadRequest, "请填写 stage_code")
		return
	}
	h.db.Table("paper_llm_strategy_route").Create(map[string]any{
		"stage_code":      strings.TrimSpace(req.StageCode),
		"model_config_id": req.ModelConfigID,
		"priority":        req.Priority,
		"enabled":         enabled,
	})
	okJSON(c, gin.H{"saved": true})
}
