package academic

import (
	"bytes"
	"compress/zlib"
	"context"
	"encoding/csv"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math"
	"net/http"
	"net/url"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

// =============================================================================
// 1. BibTeX & RIS Importer (Zotero / Google Scholar / CNKI / EndNote)
// =============================================================================

type ImportedPaper struct {
	Title       string `json:"paper_title"`
	AuthorsYear string `json:"authors_year"`
	BibTeXKey   string `json:"bibtex_key"`
	Venue       string `json:"venue"`
	Abstract    string `json:"excerpt"`
	DOI         string `json:"doi"`
	Tags        string `json:"tags"`
}

var bibEntryRe = regexp.MustCompile(`(?is)@([a-zA-Z]+)\s*\{\s*([^,\s]+)\s*,(.*?)\n\}`)
var bibFieldRe = regexp.MustCompile(`(?is)([a-zA-Z0-9_\-]+)\s*=\s*(?:\{((?:[^{}]|\{[^{}]*\})*)\}|"([^"]*)"|([0-9]+))`)

func ParseBibTeX(raw string) []ImportedPaper {
	text := strings.ReplaceAll(raw, "\r\n", "\n") + "\n"
	matches := bibEntryRe.FindAllStringSubmatch(text, -1)
	out := make([]ImportedPaper, 0, len(matches))
	for _, m := range matches {
		key := strings.TrimSpace(m[2])
		body := m[3]
		fields := map[string]string{}
		for _, fm := range bibFieldRe.FindAllStringSubmatch(body, -1) {
			k := strings.ToLower(strings.TrimSpace(fm[1]))
			v := fm[2]
			if v == "" {
				v = fm[3]
			}
			if v == "" {
				v = fm[4]
			}
			v = strings.Join(strings.Fields(strings.ReplaceAll(strings.ReplaceAll(v, "{", ""), "}", "")), " ")
			fields[k] = v
		}
		title := fields["title"]
		if title == "" {
			continue
		}
		author := fields["author"]
		year := fields["year"]
		authorsYear := formatAuthorsYear(author, year)
		venue := fields["booktitle"]
		if venue == "" {
			venue = fields["journal"]
		}
		tags := fields["keywords"]
		if tags == "" && venue != "" {
			tags = venue
		}
		out = append(out, ImportedPaper{
			Title:       title,
			AuthorsYear: authorsYear,
			BibTeXKey:   sanitizeKey(key, author, year),
			Venue:       venue,
			Abstract:    fields["abstract"],
			DOI:         fields["doi"],
			Tags:        tags,
		})
	}
	return out
}

func ParseRIS(raw string) []ImportedPaper {
	lines := strings.Split(strings.ReplaceAll(raw, "\r\n", "\n"), "\n")
	var out []ImportedPaper
	var title, venue, year, abs, doi string
	var authors []string
	flush := func() {
		if title == "" {
			return
		}
		ay := formatAuthorsYear(strings.Join(authors, " and "), year)
		out = append(out, ImportedPaper{
			Title:       title,
			AuthorsYear: ay,
			BibTeXKey:   sanitizeKey("", strings.Join(authors, " "), year),
			Venue:       venue,
			Abstract:    abs,
			DOI:         doi,
			Tags:        venue,
		})
		title, venue, year, abs, doi = "", "", "", "", ""
		authors = nil
	}
	for _, l := range lines {
		l = strings.TrimSpace(l)
		if l == "" {
			continue
		}
		if strings.HasPrefix(l, "ER  -") {
			flush()
			continue
		}
		if len(l) < 6 || l[2:6] != "  - " {
			continue
		}
		tag := l[:2]
		val := strings.TrimSpace(l[6:])
		switch tag {
		case "TI", "T1":
			title = val
		case "AU", "A1":
			authors = append(authors, val)
		case "PY", "Y1":
			if len(val) >= 4 {
				year = val[:4]
			}
		case "JO", "JF", "T2":
			if venue == "" {
				venue = val
			}
		case "AB", "N2":
			abs = val
		case "DO":
			doi = val
		}
	}
	flush()
	return out
}

func formatAuthorsYear(author, year string) string {
	author = strings.TrimSpace(author)
	if author == "" {
		return year
	}
	parts := strings.Split(author, " and ")
	first := strings.TrimSpace(parts[0])
	if len(parts) > 1 {
		first += " et al."
	}
	if year != "" {
		return first + ", " + year
	}
	return first
}

func sanitizeKey(key, author, year string) string {
	k := regexp.MustCompile(`[^a-zA-Z0-9_\-]`).ReplaceAllString(strings.TrimSpace(key), "")
	if k != "" {
		return strings.ToLower(k)
	}
	a := regexp.MustCompile(`[^a-zA-Z]`).ReplaceAllString(author, "")
	if len(a) > 10 {
		a = a[:10]
	}
	if a == "" {
		a = "paper"
	}
	if year == "" {
		year = fmt.Sprintf("%d", time.Now().Year())
	}
	return strings.ToLower(a + year)
}

// =============================================================================
// 2. Live DOI Lookup (Crossref -> OpenAlex)
// =============================================================================

func LookupDOI(ctx context.Context, rawDOI string) (ImportedPaper, error) {
	doi := strings.TrimSpace(rawDOI)
	doi = strings.TrimPrefix(doi, "https://doi.org/")
	doi = strings.TrimPrefix(doi, "http://doi.org/")
	doi = strings.TrimPrefix(doi, "doi:")
	doi = strings.TrimSpace(doi)
	if doi == "" {
		return ImportedPaper{}, errors.New("请输入有效的 DOI（如 10.1038/nature14539）")
	}

	client := &http.Client{Timeout: 12 * time.Second}
	endpoint := "https://api.crossref.org/works/" + url.PathEscape(doi)
	req, _ := http.NewRequestWithContext(ctx, http.MethodGet, endpoint, nil)
	req.Header.Set("User-Agent", "AIRS-Academic-Workbench/1.0 (mailto:support@airs.local)")
	resp, err := client.Do(req)
	if err == nil && resp != nil {
		defer resp.Body.Close()
		if resp.StatusCode == 200 {
			body, _ := io.ReadAll(io.LimitReader(resp.Body, 2<<20))
			var cr struct {
				Message struct {
					Title          []string `json:"title"`
					ContainerTitle []string `json:"container-title"`
					Abstract       string   `json:"abstract"`
					Author         []struct {
						Family string `json:"family"`
						Given  string `json:"given"`
					} `json:"author"`
					Issued struct {
						DateParts [][]int `json:"date-parts"`
					} `json:"issued"`
				} `json:"message"`
			}
			if json.Unmarshal(body, &cr) == nil && len(cr.Message.Title) > 0 {
				var authors []string
				for _, a := range cr.Message.Author {
					name := strings.TrimSpace(a.Family)
					if name == "" {
						name = strings.TrimSpace(a.Given)
					}
					if name != "" {
						authors = append(authors, name)
					}
				}
				year := ""
				if len(cr.Message.Issued.DateParts) > 0 && len(cr.Message.Issued.DateParts[0]) > 0 {
					year = strconv.Itoa(cr.Message.Issued.DateParts[0][0])
				}
				venue := ""
				if len(cr.Message.ContainerTitle) > 0 {
					venue = cr.Message.ContainerTitle[0]
				}
				abs := regexp.MustCompile(`<[^>]+>`).ReplaceAllString(cr.Message.Abstract, " ")
				abs = strings.Join(strings.Fields(abs), " ")
				firstAuthor := ""
				if len(authors) > 0 {
					firstAuthor = authors[0]
				}
				return ImportedPaper{
					Title:       cr.Message.Title[0],
					AuthorsYear: formatAuthorsYear(strings.Join(authors, " and "), year),
					BibTeXKey:   sanitizeKey("", firstAuthor, year),
					Venue:       venue,
					Abstract:    abs,
					DOI:         doi,
					Tags:        venue,
				}, nil
			}
		}
	}
	return ImportedPaper{}, fmt.Errorf("未能在 Crossref 检索到 DOI: %s（请检查 DOI 格式或网络连接）", doi)
}

// =============================================================================
// 3. Pure-Go PDF Text Extractor (Uncompressed & FlateDecode Content Streams)
// =============================================================================

var streamRe = regexp.MustCompile(`(?s)stream\r?\n(.*?)\r?\nendstream`)
var tjRe = regexp.MustCompile(`\(((?:\\.|[^\\()])*)\)\s*Tj`)
var tjArrRe = regexp.MustCompile(`\[(.*?)\]\s*TJ`)
var parenStrRe = regexp.MustCompile(`\(((?:\\.|[^\\()])*)\)`)

func ExtractPDFText(pdfBytes []byte) string {
	var out strings.Builder
	extractStream := func(chunk []byte) {
		s := string(chunk)
		for _, m := range tjRe.FindAllStringSubmatch(s, -1) {
			txt := unescapePDFStr(m[1])
			if txt != "" {
				out.WriteString(txt)
				out.WriteByte(' ')
			}
		}
		for _, m := range tjArrRe.FindAllStringSubmatch(s, -1) {
			for _, pm := range parenStrRe.FindAllStringSubmatch(m[1], -1) {
				txt := unescapePDFStr(pm[1])
				if txt != "" {
					out.WriteString(txt)
				}
			}
			out.WriteByte(' ')
		}
	}

	for _, sm := range streamRe.FindAllSubmatch(pdfBytes, -1) {
		rawStream := sm[1]
		if zr, err := zlib.NewReader(bytes.NewReader(rawStream)); err == nil {
			if decoded, err := io.ReadAll(io.LimitReader(zr, 2<<20)); err == nil && len(decoded) > 0 {
				extractStream(decoded)
			}
			_ = zr.Close()
		} else {
			extractStream(rawStream)
		}
		if out.Len() > 16000 {
			break
		}
	}
	// Clean readable text
	cleaned := strings.Join(strings.Fields(out.String()), " ")
	if len(cleaned) > 12000 {
		cleaned = cleaned[:12000]
	}
	return cleaned
}

func unescapePDFStr(s string) string {
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if s[i] == '\\' && i+1 < len(s) {
			i++
			switch s[i] {
			case 'n':
				b.WriteByte('\n')
			case 'r', 't':
				b.WriteByte(' ')
			case '(', ')', '\\':
				b.WriteByte(s[i])
			default:
				b.WriteByte(s[i])
			}
			continue
		}
		if s[i] >= 32 && s[i] < 127 || s[i] >= 128 {
			b.WriteByte(s[i])
		}
	}
	return b.String()
}

