package handler

import (
	"encoding/json"
	"fmt"
	"net/http"
	"regexp"
	"strings"
	"unicode/utf8"

	"github.com/gin-gonic/gin"

	"github.com/qingpeng2016/ai-agent-paper/common/academic"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
)

// ==================== 研究范式卡片：用配置决定链路形状 ====================
//
// 范式卡片（paper_research_paradigms）决定：隐藏哪些模块、章节骨架如何调整、
// 英文稿默认引用格式、审计规则与写作 Prompt 提示。论文模式（四种）负责「写什么类型的稿」，
// 范式负责「按什么学科习惯写」，两者叠加生效。

type chapterDef struct {
	Key   string
	Title string
	Order int
}

type paradigmRow struct {
	ID              uint64 `gorm:"column:id"`
	Code            string `gorm:"column:code"`
	Name            string `gorm:"column:name"`
	Maturity        string `gorm:"column:maturity"`
	Description     string `gorm:"column:description"`
	DisciplinesHint string `gorm:"column:disciplines_hint"`
	CitationDefault string `gorm:"column:citation_default"`
	HiddenModules   string `gorm:"column:hidden_modules"`
	ChapterPlan     string `gorm:"column:chapter_plan"`
	StatTools       string `gorm:"column:stat_tools"`
	AuditRules      string `gorm:"column:audit_rules"`
	PromptHint      string `gorm:"column:prompt_hint"`
	SkillCodes      string `gorm:"column:skill_codes"`
	SortOrder       int    `gorm:"column:sort_order"`
	IsEnabled       bool   `gorm:"column:is_enabled"`
}

func (paradigmRow) TableName() string { return "paper_research_paradigms" }

type paradigmChapterPlan struct {
	Drop      []string                     `json:"drop"`
	Overrides map[string]map[string]string `json:"overrides"`
	Extra     []paradigmExtraChapter       `json:"extra"`
}

type paradigmExtraChapter struct {
	Key   string `json:"key"`
	After string `json:"after"`
	Zh    string `json:"zh"`
	En    string `json:"en"`
}

type paradigmAuditRule struct {
	Label      string   `json:"label"`
	AnyOf      []string `json:"any_of"`
	Severity   string   `json:"severity"`
	Gate       string   `json:"gate"`
	Suggestion string   `json:"suggestion"`
}

func parseJSONList[T any](raw string) []T {
	var out []T
	if strings.TrimSpace(raw) != "" {
		_ = json.Unmarshal([]byte(raw), &out)
	}
	return out
}

func (p paradigmRow) plan() paradigmChapterPlan {
	var pl paradigmChapterPlan
	if strings.TrimSpace(p.ChapterPlan) != "" {
		_ = json.Unmarshal([]byte(p.ChapterPlan), &pl)
	}
	return pl
}

func (p paradigmRow) card() gin.H {
	pl := p.plan()
	extra := make([]gin.H, 0, len(pl.Extra))
	for _, e := range pl.Extra {
		extra = append(extra, gin.H{"key": e.Key, "after": e.After, "zh": e.Zh, "en": e.En})
	}
	hidden := parseJSONList[string](p.HiddenModules)
	if hidden == nil {
		hidden = []string{}
	}
	stat := parseJSONList[map[string]any](p.StatTools)
	if stat == nil {
		stat = []map[string]any{}
	}
	skills := parseJSONList[string](p.SkillCodes)
	if skills == nil {
		skills = []string{}
	}
	return gin.H{
		"code":             p.Code,
		"name":             p.Name,
		"maturity":         p.Maturity,
		"description":      p.Description,
		"disciplines_hint": p.DisciplinesHint,
		"citation_default": p.CitationDefault,
		"hidden_modules":   hidden,
		"stat_tools":       stat,
		"skill_codes":      skills,
		"dropped_chapters": pl.Drop,
		"extra_chapters":   extra,
		"audit_rule_count": len(parseJSONList[paradigmAuditRule](p.AuditRules)),
	}
}

