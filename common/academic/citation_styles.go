package academic

import (
	"fmt"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"unicode"
)

// 引用格式引擎：把正文里的 [@bibtex_key] 渲染为各学科期刊/学位论文要求的文内引用，
// 并生成对应格式的参考文献表。数字制按首次出现顺序编号，作者-年份制按作者字母序排列。

const (
	StyleGBT7714   = "gbt7714"
	StyleIEEE      = "ieee"
	StyleVancouver = "vancouver"
	StyleAPA       = "apa"
	StyleMLA       = "mla"
	StyleChicago   = "chicago"
)

type CitationStyleInfo struct {
	Code     string `json:"code"`
	Name     string `json:"name"`
	Kind     string `json:"kind"` // numeric | author_year
	Example  string `json:"example"`
	Suitable string `json:"suitable"`
}

func AllCitationStyles() []CitationStyleInfo {
	return []CitationStyleInfo{
		{StyleGBT7714, "GB/T 7714-2015", "numeric", "[1]", "国内学位论文、中文核心期刊"},
		{StyleIEEE, "IEEE", "numeric", "[1]", "工科、计算机、英文会议/期刊"},
		{StyleVancouver, "Vancouver", "numeric", "[1]", "医学、生命科学（ICMJE 体系）"},
		{StyleAPA, "APA 7th", "author_year", "(Zhang et al., 2023)", "心理学、教育、经管社科"},
		{StyleMLA, "MLA 9th", "author_year", "(Zhang et al.)", "人文、语言文学"},
		{StyleChicago, "Chicago（作者-年份）", "author_year", "(Zhang et al. 2023)", "历史、社科、部分人文"},
	}
}

// NormalizeCitationStyle returns a supported style code; falls back to a language-based default.
func NormalizeCitationStyle(style, language string) string {
	s := strings.ToLower(strings.TrimSpace(style))
	switch s {
	case "gb", "gbt", "gb/t7714", "gbt7714", "gb7714":
		return StyleGBT7714
	case StyleIEEE, StyleVancouver, StyleAPA, StyleMLA, StyleChicago:
		return s
	}
	if strings.EqualFold(strings.TrimSpace(language), "zh") {
		return StyleGBT7714
	}
	return StyleIEEE
}

func IsAuthorYearStyle(style string) bool {
	switch style {
	case StyleAPA, StyleMLA, StyleChicago:
		return true
	}
	return false
}

// RefEntry 是精读矩阵中一条已验证文献的最小信息。
type RefEntry struct {
	Key         string
	AuthorsYear string
	Title       string
	VenueTags   string // 逗号分隔的标签 / 来源，首个非内部标记项视为刊名/会议名
	DocType     string // 可选：J / C / D / M（用于 GB/T 7714）
}

var (
	reCiteGroup  = regexp.MustCompile(`\[@([A-Za-z0-9_:\-]+(?:\s*[;,]\s*@?[A-Za-z0-9_:\-]+)*)\]`)
	reEtAl       = regexp.MustCompile(`(?i)\s*(?:et\s+al\.?|等)\s*$`)
	reLastFirst  = regexp.MustCompile(`^\p{Lu}[\p{L}'\-]+,\s*\p{Lu}[\p{L}.\-]*(?:\s+\p{Lu}[\p{L}.\-]*)?$`)
	reAuthorSep  = regexp.MustCompile(`\s*(?:[;；,，、]|\s+and\s+|\s+&\s+|及|和)\s*`)
	reInternalSf = regexp.MustCompile(`\s*\(@[^)]*\)\s*$`)
)

func venueFromTags(tags string) string {
	for _, p := range strings.Split(tags, ",") {
		t := strings.TrimSpace(p)
		if t == "" {
			continue
		}
		switch strings.ToLower(t) {
		case "pdf-import", "doi-import", "bibtex", "zotero", "cnki", "ris":
			continue
		}
		return t
	}
	return ""
}

type parsedAuthors struct {
	Names   []string
	EtAl    bool
	Year    string
	HasHan  bool
	Display string // 原始作者串（已去年份）
}

