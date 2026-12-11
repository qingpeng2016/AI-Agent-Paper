package handler

import (
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
	"time"

	"github.com/gin-gonic/gin"
	"github.com/qingpeng2016/ai-agent-paper/common/academic"
	"github.com/qingpeng2016/ai-agent-paper/common/agentruntime"
	"github.com/qingpeng2016/ai-agent-paper/common/billing"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
	"github.com/qingpeng2016/ai-agent-paper/common/ooxml"
)

// ==================== 1. 4 Graduate Project Modes (中文硕博大论文 / 开题中期 / 英文SCI / 中文核心) ====================

type graduateModeSpec struct {
	Code          string `json:"code"`
	Name          string `json:"name"`
	Language      string `json:"language"`
	CitationStyle string `json:"citation_style"`
	TargetWords   uint   `json:"target_words"`
	Description   string `json:"description"`
	Chapters      []struct {
		Key   string `json:"key"`
		Title string `json:"title"`
		Order int    `json:"order"`
	} `json:"chapters"`
}

func allGraduateModes() []graduateModeSpec {
	return []graduateModeSpec{
		{
			Code:          "zh_thesis",
			Name:          "中文硕博毕业大论文",
			Language:      "zh",
			CitationStyle: "gbt7714",
			TargetWords:   35000,
			Description:   "标准国内硕博学位论文骨架（GB/T 7714 参考文献、中英文摘要、绪论/相关工作/核心方法/实验分析/总结展望/致谢）",
			Chapters: []struct {
				Key   string `json:"key"`
				Title string `json:"title"`
				Order int    `json:"order"`
			}{
				{Key: "abstract", Title: "中英文摘要与关键词", Order: 1},
				{Key: "intro", Title: "第一章 绪论（研究背景、意义与本文主要贡献）", Order: 2},
				{Key: "related", Title: "第二章 国内外研究现状与相关理论基础", Order: 3},
				{Key: "method", Title: "第三章 核心方法设计与关键技术实现", Order: 4},
				{Key: "experiments", Title: "第四章 实验设计、消融分析与结果讨论", Order: 5},
				{Key: "conclusion", Title: "第五章 总结、局限性与未来工作展望", Order: 6},
			},
		},
		{
			Code:          "thesis_proposal",
			Name:          "开题报告 / 中期考核报告",
			Language:      "zh",
			CitationStyle: "gbt7714",
			TargetWords:   10000,
			Description:   "国内硕博必过关卡（立题依据、国内外综述、拟解决关键问题、技术路线与进度安排、阶段性进展与风险预案）",
			Chapters: []struct {
				Key   string `json:"key"`
				Title string `json:"title"`
				Order int    `json:"order"`
			}{
				{Key: "abstract", Title: "一、选题背景与研究意义", Order: 1},
				{Key: "related", Title: "二、国内外研究现状与文献述评", Order: 2},
				{Key: "intro", Title: "三、主要研究内容与拟解决的关键科学问题", Order: 3},
				{Key: "method", Title: "四、研究方案、技术路线与可行性分析", Order: 4},
				{Key: "experiments", Title: "五、预期创新点、阶段进展与风险预案", Order: 5},
				{Key: "conclusion", Title: "六、研究工作进度安排与预期成果", Order: 6},
			},
		},
		{
			Code:          "en_journal",
			Name:          "英文 SCI / 顶会小论文",
			Language:      "en",
			CitationStyle: "ieee",
			TargetWords:   7500,
			Description:   "NeurIPS / ICML / ACL / IEEE / Nature 标准 IMRAD 英文期刊与顶会结构",
			Chapters: []struct {
				Key   string `json:"key"`
				Title string `json:"title"`
				Order int    `json:"order"`
			}{
				{Key: "abstract", Title: "Abstract", Order: 1},
				{Key: "intro", Title: "1. Introduction", Order: 2},
				{Key: "related", Title: "2. Related Work", Order: 3},
				{Key: "method", Title: "3. Methodology", Order: 4},
				{Key: "experiments", Title: "4. Experiments and Ablation Study", Order: 5},
				{Key: "conclusion", Title: "5. Limitations and Conclusion", Order: 6},
			},
		},
		{
			Code:          "zh_journal",
			Name:          "中文核心期刊小论文",
			Language:      "zh",
			CitationStyle: "gbt7714",
			TargetWords:   8500,
			Description:   "《计算机学报》《软件学报》《管理世界》等中文核心 / CSSCI / CSCD 期刊标准结构",
			Chapters: []struct {
				Key   string `json:"key"`
				Title string `json:"title"`
				Order int    `json:"order"`
			}{
				{Key: "abstract", Title: "中英文摘要与关键词", Order: 1},
				{Key: "intro", Title: "1 引言", Order: 2},
				{Key: "related", Title: "2 相关研究", Order: 3},
				{Key: "method", Title: "3 模型构建与核心方法", Order: 4},
				{Key: "experiments", Title: "4 实验结果与对比分析", Order: 5},
				{Key: "conclusion", Title: "5 结语", Order: 6},
			},
		},
	}
}

func findGraduateMode(code string) (graduateModeSpec, bool) {
	for _, m := range allGraduateModes() {
		if m.Code == code {
			return m, true
		}
	}
	return graduateModeSpec{}, false
}

