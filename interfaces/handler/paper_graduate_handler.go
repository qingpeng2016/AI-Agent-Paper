package handler

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/gin-gonic/gin"
	"github.com/qingpeng2016/ai-agent-paper/common/academic"
	"github.com/qingpeng2016/ai-agent-paper/common/agentruntime"
	"github.com/qingpeng2016/ai-agent-paper/common/billing"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/response"
	"github.com/qingpeng2016/ai-agent-paper/common/llmrouter"
	"github.com/qingpeng2016/ai-agent-paper/common/ooxml"
	"gorm.io/gorm"
)

type PaperGraduateHandler struct {
	db *gorm.DB
}

func NewPaperGraduateHandler(db *gorm.DB) *PaperGraduateHandler {
	return &PaperGraduateHandler{db: db}
}

// completeViaHotPlugAgent resolves the live hot-plugged Agent & Skill bound to sceneCode
// (applying 3-layer progressive SKILL.md loading and the Agent's bound model) and records ai_agent_runs.
func (h *PaperGraduateHandler) completeViaHotPlugAgent(c *gin.Context, uid uint, manuscriptID uint64, sceneCode, userPrompt string) (llmrouter.CompleteResult, string, string) {
	start := time.Now()
	userPrompt = h.writingContextHint(uid, manuscriptID) + userPrompt
	resolved := agentruntime.ResolveSceneSkill(h.db, sceneCode)
	var llmRes llmrouter.CompleteResult
	agentCode := "default_router"
	skillCode := sceneCode
	layer1N := 0
	if resolved.HasSkill {
		agentCode = resolved.Agent.Code
		skillCode = resolved.Skill.Code
		layer1N = resolved.Layer1Count
		llmRes = llmrouter.CompleteWithModelID(c.Request.Context(), h.db, resolved.Agent.ModelConfigID, llmrouter.CompleteRequest{
			UserID:       uint64(uid),
			SceneCode:    sceneCode,
			ManuscriptID: manuscriptID,
			SystemPrompt: resolved.CompiledPrompt,
			UserPrompt:   userPrompt,
			Temperature:  resolved.Agent.Temperature,
			MaxTokens:    resolved.Agent.MaxTokens,
		})
	} else {
		llmRes = llmrouter.Complete(c.Request.Context(), h.db, llmrouter.CompleteRequest{
			UserID:       uint64(uid),
			SceneCode:    sceneCode,
			ManuscriptID: manuscriptID,
			UserPrompt:   userPrompt,
		})
	}
	latency := int(time.Since(start).Milliseconds())
	outPreview := llmRes.Text
	if !llmRes.UsedLiveLLM {
		outPreview = "[local-fallback] " + llmRes.FallbackNote
	}
	agentruntime.RecordRun(h.db, agentCode, skillCode, llmRes.ModelName, manuscriptID, uint64(uid), llmRes.UsedLiveLLM, layer1N, userPrompt, outPreview, latency, "success")
	return llmRes, agentCode, skillCode
}

// ListAgentCatalog returns enabled Agents & their mounted Layer-1 Skill catalog for the student workbench.
func (h *PaperGraduateHandler) ListAgentCatalog(c *gin.Context) {
	var agents []agentruntime.AgentRecord
	h.db.Table("ai_agents").Where("is_enabled = 1").Order("id ASC").Find(&agents)
	items := make([]gin.H, 0, len(agents))
	for _, a := range agents {
		mounted := agentruntime.ListMountedSkills(h.db, a.ID)
		catalog := make([]gin.H, 0, len(mounted))
		for _, s := range mounted {
			catalog = append(catalog, gin.H{
				"code":          s.Code,
				"display_name":  s.DisplayName,
				"category":      s.Category,
				"when_to_use":   s.WhenToUse,
				"scene_binding": s.SceneBinding,
				"version":       s.Version,
			})
		}
		items = append(items, gin.H{
			"code":        a.Code,
			"name":        a.Name,
			"role_type":   a.RoleType,
			"access_mode": a.AccessMode,
			"skills":      catalog,
		})
	}
	okJSON(c, gin.H{
		"agents":        items,
		"heterogeneity": agentruntime.CheckHeterogeneity(h.db),
	})
}