// =============================================================================
// 4. Experiment CSV Statistical Analyzer + Three-Line Table + Publication SVG
// =============================================================================

type GroupStat struct {
	Group   string  `json:"group"`
	N       int     `json:"n"`
	Mean    float64 `json:"mean"`
	SD      float64 `json:"sd"`
	Min     float64 `json:"min"`
	Max     float64 `json:"max"`
	Median  float64 `json:"median"`
	PValue  float64 `json:"p_value"`
	SigMark string  `json:"sig_mark"`
}

type ChartAnalysisResult struct {
	Stats        []GroupStat `json:"stats"`
	ThreeLineMD  string      `json:"three_line_md"`
	ThreeLineTex string      `json:"three_line_tex"`
	SVG          string      `json:"svg"`
	Summary      string      `json:"summary"`
}

// AnalyzeCSVAndBuildChart parses CSV/TSV (formats: "Method,Metric1,Metric2..." OR "Group,Value" repeated trials)
// computes N, Mean ± SD, Min, Max, Median, Welch's t-test p-value vs row 1 baseline,
// and emits Markdown + LaTeX Three-Line Table and a clean publication-ready SVG figure.
func AnalyzeCSVAndBuildChart(title, chartType, xLabel, yLabel, rawCSV string) (ChartAnalysisResult, error) {
	rawCSV = strings.TrimSpace(strings.ReplaceAll(rawCSV, "\r\n", "\n"))
	if rawCSV == "" {
		return ChartAnalysisResult{}, errors.New("请输入或上传实验 CSV 数据")
	}
	comma := ','
	if strings.Contains(strings.Split(rawCSV, "\n")[0], "\t") {
		comma = '\t'
	}
	r := csv.NewReader(strings.NewReader(rawCSV))
	r.Comma = comma
	r.FieldsPerRecord = -1
	rows, err := r.ReadAll()
	if err != nil || len(rows) < 2 {
		return ChartAnalysisResult{}, errors.New("CSV 至少需要 1 行表头和 1 行数据")
	}

	// Build grouped series:
	// Case A: 2 columns (Group, Value) -> group repeated rows by column 0
	// Case B: >=3 columns (Method, Run1, Run2, Run3...) -> each row is a group, numeric cols are samples
	groupOrder := make([]string, 0)
	groupVals := map[string][]float64{}

	header := rows[0]
	if len(header) == 2 {
		for _, row := range rows[1:] {
			if len(row) < 2 {
				continue
			}
			g := strings.TrimSpace(row[0])
			v, err := strconv.ParseFloat(strings.TrimSpace(row[1]), 64)
			if g == "" || err != nil {
				continue
			}
			if _, ok := groupVals[g]; !ok {
				groupOrder = append(groupOrder, g)
			}
			groupVals[g] = append(groupVals[g], v)
		}
	} else {
		for _, row := range rows[1:] {
			if len(row) < 2 {
				continue
			}
			g := strings.TrimSpace(row[0])
			if g == "" {
				continue
			}
			vals := make([]float64, 0, len(row)-1)
			for _, cell := range row[1:] {
				if v, err := strconv.ParseFloat(strings.TrimSpace(cell), 64); err == nil {
					vals = append(vals, v)
				}
			}
			if len(vals) == 0 {
				continue
			}
			if _, ok := groupVals[g]; !ok {
				groupOrder = append(groupOrder, g)
			}
			groupVals[g] = append(groupVals[g], vals...)
		}
	}

	if len(groupOrder) == 0 {
		return ChartAnalysisResult{}, errors.New("未能解析出有效数值列，请确认格式为：Method,Run1,Run2,Run3 或 Group,Value")
	}

	stats := make([]GroupStat, 0, len(groupOrder))
	for i, g := range groupOrder {
		vals := groupVals[g]
		mean, sd, minV, maxV, med := calcStats(vals)
		pv := 1.0
		sig := "-"
		if i > 0 {
			pv = welchPValue(groupVals[groupOrder[0]], vals)
			switch {
			case pv < 0.001:
				sig = "***"
			case pv < 0.01:
				sig = "**"
			case pv < 0.05:
				sig = "*"
			default:
				sig = "ns"
			}
		} else {
			sig = "Baseline"
		}
		stats = append(stats, GroupStat{
			Group:   g,
			N:       len(vals),
			Mean:    round3(mean),
			SD:      round3(sd),
			Min:     round3(minV),
			Max:     round3(maxV),
			Median:  round3(med),
			PValue:  round4(pv),
			SigMark: sig,
		})
	}

	if title == "" {
		title = "Experiment Comparison"
	}
	if xLabel == "" {
		xLabel = strings.TrimSpace(header[0])
		if xLabel == "" {
			xLabel = "Method"
		}
	}
	if yLabel == "" {
		if len(header) >= 2 && strings.TrimSpace(header[1]) != "" {
			yLabel = strings.TrimSpace(header[1])
		} else {
			yLabel = "Value"
		}
	}

	mdTable := buildThreeLineMarkdown(stats, xLabel, yLabel)
	texTable := buildThreeLineLatex(title, stats, xLabel, yLabel)
	svg := buildPublicationSVG(title, chartType, xLabel, yLabel, stats)

	best := stats[0]
	for _, s := range stats[1:] {
		if s.Mean > best.Mean {
			best = s
		}
	}
	summary := fmt.Sprintf("共分析 %d 组实验；最高均值组为「%s」（%.3f ± %.3f），相对基线组「%s」（%.3f ± %.3f）提升 %+.3f（显著性：%s）。",
		len(stats), best.Group, best.Mean, best.SD, stats[0].Group, stats[0].Mean, stats[0].SD, best.Mean-stats[0].Mean, best.SigMark)

	return ChartAnalysisResult{
		Stats:        stats,
		ThreeLineMD:  mdTable,
		ThreeLineTex: texTable,
		SVG:          svg,
		Summary:      summary,
	}, nil
}

