package academic

import (
	"fmt"
	"regexp"
	"sort"
	"strings"
)

// IntegrityAuditReport is the deterministic mechanical diff result between original and AI-revised prose.
type IntegrityAuditReport struct {
	Passed             bool     `json:"passed"`
	NumbersBefore      int      `json:"numbers_before"`
	NumbersPreserved   int      `json:"numbers_preserved"`
	MissingNumbers     []string `json:"missing_numbers"`
	CitationsBefore    int      `json:"citations_before"`
	CitationsPreserved int      `json:"citations_preserved"`
	MissingCitations   []string `json:"missing_citations"`
	Summary            string   `json:"summary"`
}

var (
	reNumericToken = regexp.MustCompile(`(?i)(?:p\s*[<>=≤≥]\s*0?\.\d+|n\s*=\s*\d+|\b\d+(?:\.\d+)?%|\b\d+\.\d+\b)`)
	reCiteToken    = regexp.MustCompile(`(?:\[@[A-Za-z0-9_.:-]+\]|\\cite[pt]?\{[^}]+\}|\[\d+(?:\s*[-,]\s*\d+)*\])`)
)

// CheckNumericAndCitationIntegrity deterministically verifies that AI polishing / humanizing
// did not drop or tamper with experimental numbers, percentages, p-values, or citation keys.
func CheckNumericAndCitationIntegrity(before, after string) IntegrityAuditReport {
	origNums := uniqueMatches(reNumericToken.FindAllString(before, -1))
	afterLower := strings.ToLower(after)

	var missingNums []string
	preservedNums := 0
	for _, n := range origNums {
		norm := strings.ToLower(strings.ReplaceAll(n, " ", ""))
		afterCompact := strings.ReplaceAll(afterLower, " ", "")
		if strings.Contains(afterCompact, norm) {
			preservedNums++
		} else {
			missingNums = append(missingNums, n)
		}
	}

	origCites := uniqueMatches(reCiteToken.FindAllString(before, -1))
	var missingCites []string
	preservedCites := 0
	for _, c := range origCites {
		if strings.Contains(after, c) {
			preservedCites++
		} else {
			missingCites = append(missingCites, c)
		}
	}

	passed := len(missingNums) == 0 && len(missingCites) == 0
	summary := fmt.Sprintf("机械完整性校验通过：关键数值/统计量保留 %d/%d，引用标记保留 %d/%d。",
		preservedNums, len(origNums), preservedCites, len(origCites))
	if !passed {
		summary = fmt.Sprintf("检测到潜在篡改或遗漏：缺失数值 %d 处，缺失引用 %d 处，请核对后再采纳！",
			len(missingNums), len(missingCites))
	}
	return IntegrityAuditReport{
		Passed:             passed,
		NumbersBefore:      len(origNums),
		NumbersPreserved:   preservedNums,
		MissingNumbers:     missingNums,
		CitationsBefore:    len(origCites),
		CitationsPreserved: preservedCites,
		MissingCitations:   missingCites,
		Summary:            summary,
	}
}

func uniqueMatches(in []string) []string {
	seen := make(map[string]bool, len(in))
	out := make([]string, 0, len(in))
	for _, s := range in {
		s = strings.TrimSpace(s)
		if s == "" || seen[s] {
			continue
		}
		seen[s] = true
		out = append(out, s)
	}
	sort.Strings(out)
	return out
}

// DoubleBlindSection is an input section for deterministic double-blind anonymity leak scanning.
type DoubleBlindSection struct {
	Key   string
	Title string
	Body  string
}

type DoubleBlindLeak struct {
	Severity   string `json:"severity"` // high | medium
	Category   string `json:"category"`
	Section    string `json:"section"`
	Snippet    string `json:"snippet"`
	Suggestion string `json:"suggestion"`
}