func parseAuthorsYear(authorsYear string) parsedAuthors {
	year := year4Re.FindString(authorsYear)
	raw := strings.TrimSpace(authorsYear)
	if year != "" {
		raw = strings.ReplaceAll(raw, year, "")
	}
	raw = strings.Trim(raw, " ,，·-()（）;；")
	p := parsedAuthors{Year: year, Display: raw}
	if reEtAl.MatchString(raw) {
		p.EtAl = true
		raw = strings.Trim(reEtAl.ReplaceAllString(raw, ""), " ,，")
	}
	parts := reAuthorSep.Split(raw, -1)
	if reLastFirst.MatchString(raw) {
		// "Vaswani, Ashish" 是单个作者的「姓, 名」写法，不是两位作者
		parts = []string{raw}
	}
	for _, part := range parts {
		part = strings.TrimSpace(part)
		if part != "" {
			p.Names = append(p.Names, part)
		}
	}
	for _, r := range raw {
		if unicode.Is(unicode.Han, r) {
			p.HasHan = true
			break
		}
	}
	return p
}

// surname 取姓：中文名整体保留；英文 "San Zhang" 取最后一词，"Zhang" 原样。
func surname(name string) string {
	name = strings.TrimSpace(name)
	for _, r := range name {
		if unicode.Is(unicode.Han, r) {
			return name
		}
	}
	if i := strings.Index(name, ","); i > 0 {
		return strings.TrimSpace(name[:i])
	}
	fields := strings.Fields(name)
	if len(fields) == 0 {
		return name
	}
	return fields[len(fields)-1]
}

func etAlWord(han bool) string {
	if han {
		return "等"
	}
	return "et al."
}

// inTextAuthorYear 生成作者-年份制文内引用（不含括号）。
func inTextAuthorYear(style string, e RefEntry) string {
	p := parseAuthorsYear(e.AuthorsYear)
	year := p.Year
	if year == "" {
		year = "n.d."
	}
	who := "Anon."
	switch {
	case len(p.Names) == 0:
	case p.EtAl || len(p.Names) >= 3:
		who = surname(p.Names[0]) + " " + etAlWord(p.HasHan)
		if p.HasHan {
			who = surname(p.Names[0]) + etAlWord(true)
		}
	case len(p.Names) == 2:
		join := " & "
		if style != StyleAPA {
			join = " and "
		}
		if p.HasHan {
			join = "、"
		}
		who = surname(p.Names[0]) + join + surname(p.Names[1])
	default:
		who = surname(p.Names[0])
	}
	switch style {
	case StyleMLA:
		return who
	case StyleChicago:
		return who + " " + year
	default:
		return who + ", " + year
	}
}

func joinNonEmpty(parts []string, sep string) string {
	out := make([]string, 0, len(parts))
	for _, s := range parts {
		if strings.TrimSpace(s) != "" {
			out = append(out, s)
		}
	}
	return strings.Join(out, sep)
}

func dotted(s string) string {
	s = strings.TrimSpace(s)
	if s == "" || strings.HasSuffix(s, ".") {
		return s
	}
	return s + "."
}

// splitName 把 "Vaswani, Ashish" / "Ashish Vaswani" 拆成 姓、名（名可能为空）。
func splitName(name string) (last, first string) {
	name = strings.TrimSpace(name)
	if i := strings.Index(name, ","); i > 0 {
		return strings.TrimSpace(name[:i]), strings.TrimSpace(name[i+1:])
	}
	f := strings.Fields(name)
	if len(f) <= 1 {
		return name, ""
	}
	return f[len(f)-1], strings.Join(f[:len(f)-1], " ")
}

// initials "Ashish Kumar" -> "AK"（withDots 时为 "A. K."）。
func initials(first string, withDots bool) string {
	var out []string
	for _, w := range strings.FieldsFunc(first, func(r rune) bool { return r == ' ' || r == '.' || r == '-' }) {
		r := []rune(w)
		if len(r) == 0 {
			continue
		}
		if withDots {
			out = append(out, string(unicode.ToUpper(r[0]))+".")
		} else {
			out = append(out, string(unicode.ToUpper(r[0])))
		}
	}
	if withDots {
		return strings.Join(out, " ")
	}
	return strings.Join(out, "")
}