// applyParadigmChapters 在基础章节上叠加范式调整：删除、改名、插入。lang 为 "zh" 或 "en"。
func applyParadigmChapters(base []chapterDef, p paradigmRow, lang string) []chapterDef {
	pl := p.plan()
	pick := func(m map[string]string) string {
		if lang == "zh" {
			return m["zh"]
		}
		return m["en"]
	}
	drop := map[string]bool{}
	for _, k := range pl.Drop {
		drop[k] = true
	}
	out := make([]chapterDef, 0, len(base)+len(pl.Extra))
	for _, ch := range base {
		if drop[ch.Key] {
			continue
		}
		if ov, ok := pl.Overrides[ch.Key]; ok {
			if t := strings.TrimSpace(pick(ov)); t != "" {
				ch.Title = t
			}
		}
		out = append(out, ch)
	}
	for _, ex := range pl.Extra {
		title := ex.En
		if lang == "zh" {
			title = ex.Zh
		}
		exists := false
		for _, ch := range out {
			if ch.Key == ex.Key {
				exists = true
				break
			}
		}
		if exists {
			continue
		}
		def := chapterDef{Key: ex.Key, Title: title}
		inserted := false
		for i, ch := range out {
			if ch.Key == ex.After {
				out = append(out[:i+1], append([]chapterDef{def}, out[i+1:]...)...)
				inserted = true
				break
			}
		}
		if !inserted {
			// 找不到锚点则放在最后一章（通常是结论）之前
			if n := len(out); n > 0 {
				out = append(out[:n-1], append([]chapterDef{def}, out[n-1:]...)...)
			} else {
				out = append(out, def)
			}
		}
	}
	for i := range out {
		out[i].Order = i + 1
	}
	return renumberChapterTitles(out)
}

var (
	reNumDot   = regexp.MustCompile(`^\d+\.\s*`)
	reNumSpace = regexp.MustCompile(`^\d+\s+`)
	reCnChap   = regexp.MustCompile(`^第[一二三四五六七八九十]+章\s*`)
	cnNumerals = []string{"", "一", "二", "三", "四", "五", "六", "七", "八", "九", "十", "十一", "十二", "十三", "十四", "十五"}
)

// renumberChapterTitles 在章节增删后统一章节编号，沿用基础骨架的编号风格（"1. " / "1 " / "第一章"）。
// abstract 不参与编号；基础骨架没有编号则不处理。
func renumberChapterTitles(chs []chapterDef) []chapterDef {
	style := ""
	for _, ch := range chs {
		if ch.Key == "abstract" {
			continue
		}
		switch {
		case reCnChap.MatchString(ch.Title):
			style = "cn"
		case reNumDot.MatchString(ch.Title):
			style = "dot"
		case reNumSpace.MatchString(ch.Title):
			style = "space"
		}
		if style != "" {
			break
		}
	}
	if style == "" {
		return chs
	}
	n := 0
	for i := range chs {
		if chs[i].Key == "abstract" {
			continue
		}
		n++
		t := chs[i].Title
		t = reCnChap.ReplaceAllString(t, "")
		t = reNumDot.ReplaceAllString(t, "")
		t = reNumSpace.ReplaceAllString(t, "")
		switch style {
		case "cn":
			cn := ""
			if n < len(cnNumerals) {
				cn = cnNumerals[n]
			} else {
				cn = fmt.Sprint(n)
			}
			chs[i].Title = fmt.Sprintf("第%s章 %s", cn, t)
		case "dot":
			chs[i].Title = fmt.Sprintf("%d. %s", n, t)
		default:
			chs[i].Title = fmt.Sprintf("%d %s", n, t)
		}
	}
	return chs
}

func (h *PaperGraduateHandler) loadParadigmByCode(code string) *paradigmRow {
	code = strings.TrimSpace(code)
	if code == "" {
		return nil
	}
	var p paradigmRow
	if err := h.db.Where("code = ? AND is_enabled = 1", code).First(&p).Error; err != nil {
		return nil
	}
	return &p
}

type manuscriptContext struct {
	Kind     string
	Language string
	Paradigm string
	Citation string
}

func (h *PaperGraduateHandler) loadManuscriptContext(uid uint, msID uint64) manuscriptContext {
	var row struct {
		Kind     string `gorm:"column:manuscript_kind"`
		Language string `gorm:"column:language"`
		Paradigm string `gorm:"column:paradigm"`
		Citation string `gorm:"column:citation_style"`
	}
	_ = h.db.Table("paper_manuscript").Select("manuscript_kind, language, paradigm, citation_style").
		Where("id = ? AND user_id = ?", msID, uid).Scan(&row).Error
	return manuscriptContext{Kind: row.Kind, Language: row.Language, Paradigm: row.Paradigm, Citation: row.Citation}
}