func (h *PaperGraduateHandler) GetManuscriptMode(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Param("id"))
	var ms struct {
		ID             uint64 `gorm:"column:id"`
		Title          string `gorm:"column:title"`
		ManuscriptKind string `gorm:"column:manuscript_kind"`
		Language       string `gorm:"column:language"`
		CitationStyle  string `gorm:"column:citation_style"`
		TargetWords    uint   `gorm:"column:target_words"`
	}
	if err := h.db.Table("paper_manuscript").Where("id = ? AND user_id = ?", msID, uid).First(&ms).Error; err != nil {
		errJSON(c, http.StatusNotFound, "论文项目不存在")
		return
	}
	mode := strings.TrimSpace(ms.ManuscriptKind)
	if _, ok := findGraduateMode(mode); !ok {
		if strings.EqualFold(ms.Language, "en") {
			mode = "en_journal"
		} else {
			mode = "zh_thesis"
		}
	}
	okJSON(c, gin.H{
		"manuscript_id":   ms.ID,
		"title":           ms.Title,
		"mode":            mode,
		"language":        ms.Language,
		"citation_style":  academic.NormalizeCitationStyle(ms.CitationStyle, ms.Language),
		"citation_styles": academic.AllCitationStyles(),
		"target_words":    ms.TargetWords,
		"modes":           allGraduateModes(),
	})
}

func (h *PaperGraduateHandler) UpdateManuscriptMode(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Param("id"))
	var req struct {
		Mode          string `json:"mode"`
		ApplySkeleton bool   `json:"apply_skeleton"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	spec, found := findGraduateMode(strings.TrimSpace(req.Mode))
	if !found {
		errJSON(c, http.StatusBadRequest, "不支持的论文模式")
		return
	}
	if err := h.db.Table("paper_manuscript").Where("id = ? AND user_id = ?", msID, uid).Updates(map[string]any{
		"manuscript_kind": spec.Code,
		"language":        spec.Language,
		"citation_style":  spec.CitationStyle,
		"target_words":    spec.TargetWords,
	}).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, err.Error())
		return
	}

	if req.ApplySkeleton {
		h.applyChapterSkeleton(uid, msID)
	}

	okJSON(c, gin.H{
		"manuscript_id":  msID,
		"mode":           spec.Code,
		"mode_name":      spec.Name,
		"language":       spec.Language,
		"citation_style": spec.CitationStyle,
		"target_words":   spec.TargetWords,
		"skeleton_saved": req.ApplySkeleton,
	})
}

// ==================== 2. 小论文合集 → 拼装改写硕博毕业大论文 ====================

func (h *PaperGraduateHandler) AssembleThesisFromSmallPapers(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Param("id"))
	var req struct {
		ThesisTitle   string   `json:"thesis_title"`
		SourceIDs     []uint64 `json:"source_manuscript_ids"`
		ExtraAbstract string   `json:"extra_papers_text"`
		WriteToIntro  bool     `json:"write_to_intro"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if _, err := billing.Charge(h.db, uid, "writing_polish", msID, "小论文拼装大论文"); err != nil {
		errJSON(c, http.StatusPaymentRequired, err.Error())
		return
	}

	var msTitle string
	_ = h.db.Table("paper_manuscript").Select("title").Where("id = ? AND user_id = ?", msID, uid).Scan(&msTitle).Error
	if strings.TrimSpace(req.ThesisTitle) != "" {
		msTitle = strings.TrimSpace(req.ThesisTitle)
	}

	var corpus strings.Builder
	for idx, sid := range req.SourceIDs {
		var t string
		_ = h.db.Table("paper_manuscript").Select("title").Where("id = ? AND user_id = ?", sid, uid).Scan(&t).Error
		var secs []writingSectionRow
		_ = h.db.Where("manuscript_id = ? AND user_id = ?", sid, uid).Order("sort_order ASC").Find(&secs).Error
		corpus.WriteString(fmt.Sprintf("\n### 小论文 %d：%s\n", idx+1, t))
		for _, s := range secs {
			if strings.TrimSpace(s.BodyMD) != "" {
				corpus.WriteString(fmt.Sprintf("- %s：%s\n", s.SectionTitle, truncateRunesStr(s.BodyMD, 450)))
			}
		}
	}
	if strings.TrimSpace(req.ExtraAbstract) != "" {
		corpus.WriteString("\n### 用户粘贴补充小论文内容：\n" + truncateRunesStr(req.ExtraAbstract, 3000) + "\n")
	}
	if corpus.Len() == 0 {
		errJSON(c, http.StatusBadRequest, "请至少选择 1 篇已有小论文或粘贴小论文摘要/正文")
		return
	}

	prompt := fmt.Sprintf("毕业大论文题目：《%s》\n请将以下多篇小论文整合规划为结构连贯、逻辑递进的中文硕博毕业大论文：\n1. 提炼贯穿全文的主科学问题主线；\n2. 给出统一全局符号与术语对照表；\n3. 规划第 1~6 章衔接大纲，标出每篇小论文对应章节及降低自我查重的转述策略；\n4. 直接起草可直接放进《第一章 绪论 · 研究内容与章节安排》的 600 字连贯学术段落。\n\n小论文材料：\n%s", msTitle, corpus.String())

	runRes, runErr := agentruntime.RunSkill(c.Request.Context(), h.db, agentruntime.RunRequest{
		AgentCode:    "research_agent",
		SkillCode:    "thesis.assemble",
		ManuscriptID: msID,
		UserID:       uint64(uid),
		Input:        prompt,
	})

	content := ""
	modelName := "local-thesis-assembler"
	if runErr == nil && strings.TrimSpace(runRes.Output) != "" && runRes.UsedLiveLLM {
		content = runRes.Output
		modelName = runRes.ModelName
	} else {
		content = fmt.Sprintf(`# 硕博毕业大论文整合方案：《%s》

## 一、贯穿全文的主科学问题主线
针对现有方法在跨场景泛化、证据可追溯性与复杂约束优化方面的共性瓶颈，本文将已完成的 %d 项阶段性研究有机组织为「问题建模 → 核心机制突破 → 系统验证与泛化」三层递进结构，消除多篇小论文简单堆砌带来的割裂感。

## 二、全局符号与核心术语统一对照表
| 概念 | 原小论文常见写法 | 大论文统一符号/中文译名 | 备注 |
| --- | --- | --- | --- |
| 研究对象集合 | $D, \mathcal{D}, S$ | $\mathcal{D}$ （数据集/语料库） | 全文第 3~5 章强制统一 |
| 目标损失函数 | $L, \mathcal{L}_{all}$ | $\mathcal{L}_{\text{total}}$ | 下标统一正体缩写 |
| 评价主指标 | Acc / F1 / ROUGE | 统一按各章核心任务并列报告均值±标准差 | 避免不同章节统计口径冲突 |

## 三、章节重组与降自我查重策略
- **第一章 绪论**：不要照搬单篇小论文 Introduction，改为从宏观领域痛点切入，引出 3 个递进子问题，并在 1.4 节总览全文组织架构。
- **第二章 国内外研究现状**：将各篇小论文的 Related Work 合并去重，按「技术路线维度」重新主题综合（严禁按篇罗列）。
- **第三至五章 核心研究章节**：英文小论文按中文硕博语体意译重构（去掉直译长定语）；中文小论文对方法背景段做句式重构与补充更细致的消融对比表，将正文自我重复率控制在 5%% 以内。
- **第六章 总结与展望**：跨章节横向提炼共性规律与局限性，而非逐章复述摘要。

## 四、第一章「本文主要研究内容与结构安排」衔接草稿（可直接采纳）
围绕上述关键科学问题，本文按照由浅入深、层层递进的研究脉络展开系统性工作。首先，在理论与表征层面梳理现有方法的结构性局限并建立统一的问题形式化框架；其次，针对核心瓶颈提出改进机制并在多组公开与实测基准上完成严格消融验证；最后，进一步考察方法在复杂边界条件下的鲁棒性与工程可用性。全文各章内容相互支撑、有机衔接，共同构成完整的技术与实证闭环。
`, msTitle, maxInt(len(req.SourceIDs), 1))
	}

	_ = h.db.Table("paper_presubmit_reports").Create(map[string]any{
		"user_id":       uid,
		"manuscript_id": msID,
		"report_type":   "thesis_merge",
		"title":         "小论文拼装毕业大论文方案 · " + msTitle,
		"verdict":       "ready",
		"score":         92.0,
		"content_md":    content,
		"model_name":    modelName,
	}).Error

	if req.WriteToIntro {
		rows, _ := h.ensureSections(uid, msID)
		for _, s := range rows {
			if s.SectionKey == "intro" {
				_ = h.db.Table("paper_writing_sections").Where("id = ?", s.ID).Updates(map[string]any{
					"last_diff_before":      s.BodyMD,
					"last_diff_after":       content,
					"last_diff_instruction": "小论文合集拼装毕业大论文（可审阅后采纳至绪论/全文框架）",
				}).Error
				break
			}
		}
	}

	okJSON(c, gin.H{
		"content_md": content,
		"model_name": modelName,
		"written":    req.WriteToIntro,
	})
}

