package academic

import (
	"fmt"
	"regexp"
	"strings"
)

// ParseCNKI parses Chinese CNKI exports in NoteExpress ({Title}: ...), RefWorks (RT / T1 / A1 / JF / YR),
// and EndNote Tagged (%0 / %T / %A / %J / %D) formats.
func ParseCNKI(raw string) []ImportedPaper {
	text := strings.ReplaceAll(raw, "\r\n", "\n")
	if strings.Contains(text, "{Title}:") || strings.Contains(text, "{Author}:") || strings.Contains(text, "{Reference Type}:") {
		return parseNoteExpress(text)
	}
	if strings.Contains(text, "\n%T ") || strings.HasPrefix(strings.TrimSpace(text), "%0 ") || strings.HasPrefix(strings.TrimSpace(text), "%T ") {
		return parseEndNoteTagged(text)
	}
	if strings.Contains(text, "\nT1 ") || strings.HasPrefix(strings.TrimSpace(text), "RT ") || strings.HasPrefix(strings.TrimSpace(text), "T1 ") {
		return parseRefWorks(text)
	}
	return nil
}

// ParseAnyCitations auto-detects BibTeX, RIS, CNKI NoteExpress, CNKI RefWorks, and EndNote Tagged formats.
func ParseAnyCitations(raw string) []ImportedPaper {
	if items := ParseCNKI(raw); len(items) > 0 {
		return items
	}
	if items := ParseBibTeX(raw); len(items) > 0 {
		return items
	}
	return ParseRIS(raw)
}

func parseNoteExpress(text string) []ImportedPaper {
	var out []ImportedPaper
	var title, venue, year, abs, doi, refType, keywords string
	var authors []string
	flush := func() {
		if strings.TrimSpace(title) == "" {
			return
		}
		ay := formatAuthorsYear(strings.Join(authors, " and "), year)
		tags := keywords
		if tags == "" {
			tags = venue
		}
		if refType != "" && !strings.Contains(tags, refType) {
			if tags != "" {
				tags += "," + refType
			} else {
				tags = refType
			}
		}
		out = append(out, ImportedPaper{
			Title:       strings.TrimSpace(title),
			AuthorsYear: ay,
			BibTeXKey:   sanitizeCNKIKey(authors, year, len(out)+1),
			Venue:       strings.TrimSpace(venue),
			Abstract:    strings.TrimSpace(abs),
			DOI:         strings.TrimSpace(doi),
			Tags:        strings.TrimSpace(tags),
		})
		title, venue, year, abs, doi, refType, keywords = "", "", "", "", "", "", ""
		authors = nil
	}
	for _, rawLine := range strings.Split(text, "\n") {
		line := strings.TrimSpace(rawLine)
		if line == "" {
			continue
		}
		if strings.HasPrefix(line, "{Reference Type}:") {
			flush()
			refType = strings.TrimSpace(strings.TrimPrefix(line, "{Reference Type}:"))
			continue
		}
		idx := strings.Index(line, "}:")
		if !strings.HasPrefix(line, "{") || idx <= 1 {
			continue
		}
		k := strings.ToLower(strings.TrimSpace(line[1:idx]))
		v := strings.TrimSpace(line[idx+2:])
		switch k {
		case "title":
			title = v
		case "author":
			for _, a := range strings.FieldsFunc(v, func(r rune) bool { return r == ';' || r == '；' }) {
				if t := strings.TrimSpace(a); t != "" {
					authors = append(authors, t)
				}
			}
		case "journal", "secondary title", "publisher":
			if venue == "" {
				venue = v
			}
		case "year":
			if len(v) >= 4 {
				year = v[:4]
			}
		case "abstract":
			abs = v
		case "doi":
			doi = v
		case "keywords":
			keywords = strings.ReplaceAll(v, ";", ",")
		}
	}
	flush()
	return out
}