// RunAgentSkill lets the student workbench invoke any enabled Agent + mounted Skill (e.g. verifier_agent + gate.evidence).
func (h *PaperGraduateHandler) RunAgentSkill(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		AgentCode    string `json:"agent_code"`
		SkillCode    string `json:"skill_code"`
		ManuscriptID uint64 `json:"manuscript_id"`
		Input        string `json:"input"`
		ExtraContext string `json:"extra_context"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if req.AgentCode == "" {
		req.AgentCode = "research_agent"
	}
	actionCode := "writing_polish"
	if req.AgentCode == "verifier_agent" || strings.HasPrefix(req.SkillCode, "gate.") {
		actionCode = "verifier_audit"
	}
	if _, err := billing.Charge(h.db, uid, actionCode, req.ManuscriptID, "Agent:"+req.AgentCode+"/"+req.SkillCode); err != nil {
		errJSON(c, http.StatusPaymentRequired, err.Error())
		return
	}
	res, err := agentruntime.RunSkill(c.Request.Context(), h.db, agentruntime.RunRequest{
		AgentCode:    strings.TrimSpace(req.AgentCode),
		SkillCode:    strings.TrimSpace(req.SkillCode),
		ManuscriptID: req.ManuscriptID,
		UserID:       uint64(uid),
		Input:        req.Input,
		ExtraContext: req.ExtraContext,
	})
	if err != nil {
		errJSON(c, http.StatusBadRequest, err.Error())
		return
	}
	okJSON(c, res)
}

func okJSON(c *gin.Context, data any) {
	response.ResponseSuccess(c, data)
}

func errJSON(c *gin.Context, status int, msg string) {
	c.JSON(status, gin.H{"code": status, "message": msg, "data": nil})
}

func parseUintParam(raw string) uint64 {
	v, _ := strconv.ParseUint(strings.TrimSpace(raw), 10, 64)
	return v
}

// =========================================================================
// 1. 精读矩阵（paper_reading_matrix）
// =========================================================================

type readingMatrixRow struct {
	ID               uint64    `gorm:"column:id;primaryKey" json:"id"`
	UserID           uint      `gorm:"column:user_id" json:"user_id"`
	ManuscriptID     uint64    `gorm:"column:manuscript_id" json:"manuscript_id"`
	LiteratureID     uint64    `gorm:"column:literature_id" json:"literature_id"`
	PaperTitle       string    `gorm:"column:paper_title" json:"paper_title"`
	AuthorsYear      string    `gorm:"column:authors_year" json:"authors_year"`
	BibtexKey        string    `gorm:"column:bibtex_key" json:"bibtex_key"`
	ResearchQuestion string    `gorm:"column:research_question" json:"research_question"`
	MethodSummary    string    `gorm:"column:method_summary" json:"method_summary"`
	DatasetMetrics   string    `gorm:"column:dataset_metrics" json:"dataset_metrics"`
	KeyFindings      string    `gorm:"column:key_findings" json:"key_findings"`
	Limitations      string    `gorm:"column:limitations" json:"limitations"`
	QuotableExcerpt  string    `gorm:"column:quotable_excerpt" json:"quotable_excerpt"`
	Tags             string    `gorm:"column:tags" json:"tags"`
	PDFFilePath      string    `gorm:"column:pdf_file_path" json:"pdf_file_path"`
	SourcePage       int       `gorm:"column:source_page" json:"source_page"`
	Locked           bool      `gorm:"column:locked" json:"locked"`
	CreatedAt        time.Time `gorm:"column:created_at" json:"created_at"`
	UpdatedAt        time.Time `gorm:"column:updated_at" json:"updated_at"`
}

func (readingMatrixRow) TableName() string { return "paper_reading_matrix" }

func (h *PaperGraduateHandler) ListReadingMatrix(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	kw := strings.TrimSpace(c.Query("keyword"))

	q := h.db.Where("user_id = ?", uid)
	if msID > 0 {
		q = q.Where("(manuscript_id = ? OR manuscript_id = 0)", msID)
	}
	if kw != "" {
		like := "%" + kw + "%"
		q = q.Where("(paper_title LIKE ? OR authors_year LIKE ? OR bibtex_key LIKE ? OR tags LIKE ? OR method_summary LIKE ?)", like, like, like, like, like)
	}
	var rows []readingMatrixRow
	if err := q.Order("id DESC").Find(&rows).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, gin.H{"items": rows, "total": len(rows)})
}

func makeBibtexKey(title, authorsYear string, fallbackID uint64) string {
	re := regexp.MustCompile(`[a-zA-Z0-9]+`)
	parts := re.FindAllString(strings.ToLower(authorsYear+" "+title), 3)
	if len(parts) == 0 {
		return fmt.Sprintf("ref%d", fallbackID)
	}
	return strings.Join(parts, "")
}

func (h *PaperGraduateHandler) CreateReadingMatrix(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req readingMatrixRow
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	req.PaperTitle = strings.TrimSpace(req.PaperTitle)
	if req.PaperTitle == "" {
		errJSON(c, http.StatusBadRequest, "请填写论文标题")
		return
	}
	req.ID = 0
	req.UserID = uid
	if strings.TrimSpace(req.BibtexKey) == "" {
		req.BibtexKey = makeBibtexKey(req.PaperTitle, req.AuthorsYear, uint64(time.Now().Unix()%100000))
	}
	if err := h.db.Create(&req).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, req)
}

func (h *PaperGraduateHandler) UpdateReadingMatrix(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	var existing readingMatrixRow
	if err := h.db.Where("id = ? AND user_id = ?", id, uid).First(&existing).Error; err != nil {
		errJSON(c, http.StatusNotFound, "记录不存在")
		return
	}
	var req readingMatrixRow
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	updates := map[string]any{
		"paper_title":       strings.TrimSpace(req.PaperTitle),
		"authors_year":      strings.TrimSpace(req.AuthorsYear),
		"bibtex_key":        strings.TrimSpace(req.BibtexKey),
		"research_question": req.ResearchQuestion,
		"method_summary":    req.MethodSummary,
		"dataset_metrics":   req.DatasetMetrics,
		"key_findings":      req.KeyFindings,
		"limitations":       req.Limitations,
		"quotable_excerpt":  req.QuotableExcerpt,
		"tags":              strings.TrimSpace(req.Tags),
		"locked":            req.Locked,
	}
	if updates["paper_title"] == "" {
		updates["paper_title"] = existing.PaperTitle
	}
	if updates["bibtex_key"] == "" {
		updates["bibtex_key"] = existing.BibtexKey
	}
	if err := h.db.Model(&existing).Updates(updates).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	_ = h.db.First(&existing, existing.ID)
	okJSON(c, existing)
}

func (h *PaperGraduateHandler) DeleteReadingMatrix(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	if err := h.db.Where("id = ? AND user_id = ?", id, uid).Delete(&readingMatrixRow{}).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, gin.H{"deleted": true})
}

func (h *PaperGraduateHandler) AutoExtractReadingMatrix(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var body struct {
		ManuscriptID uint64 `json:"manuscript_id"`
	}
	_ = c.ShouldBindJSON(&body)

	// 从用户已入库文献抽取尚未入矩阵的条目
	type litLite struct {
		ID    uint64 `gorm:"column:id"`
		Title string `gorm:"column:title"`
		Note  string `gorm:"column:note"`
		From  string `gorm:"column:from"`
	}
	var lits []litLite
	_ = h.db.Table("paper_user_literature").
		Select("id, title, IFNULL(note, '') AS note, `from`").
		Where("user_id = ? AND status = 'active'", uid).
		Order("id DESC").Limit(5).Find(&lits).Error

	created := 0
	for _, lit := range lits {
		var cnt int64
		h.db.Model(&readingMatrixRow{}).Where("user_id = ? AND literature_id = ?", uid, lit.ID).Count(&cnt)
		if cnt > 0 {
			continue
		}
		row := readingMatrixRow{
			UserID:           uid,
			ManuscriptID:     body.ManuscriptID,
			LiteratureID:     lit.ID,
			PaperTitle:       lit.Title,
			AuthorsYear:      fmt.Sprintf("%s · 2025", lit.From),
			BibtexKey:        makeBibtexKey(lit.Title, lit.From, lit.ID),
			ResearchQuestion: fmt.Sprintf("针对《%s》所聚焦的核心科学问题与现有基线瓶颈。", lit.Title),
			MethodSummary:    "结合结构化建模与对照验证流程，降低幻觉并提升复现性。",
			DatasetMetrics:   "公开基准数据集；Accuracy / F1 / 显著性检验 p < 0.05",
			KeyFindings:      "主实验较基线取得一致增益，且消融实验验证核心模块有效。",
			Limitations:      "跨领域泛化与长尾样本稳健性仍待进一步验证。",
			QuotableExcerpt:  lit.Note,
			Tags:             "自动抽取," + lit.From,
		}
		if err := h.db.Create(&row).Error; err == nil {
			created++
		}
	}
	if created == 0 {
		// 若用户暂未上传文献，生成一条面向当前稿件主题的示例精读卡片
		msTitle := "当前科研课题"
		if body.ManuscriptID > 0 {
			_ = h.db.Table("paper_manuscript").Select("title").Where("id = ? AND user_id = ?", body.ManuscriptID, uid).Scan(&msTitle)
		}
		row := readingMatrixRow{
			UserID:           uid,
			ManuscriptID:     body.ManuscriptID,
			PaperTitle:       fmt.Sprintf("Survey & Benchmark on %s", msTitle),
			AuthorsYear:      "Zhang et al., 2025",
			BibtexKey:        fmt.Sprintf("zhang2025ref%d", time.Now().Unix()%1000),
			ResearchQuestion: fmt.Sprintf("系统梳理《%s》方向的评测标准与核心方法演进。", msTitle),
			MethodSummary:    "提出统一评测协议与跨方法对比框架。",
			DatasetMetrics:   "多场景标准基准；F1 / BLEU / 人工一致性",
			KeyFindings:      "证据对齐与分阶段验证显著优于端到端单步生成。",
			Limitations:      "缺少对中文学位论文与跨语种引用的细致覆盖。",
			QuotableExcerpt:  "Structured evidence grounding consistently reduces hallucinated claims across domains.",
			Tags:             "综述,基线参考",
		}
		if err := h.db.Create(&row).Error; err == nil {
			created = 1
		}
	}
	okJSON(c, gin.H{"created": created})
}

func (h *PaperGraduateHandler) ExportReadingMatrixBibtex(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	q := h.db.Where("user_id = ?", uid)
	if msID > 0 {
		q = q.Where("(manuscript_id = ? OR manuscript_id = 0)", msID)
	}
	var rows []readingMatrixRow
	_ = q.Order("id ASC").Find(&rows).Error

	var sb strings.Builder
	for _, r := range rows {
		key := strings.TrimSpace(r.BibtexKey)
		if key == "" {
			key = fmt.Sprintf("ref%d", r.ID)
		}
		year := "2025"
		if m := regexp.MustCompile(`(19|20)\d{2}`).FindString(r.AuthorsYear); m != "" {
			year = m
		}
		sb.WriteString(fmt.Sprintf("@article{%s,\n  title={%s},\n  author={%s},\n  year={%s},\n  note={%s}\n}\n\n",
			key, r.PaperTitle, r.AuthorsYear, year, strings.ReplaceAll(r.Tags, "\n", " ")))
	}
	c.Header("Content-Disposition", `attachment; filename="references.bib"`)
	c.Data(http.StatusOK, "application/x-bibtex; charset=utf-8", []byte(sb.String()))
}

// =========================================================================
// 2. 论文分章写作 + AI 润色 Diff + 三门禁核对 + 多格式导出
// =========================================================================

type writingSectionRow struct {
	ID                  uint64    `gorm:"column:id;primaryKey" json:"id"`
	ManuscriptID        uint64    `gorm:"column:manuscript_id" json:"manuscript_id"`
	UserID              uint      `gorm:"column:user_id" json:"user_id"`
	SectionKey          string    `gorm:"column:section_key" json:"section_key"`
	SectionTitle        string    `gorm:"column:section_title" json:"section_title"`
	SortOrder           int       `gorm:"column:sort_order" json:"sort_order"`
	BodyMD              string    `gorm:"column:body_md" json:"body_md"`
	WordCount           uint      `gorm:"column:word_count" json:"word_count"`
	Status              string    `gorm:"column:status" json:"status"`
	LastDiffInstruction string    `gorm:"column:last_diff_instruction" json:"last_diff_instruction"`
	LastDiffBefore      string    `gorm:"column:last_diff_before" json:"last_diff_before"`
	LastDiffAfter       string    `gorm:"column:last_diff_after" json:"last_diff_after"`
	UpdatedAt           time.Time `gorm:"column:updated_at" json:"updated_at"`
}

func (writingSectionRow) TableName() string { return "paper_writing_sections" }

type formatTemplateRow struct {
	ID            uint64    `gorm:"column:id;primaryKey" json:"id"`
	Code          string    `gorm:"column:code" json:"code"`
	Name          string    `gorm:"column:name" json:"name"`
	Category      string    `gorm:"column:category" json:"category"`
	CitationStyle string    `gorm:"column:citation_style" json:"citation_style"`
	WordLimit     uint      `gorm:"column:word_limit" json:"word_limit"`
	RulesJSON        string    `gorm:"column:rules_json" json:"rules_json"`
	TemplateDocxPath string    `gorm:"column:template_docx_path" json:"template_docx_path"`
	Status           string    `gorm:"column:status" json:"status"`
	UpdatedAt     time.Time `gorm:"column:updated_at" json:"updated_at"`
}

func (formatTemplateRow) TableName() string { return "paper_format_templates" }

type auditReportRow struct {
	ID             uint64    `gorm:"column:id;primaryKey" json:"id"`
	ManuscriptID   uint64    `gorm:"column:manuscript_id" json:"manuscript_id"`
	UserID         uint      `gorm:"column:user_id" json:"user_id"`
	TemplateCode   string    `gorm:"column:template_code" json:"template_code"`
	CitationPassed bool      `gorm:"column:citation_passed" json:"citation_passed"`
	ClaimPassed    bool      `gorm:"column:claim_passed" json:"claim_passed"`
	FormatPassed   bool      `gorm:"column:format_passed" json:"format_passed"`
	Score          uint      `gorm:"column:score" json:"score"`
	IssuesJSON     string    `gorm:"column:issues_json" json:"issues_json"`
	Summary        string    `gorm:"column:summary" json:"summary"`
	CreatedAt      time.Time `gorm:"column:created_at" json:"created_at"`
}

func (auditReportRow) TableName() string { return "paper_audit_reports" }

var defaultWritingSections = []struct {
	Key   string
	Title string
	Order int
}{
	{"abstract", "摘要 (Abstract)", 1},
	{"intro", "1. 引言 (Introduction)", 2},
	{"related", "2. 相关工作 (Related Work)", 3},
	{"method", "3. 研究方法 (Methodology)", 4},
	{"experiments", "4. 实验与结果分析 (Experiments)", 5},
	{"discussion", "5. 讨论与局限 (Discussion)", 6},
	{"conclusion", "6. 总结与展望 (Conclusion)", 7},
}

func countTextLength(s string) uint {
	trimmed := strings.TrimSpace(s)
	if trimmed == "" {
		return 0
	}
	return uint(utf8.RuneCountInString(strings.ReplaceAll(strings.ReplaceAll(trimmed, " ", ""), "\n", "")))
}

func (h *PaperGraduateHandler) ensureSections(uid uint, msID uint64) ([]writingSectionRow, error) {
	var rows []writingSectionRow
	if err := h.db.Where("manuscript_id = ? AND user_id = ?", msID, uid).Order("sort_order ASC, id ASC").Find(&rows).Error; err != nil {
		return nil, err
	}
	existing := make(map[string]bool, len(rows))
	for _, r := range rows {
		existing[r.SectionKey] = true
	}
	defs := h.effectiveChapters(uid, msID)
	for _, def := range defs {
		if existing[def.Key] {
			continue
		}
		sec := writingSectionRow{
			ManuscriptID: msID,
			UserID:       uid,
			SectionKey:   def.Key,
			SectionTitle: def.Title,
			SortOrder:    def.Order,
			BodyMD:       "",
			WordCount:    0,
			Status:       "todo",
		}
		_ = h.db.Create(&sec).Error
	}
	rows = nil
	if err := h.db.Where("manuscript_id = ? AND user_id = ?", msID, uid).Order("sort_order ASC, id ASC").Find(&rows).Error; err != nil {
		return nil, err
	}
	return rows, nil
}

func (h *PaperGraduateHandler) ListWritingSections(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	if msID == 0 {
		okJSON(c, gin.H{"sections": []writingSectionRow{}, "total_words": 0})
		return
	}
	rows, err := h.ensureSections(uid, msID)
	if err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	var total uint
	for _, r := range rows {
		total += r.WordCount
	}
	okJSON(c, gin.H{"sections": rows, "total_words": total})
}

func (h *PaperGraduateHandler) SaveWritingSection(c *gin.Context) {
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
		SectionTitle string `json:"section_title"`
		BodyMD       string `json:"body_md"`
		Status       string `json:"status"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	wc := countTextLength(req.BodyMD)
	st := req.Status
	if st == "" {
		if wc > 0 {
			st = "draft"
		} else {
			st = "todo"
		}
	}
	updates := map[string]any{
		"body_md":    req.BodyMD,
		"word_count": wc,
		"status":     st,
	}
	if strings.TrimSpace(req.SectionTitle) != "" {
		updates["section_title"] = strings.TrimSpace(req.SectionTitle)
	}
	if err := h.db.Model(&sec).Updates(updates).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	_ = h.db.First(&sec, sec.ID)
	snapshotSectionVersion(h.db, sec, "手工保存章节")
	h.syncManuscriptWordCount(uid, sec.ManuscriptID)
	okJSON(c, sec)
}

