package handler

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"mime/multipart"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/gin-gonic/gin"
	"github.com/qingpeng2016/ai-agent-paper/common/academic"
	"github.com/qingpeng2016/ai-agent-paper/common/billing"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
	"github.com/qingpeng2016/ai-agent-paper/common/llmrouter"
	"gorm.io/gorm"
)

// PaperProHandler provides PDF/BibTeX/DOI importers, Experiment CSV & Academic Chart Lab,
// and Advisor Share-Link / Inline Annotation collaboration.
type PaperProHandler struct {
	db *gorm.DB
}

func NewPaperProHandler(db *gorm.DB) *PaperProHandler {
	return &PaperProHandler{db: db}
}

// =========================================================================
// 1. BibTeX / RIS / DOI / PDF Smart Import -> paper_reading_matrix
// =========================================================================

func (h *PaperProHandler) ImportBibTeXOrRIS(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ManuscriptID uint64 `json:"manuscript_id"`
		RawText      string `json:"raw_text"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || strings.TrimSpace(req.RawText) == "" {
		errJSON(c, http.StatusBadRequest, "请粘贴 BibTeX (.bib) 或 RIS (.ris) 题录内容")
		return
	}

	parsed := academic.ParseAnyCitations(req.RawText)
	if len(parsed) == 0 {
		errJSON(c, http.StatusBadRequest, "未能识别有效 BibTeX / RIS / 知网(NoteExpress·RefWorks·EndNote) 题录，请检查格式")
		return
	}

	created := 0
	var items []readingMatrixRow
	for _, p := range parsed {
		row := readingMatrixRow{
			UserID:           uid,
			ManuscriptID:     req.ManuscriptID,
			PaperTitle:       p.Title,
			AuthorsYear:      p.AuthorsYear,
			BibtexKey:        p.BibTeXKey,
			ResearchQuestion: "待精读补充（已从题录自动导入）",
			MethodSummary:    p.Venue,
			QuotableExcerpt:          p.Abstract,
			Tags:             p.Tags,
		}
		if err := h.db.Create(&row).Error; err == nil {
			created++
			items = append(items, row)
		}
	}
	okJSON(c, gin.H{"imported": created, "items": items})
}

func (h *PaperProHandler) ImportByDOI(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ManuscriptID uint64 `json:"manuscript_id"`
		DOI          string `json:"doi"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || strings.TrimSpace(req.DOI) == "" {
		errJSON(c, http.StatusBadRequest, "请输入 DOI")
		return
	}
	p, err := academic.LookupDOI(c.Request.Context(), req.DOI)
	if err != nil {
		errJSON(c, http.StatusBadGateway, err.Error())
		return
	}
	row := readingMatrixRow{
		UserID:           uid,
		ManuscriptID:     req.ManuscriptID,
		PaperTitle:       p.Title,
		AuthorsYear:      p.AuthorsYear,
		BibtexKey:        p.BibTeXKey,
		ResearchQuestion: fmt.Sprintf("DOI: %s（来自 Crossref 实时抓取）", p.DOI),
		MethodSummary:    p.Venue,
		QuotableExcerpt:          p.Abstract,
		Tags:             p.Tags,
	}
	if err := h.db.Create(&row).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, row)
}