func parseRefWorks(text string) []ImportedPaper {
	var out []ImportedPaper
	var title, venue, year, abs, doi, refType, keywords string
	var authors []string
	flush := func() {
		if strings.TrimSpace(title) == "" {
			return
		}
		ay := formatAuthorsYear(strings.Join(authors, " and "), year)
		tags := keywords
		if tags == "" {
			tags = venue
		}
		if refType != "" && tags == "" {
			tags = refType
		}
		out = append(out, ImportedPaper{
			Title:       strings.TrimSpace(title),
			AuthorsYear: ay,
			BibTeXKey:   sanitizeCNKIKey(authors, year, len(out)+1),
			Venue:       strings.TrimSpace(venue),
			Abstract:    strings.TrimSpace(abs),
			DOI:         strings.TrimSpace(doi),
			Tags:        strings.TrimSpace(tags),
		})
		title, venue, year, abs, doi, refType, keywords = "", "", "", "", "", "", ""
		authors = nil
	}
	for _, rawLine := range strings.Split(text, "\n") {
		line := strings.TrimSpace(rawLine)
		if line == "" {
			flush()
			continue
		}
		if len(line) < 3 || line[2] != ' ' {
			continue
		}
		tag := line[:2]
		val := strings.TrimSpace(line[3:])
		switch tag {
		case "RT":
			if title != "" {
				flush()
			}
			refType = val
		case "T1":
			title = val
		case "A1":
			for _, a := range strings.FieldsFunc(val, func(r rune) bool { return r == ';' || r == '；' }) {
				if t := strings.TrimSpace(a); t != "" {
					authors = append(authors, t)
				}
			}
		case "JF", "T2", "PB":
			if venue == "" {
				venue = val
			}
		case "YR":
			if len(val) >= 4 {
				year = val[:4]
			}
		case "AB":
			abs = val
		case "DO":
			doi = val
		case "K1":
			if keywords != "" {
				keywords += "," + val
			} else {
				keywords = val
			}
		}
	}
	flush()
	return out
}

func parseEndNoteTagged(text string) []ImportedPaper {
	var out []ImportedPaper
	var title, venue, year, abs, doi, refType, keywords string
	var authors []string
	flush := func() {
		if strings.TrimSpace(title) == "" {
			return
		}
		ay := formatAuthorsYear(strings.Join(authors, " and "), year)
		tags := keywords
		if tags == "" {
			tags = venue
		}
		if refType != "" && !strings.Contains(tags, refType) {
			if tags != "" {
				tags += "," + refType
			} else {
				tags = refType
			}
		}
		out = append(out, ImportedPaper{
			Title:       strings.TrimSpace(title),
			AuthorsYear: ay,
			BibTeXKey:   sanitizeCNKIKey(authors, year, len(out)+1),
			Venue:       strings.TrimSpace(venue),
			Abstract:    strings.TrimSpace(abs),
			DOI:         strings.TrimSpace(doi),
			Tags:        strings.TrimSpace(tags),
		})
		title, venue, year, abs, doi, refType, keywords = "", "", "", "", "", "", ""
		authors = nil
	}
	for _, rawLine := range strings.Split(text, "\n") {
		line := strings.TrimSpace(rawLine)
		if line == "" {
			continue
		}
		if strings.HasPrefix(line, "%0 ") {
			flush()
			refType = strings.TrimSpace(line[3:])
			continue
		}
		if len(line) < 3 || line[0] != '%' || line[2] != ' ' {
			continue
		}
		val := strings.TrimSpace(line[3:])
		switch line[:2] {
		case "%T":
			title = val
		case "%A":
			authors = append(authors, val)
		case "%J", "%B", "%I":
			if venue == "" {
				venue = val
			}
		case "%D":
			if len(val) >= 4 {
				year = val[:4]
			}
		case "%X":
			abs = val
		case "%R":
			doi = val
		case "%K":
			keywords = strings.ReplaceAll(val, ";", ",")
		}
	}
	flush()
	return out
}