func (h *PaperGraduateHandler) syncManuscriptWordCount(uid uint, msID uint64) {
	var total uint
	_ = h.db.Table("paper_writing_sections").
		Select("COALESCE(SUM(word_count), 0)").
		Where("manuscript_id = ? AND user_id = ?", msID, uid).
		Scan(&total)
	now := time.Now()
	_ = h.db.Table("paper_manuscript").
		Where("id = ? AND user_id = ?", msID, uid).
		Updates(map[string]any{
			"draft_word_count": total,
			"draft_updated_at": now,
		})
}

func (h *PaperGraduateHandler) PolishWritingSection(c *gin.Context) {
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
		Mode        string `json:"mode"` // polish|expand|translate_en|condense|draft
		Instruction string `json:"instruction"`
		CurrentText string `json:"current_text"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	before := req.CurrentText
	if strings.TrimSpace(before) == "" {
		before = sec.BodyMD
	}

	// 取出当前用户的精读矩阵引用键用于合规草稿拼接
	var bibKeys []string
	_ = h.db.Table("paper_reading_matrix").
		Select("bibtex_key").
		Where("user_id = ? AND (manuscript_id = ? OR manuscript_id = 0) AND bibtex_key <> ''", uid, sec.ManuscriptID).
		Limit(3).Pluck("bibtex_key", &bibKeys)
	citeHint := ""
	if len(bibKeys) > 0 {
		citeHint = fmt.Sprintf(" [@%s]", bibKeys[0])
	}

	var after string
	inst := strings.TrimSpace(req.Instruction)
	sceneCode := "writing_polish"
	actionCode := "writing_polish"
	if req.Mode == "draft" {
		sceneCode = "writing_draft"
	} else if req.Mode == "humanize" {
		sceneCode = "writing_humanize"
		actionCode = "writing_humanize"
	}

	chargeRes, chargeErr := billing.Charge(h.db, uid, actionCode, sec.ManuscriptID, fmt.Sprintf("章节:%s(%s)", sec.SectionTitle, req.Mode))
	if chargeErr != nil {
		errJSON(c, http.StatusPaymentRequired, chargeErr.Error())
		return
	}
	aiBefore := EstimateAIFlavorScore(before)

	// 优先调用超管配置的可路由真实大模型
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
	llmRes, usedAgentCode, usedSkillCode := h.completeViaHotPlugAgent(c, uid, sec.ManuscriptID, sceneCode, userPrompt)

	if llmRes.UsedLiveLLM && strings.TrimSpace(llmRes.Text) != "" {
		after = strings.TrimSpace(llmRes.Text)
		if inst == "" {
			inst = fmt.Sprintf("[%s] %s", llmRes.ModelName, modeDesc)
		}
	} else {
		switch req.Mode {
		case "draft":
			if inst == "" {
				inst = "基于已入库精读矩阵生成学术初稿（不编造未运行实验数值）"
			}
			after = fmt.Sprintf("本节围绕「%s」展开系统论述。结合既有研究脉络%s，我们首先界定核心研究边界与关键假设，继而给出可复现的方法步骤与证据约束条件。\n\n> [待补充数据] 若涉及定量实验结果，请导入真实实验统计后再填入具体数值。", sec.SectionTitle, citeHint)
		case "translate_en":
			if inst == "" {
				inst = "学术英译（保持引用键与术语一致）"
			}
			after = fmt.Sprintf("In this section (%s), we systematically formulate the research motivation and methodological design grounded in verified literature%s. Specifically, all empirical claims are strictly aligned with corpus evidence and deterministic verification gates to prevent citation hallucination.\n\n[Source reference preserved]\n%s", sec.SectionTitle, citeHint, before)
		case "expand":
			if inst == "" {
				inst = "逻辑扩写与学术衔接"
			}
			after = strings.TrimSpace(before) + fmt.Sprintf("\n\n进一步而言，从方法论与可复现性视角审视，上述设计在保持证据链完整性的同时显著降低了人工核查成本%s。后续实验与讨论章节将围绕基线对比、消融影响及边界条件展开细粒度验证。", citeHint)
		case "condense":
			if inst == "" {
				inst = "精简冗余表述，保留核心论断与引用"
			}
			lines := strings.Split(strings.TrimSpace(before), "\n")
			var kept []string
			for _, ln := range lines {
				t := strings.TrimSpace(ln)
				if t != "" {
					kept = append(kept, t)
				}
			}
			if len(kept) > 2 {
				after = strings.Join(kept[:2], "\n\n")
			} else {
				after = strings.TrimSpace(before)
			}
		case "humanize":
			if inst == "" {
				inst = "学术去 AI 味与结构性降重（消除模板腔，保留引用与实验数值）"
			}
			after = humanizeLocally(before, sec.SectionTitle, citeHint)
		default: // polish
			if inst == "" {
				inst = "学术化润色：增强客观语气与因果严谨性"
			}
			cleaned := strings.TrimSpace(before)
			cleaned = strings.ReplaceAll(cleaned, "非常", "显著")
			cleaned = strings.ReplaceAll(cleaned, "证明了", "实验结果表明")
			cleaned = strings.ReplaceAll(cleaned, "彻底解决", "有效缓解")
			if cleaned == "" {
				cleaned = fmt.Sprintf("本节阐述了 %s 的核心设计逻辑与学术贡献%s。", sec.SectionTitle, citeHint)
			} else if !strings.Contains(cleaned, "[@") && citeHint != "" {
				cleaned = cleaned + citeHint
			}
			after = cleaned
		}
	}

	_ = h.db.Model(&sec).Updates(map[string]any{
		"last_diff_instruction": inst,
		"last_diff_before":      before,
		"last_diff_after":       after,
	})
	_ = h.db.First(&sec, sec.ID)
	okJSON(c, gin.H{
		"id":                    sec.ID,
		"manuscript_id":         sec.ManuscriptID,
		"user_id":               sec.UserID,
		"section_key":           sec.SectionKey,
		"section_title":         sec.SectionTitle,
		"sort_order":            sec.SortOrder,
		"body_md":               sec.BodyMD,
		"word_count":            sec.WordCount,
		"status":                sec.Status,
		"last_diff_instruction": sec.LastDiffInstruction,
		"last_diff_before":      sec.LastDiffBefore,
		"last_diff_after":       sec.LastDiffAfter,
		"updated_at":            sec.UpdatedAt,
		"used_live_llm":         llmRes.UsedLiveLLM,
		"model_name":            llmRes.ModelName,
		"fallback_note":         llmRes.FallbackNote,
		"agent_code":            usedAgentCode,
		"skill_code":            usedSkillCode,
		"ai_score_before":       aiBefore,
		"ai_score_after":        EstimateAIFlavorScore(after),
		"billing":               chargeRes,
	})
}

func (h *PaperGraduateHandler) ResolveSectionDiff(c *gin.Context) {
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
		Action string `json:"action"` // accept|reject
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	updates := map[string]any{
		"last_diff_instruction": "",
		"last_diff_before":      "",
		"last_diff_after":       "",
	}
	if req.Action == "accept" && sec.LastDiffAfter != "" {
		snapshotSectionVersion(h.db, sec, "采纳 AI 改稿 Diff 前自动备份")
		updates["body_md"] = sec.LastDiffAfter
		updates["word_count"] = countTextLength(sec.LastDiffAfter)
		updates["status"] = "draft"
	}
	_ = h.db.Model(&sec).Updates(updates)
	_ = h.db.First(&sec, sec.ID)
	if req.Action == "accept" {
		snapshotSectionVersion(h.db, sec, "采纳 AI 改稿 Diff")
	}
	h.syncManuscriptWordCount(uid, sec.ManuscriptID)
	okJSON(c, sec)
}

func (h *PaperGraduateHandler) ListFormatTemplates(c *gin.Context) {
	var rows []formatTemplateRow
	_ = h.db.Where("status = 'active'").Order("id ASC").Find(&rows).Error
	okJSON(c, gin.H{"items": rows})
}

type auditIssue struct {
	Gate       string `json:"gate"` // citation|claim|format
	Severity   string `json:"severity"` // blocker|warn
	SectionKey string `json:"section_key"`
	Message    string `json:"message"`
	Suggestion string `json:"suggestion"`
}

func (h *PaperGraduateHandler) RunManuscriptAudit(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ManuscriptID uint64 `json:"manuscript_id"`
		TemplateCode string `json:"template_code"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || req.ManuscriptID == 0 {
		errJSON(c, http.StatusBadRequest, "缺少 manuscript_id")
		return
	}
	sections, err := h.ensureSections(uid, req.ManuscriptID)
	if err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}

	// 加载有效 BibTeX 键
	var validKeys []string
	_ = h.db.Table("paper_reading_matrix").
		Select("bibtex_key").
		Where("user_id = ? AND (manuscript_id = ? OR manuscript_id = 0) AND bibtex_key <> ''", uid, req.ManuscriptID).
		Pluck("bibtex_key", &validKeys)
	validSet := make(map[string]bool, len(validKeys))
	for _, k := range validKeys {
		validSet[strings.TrimSpace(k)] = true
	}

	var tpl formatTemplateRow
	if req.TemplateCode != "" {
		_ = h.db.Where("code = ?", req.TemplateCode).First(&tpl)
	}

	citeRe := regexp.MustCompile(`\[@([a-zA-Z0-9_:-]+)\]|\\cite\{([a-zA-Z0-9_,: -]+)\}`)
	exaggeratedWords := []string{"彻底解决", "首次证明", "100%准确", "绝对最优", "碾压所有", "proves beyond doubt"}

	var issues []auditIssue
	citationPassed := true
	claimPassed := true
	formatPassed := true
	totalWords := uint(0)
	totalCites := 0

	for _, sec := range sections {
		totalWords += sec.WordCount
		body := strings.TrimSpace(sec.BodyMD)
		if body == "" && (sec.SectionKey == "abstract" || sec.SectionKey == "intro" || sec.SectionKey == "method" || sec.SectionKey == "conclusion") {
			formatPassed = false
			issues = append(issues, auditIssue{
				Gate:       "format",
				Severity:   "warn",
				SectionKey: sec.SectionKey,
				Message:    fmt.Sprintf("必填章节「%s」正文为空", sec.SectionTitle),
				Suggestion: "请先完成该章节初稿后再导出终稿",
			})
		}
		matches := citeRe.FindAllStringSubmatch(body, -1)
		for _, m := range matches {
			rawKey := m[1]
			if rawKey == "" {
				rawKey = m[2]
			}
			for _, k := range strings.Split(rawKey, ",") {
				k = strings.TrimSpace(k)
				if k == "" {
					continue
				}
				totalCites++
				if !validSet[k] {
					citationPassed = false
					issues = append(issues, auditIssue{
						Gate:       "citation",
						Severity:   "blocker",
						SectionKey: sec.SectionKey,
						Message:    fmt.Sprintf("章节「%s」中的引用键 [%s] 未在精读矩阵中入库", sec.SectionTitle, k),
						Suggestion: "请先在「精读矩阵」核实并入库该文献，或修正引用键，杜绝编造引用",
					})
				}
			}
		}
		for _, w := range exaggeratedWords {
			if strings.Contains(body, w) {
				claimPassed = false
				issues = append(issues, auditIssue{
					Gate:       "claim",
					Severity:   "warn",
					SectionKey: sec.SectionKey,
					Message:    fmt.Sprintf("章节「%s」包含过度绝对化表述「%s」", sec.SectionTitle, w),
					Suggestion: "建议改为基于实验/证据边界的审慎学术表述",
				})
			}
		}
	}

	if totalCites == 0 {
		citationPassed = false
		issues = append(issues, auditIssue{
			Gate:       "citation",
			Severity:   "blocker",
			SectionKey: "intro",
			Message:    "全文尚未检测到任何结构化引用（[@bibtex_key] 或 \\cite{key}）",
			Suggestion: "请在编辑区右侧点击精读矩阵文献键插入可溯源引用",
		})
	}
	// 论文模式感知：占位符未清、字数量级、模式必填章节
	var modeKind string
	var modeTarget uint
	var mrow struct {
		Kind   string `gorm:"column:manuscript_kind"`
		Target uint   `gorm:"column:target_words"`
	}
	_ = h.db.Table("paper_manuscript").Select("manuscript_kind, target_words").Where("id = ? AND user_id = ?", req.ManuscriptID, uid).Scan(&mrow).Error
	modeKind, modeTarget = mrow.Kind, mrow.Target
	if spec, okMode := findGraduateMode(strings.TrimSpace(modeKind)); okMode {
		requiredMode := map[string]bool{}
		for _, ch := range spec.Chapters {
			requiredMode[ch.Key] = true
		}
		for _, sec := range sections {
			if requiredMode[sec.SectionKey] && strings.TrimSpace(sec.BodyMD) == "" &&
				sec.SectionKey != "abstract" && sec.SectionKey != "intro" && sec.SectionKey != "method" && sec.SectionKey != "conclusion" {
				formatPassed = false
				issues = append(issues, auditIssue{
					Gate:       "format",
					Severity:   "warn",
					SectionKey: sec.SectionKey,
					Message:    fmt.Sprintf("「%s」模式要求的章节「%s」尚未撰写", spec.Name, sec.SectionTitle),
					Suggestion: "按该模式的章节骨架补齐后再进入投前预审",
				})
			}
		}
		if modeTarget > 0 && totalWords > modeTarget*13/10 && tpl.WordLimit == 0 {
			formatPassed = false
			issues = append(issues, auditIssue{
				Gate:       "format",
				Severity:   "warn",
				SectionKey: "all",
				Message:    fmt.Sprintf("全文约 %d 字，明显超过「%s」建议篇幅约 %d 字", totalWords, spec.Name, modeTarget),
				Suggestion: "可用「精简」Diff 工具压缩冗余，或确认是否应切换论文模式",
			})
		}
	}
	for _, pi := range h.paradigmAuditIssues(uid, req.ManuscriptID, sections) {
		issues = append(issues, pi)
		switch pi.Gate {
		case "citation":
			citationPassed = false
		case "claim":
			claimPassed = false
		default:
			formatPassed = false
		}
	}
	for _, sec := range sections {
		body := sec.BodyMD
		for _, ph := range []string{"[待补充", "[CITATION NEEDED]", "[待核验]", "[请补充", "[需作者补充"} {
			if strings.Contains(body, ph) {
				formatPassed = false
				issues = append(issues, auditIssue{
					Gate:       "format",
					Severity:   "warn",
					SectionKey: sec.SectionKey,
					Message:    fmt.Sprintf("章节「%s」仍含未完成占位符「%s」", sec.SectionTitle, ph),
					Suggestion: "AI 生成时因缺少真实数据/文献留下的占位，请补齐真实内容后再终稿",
				})
				break
			}
		}
	}
	if tpl.WordLimit > 0 && totalWords > tpl.WordLimit {
		formatPassed = false
		issues = append(issues, auditIssue{
			Gate:       "format",
			Severity:   "warn",
			SectionKey: "all",
			Message:    fmt.Sprintf("当前全文约 %d 字，超过模板「%s」建议上限 %d 字", totalWords, tpl.Name, tpl.WordLimit),
			Suggestion: "可使用「精简」Diff 工具压缩冗余段落",
		})
	}

	score := 100
	for _, iss := range issues {
		if iss.Severity == "blocker" {
			score -= 22
		} else {
			score -= 8
		}
	}
	if score < 20 {
		score = 20
	}

	issuesBytes, _ := json.Marshal(issues)
	summary := fmt.Sprintf("核对完成：总计 %d 字、%d 处引用、发现 %d 项提示", totalWords, totalCites, len(issues))
	report := auditReportRow{
		ManuscriptID:   req.ManuscriptID,
		UserID:         uid,
		TemplateCode:   req.TemplateCode,
		CitationPassed: citationPassed,
		ClaimPassed:    claimPassed,
		FormatPassed:   formatPassed,
		Score:          uint(score),
		IssuesJSON:     string(issuesBytes),
		Summary:        summary,
	}
	if err := h.db.Create(&report).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, report)
}