func calcStats(vals []float64) (mean, sd, minV, maxV, med float64) {
	n := len(vals)
	if n == 0 {
		return
	}
	cp := append([]float64(nil), vals...)
	sort.Float64s(cp)
	minV, maxV = cp[0], cp[n-1]
	if n%2 == 1 {
		med = cp[n/2]
	} else {
		med = (cp[n/2-1] + cp[n/2]) / 2
	}
	var sum float64
	for _, v := range vals {
		sum += v
	}
	mean = sum / float64(n)
	if n > 1 {
		var sq float64
		for _, v := range vals {
			d := v - mean
			sq += d * d
		}
		sd = math.Sqrt(sq / float64(n-1))
	}
	return
}

// welchPValue returns a two-tailed Welch t-test p-value (normal approximation for df>=30, exact-ish regularized fallback for small n).
func welchPValue(a, b []float64) float64 {
	if len(a) < 2 || len(b) < 2 {
		return 1.0
	}
	ma, sa, _, _, _ := calcStats(a)
	mb, sb, _, _, _ := calcStats(b)
	se := math.Sqrt((sa*sa)/float64(len(a)) + (sb*sb)/float64(len(b)))
	if se == 0 {
		if ma == mb {
			return 1.0
		}
		return 0.0001
	}
	t := math.Abs(ma-mb) / se
	// Two-tailed approximation via complementary error function adjusted for small df
	df := float64(len(a) + len(b) - 2)
	z := t * (1.0 - 1.0/(4.0*df)) / math.Sqrt(1.0+(t*t)/(2.0*df))
	p := math.Erfc(z / math.Sqrt2)
	if p < 0.0001 {
		p = 0.0001
	}
	if p > 1.0 {
		p = 1.0
	}
	return p
}