func sanitizeCNKIKey(authors []string, year string, idx int) string {
	joined := strings.Join(authors, " ")
	ascii := regexp.MustCompile(`[^a-zA-Z]`).ReplaceAllString(joined, "")
	if len(ascii) > 8 {
		ascii = ascii[:8]
	}
	if ascii == "" {
		ascii = fmt.Sprintf("cnki%d", idx)
	}
	if year == "" {
		year = "2026"
	}
	return strings.ToLower(ascii) + year
}

var year4Re = regexp.MustCompile(`\b(19|20)\d{2}\b`)

// FormatGBT7714 formats a reading matrix entry into standard Chinese GB/T 7714-2015 reference syntax:
// e.g. "张三, 李四. 基于大模型的学术核验研究[J]. 软件学报, 2025."
func FormatGBT7714(authorsYear, title, tagsOrVenue, bibKey string) string {
	year := year4Re.FindString(authorsYear)
	authors := strings.TrimSpace(authorsYear)
	if year != "" {
		authors = strings.TrimSpace(strings.TrimRight(strings.ReplaceAll(authors, year, ""), ",， ·-()（）"))
	}
	if authors == "" {
		authors = "佚名"
	}
	if year == "" {
		year = "2026"
	}

	// Infer document type marker per GB/T 7714-2015: [J] 期刊 / [D] 学位论文 / [C] 会议 / [M] 专著
	lower := strings.ToLower(tagsOrVenue + " " + title)
	docType := "J"
	switch {
	case strings.Contains(lower, "thesis") || strings.Contains(lower, "dissertation") || strings.Contains(lower, "硕士") || strings.Contains(lower, "博士"):
		docType = "D"
	case strings.Contains(lower, "proc") || strings.Contains(lower, "conf") || strings.Contains(lower, "neurips") || strings.Contains(lower, "icml") || strings.Contains(lower, "acl") || strings.Contains(lower, "cvpr") || strings.Contains(lower, "会议"):
		docType = "C"
	case strings.Contains(lower, "book") || strings.Contains(lower, "press") || strings.Contains(lower, "出版社"):
		docType = "M"
	}

	venue := ""
	if strings.TrimSpace(tagsOrVenue) != "" {
		parts := strings.Split(tagsOrVenue, ",")
		for _, p := range parts {
			t := strings.TrimSpace(p)
			if t != "" && !strings.EqualFold(t, "pdf-import") && !strings.EqualFold(t, "doi-import") && !strings.EqualFold(t, "bibtex") {
				venue = t
				break
			}
		}
	}
	if venue != "" {
		return fmt.Sprintf("%s. %s[%s]. %s, %s. (@%s)", authors, strings.TrimSpace(title), docType, venue, year, bibKey)
	}
	return fmt.Sprintf("%s. %s[%s]. %s. (@%s)", authors, strings.TrimSpace(title), docType, year, bibKey)
}

// FormatIEEE formats a reading matrix entry into IEEE-style reference syntax:
// e.g. `Zhang San, Li Si, "Title," Venue, 2025. (@key)`
func FormatIEEE(authorsYear, title, tagsOrVenue, bibKey string) string {
	year := year4Re.FindString(authorsYear)
	authors := strings.TrimSpace(authorsYear)
	if year != "" {
		authors = strings.TrimSpace(strings.TrimRight(strings.ReplaceAll(authors, year, ""), ",， ·-()（）"))
	}
	if authors == "" {
		authors = "Anon."
	}
	if year == "" {
		year = "2026"
	}
	venue := ""
	for _, p := range strings.Split(tagsOrVenue, ",") {
		t := strings.TrimSpace(p)
		if t != "" && !strings.EqualFold(t, "pdf-import") && !strings.EqualFold(t, "doi-import") && !strings.EqualFold(t, "bibtex") {
			venue = t
			break
		}
	}
	if venue != "" {
		return fmt.Sprintf("%s, \"%s,\" %s, %s. (@%s)", authors, strings.TrimSpace(title), venue, year, bibKey)
	}
	return fmt.Sprintf("%s, \"%s,\" %s. (@%s)", authors, strings.TrimSpace(title), year, bibKey)
}