func (h *PaperGraduateHandler) LatestManuscriptAudit(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	var report auditReportRow
	err := h.db.Where("manuscript_id = ? AND user_id = ?", msID, uid).Order("id DESC").First(&report).Error
	if err != nil {
		okJSON(c, nil)
		return
	}
	okJSON(c, report)
}

func (h *PaperGraduateHandler) ExportManuscript(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	format := strings.ToLower(strings.TrimSpace(c.DefaultQuery("format", "md")))
	if format == "bibtex" || format == "bib" {
		h.ExportReadingMatrixBibtex(c)
		return
	}

	var msTitle string
	_ = h.db.Table("paper_manuscript").Select("title").Where("id = ? AND user_id = ?", msID, uid).Scan(&msTitle)
	if msTitle == "" {
		msTitle = "Untitled Manuscript"
	}
	sections, _ := h.ensureSections(uid, msID)

	var aiDisclosureSetting string
	_ = h.db.Table("admin_system_settings").Select("setting_value").Where("setting_key IN ('ai_disclosure_auto_append','ai_disclosure_required')").Order("setting_key ASC").Limit(1).Scan(&aiDisclosureSetting)
	includeDisclosure := aiDisclosureSetting == "true" || aiDisclosureSetting == "1"
	if q := strings.ToLower(strings.TrimSpace(c.Query("include_disclosure"))); q == "true" || q == "1" {
		includeDisclosure = true
	} else if q == "false" || q == "0" {
		includeDisclosure = false
	}

	templateCode := strings.TrimSpace(c.Query("template_code"))
	var masterDocxPath string
	if templateCode != "" {
		_ = h.db.Table("paper_format_templates").Select("template_docx_path").Where("code = ?", templateCode).Scan(&masterDocxPath)
		if masterDocxPath != "" && !filepath.IsAbs(masterDocxPath) {
			wd, _ := os.Getwd()
			masterDocxPath = filepath.Join(wd, masterDocxPath)
		}
	}

	if format == "docx" || format == "word" {
		if _, err := billing.Charge(h.db, uid, "docx_export", msID, "Word导出:"+msTitle); err != nil {
			errJSON(c, http.StatusPaymentRequired, err.Error())
			return
		}
		var matRows []readingMatrixRow
		_ = h.db.Where("user_id = ? AND (manuscript_id = ? OR manuscript_id = 0)", uid, msID).Order("id ASC").Find(&matRows).Error
		style := h.manuscriptCitationStyle(uid, msID)
		refEntries := make([]academic.RefEntry, 0, len(matRows))
		for _, m := range matRows {
			refEntries = append(refEntries, academic.RefEntry{
				Key: m.BibtexKey, AuthorsYear: m.AuthorsYear, Title: m.PaperTitle, VenueTags: m.Tags,
			})
		}
		bodies := make([]string, 0, len(sections))
		for _, s := range sections {
			bodies = append(bodies, s.BodyMD)
		}
		rendered := academic.RenderCitations(style, bodies, refEntries)
		refs := rendered.References
		docSecs := make([]ooxml.DocxSection, 0, len(sections)+1)
		for i, s := range sections {
			docSecs = append(docSecs, ooxml.DocxSection{Title: s.SectionTitle, BodyMD: rendered.Bodies[i]})
		}
		subtitle := "AIRS AI Research Studio · 学术论文导出稿（支持 Word / WPS 直接编辑）"
		if includeDisclosure {
			subtitle += " · 含 AI 科研透明披露声明"
			discCN, discEN, _ := h.buildAIDisclosureText(uid, msID)
			docSecs = append(docSecs, ooxml.DocxSection{
				Title:  "附录：AI 辅助科研透明披露声明 / AI Transparency Disclosure",
				BodyMD: discCN + "\n\n" + discEN,
			})
		}
		doc := ooxml.DocxDocument{
			Title:      msTitle,
			Subtitle:   subtitle,
			Sections:   docSecs,
			References: refs,
			ReferencesUnnumbered: rendered.AuthorYear,
			Charts:     buildChartsForDocx(h.db, uid, msID),
		}
		data, err := ooxml.BuildDocxFromTemplate(masterDocxPath, doc)
		if err != nil {
			errJSON(c, http.StatusInternalServerError, "生成 Word 失败: "+err.Error())
			return
		}
		c.Header("Content-Disposition", `attachment; filename="manuscript.docx"`)
		c.Data(http.StatusOK, "application/vnd.openxmlformats-officedocument.wordprocessingml.document", data)
		return
	}

	var sb strings.Builder
	if format == "tex" || format == "latex" {
		sb.WriteString("\\documentclass[11pt]{article}\n\\usepackage[UTF8]{ctex}\n\\usepackage{hyperref}\n\\title{" + msTitle + "}\n\\begin{document}\n\\maketitle\n\n")
		for _, s := range sections {
			if strings.TrimSpace(s.BodyMD) == "" {
				continue
			}
			body := regexp.MustCompile(`\[@([a-zA-Z0-9_:-]+)\]`).ReplaceAllString(s.BodyMD, `\cite{$1}`)
			if s.SectionKey == "abstract" {
				sb.WriteString("\\begin{abstract}\n" + body + "\n\\end{abstract}\n\n")
			} else {
				sb.WriteString("\\section{" + s.SectionTitle + "}\n" + body + "\n\n")
			}
		}
		if includeDisclosure {
			_, discEN, _ := h.buildAIDisclosureText(uid, msID)
			sb.WriteString("\\section*{AI-Assisted Research Transparency Disclosure}\n" + discEN + "\n\n")
		}
		sb.WriteString("\\bibliographystyle{plain}\n\\bibliography{references}\n\\end{document}\n")
		c.Header("Content-Disposition", `attachment; filename="manuscript.tex"`)
		c.Data(http.StatusOK, "application/x-tex; charset=utf-8", []byte(sb.String()))
		return
	}

	sb.WriteString("# " + msTitle + "\n\n")
	for _, s := range sections {
		if strings.TrimSpace(s.BodyMD) == "" {
			continue
		}
		sb.WriteString("## " + s.SectionTitle + "\n\n" + s.BodyMD + "\n\n")
	}
	if includeDisclosure {
		discCN, discEN, _ := h.buildAIDisclosureText(uid, msID)
		sb.WriteString("---\n\n## 附录：AI 辅助科研透明披露声明\n\n" + discCN + "\n\n" + discEN + "\n")
	}
	c.Header("Content-Disposition", `attachment; filename="manuscript.md"`)
	c.Data(http.StatusOK, "text/markdown; charset=utf-8", []byte(sb.String()))
}

