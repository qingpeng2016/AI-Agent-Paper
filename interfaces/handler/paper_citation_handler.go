package handler

import (
	"net/http"
	"strings"

	"github.com/gin-gonic/gin"

	"github.com/qingpeng2016/ai-agent-paper/common/academic"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
)

// manuscriptCitationStyle 返回论文生效的引用格式：优先取 paper_manuscript.citation_style，
// 其次按论文语言回退（中文 GB/T 7714，英文 IEEE）。
func (h *PaperGraduateHandler) manuscriptCitationStyle(uid uint, msID uint64) string {
	var row struct {
		Style    string `gorm:"column:citation_style"`
		Language string `gorm:"column:language"`
	}
	_ = h.db.Table("paper_manuscript").Select("citation_style, language").
		Where("id = ? AND user_id = ?", msID, uid).Scan(&row).Error
	return academic.NormalizeCitationStyle(row.Style, row.Language)
}

// ListCitationStyles 返回系统支持的全部引用格式。
func (h *PaperGraduateHandler) ListCitationStyles(c *gin.Context) {
	okJSON(c, gin.H{"items": academic.AllCitationStyles()})
}

// UpdateManuscriptCitationStyle 手动覆盖论文引用格式（不改变论文模式与章节骨架）。
func (h *PaperGraduateHandler) UpdateManuscriptCitationStyle(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Param("id"))
	var req struct {
		Style string `json:"style"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	style := strings.ToLower(strings.TrimSpace(req.Style))
	valid := false
	for _, s := range academic.AllCitationStyles() {
		if s.Code == style {
			valid = true
			break
		}
	}
	if !valid {
		errJSON(c, http.StatusBadRequest, "不支持的引用格式")
		return
	}
	res := h.db.Table("paper_manuscript").Where("id = ? AND user_id = ?", msID, uid).Update("citation_style", style)
	if res.Error != nil || res.RowsAffected == 0 {
		errJSON(c, http.StatusNotFound, "论文项目不存在")
		return
	}
	okJSON(c, gin.H{"manuscript_id": msID, "citation_style": style})
}

// PreviewCitations 预览当前论文在所选格式下的文内引用与参考文献表（不扣费）。
func (h *PaperGraduateHandler) PreviewCitations(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	if msID == 0 {
		errJSON(c, http.StatusBadRequest, "缺少 manuscript_id")
		return
	}
	style := h.manuscriptCitationStyle(uid, msID)
	if q := strings.TrimSpace(c.Query("style")); q != "" {
		style = academic.NormalizeCitationStyle(q, "")
	}
	var matRows []readingMatrixRow
	_ = h.db.Where("user_id = ? AND (manuscript_id = ? OR manuscript_id = 0)", uid, msID).Order("id ASC").Find(&matRows).Error
	refs := make([]academic.RefEntry, 0, len(matRows))
	for _, m := range matRows {
		refs = append(refs, academic.RefEntry{Key: m.BibtexKey, AuthorsYear: m.AuthorsYear, Title: m.PaperTitle, VenueTags: m.Tags})
	}
	secs, _ := h.ensureSections(uid, msID)
	bodies := make([]string, 0, len(secs))
	for _, s := range secs {
		bodies = append(bodies, s.BodyMD)
	}
	r := academic.RenderCitations(style, bodies, refs)
	var sample string
	if len(r.CitedKeys) > 0 {
		sample = academic.RenderCitations(style, []string{"[@" + r.CitedKeys[0] + "]"}, refs).Bodies[0]
	}
	okJSON(c, gin.H{
		"style":           style,
		"author_year":     r.AuthorYear,
		"references":      r.References,
		"cited_keys":      r.CitedKeys,
		"unresolved_keys": r.Unresolved,
		"in_text_sample":  sample,
		"styles":          academic.AllCitationStyles(),
	})
}