var (
	reEmail       = regexp.MustCompile(`[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}`)
	reRepoURL     = regexp.MustCompile(`(?i)https?://(?:github\.com|gitlab\.com|huggingface\.co|gitee\.com)/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)?`)
	reGrantCode   = regexp.MustCompile(`(?i)(?:国家自然科学基金|NSFC|No\.\s*\d{6,}|项目编号[:：]?\s*[A-Za-z0-9-]+|基金资助|Supported by|Grant\s+No)`)
	reSelfCite    = regexp.MustCompile(`(?i)(?:our (?:previous|prior|earlier) (?:work|paper|study)|in our earlier paper|we (?:previously|have previously) (?:proposed|shown|showed|reported)|我们(?:在)?(?:前期|之前|此前|先前|早期)(?:的)?(?:工作|研究|论文)|笔者(?:先前|此前|之前)的?(?:研究|工作)|本课题组(?:此前|之前|先前|前期)|作者(?:前期|此前|之前)的?(?:工作|研究))`)
	reAffilHint   = regexp.MustCompile(`(?:[\p{Han}]{2,10}(?:大学|学院|研究所|实验室)|University of [A-Z][A-Za-z]+|[A-Z][A-Za-z]+ University|[A-Z][A-Za-z]+ Institute of [A-Za-z]+)`)
	reAckSection  = regexp.MustCompile(`(?i)(?:致谢|鸣谢|acknowledg(?:e)?ments?)`)
)

// ScanDoubleBlindLeaks deterministically detects identity leaks that cause instant desk-reject in blind review.
func ScanDoubleBlindLeaks(sections []DoubleBlindSection, authorName, affiliation string) []DoubleBlindLeak {
	var leaks []DoubleBlindLeak
	add := func(sev, cat, sec, snip, sug string) {
		leaks = append(leaks, DoubleBlindLeak{
			Severity:   sev,
			Category:   cat,
			Section:    sec,
			Snippet:    strings.TrimSpace(snip),
			Suggestion: sug,
		})
	}

	authorName = strings.TrimSpace(authorName)
	affiliation = strings.TrimSpace(affiliation)

	for _, s := range sections {
		body := s.Body
		if strings.TrimSpace(body) == "" {
			continue
		}
		if reAckSection.MatchString(s.Title) && len([]rune(strings.TrimSpace(body))) > 10 {
			add("high", "致谢章节未隐藏", s.Title, "送审稿包含「致谢/Acknowledgements」正文", "双盲送审版本请先清空或隐藏致谢章节，待录用后 Camera-Ready 阶段再恢复。")
		}
		if authorName != "" && strings.Contains(body, authorName) {
			add("high", "作者姓名泄露", s.Title, authorName, "请将作者姓名替换为 [Anonymous] 或删除。")
		}
		if affiliation != "" && strings.Contains(body, affiliation) {
			add("high", "单位/学校名称泄露", s.Title, affiliation, "请将学校/实验室名称脱敏为「某高校/Anonymous Institution」。")
		}
		for _, m := range uniqueMatches(reEmail.FindAllString(body, 5)) {
			add("high", "电子邮箱泄露", s.Title, m, "送审稿严禁出现作者或导师邮箱，请删除。")
		}
		for _, m := range uniqueMatches(reRepoURL.FindAllString(body, 5)) {
			if !strings.Contains(strings.ToLower(m), "anonymous") {
				add("high", "非匿名代码仓库链接", s.Title, m, "请改用 Anonymous GitHub (anonymous.4open.science) 或在送审版写「代码将于录用后开源」。")
			}
		}
		for _, m := range uniqueMatches(reGrantCode.FindAllString(body, 5)) {
			add("high", "基金项目/资助信息泄露", s.Title, m, "双盲送审版须隐藏所有基金号与资助单位，避免暴露课题组身份。")
		}
		for _, m := range uniqueMatches(reSelfCite.FindAllString(body, 5)) {
			add("medium", "第一人称自引暴露", s.Title, m, "请将「我们前期工作」改为第三人称表述（如「Zhang 等 [X] 提出…」），保持匿名。")
		}
		for _, m := range uniqueMatches(reAffilHint.FindAllString(body, 4)) {
			add("medium", "疑似机构/高校名称", s.Title, m, "请确认该机构是否为公开数据集来源；若为作者所属单位，须立即脱敏。")
		}
	}
	return leaks
}