// =========================================================================
// 3. 审稿修回 / Rebuttal（paper_rebuttal_items）
// =========================================================================

type rebuttalRow struct {
	ID               uint64    `gorm:"column:id;primaryKey" json:"id"`
	ManuscriptID     uint64    `gorm:"column:manuscript_id" json:"manuscript_id"`
	SubmissionID     uint64    `gorm:"column:submission_id" json:"submission_id"`
	UserID           uint      `gorm:"column:user_id" json:"user_id"`
	ReviewerLabel    string    `gorm:"column:reviewer_label" json:"reviewer_label"`
	CommentNo        string    `gorm:"column:comment_no" json:"comment_no"`
	Severity         string    `gorm:"column:severity" json:"severity"`
	ReviewerComment  string    `gorm:"column:reviewer_comment" json:"reviewer_comment"`
	AuthorResponse   string    `gorm:"column:author_response" json:"author_response"`
	ManuscriptChange string    `gorm:"column:manuscript_change" json:"manuscript_change"`
	Status           string    `gorm:"column:status" json:"status"`
	UpdatedAt        time.Time `gorm:"column:updated_at" json:"updated_at"`
}

func (rebuttalRow) TableName() string { return "paper_rebuttal_items" }

func (h *PaperGraduateHandler) ListRebuttals(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	q := h.db.Where("user_id = ?", uid)
	if msID > 0 {
		q = q.Where("manuscript_id = ?", msID)
	}
	var rows []rebuttalRow
	_ = q.Order("reviewer_label ASC, id ASC").Find(&rows).Error
	okJSON(c, gin.H{"items": rows})
}