// formatRefAuthors 把解析到的作者按目标格式书写。题录只存了首位作者时以 "et al." 收尾；
// 中文作者原样保留，仅统一「等」。
func formatRefAuthors(style string, p parsedAuthors) string {
	if len(p.Names) == 0 {
		return p.Display
	}
	if p.HasHan {
		s := strings.Join(p.Names, "，")
		if p.EtAl {
			s += "，等"
		}
		return s
	}
	var out []string
	for _, n := range p.Names {
		last, first := splitName(n)
		switch style {
		case StyleAPA:
			if first == "" {
				out = append(out, last)
			} else {
				out = append(out, last+", "+initials(first, true))
			}
		case StyleVancouver, StyleGBT7714:
			if first == "" {
				out = append(out, last)
			} else {
				out = append(out, last+" "+initials(first, false))
			}
		case StyleIEEE:
			if first == "" {
				out = append(out, last)
			} else {
				out = append(out, initials(first, true)+" "+last)
			}
		default: // MLA / Chicago：姓, 名（保留全名）
			if first == "" {
				out = append(out, last)
			} else {
				out = append(out, last+", "+first)
			}
		}
	}
	sep := ", "
	if len(out) == 2 && !p.EtAl && (style == StyleMLA || style == StyleChicago) {
		sep = " and "
	}
	s := strings.Join(out, sep)
	if p.EtAl {
		if _, first := splitName(p.Names[len(p.Names)-1]); first == "" {
			s += " et al." // 只有姓：Vaswani et al.
		} else {
			s += ", et al." // Vaswani, A., et al.
		}
	}
	return s
}

// FormatReferenceEntry 按所选格式输出单条参考文献（不含序号、不含内部 key 标记）。
func FormatReferenceEntry(style string, e RefEntry) string {
	p := parseAuthorsYear(e.AuthorsYear)
	authors := formatRefAuthors(style, p)
	if authors == "" {
		if p.HasHan {
			authors = "佚名"
		} else {
			authors = "Anon."
		}
	}
	year := p.Year
	if year == "" {
		year = "n.d."
	}
	title := strings.TrimSpace(e.Title)
	venue := venueFromTags(e.VenueTags)

	switch style {
	case StyleGBT7714:
		s := reInternalSf.ReplaceAllString(FormatGBT7714(e.AuthorsYear, e.Title, e.VenueTags, e.Key), "")
		if !p.HasHan && p.Display != "" {
			s = strings.Replace(s, p.Display, formatRefAuthors(StyleGBT7714, p), 1)
		}
		return strings.ReplaceAll(s, "al..", "al.")
	case StyleIEEE:
		return authors + `, "` + title + `," ` + joinNonEmpty([]string{venue, year}, ", ") + "."
	case StyleVancouver:
		parts := []string{dotted(authors), dotted(title), venue, year + "."}
		if venue != "" {
			parts[2] = venue + "."
		}
		return joinNonEmpty(parts, " ")
	case StyleAPA:
		s := fmt.Sprintf("%s (%s). %s.", authors, year, title)
		if venue != "" {
			s += " " + venue + "."
		}
		return s
	case StyleMLA:
		s := fmt.Sprintf("%s \"%s.\"", dotted(authors), title)
		tail := joinNonEmpty([]string{venue, year}, ", ")
		if tail != "" {
			s += " " + tail + "."
		}
		return s
	case StyleChicago:
		s := fmt.Sprintf("%s %s. \"%s.\"", dotted(authors), year, title)
		if venue != "" {
			s += " " + venue + "."
		}
		return s
	}
	return FormatGBT7714(e.AuthorsYear, e.Title, e.VenueTags, e.Key)
}

// compressNumbers 把 [1,2,3,5] 压成 "1-3,5"。
func compressNumbers(nums []int) string {
	sort.Ints(nums)
	var parts []string
	i := 0
	for i < len(nums) {
		j := i
		for j+1 < len(nums) && nums[j+1] == nums[j]+1 {
			j++
		}
		if j-i >= 2 {
			parts = append(parts, fmt.Sprintf("%d-%d", nums[i], nums[j]))
		} else {
			for k := i; k <= j; k++ {
				parts = append(parts, strconv.Itoa(nums[k]))
			}
		}
		i = j + 1
	}
	return strings.Join(parts, ",")
}