func (h *PaperProHandler) ImportPDF(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.PostForm("manuscript_id"))
	fileHeader, err := c.FormFile("file")
	if err != nil {
		errJSON(c, http.StatusBadRequest, "请选择要上传的 PDF 文件")
		return
	}
	if fileHeader.Size > 20<<20 {
		errJSON(c, http.StatusBadRequest, "PDF 文件不能超过 20MB")
		return
	}
	f, err := fileHeader.Open()
	if err != nil {
		errJSON(c, http.StatusBadRequest, "读取上传文件失败")
		return
	}
	defer f.Close()
	pdfBytes, _ := io.ReadAll(io.LimitReader(f, 20<<20))

	if _, err := billing.Charge(h.db, uid, "pdf_import", msID, "PDF解析:"+fileHeader.Filename); err != nil {
		errJSON(c, http.StatusPaymentRequired, err.Error())
		return
	}

	parserUsed := "builtin_go"
	extractedText := ""
	if extText, provider := h.tryExternalPDFParser(fileHeader.Filename, pdfBytes); extText != "" {
		extractedText = extText
		parserUsed = provider
	} else {
		extractedText = academic.ExtractPDFText(pdfBytes)
	}
	baseName := strings.TrimSuffix(filepath.Base(fileHeader.Filename), filepath.Ext(fileHeader.Filename))

	row := readingMatrixRow{
		UserID:           uid,
		ManuscriptID:     msID,
		PaperTitle:       baseName,
		AuthorsYear:      fmt.Sprintf("PDF 上传 · %d", time.Now().Year()),
		BibtexKey:        makeBibKeyFromTitle(baseName),
		ResearchQuestion: "基于上传 PDF 自动解析（请按需复核补充）",
		MethodSummary:    "已提取 PDF 原文文本，支持接入超管大模型自动深度结构化拆解",
		QuotableExcerpt:          truncateRune(extractedText, 360),
		Tags:             "pdf-import",
	}

	usedLiveLLM := false
	modelName := ""
	if len(extractedText) > 40 {
		llmRes := llmrouter.Complete(c.Request.Context(), h.db, llmrouter.CompleteRequest{
			UserID:       uint64(uid),
			SceneCode:    "pdf_extract",
			ManuscriptID: msID,
			UserPrompt:   "请从以下 PDF 论文文本中提取严格 JSON（不要 markdown 代码块），包含字段：paper_title, authors_year, bibtex_key, research_question, method_summary, dataset_metrics, key_findings, limitations, excerpt, tags。\n\n文本：\n" + truncateRune(extractedText, 6000),
		})
		if llmRes.UsedLiveLLM && strings.TrimSpace(llmRes.Text) != "" {
			usedLiveLLM = true
			modelName = llmRes.ModelName
			rawJSON := strings.TrimSpace(llmRes.Text)
			rawJSON = strings.TrimPrefix(rawJSON, "```json")
			rawJSON = strings.TrimPrefix(rawJSON, "```")
			rawJSON = strings.TrimSuffix(rawJSON, "```")
			var parsed struct {
				PaperTitle       string `json:"paper_title"`
				AuthorsYear      string `json:"authors_year"`
				BibtexKey        string `json:"bibtex_key"`
				ResearchQuestion string `json:"research_question"`
				MethodSummary    string `json:"method_summary"`
				DatasetMetrics   string `json:"dataset_metrics"`
				KeyFindings      string `json:"key_findings"`
				Limitations      string `json:"limitations"`
				QuotableExcerpt          string `json:"excerpt"`
				Tags             string `json:"tags"`
			}
			if json.Unmarshal([]byte(strings.TrimSpace(rawJSON)), &parsed) == nil {
				if parsed.PaperTitle != "" {
					row.PaperTitle = parsed.PaperTitle
				}
				if parsed.AuthorsYear != "" {
					row.AuthorsYear = parsed.AuthorsYear
				}
				if parsed.BibtexKey != "" {
					row.BibtexKey = parsed.BibtexKey
				}
				if parsed.ResearchQuestion != "" {
					row.ResearchQuestion = parsed.ResearchQuestion
				}
				if parsed.MethodSummary != "" {
					row.MethodSummary = parsed.MethodSummary
				}
				if parsed.DatasetMetrics != "" {
					row.DatasetMetrics = parsed.DatasetMetrics
				}
				if parsed.KeyFindings != "" {
					row.KeyFindings = parsed.KeyFindings
				}
				if parsed.Limitations != "" {
					row.Limitations = parsed.Limitations
				}
				if parsed.QuotableExcerpt != "" {
					row.QuotableExcerpt = parsed.QuotableExcerpt
				}
				if parsed.Tags != "" {
					row.Tags = parsed.Tags
				}
			}
		} else {
			// Heuristic summary from extracted PDF text
			row.KeyFindings = truncateRune(extractedText, 220)
		}
	}

	if err := h.db.Create(&row).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	wd, _ := os.Getwd()
	pdfDir := filepath.Join(wd, "storage", "pdfs")
	if os.MkdirAll(pdfDir, 0o755) == nil {
		relPDF := filepath.Join("storage", "pdfs", fmt.Sprintf("rm_%d.pdf", row.ID))
		if os.WriteFile(filepath.Join(wd, relPDF), pdfBytes, 0o644) == nil {
			row.PDFFilePath = relPDF
			row.SourcePage = 1
			h.db.Table("paper_reading_matrix").Where("id = ?", row.ID).Updates(map[string]any{
				"pdf_file_path": relPDF,
				"source_page":   1,
			})
		}
	}
	okJSON(c, gin.H{
		"item":          row,
		"extracted_len": len([]rune(extractedText)),
		"used_live_llm": usedLiveLLM,
		"model_name":    modelName,
		"parser_used":   parserUsed,
	})
}