// effectiveChapters 返回论文当前生效的章节骨架：基础（论文模式或默认）+ 范式调整。
func (h *PaperGraduateHandler) effectiveChapters(uid uint, msID uint64) []chapterDef {
	ctx := h.loadManuscriptContext(uid, msID)
	var base []chapterDef
	lang := "en"
	if strings.EqualFold(ctx.Language, "zh") {
		lang = "zh"
	}
	spec, hasMode := findGraduateMode(strings.TrimSpace(ctx.Kind))
	if hasMode {
		lang = spec.Language
		for _, ch := range spec.Chapters {
			base = append(base, chapterDef{Key: ch.Key, Title: ch.Title, Order: ch.Order})
		}
	} else {
		for _, d := range defaultWritingSections {
			base = append(base, chapterDef{Key: d.Key, Title: d.Title, Order: d.Order})
		}
	}
	// 开题/中期报告的章节语义与论文主体不同，范式只调整引用与审计，不改章节
	if hasMode && spec.Code == "thesis_proposal" {
		return base
	}
	if p := h.loadParadigmByCode(ctx.Paradigm); p != nil {
		return applyParadigmChapters(base, *p, lang)
	}
	return base
}

// applyChapterSkeleton 把有效骨架落到 paper_writing_sections：改名、补建，并移除骨架之外且无正文的空章节。
func (h *PaperGraduateHandler) applyChapterSkeleton(uid uint, msID uint64) {
	chapters := h.effectiveChapters(uid, msID)
	rows, _ := h.ensureSections(uid, msID)
	byKey := make(map[string]writingSectionRow, len(rows))
	for _, r := range rows {
		byKey[r.SectionKey] = r
	}
	inSpec := make(map[string]bool, len(chapters))
	for _, ch := range chapters {
		inSpec[ch.Key] = true
	}
	for _, r := range rows {
		if !inSpec[r.SectionKey] && strings.TrimSpace(r.BodyMD) == "" {
			_ = h.db.Table("paper_writing_sections").Where("id = ?", r.ID).Delete(nil).Error
		}
	}
	for _, ch := range chapters {
		if existing, ok := byKey[ch.Key]; ok {
			_ = h.db.Table("paper_writing_sections").Where("id = ?", existing.ID).Updates(map[string]any{
				"section_title": ch.Title,
				"sort_order":    ch.Order,
			}).Error
		} else {
			_ = h.db.Table("paper_writing_sections").Create(map[string]any{
				"user_id":       uid,
				"manuscript_id": msID,
				"section_key":   ch.Key,
				"section_title": ch.Title,
				"sort_order":    ch.Order,
				"status":        "todo",
			}).Error
		}
	}
}

// ListParadigms 返回全部启用的范式卡片。
func (h *PaperGraduateHandler) ListParadigms(c *gin.Context) {
	var rows []paradigmRow
	h.db.Where("is_enabled = 1").Order("sort_order ASC, id ASC").Find(&rows)
	items := make([]gin.H, 0, len(rows))
	for _, r := range rows {
		items = append(items, r.card())
	}
	okJSON(c, gin.H{"items": items})
}

// GetManuscriptParadigm 返回论文当前范式及可选范式列表。
func (h *PaperGraduateHandler) GetManuscriptParadigm(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Param("id"))
	ctx := h.loadManuscriptContext(uid, msID)
	var rows []paradigmRow
	h.db.Where("is_enabled = 1").Order("sort_order ASC, id ASC").Find(&rows)
	items := make([]gin.H, 0, len(rows))
	var current gin.H
	for _, r := range rows {
		card := r.card()
		items = append(items, card)
		if r.Code == ctx.Paradigm {
			current = card
		}
	}
	okJSON(c, gin.H{
		"manuscript_id": msID,
		"paradigm":      ctx.Paradigm,
		"card":          current,
		"paradigms":     items,
	})
}