// ==================== 3. 投前预审与投稿包（五人模拟审稿 / 双盲隐私扫描 / Cover Letter） ====================

func (h *PaperGraduateHandler) ListPreSubmitReports(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	msID := parseUintParam(c.Query("manuscript_id"))
	var items []map[string]any
	q := h.db.Table("paper_presubmit_reports").Where("user_id = ?", uid)
	if msID > 0 {
		q = q.Where("manuscript_id = ?", msID)
	}
	q.Order("id DESC").Limit(30).Find(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *PaperGraduateHandler) RunFiveReviewerPanel(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ManuscriptID uint64 `json:"manuscript_id"`
		TargetVenue  string `json:"target_venue"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || req.ManuscriptID == 0 {
		errJSON(c, http.StatusBadRequest, "请选择论文项目")
		return
	}
	if _, err := billing.Charge(h.db, uid, "verifier_audit", req.ManuscriptID, "五人模拟审稿小组"); err != nil {
		errJSON(c, http.StatusPaymentRequired, err.Error())
		return
	}

	var msTitle string
	_ = h.db.Table("paper_manuscript").Select("title").Where("id = ? AND user_id = ?", req.ManuscriptID, uid).Scan(&msTitle).Error
	secs, _ := h.ensureSections(uid, req.ManuscriptID)
	var matrixCount int64
	h.db.Table("paper_reading_matrix").Where("user_id = ? AND manuscript_id = ?", uid, req.ManuscriptID).Count(&matrixCount)
	var chartCount int64
	h.db.Table("paper_data_charts").Where("user_id = ? AND manuscript_id = ?", uid, req.ManuscriptID).Count(&chartCount)

	var bodyBuf strings.Builder
	totalWords := uint(0)
	nonEmptySecs := 0
	for _, s := range secs {
		totalWords += s.WordCount
		if strings.TrimSpace(s.BodyMD) != "" {
			nonEmptySecs++
			bodyBuf.WriteString(fmt.Sprintf("## %s\n%s\n\n", s.SectionTitle, truncateRunesStr(s.BodyMD, 900)))
		}
	}

	venue := strings.TrimSpace(req.TargetVenue)
	if venue == "" {
		venue = "国内双一流高校硕博盲审 / CCF-B 及以上顶会期刊"
	}

	prompt := fmt.Sprintf("目标评审标准：%s\n论文题目：《%s》\n全文约 %d 字，已写章节 %d/%d，绑定已验证精读文献 %d 篇，实验图表 %d 张。\n请扮演 5 位独立审稿专家（R1 方法论严师 / R2 领域大牛 / R3 实验统计考官 / R4 写作格式编辑 / AC 盲审组长）分别给出评分（10分制）、核心优缺点、拒稿风险点与 7 天优先修改路线图。\n\n论文节选：\n%s",
		venue, msTitle, totalWords, nonEmptySecs, len(secs), matrixCount, chartCount, bodyBuf.String())

	runRes, runErr := agentruntime.RunSkill(c.Request.Context(), h.db, agentruntime.RunRequest{
		AgentCode:    "verifier_agent",
		SkillCode:    "review.panel_5",
		ManuscriptID: req.ManuscriptID,
		UserID:       uint64(uid),
		Input:        prompt,
	})

	score := 7.2
	verdict := "Minor Revision（建议小修后送审）"
	if totalWords < 1200 || nonEmptySecs < 3 {
		score = 5.4
		verdict = "Major Revision（核心章节与实验支撑不足）"
	} else if matrixCount < 3 {
		score = 6.3
		verdict = "Borderline（文献覆盖与对比基线偏薄）"
	}

	content := ""
	modelName := "verifier-panel-local"
	if runErr == nil && strings.TrimSpace(runRes.Output) != "" && runRes.UsedLiveLLM {
		content = runRes.Output
		modelName = runRes.ModelName
	} else {
		content = fmt.Sprintf(`# 五人模拟审稿小组投前评审报告

- **受审论文**：《%s》
- **对标标准**：%s
- **量化概况**：当前正文约 **%d 字**｜完成章节 **%d/%d**｜白名单文献 **%d 篇**｜实验图表 **%d 张**
- **模拟综合评分**：**%.1f / 10.0** ｜ **模拟裁决**：**%s**

---

### R1 · 方法论与理论严师（评分：%.1f / 10）
- **肯定之处**：问题定义较清晰，框架模块拆分具备可解释性。
- **尖锐质疑**：方法章节需补充关键假设的边界条件，并明确每个损失项/超参数的理论动机，防止被批「启发式拼凑」。

### R2 · 领域大牛（评分：%.1f / 10）
- **肯定之处**：选题紧贴当前学术前沿与实际研究痛点。
- **尖锐质疑**：当前已绑定精读文献 %d 篇；建议补充近 2 年顶会/顶刊 SOTA 基线对比，并在相关工作末段用对比表格直击本文差异化贡献。

### R3 · 实验与统计考官（评分：%.1f / 10）
- **肯定之处**：已具备实验数据展示意识（当前关联图表 %d 张）。
- **尖锐质疑**：请确保核心对比表全部汇报 **Mean ± SD** 与统计显著性检验（如 paired t-test, *p* < 0.05），并补齐关键组件的消融实验（Ablation Study）与失败案例分析。

### R4 · 学术写作与格式编辑（评分：%.1f / 10）
- **肯定之处**：章节结构符合学术规范，支持引用键追踪。
- **尖锐质疑**：投稿前建议对全文执行一遍「学术去 AI 味（Humanize）」并运行「双盲隐私脱敏扫描」，确保摘要数字与实验表 100%% 对齐。

### AC · 领域主席 / 盲审组长综合裁决（Top 3 优先修改路线图）
1. **P0（决定录用/过盲审）**：补齐核心实验显著性检验与关键消融结果，做到正文每个性能断言都有图/表/统计值锚定。
2. **P1（明显提分）**：扩充近 2 年核心文献对比，将相关工作改写为主题综合式而非逐篇罗列。
3. **P2（防 Desk Reject）**：送审前跑一次「双盲脱敏预检」与「三门禁核对」，确认无个人/单位/基金号泄露与悬空引用。
`, msTitle, venue, totalWords, nonEmptySecs, len(secs), matrixCount, chartCount, score, verdict,
			score-0.2, score-0.1, matrixCount, score-0.3, chartCount, score+0.4)
	}

	rec := map[string]any{
		"user_id":       uid,
		"manuscript_id": req.ManuscriptID,
		"report_type":   "panel_5_review",
		"title":         "五人模拟审稿报告 · " + venue,
		"verdict":       verdict,
		"score":         score,
		"content_md":    content,
		"model_name":    modelName,
	}
	_ = h.db.Table("paper_presubmit_reports").Create(rec).Error

	okJSON(c, gin.H{
		"score":      score,
		"verdict":    verdict,
		"content_md": content,
		"model_name": modelName,
	})
}

func (h *PaperGraduateHandler) RunDoubleBlindScan(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ManuscriptID uint64 `json:"manuscript_id"`
		AuthorName   string `json:"author_name"`
		Affiliation  string `json:"affiliation"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || req.ManuscriptID == 0 {
		errJSON(c, http.StatusBadRequest, "请选择论文项目")
		return
	}

	secs, _ := h.ensureSections(uid, req.ManuscriptID)
	inputs := make([]academic.DoubleBlindSection, 0, len(secs))
	for _, s := range secs {
		inputs = append(inputs, academic.DoubleBlindSection{
			Key:   s.SectionKey,
			Title: s.SectionTitle,
			Body:  s.BodyMD,
		})
	}
	leaks := academic.ScanDoubleBlindLeaks(inputs, req.AuthorName, req.Affiliation)

	highCount := 0
	for _, l := range leaks {
		if l.Severity == "high" {
			highCount++
		}
	}
	verdict := "PASS（未发现双盲泄露风险）"
	score := 100.0
	if highCount > 0 {
		verdict = fmt.Sprintf("BLOCKED（发现 %d 处高危匿名泄露，直接送审有 Desk-Reject 风险）", highCount)
		score = float64(maxInt(100-highCount*20-(len(leaks)-highCount)*8, 20))
	} else if len(leaks) > 0 {
		verdict = fmt.Sprintf("WARNING（发现 %d 处疑似机构/自引提醒，建议人工复核）", len(leaks))
		score = float64(maxInt(100-len(leaks)*8, 60))
	}

	var md strings.Builder
	md.WriteString(fmt.Sprintf("# 双盲隐私脱敏 & Desk-Reject 预检报告\n\n- **综合结论**：%s\n- **安全评分**：%.0f / 100\n- **检测命中数**：高危 %d 处 / 提醒 %d 处\n\n", verdict, score, highCount, len(leaks)-highCount))
	if len(leaks) == 0 {
		md.WriteString("✅ 恭喜！所有章节均未检测到作者姓名、邮箱、非匿名 GitHub 链接、基金编号、致谢正文或第一人称自引暴露。\n")
	} else {
		for idx, l := range leaks {
			badge := "🟡 提醒"
			if l.Severity == "high" {
				badge = "🔴 高危"
			}
			md.WriteString(fmt.Sprintf("%d. %s **【%s】**（章节：%s）\n   - 命中片段：`%s`\n   - 脱敏建议：%s\n", idx+1, badge, l.Category, l.Section, l.Snippet, l.Suggestion))
		}
	}

	findingsJSON, _ := json.Marshal(leaks)
	_ = h.db.Table("paper_presubmit_reports").Create(map[string]any{
		"user_id":       uid,
		"manuscript_id": req.ManuscriptID,
		"report_type":   "double_blind_scan",
		"title":         "双盲脱敏与 Desk-Reject 预检",
		"verdict":       verdict,
		"score":         score,
		"content_md":    md.String(),
		"findings_json": string(findingsJSON),
		"model_name":    "deterministic-double-blind-scanner",
	}).Error

	okJSON(c, gin.H{
		"verdict":    verdict,
		"score":      score,
		"high_count": highCount,
		"leaks":      leaks,
		"content_md": md.String(),
	})
}

func (h *PaperGraduateHandler) GenerateCoverLetter(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ManuscriptID uint64 `json:"manuscript_id"`
		JournalName  string `json:"journal_name"`
		Language     string `json:"language"` // en | zh
		AuthorName   string `json:"author_name"`
		Affiliation  string `json:"affiliation"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || req.ManuscriptID == 0 {
		errJSON(c, http.StatusBadRequest, "请选择论文项目")
		return
	}
	var msTitle string
	_ = h.db.Table("paper_manuscript").Select("title").Where("id = ? AND user_id = ?", req.ManuscriptID, uid).Scan(&msTitle).Error
	secs, _ := h.ensureSections(uid, req.ManuscriptID)
	absText := ""
	for _, s := range secs {
		if s.SectionKey == "abstract" && strings.TrimSpace(s.BodyMD) != "" {
			absText = truncateRunesStr(s.BodyMD, 1200)
			break
		}
	}
	journal := strings.TrimSpace(req.JournalName)
	if journal == "" {
		journal = "Target Journal / Conference"
	}
	author := strings.TrimSpace(req.AuthorName)
	if author == "" {
		author = "[Your Name]"
	}
	affil := strings.TrimSpace(req.Affiliation)
	if affil == "" {
		affil = "[Your University / Department]"
	}
	lang := strings.ToLower(strings.TrimSpace(req.Language))
	if lang == "" {
		lang = "en"
	}

	prompt := fmt.Sprintf("请为论文《%s》撰写一封专业、精炼、不卑不亢的投稿信（Cover Letter），目标期刊/会议：%s，语言：%s，通讯/第一作者：%s（%s）。\n摘要参考：%s\n要求包含：投稿声明、核心研究贡献 3 点提炼、与该期刊范围的契合度说明、原创性与无利益冲突声明。",
		msTitle, journal, lang, author, affil, absText)
	llmRes, _, _ := h.completeViaHotPlugAgent(c, uid, req.ManuscriptID, "writing_polish", prompt)

	letter := ""
	modelName := "local-cover-letter"
	if llmRes.UsedLiveLLM && strings.TrimSpace(llmRes.Text) != "" {
		letter = llmRes.Text
		modelName = llmRes.ModelName
	} else if lang == "zh" {
		letter = fmt.Sprintf(`尊敬的《%s》编辑部老师：

您好！

现将我们的原创学术论文《%s》投稿至贵刊，恳请予以审阅并考虑发表。

**一、论文核心内容与主要贡献**
本文针对当前领域中的关键瓶颈，开展了系统的理论建模与实证研究（核心摘要概述：%s）。本研究的主要创新体现在：
1. 提出了严谨的方法框架，有效弥补了现有基线在复杂边界条件下的不足；
2. 设计了完整的对比与消融实验，所有核心结论均有可复现的定量指标与统计检验支撑；
3. 与贵刊长期关注的前沿议题高度契合，对本领域后续研究具有直接参考价值。

**二、学术规范与原创性声明**
我们郑重声明：本文系原创研究成果，未曾在任何其他期刊或会议发表，也不存在一稿多投情形；所有作者均已审阅并同意本文投稿，不存在潜在利益冲突。

衷心感谢您与各位审稿专家在百忙之中审阅我们的稿件！如有任何需要补充说明的材料，请随时联系我们。

此致
敬礼！

%s
%s
日期：%s`, journal, msTitle, fallbackText(absText, "详见正文摘要与核心实验章节"), author, affil, time.Now().Format("2006-01-02"))
	} else {
		letter = fmt.Sprintf(`Dear Editor-in-Chief and Editorial Board of %s,

We are pleased to submit our original research manuscript entitled "%s" for consideration for publication in %s.

In this work, we address a critical challenge in the field and present a rigorously validated approach grounded in reproducible empirical evidence. Our primary contributions are summarized as follows:
1. We formulate the core research gap and introduce a principled methodology that overcomes key limitations of existing baselines.
2. We conduct comprehensive comparative and ablation experiments with rigorous statistical validation demonstrating consistent gains.
3. We believe our findings align closely with the scope and readership of %s and provide actionable insights for future studies.

We confirm that this manuscript is original, has not been published previously, and is not under consideration for publication elsewhere. All authors have approved the manuscript and declare no competing financial or non-financial interests.

Thank you very much for your time and consideration. We look forward to your feedback.

Sincerely,
%s
%s
Date: %s`, journal, msTitle, journal, journal, author, affil, time.Now().Format("2006-01-02"))
	}

	_ = h.db.Table("paper_presubmit_reports").Create(map[string]any{
		"user_id":       uid,
		"manuscript_id": req.ManuscriptID,
		"report_type":   "cover_letter",
		"title":         "投稿信 Cover Letter · " + journal,
		"verdict":       "ready",
		"score":         100,
		"content_md":    letter,
		"model_name":    modelName,
	}).Error

	okJSON(c, gin.H{"content_md": letter, "model_name": modelName})
}

// ==================== 4. 一键导出中文硕博《盲审意见逐条修改对照表》Word (.docx) ====================

func (h *PaperGraduateHandler) ExportBlindRevisionTableDocx(c *gin.Context) {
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
	var msTitle string
	_ = h.db.Table("paper_manuscript").Select("title").Where("id = ? AND user_id = ?", msID, uid).Scan(&msTitle).Error
	if msTitle == "" {
		msTitle = "学位论文"
	}

	var rows []struct {
		ID              uint64 `gorm:"column:id"`
		ReviewerLabel   string `gorm:"column:reviewer_label"`
		ReviewerComment string `gorm:"column:reviewer_comment"`
		DraftResponse   string `gorm:"column:author_response"`
		LinkedSection   string `gorm:"column:manuscript_change"`
		Status          string `gorm:"column:status"`
	}
	h.db.Table("paper_rebuttal_items").
		Where("user_id = ? AND manuscript_id = ?", uid, msID).
		Order("id ASC").
		Find(&rows)

	var tableMD strings.Builder
	tableMD.WriteString("本表依据盲审/同行评议专家意见逐条核对修订情况，供学位评定分委员会及复审专家审阅。\n\n")
	tableMD.WriteString("| 序号 | 评审专家 | 专家原始意见 | 逐条修改说明与回应 | 正文修改定位 |\n")
	tableMD.WriteString("| --- | --- | --- | --- | --- |\n")
	if len(rows) == 0 {
		tableMD.WriteString("| 1 | 盲审专家 1 | （尚未录入评审意见，请先在「审稿修回」添加意见条目） | 待补充 | 待定位 |\n")
	} else {
		cleanCell := func(s string) string {
			s = strings.ReplaceAll(strings.TrimSpace(s), "\n", " ")
			s = strings.ReplaceAll(s, "|", "｜")
			if s == "" {
				return "—"
			}
			return truncateRunesStr(s, 220)
		}
		for i, r := range rows {
			tableMD.WriteString(fmt.Sprintf("| %d | %s | %s | %s | %s |\n",
				i+1,
				cleanCell(r.ReviewerLabel),
				cleanCell(r.ReviewerComment),
				cleanCell(r.DraftResponse),
				cleanCell(r.LinkedSection),
			))
		}
	}

	docxBytes, err := ooxml.BuildDocx(ooxml.DocxDocument{
		Title:    fmt.Sprintf("学位论文盲审意见逐条修改对照表：《%s》", msTitle),
		Subtitle: fmt.Sprintf("生成日期：%s ｜ 共 %d 条评审意见修订记录", time.Now().Format("2006-01-02"), len(rows)),
		Sections: []ooxml.DocxSection{
			{Title: "一、盲审意见逐条修订对照总表", BodyMD: tableMD.String()},
			{Title: "二、作者修改承诺声明", BodyMD: "本人已对照上述评审专家意见逐条核查论文正文、实验数据与参考文献，并完成了相应修改与补充说明。特此呈报复审。"},
		},
	})
	if err != nil {
		errJSON(c, http.StatusInternalServerError, "生成盲审修改对照表失败："+err.Error())
		return
	}
	c.Header("Content-Type", "application/vnd.openxmlformats-officedocument.wordprocessingml.document")
	c.Header("Content-Disposition", `attachment; filename="blind_review_revision_table.docx"`)
	c.Data(http.StatusOK, "application/vnd.openxmlformats-officedocument.wordprocessingml.document", docxBytes)
}

// ==================== 5. 科研快修箱（免建项目，6 大日常高频工具 + 机械完整性校验） ====================

func (h *PaperGraduateHandler) ListQuickToolRuns(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var items []map[string]any
	h.db.Table("paper_quick_tool_runs").Where("user_id = ?", uid).Order("id DESC").Limit(30).Find(&items)
	okJSON(c, gin.H{"items": items})
}

func (h *PaperGraduateHandler) RunQuickTool(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		ToolCode string `json:"tool_code"` // humanize_check | deep_read | academic_translate | academic_email | nsfc_grant | patent_disclosure
		Input    string `json:"input"`
		Option   string `json:"option"` // e.g. style / email scenario / language direction
	}
	if err := c.ShouldBindJSON(&req); err != nil || strings.TrimSpace(req.Input) == "" {
		errJSON(c, http.StatusBadRequest, "请输入需要处理的科研文本内容")
		return
	}
	toolCode := strings.TrimSpace(req.ToolCode)
	opt := strings.TrimSpace(req.Option)

	actionCode := "writing_polish"
	toolName := "科研快修"
	skillCode := "write.revise"
	var prompt string

	switch toolCode {
	case "humanize_check":
		actionCode = "writing_humanize"
		toolName = "学术去 AI 味 + 数值引用零篡改校验"
		skillCode = "write.humanize"
		prompt = fmt.Sprintf("请对以下学术段落执行深度「学术去 AI 味」改写（保持严谨学者语体，严格保留所有数字、百分比、p值与引用标记）：\n\n%s", req.Input)
	case "deep_read":
		toolName = "单篇难论文保姆级拆解"
		skillCode = "paper.deep_read"
		prompt = fmt.Sprintf("请用通俗易懂又硬核的方式拆解以下论文片段（包含：一句话人话总结、核心痛点与方法 3 步走、关键公式/符号逐项解释、实验局限与 3 个可借鉴延伸 Idea）：\n\n%s", req.Input)
	case "academic_translate":
		toolName = "中英学术双向精译"
		skillCode = "write.revise"
		if opt == "" {
			opt = "自动识别方向（中→英对齐 IEEE/Nature，英→中对齐中文核心期刊）"
		}
		prompt = fmt.Sprintf("翻译要求：%s。请严格保留所有数字、公式符号与引用标记，输出地道学术译文：\n\n%s", opt, req.Input)
	case "academic_email":
		toolName = "研究生学术邮件一键生成"
		skillCode = "write.revise"
		if opt == "" {
			opt = "向导师汇报科研进展 / 请教问题"
		}
		prompt = fmt.Sprintf("邮件场景：%s。请根据以下要点生成一封礼貌、简洁、重点突出的学术邮件（含邮件主题 Subject 与正文）：\n\n%s", opt, req.Input)
	case "nsfc_grant":
		actionCode = "verifier_audit"
		toolName = "国自然基金立项依据 8 红线审计与润色"
		skillCode = "grant.nsfc_patent"
		prompt = fmt.Sprintf("请按国自然（NSFC）模式对以下申请书片段执行「评审 5 问审计 + 8 条一票否决红线排查 + 学术润色建议」：\n\n%s", req.Input)
	case "patent_disclosure":
		toolName = "发明专利技术交底书生成"
		skillCode = "grant.nsfc_patent"
		prompt = fmt.Sprintf("请按国家知识产权局发明专利实审标准，将以下技术思路整理为 6 大板块完整《发明专利技术交底书》初稿：\n\n%s", req.Input)
	default:
		errJSON(c, http.StatusBadRequest, "不支持的快修工具类型")
		return
	}

	if _, err := billing.Charge(h.db, uid, actionCode, 0, "科研快修箱:"+toolName); err != nil {
		errJSON(c, http.StatusPaymentRequired, err.Error())
		return
	}

	runRes, runErr := agentruntime.RunSkill(c.Request.Context(), h.db, agentruntime.RunRequest{
		AgentCode: "research_agent",
		SkillCode: skillCode,
		UserID:    uint64(uid),
		Input:     prompt,
	})

	output := ""
	modelName := "local-quick-tool"
	chargedTokens := int64(0)
	if runErr == nil && strings.TrimSpace(runRes.Output) != "" && runRes.UsedLiveLLM {
		output = runRes.Output
		modelName = runRes.ModelName
		chargedTokens = runRes.ChargedTokens
	} else {
		output = buildQuickToolFallback(toolCode, req.Input, opt)
	}

	auditObj := map[string]any{}
	if toolCode == "humanize_check" || toolCode == "academic_translate" {
		integrity := academic.CheckNumericAndCitationIntegrity(req.Input, output)
		aiBefore := EstimateAIFlavorScore(req.Input)
		aiAfter := EstimateAIFlavorScore(output)
		auditObj["integrity"] = integrity
		auditObj["ai_score_before"] = aiBefore
		auditObj["ai_score_after"] = aiAfter
	}
	auditBytes, _ := json.Marshal(auditObj)

	_ = h.db.Table("paper_quick_tool_runs").Create(map[string]any{
		"user_id":        uid,
		"tool_code":      toolCode,
		"tool_name":      toolName,
		"title":          truncateRunesStr(req.Input, 48),
		"input_text":     req.Input,
		"output_md":      output,
		"audit_json":     string(auditBytes),
		"model_name":     modelName,
		"charged_tokens": chargedTokens,
	}).Error

	okJSON(c, gin.H{
		"tool_code":      toolCode,
		"tool_name":      toolName,
		"output_md":      output,
		"audit":          auditObj,
		"model_name":     modelName,
		"charged_tokens": chargedTokens,
	})
}

func buildQuickToolFallback(toolCode, input, opt string) string {
	switch toolCode {
	case "humanize_check":
		return humanizeLocally(input, "学术段落", "")
	case "deep_read":
		return fmt.Sprintf(`## 单篇论文保姆级拆解（快速通读版）

### 1. 一句话人话总结
本文聚焦于「%s」所揭示的核心问题，试图用更简洁可控的机制替代现有依赖人工经验或高昂算力的传统方案。

### 2. 核心思路三步走
1. **痛点定位**：现有方法在边界条件与稳定性上存在明显短板；
2. **关键洞察**：通过结构化约束与显式对齐机制降低噪声放大；
3. **验证闭环**：在对比基线与消融实验中检验各模块独立增益。

### 3. 公式与复现核对清单
- 核查原文目标函数中的平衡超参（如 $\lambda$）是否对数据集敏感；
- 重点关注作者是否公开随机种子、训练轮次与数据划分脚本；
- **可借鉴延伸 Idea**：① 将该机制迁移到跨领域/低资源场景；② 补充极端噪声下的鲁棒性消融；③ 结合轻量化蒸馏降低推理开销。

> 💡 提示：在超管后台配置真实大模型 API Key 后，将自动执行逐行公式白话推导与深度源码复现拆解。`, truncateRunesStr(input, 80))
	case "academic_translate":
		return fmt.Sprintf("【学术精译输出（%s）】\n\n%s\n\n（当前为本地学术模板兜底，配置真实大模型 Key 后将输出 Nature/IEEE 级地道双语精译，并保持所有数值与引用 100%% 零篡改。）", fallbackText(opt, "中英学术互译"), strings.TrimSpace(input))
	case "academic_email":
		return fmt.Sprintf(`**Subject**: Research Progress Update & Discussion Request — %s

尊敬的老师 / Dear Editor：

您好！向您简要汇报近期工作进展与需要请示的核心事项：

%s

附件已整理好最新实验数据与修订稿。如您本周有空，希望能约 15 分钟当面或线上向您汇报请教，非常感谢您的指导与支持！

祝好，
[您的姓名]
%s`, truncateRunesStr(input, 32), strings.TrimSpace(input), time.Now().Format("2006-01-02"))
	case "nsfc_grant":
		return fmt.Sprintf(`## 国自然（NSFC）立项依据 5 问审计 & 8 红线自查报告

### 一、评审 5 问快速体检
1. **科学问题是否凝练**：需从工程现象进一步抽象为「机理 / 约束 / 规律」层面的科学问题，避免写成软件开发方案。
2. **逻辑闭环**：建议按「国家需求/学科痛点 → 国内外进展与共性瓶颈 → 前期工作发现的异常现象 → 凝练核心科学假说」四拍推进。
3. **关键科学问题**：控制在 2~3 个以内，每条均须与研究内容一一映射。

### 二、8 条一票否决红线核对
- [ ] 是否存在「以工程实现替代科学问题」的风险？
- [ ] 研究目标是否贪大求全（3~4 年内可验证闭环）？
- [ ] 特色与创新点是否写成「评审专家可直接摘抄进评语」的精炼 3 条？
- [ ] 前期工作基础是否给出真实数据/已发表论文支撑（缺失处请标「[补充前期实测数据]」）？

### 三、原文重点审阅对象
> %s`, truncateRunesStr(input, 240))
	case "patent_disclosure":
		return fmt.Sprintf(`# 发明专利技术交底书（初稿骨架）

## 一、发明名称
一种基于多阶段约束优化的智能处理方法、装置及存储介质

## 二、技术领域
本发明属于人工智能与自动化信息处理技术领域，具体涉及针对「%s」的高效实现方案。

## 三、背景技术及现有技术缺陷
现有技术通常存在以下不足：（1）对复杂边界条件适应性弱，容易出现精度衰减；（2）缺乏端到端的可验证约束机制，人工复核成本高。

## 四、发明内容
### 1. 要解决的技术问题
克服现有技术精度不足与鲁棒性差的问题，提供一种流程闭环、可量化验证的技术方案。
### 2. 技术方案核心步骤
- **步骤 S1**：采集并标准化预处理输入数据，提取关键特征表示；
- **步骤 S2**：构建核心计算与约束优化模块，按设定规则执行迭代求解；
- **步骤 S3**：输出校验结果并反馈至参数更新闭环。
### 3. 有益效果
相较现有技术，在保证可解释性的同时显著提升处理稳定性与自动化程度（[请补充对比实测提升百分比]）。

## 五、具体实施例与附图建议
建议配套提供：① 总体方法流程图（图 1）；② 系统模块架构图（图 2）；③ 实施例对比曲线图（图 3）。

## 六、权利要求撰写要点
- **独立权利要求 1**：锁定 S1→S2→S3 最小必要技术特征，避免写入非必要细节缩小保护范围；
- **从属权利要求 2~5**：逐层限定核心公式、约束阈值、容错机制与硬件部署形态。`, truncateRunesStr(input, 90))
	default:
		return input
	}
}

func truncateRunesStr(s string, max int) string {
	r := []rune(strings.TrimSpace(s))
	if len(r) <= max {
		return string(r)
	}
	return string(r[:max]) + "…"
}

func fallbackText(s, def string) string {
	if strings.TrimSpace(s) == "" {
		return def
	}
	return strings.TrimSpace(s)
}

func maxInt(a, b int) int {
	if a > b {
		return a
	}
	return b
}