func (h *PaperProHandler) tryExternalPDFParser(filename string, pdfBytes []byte) (string, string) {
	var provider, endpoint, apiKey string
	_ = h.db.Table("admin_system_settings").Select("setting_value").Where("setting_key = 'pdf_parser_provider'").Scan(&provider)
	_ = h.db.Table("admin_system_settings").Select("setting_value").Where("setting_key = 'pdf_parser_endpoint'").Scan(&endpoint)
	_ = h.db.Table("admin_system_settings").Select("setting_value").Where("setting_key = 'pdf_parser_api_key'").Scan(&apiKey)
	provider = strings.TrimSpace(provider)
	endpoint = strings.TrimSpace(endpoint)
	if provider == "" || provider == "builtin_go" || endpoint == "" {
		return "", ""
	}

	var body bytes.Buffer
	mw := multipart.NewWriter(&body)
	fieldName := "file"
	if strings.EqualFold(provider, "grobid") {
		fieldName = "input"
	}
	part, err := mw.CreateFormFile(fieldName, filename)
	if err != nil {
		return "", ""
	}
	_, _ = part.Write(pdfBytes)
	_ = mw.Close()

	req, err := http.NewRequest(http.MethodPost, endpoint, &body)
	if err != nil {
		return "", ""
	}
	req.Header.Set("Content-Type", mw.FormDataContentType())
	if apiKey != "" {
		req.Header.Set("Authorization", "Bearer "+apiKey)
	}
	client := &http.Client{Timeout: 35 * time.Second}
	resp, err := client.Do(req)
	if err != nil || resp.StatusCode < 200 || resp.StatusCode >= 300 {
		if resp != nil {
			_ = resp.Body.Close()
		}
		return "", ""
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	txt := strings.TrimSpace(string(raw))
	// Unwrap JSON {text / markdown / content} if returned by MinerU / PyMuPDF microservice
	if strings.HasPrefix(txt, "{") {
		var obj map[string]any
		if json.Unmarshal(raw, &obj) == nil {
			for _, k := range []string{"markdown", "md_content", "text", "content"} {
				if v, ok := obj[k].(string); ok && len(strings.TrimSpace(v)) > 20 {
					return strings.TrimSpace(v), provider
				}
			}
		}
	}
	if len(txt) > 30 {
		return txt, provider
	}
	return "", ""
}

func makeBibKeyFromTitle(title string) string {
	var b strings.Builder
	for _, r := range strings.ToLower(title) {
		if (r >= 'a' && r <= 'z') || (r >= '0' && r <= '9') {
			b.WriteRune(r)
			if b.Len() >= 14 {
				break
			}
		}
	}
	if b.Len() < 3 {
		return fmt.Sprintf("pdf%d", time.Now().Unix()%100000)
	}
	return fmt.Sprintf("%s%d", b.String(), time.Now().Year())
}

// =========================================================================
// 2. Experiment CSV Statistical Analyzer, Three-Line Table & SVG Chart Lab
// =========================================================================

type dataChartRow struct {
	ID           uint64    `gorm:"column:id;primaryKey" json:"id"`
	ManuscriptID uint64    `gorm:"column:manuscript_id" json:"manuscript_id"`
	UserID       uint      `gorm:"column:user_id" json:"user_id"`
	Title        string    `gorm:"column:title" json:"title"`
	ChartType    string    `gorm:"column:chart_type" json:"chart_type"`
	XLabel       string    `gorm:"column:x_label" json:"x_label"`
	YLabel       string    `gorm:"column:y_label" json:"y_label"`
	RawCSV       string    `gorm:"column:raw_csv" json:"raw_csv"`
	StatsJSON    string    `gorm:"column:stats_json" json:"stats_json"`
	ThreeLineMD  string    `gorm:"column:three_line_md" json:"three_line_md"`
	ThreeLineTex string    `gorm:"column:three_line_tex" json:"three_line_tex"`
	SVGContent   string    `gorm:"column:svg_content" json:"svg_content"`
	CreatedAt    time.Time `gorm:"column:created_at" json:"created_at"`
	UpdatedAt    time.Time `gorm:"column:updated_at" json:"updated_at"`
}

func (dataChartRow) TableName() string { return "paper_data_charts" }

func (h *PaperProHandler) PreviewDataChart(c *gin.Context) {
	if _, ok := middleware.UserIDFromContext(c); !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		Title     string `json:"title"`
		ChartType string `json:"chart_type"`
		XLabel    string `json:"x_label"`
		YLabel    string `json:"y_label"`
		RawCSV    string `json:"raw_csv"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	res, err := academic.AnalyzeCSVAndBuildChart(req.Title, req.ChartType, req.XLabel, req.YLabel, req.RawCSV)
	if err != nil {
		errJSON(c, http.StatusBadRequest, err.Error())
		return
	}
	okJSON(c, res)
}

func (h *PaperProHandler) ListDataCharts(c *gin.Context) {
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
	var items []dataChartRow
	_ = q.Order("id DESC").Find(&items).Error
	okJSON(c, gin.H{"items": items})
}

func (h *PaperProHandler) CreateDataChart(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ManuscriptID uint64 `json:"manuscript_id"`
		Title        string `json:"title"`
		ChartType    string `json:"chart_type"`
		XLabel       string `json:"x_label"`
		YLabel       string `json:"y_label"`
		RawCSV       string `json:"raw_csv"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if strings.TrimSpace(req.Title) == "" {
		req.Title = "实验结果对比图"
	}
	if req.ChartType == "" {
		req.ChartType = "bar"
	}
	analysis, err := academic.AnalyzeCSVAndBuildChart(req.Title, req.ChartType, req.XLabel, req.YLabel, req.RawCSV)
	if err != nil {
		errJSON(c, http.StatusBadRequest, err.Error())
		return
	}
	statsBytes, _ := json.Marshal(analysis.Stats)
	row := dataChartRow{
		ManuscriptID: req.ManuscriptID,
		UserID:       uid,
		Title:        strings.TrimSpace(req.Title),
		ChartType:    req.ChartType,
		XLabel:       req.XLabel,
		YLabel:       req.YLabel,
		RawCSV:       req.RawCSV,
		StatsJSON:    string(statsBytes),
		ThreeLineMD:  analysis.ThreeLineMD,
		ThreeLineTex: analysis.ThreeLineTex,
		SVGContent:   analysis.SVG,
	}
	if err := h.db.Create(&row).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, gin.H{"item": row, "summary": analysis.Summary})
}