// UpdateManuscriptParadigm 设置论文范式；paradigm 为空表示清除范式。
func (h *PaperGraduateHandler) UpdateManuscriptParadigm(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Param("id"))
	var req struct {
		Paradigm      string `json:"paradigm"`
		ApplySkeleton bool   `json:"apply_skeleton"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	code := strings.TrimSpace(req.Paradigm)
	var p *paradigmRow
	if code != "" {
		p = h.loadParadigmByCode(code)
		if p == nil {
			errJSON(c, http.StatusBadRequest, "不支持的研究范式")
			return
		}
	}
	ctx := h.loadManuscriptContext(uid, msID)
	updates := map[string]any{}
	if p == nil {
		updates["paradigm"] = nil
	} else {
		updates["paradigm"] = p.Code
		// 范式的默认引用格式只对英文稿生效；中文稿仍按 GB/T 7714
		if p.CitationDefault != "" && strings.EqualFold(ctx.Language, "en") {
			updates["citation_style"] = p.CitationDefault
		}
	}
	res := h.db.Table("paper_manuscript").Where("id = ? AND user_id = ?", msID, uid).Updates(updates)
	if res.Error != nil || res.RowsAffected == 0 {
		errJSON(c, http.StatusNotFound, "论文项目不存在")
		return
	}
	if req.ApplySkeleton {
		h.applyChapterSkeleton(uid, msID)
	}
	var card gin.H
	if p != nil {
		card = p.card()
	}
	okJSON(c, gin.H{
		"manuscript_id":  msID,
		"paradigm":       code,
		"card":           card,
		"citation_style": h.manuscriptCitationStyle(uid, msID),
		"skeleton_saved": req.ApplySkeleton,
	})
}

// paradigmAuditIssues 依据范式卡片的审计规则扫描全文。仅在全文足够长时检查，避免草稿期噪音。
func (h *PaperGraduateHandler) paradigmAuditIssues(uid uint, msID uint64, sections []writingSectionRow) []auditIssue {
	ctx := h.loadManuscriptContext(uid, msID)
	p := h.loadParadigmByCode(ctx.Paradigm)
	if p == nil {
		return nil
	}
	var all strings.Builder
	for _, s := range sections {
		all.WriteString(s.BodyMD)
		all.WriteString("\n")
	}
	text := strings.ToLower(all.String())
	if utf8.RuneCountInString(strings.TrimSpace(text)) < 600 {
		return nil
	}
	var issues []auditIssue
	for _, rule := range parseJSONList[paradigmAuditRule](p.AuditRules) {
		hit := false
		for _, kw := range rule.AnyOf {
			if kw != "" && strings.Contains(text, strings.ToLower(kw)) {
				hit = true
				break
			}
		}
		if hit {
			continue
		}
		gate := rule.Gate
		if gate == "" {
			gate = "format"
		}
		sev := rule.Severity
		if sev == "" {
			sev = "warn"
		}
		issues = append(issues, auditIssue{
			Gate:       gate,
			Severity:   sev,
			SectionKey: "all",
			Message:    fmt.Sprintf("「%s」范式检查：全文未发现「%s」相关内容", p.Name, rule.Label),
			Suggestion: rule.Suggestion,
		})
	}
	return issues
}

// writingContextHint 把论文模式、范式与引用格式规则拼成写作上下文，注入到章节 AI 调用的 Prompt 前。
func (h *PaperGraduateHandler) writingContextHint(uid uint, msID uint64) string {
	if msID == 0 {
		return ""
	}
	ctx := h.loadManuscriptContext(uid, msID)
	var parts []string
	if spec, ok := findGraduateMode(strings.TrimSpace(ctx.Kind)); ok {
		parts = append(parts, fmt.Sprintf("论文模式：%s（目标约 %d 字）", spec.Name, spec.TargetWords))
	}
	var hint string
	if p := h.loadParadigmByCode(ctx.Paradigm); p != nil {
		parts = append(parts, "研究范式："+p.Name)
		hint = strings.TrimSpace(p.PromptHint)
	}
	style := academic.NormalizeCitationStyle(ctx.Citation, ctx.Language)
	for _, s := range academic.AllCitationStyles() {
		if s.Code == style {
			parts = append(parts, "引用格式："+s.Name+"（正文只写 [@bibtex_key] 占位，导出时系统自动渲染为文内引用，请勿手写作者年份或编号）")
		}
	}
	if len(parts) == 0 && hint == "" {
		return ""
	}
	out := "【写作上下文】" + strings.Join(parts, "；") + "\n"
	if hint != "" {
		out += hint + "\n"
	}
	return out + "\n"
}