func splitCiteKeys(group string) []string {
	var keys []string
	for _, k := range regexp.MustCompile(`\s*[;,]\s*`).Split(group, -1) {
		k = strings.TrimSpace(strings.TrimPrefix(strings.TrimSpace(k), "@"))
		if k != "" {
			keys = append(keys, k)
		}
	}
	return keys
}

type RenderedCitations struct {
	Bodies     []string `json:"bodies"`
	References []string `json:"references"`
	Style      string   `json:"style"`
	CitedKeys  []string `json:"cited_keys"`
	Unresolved []string `json:"unresolved_keys"`
	AuthorYear bool     `json:"author_year"`
}

// RenderCitations 将多章正文中的 [@key] 渲染为文内引用，并返回对应格式、已排序的参考文献表。
// 未入库的 key 保持原样 [@key] 以便用户发现；参考文献表只包含实际被引用的条目（无引用时退化为全部条目）。
func RenderCitations(style string, bodies []string, refs []RefEntry) RenderedCitations {
	byKey := make(map[string]RefEntry, len(refs))
	for _, r := range refs {
		if strings.TrimSpace(r.Key) != "" {
			byKey[strings.TrimSpace(r.Key)] = r
		}
	}
	res := RenderedCitations{Style: style, AuthorYear: IsAuthorYearStyle(style)}
	order := []string{} // 首次出现顺序
	seen := map[string]int{}
	unresolved := map[string]bool{}

	// 第一遍：按出现顺序收集已入库 key
	for _, b := range bodies {
		for _, m := range reCiteGroup.FindAllStringSubmatch(b, -1) {
			for _, k := range splitCiteKeys(m[1]) {
				if _, ok := byKey[k]; !ok {
					unresolved[k] = true
					continue
				}
				if _, dup := seen[k]; !dup {
					order = append(order, k)
					seen[k] = len(order)
				}
			}
		}
	}

	finalOrder := order
	if res.AuthorYear {
		finalOrder = append([]string(nil), order...)
		sort.SliceStable(finalOrder, func(i, j int) bool {
			a := strings.ToLower(parseAuthorsYear(byKey[finalOrder[i]].AuthorsYear).Display)
			b := strings.ToLower(parseAuthorsYear(byKey[finalOrder[j]].AuthorsYear).Display)
			if a != b {
				return a < b
			}
			return byKey[finalOrder[i]].Title < byKey[finalOrder[j]].Title
		})
	}
	if len(finalOrder) == 0 {
		// 没有任何已入库引用：退化为列出全部条目，避免导出时参考文献整体消失
		for _, r := range refs {
			finalOrder = append(finalOrder, strings.TrimSpace(r.Key))
		}
		sort.SliceStable(finalOrder, func(i, j int) bool { return finalOrder[i] < finalOrder[j] })
	}

	// 第二遍：替换文内引用
	for _, b := range bodies {
		out := reCiteGroup.ReplaceAllStringFunc(b, func(m string) string {
			sub := reCiteGroup.FindStringSubmatch(m)
			keys := splitCiteKeys(sub[1])
			var resolved []string
			for _, k := range keys {
				if _, ok := byKey[k]; ok {
					resolved = append(resolved, k)
				}
			}
			if len(resolved) == 0 {
				return m
			}
			if res.AuthorYear {
				parts := make([]string, 0, len(resolved))
				for _, k := range resolved {
					parts = append(parts, inTextAuthorYear(style, byKey[k]))
				}
				return "(" + strings.Join(parts, "; ") + ")"
			}
			nums := make([]int, 0, len(resolved))
			for _, k := range resolved {
				nums = append(nums, seen[k])
			}
			return "[" + compressNumbers(nums) + "]"
		})
		res.Bodies = append(res.Bodies, out)
	}

	for _, k := range finalOrder {
		e, ok := byKey[k]
		if !ok {
			continue
		}
		res.References = append(res.References, FormatReferenceEntry(style, e))
		res.CitedKeys = append(res.CitedKeys, k)
	}
	for k := range unresolved {
		res.Unresolved = append(res.Unresolved, k)
	}
	sort.Strings(res.Unresolved)
	return res
}