func (h *PaperProHandler) DeleteDataChart(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	_ = h.db.Where("id = ? AND user_id = ?", id, uid).Delete(&dataChartRow{})
	okJSON(c, gin.H{"deleted": true})
}

// =========================================================================
// 3. Advisor Share Links & Inline Manuscript Annotations
// =========================================================================

type advisorReviewRow struct {
	ID           uint64     `gorm:"column:id;primaryKey" json:"id"`
	ManuscriptID uint64     `gorm:"column:manuscript_id" json:"manuscript_id"`
	UserID       uint       `gorm:"column:user_id" json:"user_id"`
	ShareToken   string     `gorm:"column:share_token" json:"share_token"`
	AdvisorName  string     `gorm:"column:advisor_name" json:"advisor_name"`
	Note         string     `gorm:"column:note" json:"note"`
	Status       string     `gorm:"column:status" json:"status"`
	ExpiresAt    *time.Time `gorm:"column:expires_at" json:"expires_at"`
	CreatedAt    time.Time  `gorm:"column:created_at" json:"created_at"`
}

func (advisorReviewRow) TableName() string { return "paper_advisor_reviews" }

type advisorCommentRow struct {
	ID           uint64    `gorm:"column:id;primaryKey" json:"id"`
	ReviewID     uint64    `gorm:"column:review_id" json:"review_id"`
	ManuscriptID uint64    `gorm:"column:manuscript_id" json:"manuscript_id"`
	SectionID    uint64    `gorm:"column:section_id" json:"section_id"`
	AuthorName   string    `gorm:"column:author_name" json:"author_name"`
	QuoteText    string    `gorm:"column:quote_text" json:"quote_text"`
	CommentBody  string    `gorm:"column:comment_body" json:"comment_body"`
	Severity     string    `gorm:"column:severity" json:"severity"`
	Status       string    `gorm:"column:status" json:"status"`
	CreatedAt    time.Time `gorm:"column:created_at" json:"created_at"`
	UpdatedAt    time.Time `gorm:"column:updated_at" json:"updated_at"`
}

func (advisorCommentRow) TableName() string { return "paper_advisor_comments" }