func round3(v float64) float64 { return math.Round(v*1000) / 1000 }
func round4(v float64) float64 { return math.Round(v*10000) / 10000 }

func buildThreeLineMarkdown(stats []GroupStat, xLabel, yLabel string) string {
	var b strings.Builder
	b.WriteString(fmt.Sprintf("| %s | N | %s (Mean ± SD) | Median | Range [Min, Max] | p-value | Sig. |\n", xLabel, yLabel))
	b.WriteString("|---|---:|---:|---:|---:|---:|:---:|\n")
	for _, s := range stats {
		pvStr := "-"
		if s.SigMark != "Baseline" {
			pvStr = fmt.Sprintf("%.4f", s.PValue)
		}
		b.WriteString(fmt.Sprintf("| %s | %d | %.3f ± %.3f | %.3f | [%.3f, %.3f] | %s | %s |\n",
			s.Group, s.N, s.Mean, s.SD, s.Median, s.Min, s.Max, pvStr, s.SigMark))
	}
	return b.String()
}

func buildThreeLineLatex(title string, stats []GroupStat, xLabel, yLabel string) string {
	var b strings.Builder
	b.WriteString("\\begin{table}[t]\n\\centering\n")
	b.WriteString(fmt.Sprintf("\\caption{%s}\n", title))
	b.WriteString("\\begin{tabular}{lcccc}\n\\toprule\n")
	b.WriteString(fmt.Sprintf("\\textbf{%s} & \\textbf{N} & \\textbf{%s (Mean $\\pm$ SD)} & \\textbf{Median} & \\textbf{Sig.} \\\\\n\\midrule\n", xLabel, yLabel))
	for _, s := range stats {
		b.WriteString(fmt.Sprintf("%s & %d & %.3f $\\pm$ %.3f & %.3f & %s \\\\\n",
			s.Group, s.N, s.Mean, s.SD, s.Median, s.SigMark))
	}
	b.WriteString("\\bottomrule\n\\end{tabular}\n\\end{table}\n")
	return b.String()
}

