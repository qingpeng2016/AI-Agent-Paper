package handler

import (
	"encoding/json"
	"net/http"
	"strings"
	"time"

	"github.com/gin-gonic/gin"
	"github.com/qingpeng2016/ai-agent-paper/common/auth"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
	"github.com/qingpeng2016/ai-agent-paper/common/llmrouter"
	"golang.org/x/crypto/bcrypt"
	"gorm.io/gorm"
)

type AdminHandler struct {
	db *gorm.DB
}

func NewAdminHandler(db *gorm.DB) *AdminHandler {
	return &AdminHandler{db: db}
}

type adminUserRow struct {
	ID           uint       `gorm:"column:id;primaryKey" json:"id"`
	Username     string     `gorm:"column:username" json:"username"`
	PasswordHash string     `gorm:"column:password_hash" json:"-"`
	Nickname     string     `gorm:"column:nickname" json:"nickname"`
	Role         string     `gorm:"column:role" json:"role"`
	Status       string     `gorm:"column:status" json:"status"`
	LastLoginAt  *time.Time `gorm:"column:last_login_at" json:"last_login_at"`
	CreatedAt    time.Time  `gorm:"column:created_at" json:"created_at"`
}

func (adminUserRow) TableName() string { return "admin_users" }

func (h *AdminHandler) Login(c *gin.Context) {
	var req struct {
		Username string `json:"username"`
		Password string `json:"password"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	username := strings.TrimSpace(req.Username)
	if username == "" || req.Password == "" {
		errJSON(c, http.StatusBadRequest, "请输入管理员账号与密码")
		return
	}
	var admin adminUserRow
	if err := h.db.Where("username = ?", username).First(&admin).Error; err != nil {
		errJSON(c, http.StatusUnauthorized, "管理员账号或密码错误")
		return
	}
	if admin.Status != "active" {
		errJSON(c, http.StatusForbidden, "该管理员账号已禁用")
		return
	}
	if err := bcrypt.CompareHashAndPassword([]byte(admin.PasswordHash), []byte(req.Password)); err != nil {
		errJSON(c, http.StatusUnauthorized, "管理员账号或密码错误")
		return
	}
	token, err := auth.IssueAdminToken(admin.ID, admin.Username, admin.Role)
	if err != nil {
		errJSON(c, http.StatusInternalServerError, "签发凭证失败")
		return
	}
	now := time.Now()
	_ = h.db.Model(&admin).Update("last_login_at", now)
	admin.LastLoginAt = &now
	c.SetCookie(auth.AdminTokenCookie, token, int(auth.AdminTokenTTL.Seconds()), "/", "", false, false)
	okJSON(c, gin.H{"token": token, "admin": admin})
}

func (h *AdminHandler) Me(c *gin.Context) {
	claims, ok := middleware.AdminClaimsFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var admin adminUserRow
	if err := h.db.First(&admin, claims.AdminID).Error; err != nil {
		errJSON(c, http.StatusUnauthorized, "管理员不存在")
		return
	}
	okJSON(c, admin)
}

func (h *AdminHandler) Dashboard(c *gin.Context) {
	var usersTotal, msTotal, litTotal, figTotal, auditTotal, llmCalls, rebuttalTotal, reportTotal int64
	h.db.Table("users").Count(&usersTotal)
	h.db.Table("paper_manuscript").Where("status = 'active'").Count(&msTotal)
	h.db.Table("paper_user_literature").Where("status = 'active'").Count(&litTotal)
	h.db.Table("paper_user_figure").Where("status = 'active'").Count(&figTotal)
	h.db.Table("paper_audit_reports").Count(&auditTotal)
	h.db.Table("paper_llm_call_logs").Count(&llmCalls)
	h.db.Table("paper_rebuttal_items").Count(&rebuttalTotal)
	h.db.Table("paper_course_reports").Count(&reportTotal)

	var totalTokens uint64
	_ = h.db.Table("paper_llm_model_config").Select("COALESCE(SUM(use_in_tokens + use_out_tokens), 0)").Scan(&totalTokens)

	type userLite struct {
		ID            uint      `json:"id"`
		Email         string    `json:"email"`
		Phone         string    `json:"phone"`
		Nickname      string    `json:"nickname"`
		Status        string    `json:"status"`
		WalletBalance float64   `json:"wallet_balance"`
		CreatedAt     time.Time `json:"created_at"`
	}
	var recentUsers []userLite
	_ = h.db.Table("users").
		Select("id, IFNULL(email,'') AS email, IFNULL(phone,'') AS phone, IFNULL(nickname,'') AS nickname, status, wallet_balance, created_at").
		Order("id DESC").Limit(8).Scan(&recentUsers)

	type msLite struct {
		ID               uint64    `json:"id"`
		UserID           uint      `json:"user_id"`
		Title            string    `json:"title"`
		Language         string    `json:"language"`
		DraftWordCount   uint      `json:"draft_word_count"`
		DraftStatus      string    `json:"draft_status"`
		SubmissionStatus string    `json:"submission_status"`
		UpdatedAt        time.Time `json:"updated_at"`
	}
	var recentMs []msLite
	_ = h.db.Table("paper_manuscript").
		Select("id, user_id, title, language, IFNULL(draft_word_count,0) AS draft_word_count, draft_status, submission_status, updated_at").
		Order("updated_at DESC").Limit(8).Scan(&recentMs)

	okJSON(c, gin.H{
		"kpi": gin.H{
			"users_total":         usersTotal,
			"manuscripts_total":   msTotal,
			"literature_total":    litTotal,
			"figures_total":       figTotal,
			"audit_reports_total": auditTotal,
			"rebuttals_total":     rebuttalTotal,
			"course_reports":      reportTotal,
			"llm_calls_total":     llmCalls,
			"llm_tokens_total":    totalTokens,
		},
		"recent_users":       recentUsers,
		"recent_manuscripts": recentMs,
	})
}

// ---------- 用户管理 ----------

func (h *AdminHandler) ListUsers(c *gin.Context) {
	kw := strings.TrimSpace(c.Query("keyword"))
	type row struct {
		ID                uint       `json:"id"`
		Email             string     `json:"email"`
		Phone             string     `json:"phone"`
		Nickname          string     `json:"nickname"`
		Status            string     `json:"status"`
		WalletBalance     float64    `json:"wallet_balance"`
		CommissionBalance float64    `json:"commission_balance"`
		LastLoginAt       *time.Time `json:"last_login_at"`
		CreatedAt         time.Time  `json:"created_at"`
		ManuscriptCount   int64      `json:"manuscript_count"`
	}
	q := h.db.Table("users u").
		Select("u.id, IFNULL(u.email,'') AS email, IFNULL(u.phone,'') AS phone, IFNULL(u.nickname,'') AS nickname, u.status, u.wallet_balance, u.commission_balance, u.last_login_at, u.created_at, (SELECT COUNT(*) FROM paper_manuscript m WHERE m.user_id = u.id AND m.status = 'active') AS manuscript_count")
	if kw != "" {
		like := "%" + kw + "%"
		q = q.Where("(u.email LIKE ? OR u.phone LIKE ? OR u.nickname LIKE ?)", like, like, like)
	}
	var items []row
	_ = q.Order("u.id DESC").Limit(100).Scan(&items)
	okJSON(c, gin.H{"items": items, "total": len(items)})
}

func (h *AdminHandler) UpdateUserStatus(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	var req struct {
		Status string `json:"status"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if req.Status != "active" && req.Status != "disabled" && req.Status != "banned" {
		errJSON(c, http.StatusBadRequest, "无效状态")
		return
	}
	_ = h.db.Table("users").Where("id = ?", id).Update("status", req.Status)
	okJSON(c, gin.H{"id": id, "status": req.Status})
}

func (h *AdminHandler) AdjustUserWallet(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	var req struct {
		Delta  float64 `json:"delta"`
		Remark string  `json:"remark"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || req.Delta == 0 {
		errJSON(c, http.StatusBadRequest, "请填写非零调额金额")
		return
	}
	var bal float64
	if err := h.db.Table("users").Select("wallet_balance").Where("id = ?", id).Scan(&bal).Error; err != nil {
		errJSON(c, http.StatusNotFound, "用户不存在")
		return
	}
	after := bal + req.Delta
	if after < 0 {
		errJSON(c, http.StatusBadRequest, "余额不足以扣减")
		return
	}
	remark := strings.TrimSpace(req.Remark)
	if remark == "" {
		remark = "超管手工调额"
	}
	err := h.db.Transaction(func(tx *gorm.DB) error {
		if err := tx.Table("users").Where("id = ?", id).Update("wallet_balance", after).Error; err != nil {
			return err
		}
		flowType := "recharge"
		if req.Delta < 0 {
			flowType = "admin_deduct"
		}
		return tx.Table("user_wallet_flows").Create(map[string]any{
			"user_id":       id,
			"type":          flowType,
			"amount":        req.Delta,
			"balance_after": after,
			"currency":      "CNY",
			"ref_type":      "admin_adjust",
			"ref_id":        uint64(time.Now().UnixNano()),
			"remark":        remark,
		}).Error
	})
	if err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, gin.H{"user_id": id, "balance_after": after})
}

// ---------- 论文与核对监控 ----------

func (h *AdminHandler) ListAllManuscripts(c *gin.Context) {
	kw := strings.TrimSpace(c.Query("keyword"))
	type row struct {
		ID               uint64    `json:"id"`
		UserID           uint      `json:"user_id"`
		UserEmail        string    `json:"user_email"`
		Title            string    `json:"title"`
		Language         string    `json:"language"`
		ManuscriptKind   string    `json:"manuscript_kind"`
		DraftWordCount   uint      `json:"draft_word_count"`
		DraftStatus      string    `json:"draft_status"`
		SubmissionStatus string    `json:"submission_status"`
		Status           string    `json:"status"`
		UpdatedAt        time.Time `json:"updated_at"`
	}
	q := h.db.Table("paper_manuscript m").
		Joins("LEFT JOIN users u ON u.id = m.user_id").
		Select("m.id, m.user_id, IFNULL(u.email, IFNULL(u.phone,'')) AS user_email, m.title, m.language, IFNULL(m.manuscript_kind,'') AS manuscript_kind, IFNULL(m.draft_word_count,0) AS draft_word_count, m.draft_status, m.submission_status, m.status, m.updated_at")
	if kw != "" {
		like := "%" + kw + "%"
		q = q.Where("(m.title LIKE ? OR u.email LIKE ?)", like, like)
	}
	var items []row
	_ = q.Order("m.updated_at DESC").Limit(100).Scan(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) ListAllAuditReports(c *gin.Context) {
	type row struct {
		ID             uint64    `json:"id"`
		ManuscriptID   uint64    `json:"manuscript_id"`
		ManuscriptName string    `json:"manuscript_title"`
		UserEmail      string    `json:"user_email"`
		TemplateCode   string    `json:"template_code"`
		CitationPassed bool      `json:"citation_passed"`
		ClaimPassed    bool      `json:"claim_passed"`
		FormatPassed   bool      `json:"format_passed"`
		Score          uint      `json:"score"`
		Summary        string    `json:"summary"`
		CreatedAt      time.Time `json:"created_at"`
	}
	var items []row
	_ = h.db.Table("paper_audit_reports r").
		Joins("LEFT JOIN paper_manuscript m ON m.id = r.manuscript_id").
		Joins("LEFT JOIN users u ON u.id = r.user_id").
		Select("r.id, r.manuscript_id, IFNULL(m.title,'') AS manuscript_name, IFNULL(u.email,'') AS user_email, r.template_code, r.citation_passed, r.claim_passed, r.format_passed, r.score, r.summary, r.created_at").
		Order("r.id DESC").Limit(100).Scan(&items)
	okJSON(c, gin.H{"items": items})
}

// ---------- 学科与目标期刊/会议 ----------

func (h *AdminHandler) ListDisciplines(c *gin.Context) {
	type row struct {
		ID     uint64 `json:"id"`
		Code   string `json:"code"`
		Name   string `json:"name"`
		NameEn string `json:"name_en"`
		Sort   int    `json:"sort"`
		Status string `json:"status"`
	}
	var items []row
	_ = h.db.Table("paper_ref_discipline").Select("id, code, name, IFNULL(name_en,'') AS name_en, sort, status").Order("sort ASC, id ASC").Scan(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) SaveDiscipline(c *gin.Context) {
	var req struct {
		ID     uint64 `json:"id"`
		Code   string `json:"code"`
		Name   string `json:"name"`
		NameEn string `json:"name_en"`
		Sort   int    `json:"sort"`
		Status string `json:"status"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if strings.TrimSpace(req.Code) == "" || strings.TrimSpace(req.Name) == "" {
		errJSON(c, http.StatusBadRequest, "请填写学科编码与名称")
		return
	}
	if req.Status == "" {
		req.Status = "active"
	}
	data := map[string]any{
		"code":    strings.TrimSpace(req.Code),
		"name":    strings.TrimSpace(req.Name),
		"name_en": strings.TrimSpace(req.NameEn),
		"sort":    req.Sort,
		"status":  req.Status,
	}
	if req.ID > 0 {
		if err := h.db.Table("paper_ref_discipline").Where("id = ?", req.ID).Updates(data).Error; err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
	} else {
		if err := h.db.Table("paper_ref_discipline").Create(data).Error; err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
	}
	okJSON(c, gin.H{"saved": true})
}

func (h *AdminHandler) ListVenues(c *gin.Context) {
	type row struct {
		ID                 uint64 `json:"id"`
		Code               string `json:"code"`
		Name               string `json:"name"`
		Sort               int    `json:"sort"`
		VenueType          string `json:"venue_type"`
		StrategyProfileKey string `json:"strategy_profile_key"`
		Publisher          string `json:"publisher"`
		Status             string `json:"status"`
	}
	var items []row
	_ = h.db.Table("paper_ref_venue").
		Select("id, code, name, sort, venue_type, strategy_profile_key, IFNULL(publisher,'') AS publisher, status").
		Order("sort ASC, id ASC").Scan(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) SaveVenue(c *gin.Context) {
	var req struct {
		ID                 uint64 `json:"id"`
		Code               string `json:"code"`
		Name               string `json:"name"`
		Sort               int    `json:"sort"`
		VenueType          string `json:"venue_type"`
		StrategyProfileKey string `json:"strategy_profile_key"`
		Publisher          string `json:"publisher"`
		Status             string `json:"status"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if strings.TrimSpace(req.Code) == "" || strings.TrimSpace(req.Name) == "" {
		errJSON(c, http.StatusBadRequest, "请填写编码与名称")
		return
	}
	if req.VenueType == "" {
		req.VenueType = "conference"
	}
	if req.StrategyProfileKey == "" {
		req.StrategyProfileKey = "venue/generic"
	}
	if req.Status == "" {
		req.Status = "active"
	}
	data := map[string]any{
		"code":                 strings.TrimSpace(req.Code),
		"name":                 strings.TrimSpace(req.Name),
		"sort":                 req.Sort,
		"venue_type":           req.VenueType,
		"strategy_profile_key": req.StrategyProfileKey,
		"publisher":            strings.TrimSpace(req.Publisher),
		"status":               req.Status,
	}
	if req.ID > 0 {
		if err := h.db.Table("paper_ref_venue").Where("id = ?", req.ID).Updates(data).Error; err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
	} else {
		if err := h.db.Table("paper_ref_venue").Create(data).Error; err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
	}
	okJSON(c, gin.H{"saved": true})
}

// ---------- 格式规范模板 ----------

func (h *AdminHandler) ListFormatTemplates(c *gin.Context) {
	var items []formatTemplateRow
	_ = h.db.Order("id ASC").Find(&items).Error
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) SaveFormatTemplate(c *gin.Context) {
	var req struct {
		ID            uint64   `json:"id"`
		Code          string   `json:"code"`
		Name          string   `json:"name"`
		Category      string   `json:"category"`
		CitationStyle string   `json:"citation_style"`
		WordLimit     uint     `json:"word_limit"`
		Rules         []string `json:"rules"`
		Status        string   `json:"status"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if strings.TrimSpace(req.Code) == "" || strings.TrimSpace(req.Name) == "" {
		errJSON(c, http.StatusBadRequest, "请填写模板编码与名称")
		return
	}
	if req.Category == "" {
		req.Category = "conference"
	}
	if req.Status == "" {
		req.Status = "active"
	}
	rulesBytes, _ := json.Marshal(req.Rules)
	data := map[string]any{
		"code":           strings.TrimSpace(req.Code),
		"name":           strings.TrimSpace(req.Name),
		"category":       req.Category,
		"citation_style": strings.TrimSpace(req.CitationStyle),
		"word_limit":     req.WordLimit,
		"rules_json":     string(rulesBytes),
		"status":         req.Status,
	}
	if req.ID > 0 {
		if err := h.db.Table("paper_format_templates").Where("id = ?", req.ID).Updates(data).Error; err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
	} else {
		if err := h.db.Table("paper_format_templates").Create(data).Error; err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
	}
	okJSON(c, gin.H{"saved": true})
}

// ---------- LLM 模型配置与文献源 ----------

func maskSecret(s string) string {
	s = strings.TrimSpace(s)
	if len(s) <= 8 {
		if s == "" {
			return ""
		}
		return "****"
	}
	return s[:4] + "****" + s[len(s)-4:]
}

func (h *AdminHandler) ListLLMModels(c *gin.Context) {
	type row struct {
		ID           uint64 `json:"id"`
		Label        string `json:"label"`
		Scope        string `json:"scope"`
		ProviderCode string `json:"provider_code"`
		ModelName    string `json:"model_name"`
		APIBaseURL   string `json:"api_base_url"`
		APIKey       string `json:"api_key"`
		TimeoutMs    uint   `json:"timeout_ms"`
		UseInTokens  uint64 `json:"use_in_tokens"`
		UseOutTokens uint64 `json:"use_out_tokens"`
		Status       string `json:"status"`
	}
	var items []row
	_ = h.db.Table("paper_llm_model_config").
		Select("id, label, scope, provider_code, model_name, api_base_url, IFNULL(api_key,'') AS api_key, timeout_ms, use_in_tokens, use_out_tokens, status").
		Order("id DESC").Scan(&items)
	for i := range items {
		items[i].APIKey = maskSecret(items[i].APIKey)
	}
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) SaveLLMModel(c *gin.Context) {
	var req struct {
		ID           uint64 `json:"id"`
		Label        string `json:"label"`
		Scope        string `json:"scope"`
		ProviderCode string `json:"provider_code"`
		ModelName    string `json:"model_name"`
		APIBaseURL   string `json:"api_base_url"`
		APIKey       string `json:"api_key"`
		TimeoutMs    uint   `json:"timeout_ms"`
		Status       string `json:"status"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if strings.TrimSpace(req.Label) == "" || strings.TrimSpace(req.ModelName) == "" {
		errJSON(c, http.StatusBadRequest, "请填写展示名与模型名")
		return
	}
	if req.Scope == "" {
		req.Scope = "platform_delegate"
	}
	if req.ProviderCode == "" {
		req.ProviderCode = "openai"
	}
	if req.TimeoutMs == 0 {
		req.TimeoutMs = 120000
	}
	if req.Status == "" {
		req.Status = "active"
	}
	data := map[string]any{
		"label":         strings.TrimSpace(req.Label),
		"scope":         req.Scope,
		"provider_code": req.ProviderCode,
		"model_name":    strings.TrimSpace(req.ModelName),
		"api_base_url":  strings.TrimSpace(req.APIBaseURL),
		"timeout_ms":    req.TimeoutMs,
		"status":        req.Status,
	}
	if strings.TrimSpace(req.APIKey) != "" && !strings.Contains(req.APIKey, "****") {
		data["api_key"] = strings.TrimSpace(req.APIKey)
	}
	if req.ID > 0 {
		if err := h.db.Table("paper_llm_model_config").Where("id = ?", req.ID).Updates(data).Error; err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
	} else {
		if err := h.db.Table("paper_llm_model_config").Create(data).Error; err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
	}
	okJSON(c, gin.H{"saved": true})
}

func (h *AdminHandler) ListLiteraturePlatforms(c *gin.Context) {
	type row struct {
		ID              uint64 `json:"id"`
		Code            string `json:"code"`
		Name            string `json:"name"`
		APIKind         string `json:"api_kind"`
		BaseURL         string `json:"base_url"`
		Sort            int    `json:"sort"`
		DefaultSelected bool   `json:"default_selected"`
		Status          string `json:"status"`
	}
	var items []row
	_ = h.db.Table("paper_literature_platform").
		Select("id, code, name, api_kind, base_url, sort, default_selected, status").
		Order("sort ASC, id ASC").Scan(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) UpdateLiteraturePlatform(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	var req struct {
		BaseURL         string `json:"base_url"`
		Sort            int    `json:"sort"`
		DefaultSelected bool   `json:"default_selected"`
		Status          string `json:"status"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	updates := map[string]any{
		"sort":             req.Sort,
		"default_selected": req.DefaultSelected,
		"status":           req.Status,
	}
	if strings.TrimSpace(req.BaseURL) != "" {
		updates["base_url"] = strings.TrimSpace(req.BaseURL)
	}
	_ = h.db.Table("paper_literature_platform").Where("id = ?", id).Updates(updates)
	okJSON(c, gin.H{"saved": true})
}

func (h *AdminHandler) ListLLMLogs(c *gin.Context) {
	type row struct {
		ID           uint64    `json:"id"`
		ManuscriptID uint64    `json:"manuscript_id"`
		StageCode    string    `json:"stage_code"`
		ModelName    string    `json:"model_name"`
		InTokens     uint      `json:"in_tokens"`
		OutTokens    uint      `json:"out_tokens"`
		LatencyMs    uint      `json:"latency_ms"`
		Status       int       `json:"status"`
		CreatedAt    time.Time `json:"created_at"`
	}
	var items []row
	_ = h.db.Table("paper_llm_call_logs").
		Select("id, manuscript_id, IFNULL(stage_code,'') AS stage_code, model_name, IFNULL(use_in_tokens,0) AS in_tokens, IFNULL(use_out_tokens,0) AS out_tokens, latency_ms, status, created_at").
		Order("id DESC").Limit(50).Scan(&items)
	okJSON(c, gin.H{"items": items})
}

// ---------- Bot 调度 & 全局系统设置 ----------

func (h *AdminHandler) ListBotSchedules(c *gin.Context) {
	type row struct {
		ID                uint64 `json:"id"`
		Module            string `json:"module"`
		TaskName          string `json:"task_name"`
		IntervalSeconds   int    `json:"interval_seconds"`
		IsEnabled         bool   `json:"is_enabled"`
		IsStrategyEnabled bool   `json:"is_strategy_enabled"`
	}
	var items []row
	_ = h.db.Table("bot_schedule_config").
		Select("id, module, task_name, interval_seconds, is_enabled, is_strategy_enabled").
		Order("id ASC").Scan(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) UpdateBotSchedule(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	var req struct {
		IntervalSeconds   int  `json:"interval_seconds"`
		IsEnabled         bool `json:"is_enabled"`
		IsStrategyEnabled bool `json:"is_strategy_enabled"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if req.IntervalSeconds < 5 {
		req.IntervalSeconds = 5
	}
	_ = h.db.Table("bot_schedule_config").Where("id = ?", id).Updates(map[string]any{
		"interval_seconds":    req.IntervalSeconds,
		"is_enabled":          req.IsEnabled,
		"is_strategy_enabled": req.IsStrategyEnabled,
	})
	okJSON(c, gin.H{"saved": true})
}

func (h *AdminHandler) ListSettings(c *gin.Context) {
	type row struct {
		SettingKey   string    `json:"setting_key"`
		SettingValue string    `json:"setting_value"`
		GroupName    string    `json:"group_name"`
		Description  string    `json:"description"`
		UpdatedBy    string    `json:"updated_by"`
		UpdatedAt    time.Time `json:"updated_at"`
	}
	var items []row
	_ = h.db.Table("admin_system_settings").Order("group_name ASC, setting_key ASC").Scan(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) UpdateSettings(c *gin.Context) {
	claims, _ := middleware.AdminClaimsFromContext(c)
	operator := "admin"
	if claims != nil && claims.Username != "" {
		operator = claims.Username
	}
	var req struct {
		Settings map[string]string `json:"settings"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || len(req.Settings) == 0 {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	for k, v := range req.Settings {
		_ = h.db.Table("admin_system_settings").Where("setting_key = ?", k).Updates(map[string]any{
			"setting_value": v,
			"updated_by":    operator,
		})
	}
	okJSON(c, gin.H{"saved": true})
}

// ---------- 超管增强：大模型连通性测试 / 场景路由 / 删除管理 / 子管理员 ----------

func (h *AdminHandler) TestLLMModel(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	res, err := llmrouter.TestModel(c.Request.Context(), h.db, id)
	if err != nil {
		errJSON(c, http.StatusBadGateway, err.Error())
		return
	}
	okJSON(c, gin.H{
		"ok":         true,
		"model_name": res.ModelName,
		"latency_ms": res.LatencyMs,
		"reply":      res.Text,
		"in_tokens":  res.InTokens,
		"out_tokens": res.OutTokens,
	})
}

func (h *AdminHandler) DeleteLLMModel(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	_ = h.db.Table("paper_llm_model_config").Where("id = ?", id).Delete(nil)
	okJSON(c, gin.H{"deleted": true})
}

func (h *AdminHandler) ListLLMRouting(c *gin.Context) {
	type row struct {
		ID            uint64    `json:"id"`
		SceneCode     string    `json:"scene_code"`
		SceneName     string    `json:"scene_name"`
		ModelConfigID uint64    `json:"model_config_id"`
		Temperature   float64   `json:"temperature"`
		MaxTokens     int       `json:"max_tokens"`
		SystemPrompt  string    `json:"system_prompt"`
		IsEnabled     bool      `json:"is_enabled"`
		UpdatedAt     time.Time `json:"updated_at"`
	}
	var items []row
	_ = h.db.Table("admin_llm_scene_routing").Order("id ASC").Scan(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) UpdateLLMRouting(c *gin.Context) {
	sceneCode := strings.TrimSpace(c.Param("scene_code"))
	var req struct {
		ModelConfigID uint64  `json:"model_config_id"`
		Temperature   float64 `json:"temperature"`
		MaxTokens     int     `json:"max_tokens"`
		SystemPrompt  string  `json:"system_prompt"`
		IsEnabled     bool    `json:"is_enabled"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if req.Temperature < 0 || req.Temperature > 2 {
		req.Temperature = 0.3
	}
	if req.MaxTokens < 128 {
		req.MaxTokens = 1024
	}
	if err := h.db.Table("admin_llm_scene_routing").Where("scene_code = ?", sceneCode).Updates(map[string]any{
		"model_config_id": req.ModelConfigID,
		"temperature":     req.Temperature,
		"max_tokens":      req.MaxTokens,
		"system_prompt":   req.SystemPrompt,
		"is_enabled":      req.IsEnabled,
	}).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, gin.H{"saved": true, "scene_code": sceneCode})
}

func (h *AdminHandler) DeleteFormatTemplate(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	_ = h.db.Table("paper_format_templates").Where("id = ?", id).Delete(nil)
	okJSON(c, gin.H{"deleted": true})
}

func (h *AdminHandler) DeleteDiscipline(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	_ = h.db.Table("paper_ref_discipline").Where("id = ?", id).Delete(nil)
	okJSON(c, gin.H{"deleted": true})
}

func (h *AdminHandler) DeleteVenue(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	_ = h.db.Table("paper_ref_venue").Where("id = ?", id).Delete(nil)
	okJSON(c, gin.H{"deleted": true})
}

func (h *AdminHandler) ListAdminUsers(c *gin.Context) {
	type row struct {
		ID          uint       `json:"id"`
		Username    string     `json:"username"`
		Nickname    string     `json:"nickname"`
		Role        string     `json:"role"`
		Status      string     `json:"status"`
		LastLoginAt *time.Time `json:"last_login_at"`
		CreatedAt   time.Time  `json:"created_at"`
	}
	var items []row
	_ = h.db.Table("admin_users").Select("id, username, nickname, role, status, last_login_at, created_at").Order("id ASC").Scan(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *AdminHandler) CreateAdminUser(c *gin.Context) {
	var req struct {
		Username string `json:"username"`
		Password string `json:"password"`
		Nickname string `json:"nickname"`
		Role     string `json:"role"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	req.Username = strings.TrimSpace(req.Username)
	if len(req.Username) < 3 || len(req.Password) < 6 {
		errJSON(c, http.StatusBadRequest, "用户名至少 3 位、密码至少 6 位")
		return
	}
	if req.Role != "super_admin" && req.Role != "operator" && req.Role != "auditor" {
		req.Role = "operator"
	}
	if strings.TrimSpace(req.Nickname) == "" {
		req.Nickname = req.Username
	}
	hash, err := bcrypt.GenerateFromPassword([]byte(req.Password), bcrypt.DefaultCost)
	if err != nil {
		errJSON(c, http.StatusInternalServerError, "密码加密失败")
		return
	}
	if err := h.db.Table("admin_users").Create(map[string]any{
		"username":      req.Username,
		"password_hash": string(hash),
		"nickname":      strings.TrimSpace(req.Nickname),
		"role":          req.Role,
		"status":        "active",
	}).Error; err != nil {
		errJSON(c, http.StatusBadRequest, "创建失败（用户名可能已存在）")
		return
	}
	okJSON(c, gin.H{"created": true})
}

func (h *AdminHandler) UpdateAdminUserStatus(c *gin.Context) {
	id := parseUintParam(c.Param("id"))
	if id == 1 {
		errJSON(c, http.StatusBadRequest, "不允许禁用默认主超级管理员账号")
		return
	}
	var req struct {
		Status string `json:"status"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || (req.Status != "active" && req.Status != "disabled") {
		errJSON(c, http.StatusBadRequest, "无效状态")
		return
	}
	_ = h.db.Table("admin_users").Where("id = ?", id).Update("status", req.Status)
	okJSON(c, gin.H{"id": id, "status": req.Status})
}