func randomHexToken(n int) string {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

func (h *PaperProHandler) ListAdvisorReviews(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	var reviews []advisorReviewRow
	_ = h.db.Where("user_id = ? AND manuscript_id = ?", uid, msID).Order("id DESC").Find(&reviews).Error
	var comments []advisorCommentRow
	_ = h.db.Where("manuscript_id = ?", msID).Order("status ASC, id DESC").Find(&comments).Error
	okJSON(c, gin.H{"reviews": reviews, "comments": comments})
}

func (h *PaperProHandler) CreateAdvisorReview(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ManuscriptID uint64 `json:"manuscript_id"`
		AdvisorName  string `json:"advisor_name"`
		Note         string `json:"note"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || req.ManuscriptID == 0 {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if strings.TrimSpace(req.AdvisorName) == "" {
		req.AdvisorName = "导师/同门评审"
	}
	exp := time.Now().Add(30 * 24 * time.Hour)
	row := advisorReviewRow{
		ManuscriptID: req.ManuscriptID,
		UserID:       uid,
		ShareToken:   "rev-" + randomHexToken(12),
		AdvisorName:  strings.TrimSpace(req.AdvisorName),
		Note:         strings.TrimSpace(req.Note),
		Status:       "active",
		ExpiresAt:    &exp,
	}
	if err := h.db.Create(&row).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, row)
}

func (h *PaperProHandler) ResolveAdvisorComment(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	id := parseUintParam(c.Param("id"))
	var req struct {
		Status string `json:"status"` // resolved|open
	}
	_ = c.ShouldBindJSON(&req)
	if req.Status != "open" {
		req.Status = "resolved"
	}
	var comment advisorCommentRow
	if err := h.db.Where("id = ?", id).First(&comment).Error; err != nil {
		errJSON(c, http.StatusNotFound, "批注不存在")
		return
	}
	// Verify manuscript belongs to uid
	var cnt int64
	_ = h.db.Table("paper_manuscript").Where("id = ? AND user_id = ?", comment.ManuscriptID, uid).Count(&cnt)
	if cnt == 0 {
		errJSON(c, http.StatusForbidden, "无权操作")
		return
	}
	_ = h.db.Model(&comment).Update("status", req.Status)
	okJSON(c, gin.H{"id": id, "status": req.Status})
}

// Public token-gated advisor review view (no login needed!)
func (h *PaperProHandler) GetPublicAdvisorReview(c *gin.Context) {
	token := strings.TrimSpace(c.Param("token"))
	var rev advisorReviewRow
	if err := h.db.Where("share_token = ? AND status = 'active'", token).First(&rev).Error; err != nil {
		errJSON(c, http.StatusNotFound, "审阅链接无效或已关闭")
		return
	}
	var msTitle string
	_ = h.db.Table("paper_manuscript").Select("title").Where("id = ?", rev.ManuscriptID).Scan(&msTitle)
	var sections []writingSectionRow
	_ = h.db.Where("manuscript_id = ?", rev.ManuscriptID).Order("sort_order ASC, id ASC").Find(&sections).Error
	var comments []advisorCommentRow
	_ = h.db.Where("manuscript_id = ?", rev.ManuscriptID).Order("id DESC").Find(&comments).Error

	okJSON(c, gin.H{
		"review":           rev,
		"manuscript_title": msTitle,
		"sections":         sections,
		"comments":         comments,
	})
}

func (h *PaperProHandler) PostPublicAdvisorComment(c *gin.Context) {
	token := strings.TrimSpace(c.Param("token"))
	var rev advisorReviewRow
	if err := h.db.Where("share_token = ? AND status = 'active'", token).First(&rev).Error; err != nil {
		errJSON(c, http.StatusNotFound, "审阅链接无效或已关闭")
		return
	}
	var req struct {
		SectionID   uint64 `json:"section_id"`
		AuthorName  string `json:"author_name"`
		QuoteText   string `json:"quote_text"`
		CommentBody string `json:"comment_body"`
		Severity    string `json:"severity"` // must_fix|suggestion|praise
	}
	if err := c.ShouldBindJSON(&req); err != nil || strings.TrimSpace(req.CommentBody) == "" {
		errJSON(c, http.StatusBadRequest, "请填写批注意见内容")
		return
	}
	if strings.TrimSpace(req.AuthorName) == "" {
		req.AuthorName = rev.AdvisorName
	}
	if req.Severity != "must_fix" && req.Severity != "praise" {
		req.Severity = "suggestion"
	}
	row := advisorCommentRow{
		ReviewID:     rev.ID,
		ManuscriptID: rev.ManuscriptID,
		SectionID:    req.SectionID,
		AuthorName:   strings.TrimSpace(req.AuthorName),
		QuoteText:    strings.TrimSpace(req.QuoteText),
		CommentBody:  strings.TrimSpace(req.CommentBody),
		Severity:     req.Severity,
		Status:       "open",
	}
	if err := h.db.Create(&row).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}
	okJSON(c, row)
}