func (h *PaperGraduateHandler) CreateRebuttal(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req rebuttalRow
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if strings.TrimSpace(req.ReviewerComment) == "" {
		errJSON(c, http.StatusBadRequest, "请填写审稿人意见")
		return
	}
	req.ID = 0
	req.UserID = uid
	if req.ReviewerLabel == "" {
		req.ReviewerLabel = "Reviewer #1"
	}
	if req.CommentNo == "" {
		req.CommentNo = "C1"
	}
	if req.Severity == "" {
		req.Severity = "major"
	}
	if req.Status == "" {
		req.Status = "todo"
	}
	if err := h.db.Create(&req).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, req)
}

func (h *PaperGraduateHandler) UpdateRebuttal(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	var existing rebuttalRow
	if err := h.db.Where("id = ? AND user_id = ?", id, uid).First(&existing).Error; err != nil {
		errJSON(c, http.StatusNotFound, "记录不存在")
		return
	}
	var req rebuttalRow
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	_ = h.db.Model(&existing).Updates(map[string]any{
		"reviewer_label":    req.ReviewerLabel,
		"comment_no":        req.CommentNo,
		"severity":          req.Severity,
		"reviewer_comment":  req.ReviewerComment,
		"author_response":   req.AuthorResponse,
		"manuscript_change": req.ManuscriptChange,
		"status":            req.Status,
	})
	_ = h.db.First(&existing, existing.ID)
	okJSON(c, existing)
}