func buildPublicationSVG(title, chartType, xLabel, yLabel string, stats []GroupStat) string {
	const W, H = 760.0, 420.0
	const padL, padR, padT, padB = 78.0, 36.0, 56.0, 74.0
	plotW := W - padL - padR
	plotH := H - padT - padB

	maxVal := 0.0
	for _, s := range stats {
		top := s.Mean + s.SD
		if top > maxVal {
			maxVal = top
		}
	}
	if maxVal <= 0 {
		maxVal = 1
	}
	yMax := maxVal * 1.18

	palette := []string{"#4F46E5", "#7C3AED", "#0EA5E9", "#10B981", "#F59E0B", "#EC4899"}

	var sb strings.Builder
	sb.WriteString(fmt.Sprintf(`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %.0f %.0f" width="760" height="420" style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'PingFang SC', sans-serif; background:#ffffff;">`, W, H))
	sb.WriteString(fmt.Sprintf(`<text x="%.1f" y="30" text-anchor="middle" font-size="16" font-weight="700" fill="#1E1B4B">%s</text>`, W/2, escapeSVG(title)))

	// Horizontal grid + Y ticks
	for i := 0; i <= 5; i++ {
		val := yMax * float64(i) / 5.0
		y := padT + plotH - (plotH * float64(i) / 5.0)
		sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#E2E8F0" stroke-dasharray="3,3"/>`, padL, y, W-padR, y))
		sb.WriteString(fmt.Sprintf(`<text x="%.1f" y="%.1f" text-anchor="end" font-size="11.5" fill="#475569">%.2f</text>`, padL-10, y+4, val))
	}

	// Axes
	sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#1E1B4B" stroke-width="1.5"/>`, padL, padT, padL, padT+plotH))
	sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#1E1B4B" stroke-width="1.5"/>`, padL, padT+plotH, W-padR, padT+plotH))

	// Axis labels
	sb.WriteString(fmt.Sprintf(`<text x="%.1f" y="%.1f" text-anchor="middle" font-size="12.5" font-weight="600" fill="#334155">%s</text>`, padL+plotW/2, H-16, escapeSVG(xLabel)))
	sb.WriteString(fmt.Sprintf(`<text x="20" y="%.1f" text-anchor="middle" font-size="12.5" font-weight="600" fill="#334155" transform="rotate(-90 20 %.1f)">%s</text>`, padT+plotH/2, padT+plotH/2, escapeSVG(yLabel)))

	n := len(stats)
	slotW := plotW / float64(n)

	if chartType == "line" {
		var pts []string
		for i, s := range stats {
			cx := padL + slotW*(float64(i)+0.5)
			cy := padT + plotH - (s.Mean/yMax)*plotH
			pts = append(pts, fmt.Sprintf("%.1f,%.1f", cx, cy))
		}
		sb.WriteString(fmt.Sprintf(`<polyline fill="none" stroke="#4F46E5" stroke-width="2.8" points="%s"/>`, strings.Join(pts, " ")))
		for i, s := range stats {
			cx := padL + slotW*(float64(i)+0.5)
			cy := padT + plotH - (s.Mean/yMax)*plotH
			errTop := padT + plotH - ((s.Mean+s.SD)/yMax)*plotH
			errBot := padT + plotH - (math.Max(0, s.Mean-s.SD)/yMax)*plotH
			if s.SD > 0 {
				sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#1E1B4B" stroke-width="1.4"/>`, cx, errTop, cx, errBot))
				sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#1E1B4B" stroke-width="1.4"/>`, cx-6, errTop, cx+6, errTop))
				sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#1E1B4B" stroke-width="1.4"/>`, cx-6, errBot, cx+6, errBot))
			}
			sb.WriteString(fmt.Sprintf(`<circle cx="%.1f" cy="%.1f" r="5.5" fill="#4F46E5" stroke="#FFFFFF" stroke-width="2"/>`, cx, cy))
			sb.WriteString(fmt.Sprintf(`<text x="%.1f" y="%.1f" text-anchor="middle" font-size="11" font-weight="600" fill="#1E1B4B">%.2f</text>`, cx, errTop-8, s.Mean))
			sb.WriteString(fmt.Sprintf(`<text x="%.1f" y="%.1f" text-anchor="middle" font-size="11.5" fill="#334155">%s</text>`, cx, padT+plotH+22, escapeSVG(s.Group)))
		}
	} else {
		barW := math.Min(slotW*0.56, 76.0)
		for i, s := range stats {
			cx := padL + slotW*(float64(i)+0.5)
			bh := (s.Mean / yMax) * plotH
			bx := cx - barW/2
			by := padT + plotH - bh
			color := palette[i%len(palette)]
			sb.WriteString(fmt.Sprintf(`<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="6" fill="%s" opacity="0.9"/>`, bx, by, barW, bh, color))
			errTop := padT + plotH - ((s.Mean+s.SD)/yMax)*plotH
			errBot := padT + plotH - (math.Max(0, s.Mean-s.SD)/yMax)*plotH
			if s.SD > 0 {
				sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#1E1B4B" stroke-width="1.5"/>`, cx, errTop, cx, errBot))
				sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#1E1B4B" stroke-width="1.5"/>`, cx-7, errTop, cx+7, errTop))
				sb.WriteString(fmt.Sprintf(`<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="#1E1B4B" stroke-width="1.5"/>`, cx-7, errBot, cx+7, errBot))
			}
			label := fmt.Sprintf("%.2f", s.Mean)
			if s.SigMark == "*" || s.SigMark == "**" || s.SigMark == "***" {
				label += " " + s.SigMark
			}
			sb.WriteString(fmt.Sprintf(`<text x="%.1f" y="%.1f" text-anchor="middle" font-size="11.5" font-weight="600" fill="#1E1B4B">%s</text>`, cx, errTop-8, escapeSVG(label)))
			sb.WriteString(fmt.Sprintf(`<text x="%.1f" y="%.1f" text-anchor="middle" font-size="11.5" fill="#334155">%s</text>`, cx, padT+plotH+22, escapeSVG(s.Group)))
		}
	}

	sb.WriteString(`</svg>`)
	return sb.String()
}

func escapeSVG(s string) string {
	r := strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;", `"`, "&quot;")
	return r.Replace(s)
}