func (h *PaperGraduateHandler) DeleteRebuttal(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	_ = h.db.Where("id = ? AND user_id = ?", id, uid).Delete(&rebuttalRow{})
	okJSON(c, gin.H{"deleted": true})
}

func (h *PaperGraduateHandler) DraftRebuttalResponse(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	var existing rebuttalRow
	if err := h.db.Where("id = ? AND user_id = ?", id, uid).First(&existing).Error; err != nil {
		errJSON(c, http.StatusNotFound, "记录不存在")
		return
	}
	if _, err := billing.Charge(h.db, uid, "rebuttal_draft", existing.ManuscriptID, "审稿回复:"+existing.ReviewerLabel); err != nil {
		errJSON(c, http.StatusPaymentRequired, err.Error())
		return
	}
	llmRes, usedAgentCode, usedSkillCode := h.completeViaHotPlugAgent(c, uid, existing.ManuscriptID, "rebuttal_draft",
		fmt.Sprintf("审稿人：%s\n意见编号：%s（严重度：%s）\n审稿意见：%s\n\n请用严谨礼貌的学术语气撰写逐点回应，并说明稿件建议修订位置。",
			existing.ReviewerLabel, existing.CommentNo, existing.Severity, existing.ReviewerComment))
	var draftResp, draftChange string
	if llmRes.UsedLiveLLM && strings.TrimSpace(llmRes.Text) != "" {
		draftResp = strings.TrimSpace(llmRes.Text)
		draftChange = fmt.Sprintf("由模型 %s 辅助草拟 · 建议在修订稿对应章节用蓝色标出改动并填入页码/行号。", llmRes.ModelName)
	} else {
		draftResp = fmt.Sprintf(
			"感谢 %s 提出的宝贵且极具建设性的意见（%s）。针对您指出的问题，我们已进行了系统核查并补充如下说明：\n\n1. **核心回应**：围绕「%s」，我们进一步明确了假设边界并核对了对应文献与实验记录；\n2. **修订位置**：已在修订稿相关小节以蓝色字体标出新增论述与对比说明，确保结论严谨、可复现。",
			existing.ReviewerLabel, existing.CommentNo, truncateRune(existing.ReviewerComment, 60),
		)
		draftChange = fmt.Sprintf("针对 %s-%s：在对应章节补充方法限定条件与证据说明（请在此补填具体页码/行号）。", existing.ReviewerLabel, existing.CommentNo)
	}
	_ = h.db.Model(&existing).Updates(map[string]any{
		"author_response":   draftResp,
		"manuscript_change": draftChange,
		"status":            "drafted",
	})
	_ = h.db.First(&existing, existing.ID)
	okJSON(c, gin.H{
		"id":                existing.ID,
		"manuscript_id":     existing.ManuscriptID,
		"submission_id":     existing.SubmissionID,
		"user_id":           existing.UserID,
		"reviewer_label":    existing.ReviewerLabel,
		"comment_no":        existing.CommentNo,
		"severity":          existing.Severity,
		"reviewer_comment":  existing.ReviewerComment,
		"author_response":   existing.AuthorResponse,
		"manuscript_change": existing.ManuscriptChange,
		"status":            existing.Status,
		"updated_at":        existing.UpdatedAt,
		"used_live_llm":     llmRes.UsedLiveLLM,
		"model_name":        llmRes.ModelName,
		"fallback_note":     llmRes.FallbackNote,
		"agent_code":        usedAgentCode,
		"skill_code":        usedSkillCode,
	})
}

func (h *PaperGraduateHandler) ExportRebuttalLetter(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	var rows []rebuttalRow
	q := h.db.Where("user_id = ?", uid)
	if msID > 0 {
		q = q.Where("manuscript_id = ?", msID)
	}
	_ = q.Order("reviewer_label ASC, id ASC").Find(&rows).Error

	var sb strings.Builder
	sb.WriteString("# Response to Reviewers\n\nWe sincerely thank the editors and all reviewers for their constructive feedback. Below is our point-by-point response.\n\n")
	curReviewer := ""
	for _, r := range rows {
		if r.ReviewerLabel != curReviewer {
			curReviewer = r.ReviewerLabel
			sb.WriteString("## " + curReviewer + "\n\n")
		}
		sb.WriteString(fmt.Sprintf("### %s (%s)\n**Comment:** %s\n\n**Response:** %s\n\n**Action Taken:** %s\n\n---\n\n",
			r.CommentNo, r.Severity, r.ReviewerComment, r.AuthorResponse, r.ManuscriptChange))
	}
	c.Header("Content-Disposition", `attachment; filename="Response_to_Reviewers.md"`)
	c.Data(http.StatusOK, "text/markdown; charset=utf-8", []byte(sb.String()))
}

// =========================================================================
// 4. 组会 / 开题 / 课程汇报（paper_course_reports）
// =========================================================================

type courseReportRow struct {
	ID           uint64    `gorm:"column:id;primaryKey" json:"id"`
	UserID       uint      `gorm:"column:user_id" json:"user_id"`
	ManuscriptID uint64    `gorm:"column:manuscript_id" json:"manuscript_id"`
	Title        string    `gorm:"column:title" json:"title"`
	ReportType   string    `gorm:"column:report_type" json:"report_type"`
	CourseName   string    `gorm:"column:course_name" json:"course_name"`
	OutlineMD    string    `gorm:"column:outline_md" json:"outline_md"`
	SpeakerNotes string    `gorm:"column:speaker_notes" json:"speaker_notes"`
	Note         string    `gorm:"column:note" json:"note"`
	Status       string    `gorm:"column:status" json:"status"`
	CreatedAt    time.Time `gorm:"column:created_at" json:"created_at"`
	UpdatedAt    time.Time `gorm:"column:updated_at" json:"updated_at"`
}

func (courseReportRow) TableName() string { return "paper_course_reports" }

func (h *PaperGraduateHandler) ListCourseReports(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var rows []courseReportRow
	_ = h.db.Where("user_id = ?", uid).Order("updated_at DESC, id DESC").Find(&rows).Error
	okJSON(c, gin.H{"items": rows})
}

func buildReportTemplate(title, rtype, course string) (outline string, notes string) {
	switch rtype {
	case "paper_reading":
		outline = fmt.Sprintf("# %s（文献精读汇报）\n\n## Slide 1 · 论文背景与痛点\n- 论文出处与核心问题\n- 现有方法的 2 个主要瓶颈\n\n## Slide 2 · 方法框架拆解\n- 核心架构与关键公式\n- 与经典基线的本质区别\n\n## Slide 3 · 实验设计与核心发现\n- 数据集、指标与主实验结果\n- 消融实验带来的启发\n\n## Slide 4 · 局限性与对本课题的借鉴\n- 可复用的模块与改进方向", title)
		notes = fmt.Sprintf("各位老师同学好，今天精读汇报的题目是《%s》。首先介绍该文试图解决的核心瓶颈，随后重点拆解其方法创新点与实验结论，最后讨论对我们当前课题的启发。", title)
	case "proposal":
		outline = fmt.Sprintf("# %s（开题报告答辩）\n\n## Slide 1 · 选题背景与研究意义\n- 学术价值与现实场景\n\n## Slide 2 · 国内外研究现状与缺口\n- 文献综述脉络与 2-3 个明确 Research Gap\n\n## Slide 3 · 研究内容与技术路线\n- 总体框架、关键科学问题与创新点\n\n## Slide 4 · 实验方案与进度安排\n- 数据来源、评价指标与各阶段里程碑", title)
		notes = fmt.Sprintf("各位评审专家好，我是汇报人，今天开题汇报的题目是《%s》。我将围绕选题依据、研究现状、核心方案与可行性计划四个部分进行阐述，恳请各位老师批评指正。", title)
	case "defense":
		outline = fmt.Sprintf("# %s（学位论文答辩）\n\n## Slide 1 · 研究背景与核心问题\n## Slide 2 · 主要创新点总览（3 点）\n## Slide 3 · 关键方法与理论/实验验证\n## Slide 4 · 消融分析与误差讨论\n## Slide 5 · 总结、局限与未来展望", title)
		notes = fmt.Sprintf("尊敬的答辩委员会主席及各位专家好，今天我汇报的毕业论文题目是《%s》。下面重点展示本文的三项核心贡献及完整实验验证结果。", title)
	default: // group_meeting | midterm | course
		group := course
		if group == "" {
			group = "课题组周会"
		}
		outline = fmt.Sprintf("# %s（%s）\n\n## Slide 1 · 本阶段完成事项\n- 文献调研 / 实验推进 / 写作进度\n\n## Slide 2 · 关键结果与图表\n- 核心指标对比与异常案例分析\n\n## Slide 3 · 当前卡点与需要讨论的问题\n- 希望导师与同门给建议的 1-2 个决策点\n\n## Slide 4 · 下一阶段计划\n- 明确可验证的交付物与时间节点", title, group)
		notes = fmt.Sprintf("各位老师同学好，本次汇报主题是《%s》。先同步一下本阶段的主要进展与数据结果，然后重点讨论目前遇到的技术卡点，最后确认下周计划。", title)
	}
	return outline, notes
}

func (h *PaperGraduateHandler) CreateCourseReport(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req courseReportRow
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	req.Title = strings.TrimSpace(req.Title)
	if req.Title == "" {
		errJSON(c, http.StatusBadRequest, "请填写汇报标题")
		return
	}
	if req.ReportType == "" {
		req.ReportType = "group_meeting"
	}
	if strings.TrimSpace(req.OutlineMD) == "" {
		if _, err := billing.Charge(h.db, uid, "course_report", req.ManuscriptID, "汇报生成:"+req.Title); err != nil {
			errJSON(c, http.StatusPaymentRequired, err.Error())
			return
		}
		llmRes, _, _ := h.completeViaHotPlugAgent(c, uid, req.ManuscriptID, "course_report",
			fmt.Sprintf("汇报类型：%s\n标题：%s\n课题组/课程：%s\n补充说明：%s\n\n请按以下格式输出：\n先用 Markdown 二级标题（## Slide 1 · ...）输出 5~6 页 PPT 大纲（每页 3~4 条要点），然后用一行 ===SPEAKER_NOTES=== 分隔，再输出逐页口播讲稿。",
				req.ReportType, req.Title, req.CourseName, req.Note))
		if llmRes.UsedLiveLLM && strings.TrimSpace(llmRes.Text) != "" {
			parts := strings.SplitN(llmRes.Text, "===SPEAKER_NOTES===", 2)
			req.OutlineMD = strings.TrimSpace(parts[0])
			if len(parts) == 2 && strings.TrimSpace(req.SpeakerNotes) == "" {
				req.SpeakerNotes = strings.TrimSpace(parts[1])
			}
		} else {
			outline, notes := buildReportTemplate(req.Title, req.ReportType, req.CourseName)
			req.OutlineMD = outline
			if strings.TrimSpace(req.SpeakerNotes) == "" {
				req.SpeakerNotes = notes
			}
		}
	}
	req.ID = 0
	req.UserID = uid
	if req.Status == "" {
		req.Status = "draft"
	}
	if err := h.db.Create(&req).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, req)
}

func (h *PaperGraduateHandler) UpdateCourseReport(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	var existing courseReportRow
	if err := h.db.Where("id = ? AND user_id = ?", id, uid).First(&existing).Error; err != nil {
		errJSON(c, http.StatusNotFound, "汇报不存在")
		return
	}
	var req courseReportRow
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	_ = h.db.Model(&existing).Updates(map[string]any{
		"title":         strings.TrimSpace(req.Title),
		"report_type":   req.ReportType,
		"course_name":   req.CourseName,
		"outline_md":    req.OutlineMD,
		"speaker_notes": req.SpeakerNotes,
		"note":          req.Note,
		"status":        req.Status,
	})
	_ = h.db.First(&existing, existing.ID)
	okJSON(c, existing)
}

func (h *PaperGraduateHandler) DeleteCourseReport(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	_ = h.db.Where("id = ? AND user_id = ?", id, uid).Delete(&courseReportRow{})
	okJSON(c, gin.H{"deleted": true})
}

func (h *PaperGraduateHandler) ExportCourseReport(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	var row courseReportRow
	if err := h.db.Where("id = ? AND user_id = ?", id, uid).First(&row).Error; err != nil {
		errJSON(c, http.StatusNotFound, "汇报不存在")
		return
	}
	format := strings.ToLower(strings.TrimSpace(c.DefaultQuery("format", "md")))
	if format == "pptx" || format == "ppt" {
		subtitle := row.CourseName
		if subtitle == "" {
			subtitle = "研究生科研汇报 · " + row.ReportType
		}
		deck := ooxml.ParseOutlineToSlides(row.Title, subtitle, row.OutlineMD, row.SpeakerNotes)
		data, err := ooxml.BuildPptx(deck)
		if err != nil {
			errJSON(c, http.StatusInternalServerError, "生成 PPTX 失败: "+err.Error())
			return
		}
		c.Header("Content-Disposition", fmt.Sprintf(`attachment; filename="report-%d.pptx"`, row.ID))
		c.Data(http.StatusOK, "application/vnd.openxmlformats-officedocument.presentationml.presentation", data)
		return
	}
	content := row.OutlineMD + "\n\n---\n\n## 逐页讲稿 (Speaker Notes)\n\n" + row.SpeakerNotes + "\n"
	c.Header("Content-Disposition", fmt.Sprintf(`attachment; filename="report-%d.md"`, row.ID))
	c.Data(http.StatusOK, "text/markdown; charset=utf-8", []byte(content))
}

func truncateRune(s string, max int) string {
	r := []rune(strings.TrimSpace(s))
	if len(r) <= max {
		return string(r)
	}
	return string(r[:max]) + "…"
}
