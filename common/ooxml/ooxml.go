package ooxml

import (
	"archive/zip"
	"bytes"
	"encoding/xml"
	"fmt"
	"strings"
)

// =============================================================================
// Native OOXML (.docx & .pptx) Generators — Zero External Dependencies
// =============================================================================

type DocxSection struct {
	Title  string
	BodyMD string
}

type DocxChartImage struct {
	ID          uint64
	Title       string
	PNG         []byte
	ThreeLineMD string
}

type DocxDocument struct {
	Title      string
	Subtitle   string
	Sections   []DocxSection
	References []string
	// ReferencesUnnumbered=true 时（APA/MLA/Chicago 作者-年份制）参考文献条目不加 [n] 序号
	ReferencesUnnumbered bool
	Charts               map[uint64]DocxChartImage
}

type mediaTracker struct {
	nextRelNum int
	figNum     int
	eqNum      int
	mediaFiles map[string][]byte // e.g. "media/chart_1.png" -> PNG bytes
	rels       []struct {
		RelID  string
		Target string
	}
}

func newMediaTracker(startRel int) *mediaTracker {
	return &mediaTracker{
		nextRelNum: startRel,
		mediaFiles: map[string][]byte{},
	}
}

func (m *mediaTracker) addPNG(chartID uint64, pngBytes []byte) string {
	relID := fmt.Sprintf("rIdImg%d", m.nextRelNum)
	m.nextRelNum++
	target := fmt.Sprintf("media/chart_%d_%d.png", chartID, m.nextRelNum)
	m.mediaFiles[target] = pngBytes
	m.rels = append(m.rels, struct {
		RelID  string
		Target string
	}{RelID: relID, Target: target})
	return relID
}

func xmlEsc(s string) string {
	var b bytes.Buffer
	_ = xml.EscapeText(&b, []byte(s))
	return b.String()
}

// BuildDocx creates a Microsoft Word (.docx) file formatted for academic manuscripts
// (SimSun / Times New Roman, clean headings, 1.5 line spacing, Markdown table -> Word Three-Line Table).
func BuildDocx(doc DocxDocument) ([]byte, error) {
	var buf bytes.Buffer
	zw := zip.NewWriter(&buf)

	addFile := func(name, content string) error {
		w, err := zw.Create(name)
		if err != nil {
			return err
		}
		_, err = w.Write([]byte(content))
		return err
	}

	if err := addFile("[Content_Types].xml", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Default Extension="png" ContentType="image/png"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
  <Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
</Types>`); err != nil {
		return nil, err
	}

	if err := addFile("_rels/.rels", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>`); err != nil {
		return nil, err
	}

	tracker := newMediaTracker(10)

	if err := addFile("word/styles.xml", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:docDefaults>
    <w:rPrDefault><w:rPr>
      <w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman" w:eastAsia="SimSun"/>
      <w:sz w:val="24"/><w:szCs w:val="24"/>
    </w:rPr></w:rPrDefault>
    <w:pPrDefault><w:pPr><w:spacing w:line="360" w:lineRule="auto" w:after="120"/></w:pPr></w:pPrDefault>
  </w:docDefaults>
  <w:style w:type="paragraph" w:styleId="Title">
    <w:name w:val="Title"/>
    <w:pPr><w:jc w:val="center"/><w:spacing w:before="240" w:after="200"/></w:pPr>
    <w:rPr><w:rFonts w:ascii="Times New Roman" w:eastAsia="SimHei"/><w:b/><w:color w:val="1E1B4B"/><w:sz w:val="36"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading1">
    <w:name w:val="heading 1"/>
    <w:pPr><w:spacing w:before="280" w:after="140"/><w:keepNext/></w:pPr>
    <w:rPr><w:rFonts w:ascii="Times New Roman" w:eastAsia="SimHei"/><w:b/><w:color w:val="312E81"/><w:sz w:val="30"/></w:rPr>
  </w:style>
  <w:style w:type="paragraph" w:styleId="Heading2">
    <w:name w:val="heading 2"/>
    <w:pPr><w:spacing w:before="200" w:after="100"/><w:keepNext/></w:pPr>
    <w:rPr><w:rFonts w:ascii="Times New Roman" w:eastAsia="SimHei"/><w:b/><w:sz w:val="26"/></w:rPr>
  </w:style>
</w:styles>`); err != nil {
		return nil, err
	}

	var body strings.Builder
	// Title & subtitle
	body.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr><w:r><w:t>%s</w:t></w:r></w:p>`, xmlEsc(doc.Title)))
	if strings.TrimSpace(doc.Subtitle) != "" {
		body.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="280"/></w:pPr><w:r><w:rPr><w:color w:val="64748B"/><w:sz w:val="21"/></w:rPr><w:t>%s</w:t></w:r></w:p>`, xmlEsc(doc.Subtitle)))
	}

	for _, sec := range doc.Sections {
		body.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>%s</w:t></w:r></w:p>`, xmlEsc(sec.Title)))
		if strings.TrimSpace(sec.BodyMD) == "" {
			body.WriteString(`<w:p><w:r><w:rPr><w:i/><w:color w:val="94A3B8"/></w:rPr><w:t>（待撰写）</w:t></w:r></w:p>`)
			continue
		}
		renderMarkdownToWordWithMedia(&body, sec.BodyMD, doc.Charts, tracker)
	}

	if len(doc.References) > 0 {
		body.WriteString(`<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>参考文献 (References)</w:t></w:r></w:p>`)
		for i, ref := range doc.References {
			line := fmt.Sprintf("[%d] %s", i+1, ref)
			if doc.ReferencesUnnumbered {
				line = ref
			}
			body.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:ind w:left="420" w:hanging="420"/><w:spacing w:line="300" w:after="80"/></w:pPr><w:r><w:rPr><w:sz w:val="21"/></w:rPr><w:t>%s</w:t></w:r></w:p>`, xmlEsc(line)))
		}
	}

	var relsXML strings.Builder
	relsXML.WriteString(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>`)
	for _, r := range tracker.rels {
		relsXML.WriteString(fmt.Sprintf(`
  <Relationship Id="%s" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="%s"/>`, r.RelID, r.Target))
	}
	relsXML.WriteString(`
</Relationships>`)
	if err := addFile("word/_rels/document.xml.rels", relsXML.String()); err != nil {
		return nil, err
	}
	for target, pngBytes := range tracker.mediaFiles {
		w, err := zw.Create("word/" + target)
		if err != nil {
			return nil, err
		}
		if _, err := w.Write(pngBytes); err != nil {
			return nil, err
		}
	}

	docXML := fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">
  <w:body>
    %s
    <w:sectPr>
      <w:pgSz w:w="11906" w:h="16838"/>
      <w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/>
    </w:sectPr>
  </w:body>
</w:document>`, body.String())

	if err := addFile("word/document.xml", docXML); err != nil {
		return nil, err
	}
	if err := zw.Close(); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

func renderMarkdownToWord(b *strings.Builder, md string) {
	renderMarkdownToWordWithMedia(b, md, nil, nil)
}

func renderMarkdownToWordWithMedia(b *strings.Builder, md string, charts map[uint64]DocxChartImage, tracker *mediaTracker) {
	lines := strings.Split(strings.ReplaceAll(md, "\r\n", "\n"), "\n")
	for i := 0; i < len(lines); i++ {
		line := strings.TrimSpace(lines[i])
		if line == "" {
			continue
		}
		// Embedded academic chart token: [[chart:12]] or ![caption](chart:12)
		if chartID := parseChartToken(line); chartID > 0 && charts != nil && tracker != nil {
			if ch, ok := charts[chartID]; ok && len(ch.PNG) > 0 {
				tracker.figNum++
				relID := tracker.addPNG(chartID, ch.PNG)
				writeWordInlinePNG(b, relID, tracker.figNum, ch.Title)
				if strings.TrimSpace(ch.ThreeLineMD) != "" {
					renderMarkdownToWordWithMedia(b, ch.ThreeLineMD, nil, nil)
				}
				continue
			}
		}
		// Display math equation block: $$ ... $$
		if strings.HasPrefix(line, "$$") {
			eqText := strings.TrimSpace(strings.TrimPrefix(line, "$$"))
			if strings.HasSuffix(eqText, "$$") {
				eqText = strings.TrimSpace(strings.TrimSuffix(eqText, "$$"))
			} else {
				var eqParts []string
				if eqText != "" {
					eqParts = append(eqParts, eqText)
				}
				for i+1 < len(lines) {
					i++
					nxt := strings.TrimSpace(lines[i])
					if strings.HasSuffix(nxt, "$$") {
						if bodyPart := strings.TrimSpace(strings.TrimSuffix(nxt, "$$")); bodyPart != "" {
							eqParts = append(eqParts, bodyPart)
						}
						break
					}
					eqParts = append(eqParts, nxt)
				}
				eqText = strings.Join(eqParts, " ")
			}
			eqNo := 1
			if tracker != nil {
				tracker.eqNum++
				eqNo = tracker.eqNum
			}
			writeWordEquationParagraph(b, eqText, eqNo)
			continue
		}
		// Markdown table block -> Word Three-Line Table
		if strings.HasPrefix(line, "|") && strings.HasSuffix(line, "|") {
			var rows [][]string
			for i < len(lines) {
				tl := strings.TrimSpace(lines[i])
				if !(strings.HasPrefix(tl, "|") && strings.HasSuffix(tl, "|")) {
					i--
					break
				}
				inner := strings.Trim(tl, "|")
				cells := strings.Split(inner, "|")
				isSep := true
				for k := range cells {
					cells[k] = strings.TrimSpace(cells[k])
					cleaned := strings.Trim(cells[k], "-: ")
					if cleaned != "" {
						isSep = false
					}
				}
				if !isSep {
					rows = append(rows, cells)
				}
				i++
			}
			if len(rows) > 0 {
				writeWordThreeLineTable(b, rows)
			}
			continue
		}

		if strings.HasPrefix(line, "### ") {
			b.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr><w:r><w:t>%s</w:t></w:r></w:p>`, xmlEsc(strings.TrimPrefix(line, "### "))))
			continue
		}
		if strings.HasPrefix(line, "## ") {
			b.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr><w:r><w:t>%s</w:t></w:r></w:p>`, xmlEsc(strings.TrimPrefix(line, "## "))))
			continue
		}
		if strings.HasPrefix(line, "- ") || strings.HasPrefix(line, "* ") {
			b.WriteString(`<w:p><w:pPr><w:ind w:left="420" w:hanging="240"/></w:pPr><w:r><w:t xml:space="preserve">• </w:t></w:r>`)
			writeInlineBoldRuns(b, strings.TrimSpace(line[2:]))
			b.WriteString(`</w:p>`)
			continue
		}
		if strings.HasPrefix(line, "> ") {
			b.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:ind w:left="420"/><w:pBdr><w:left w:val="single" w:sz="12" w:space="8" w:color="6366F1"/></w:pBdr></w:pPr><w:r><w:rPr><w:color w:val="475569"/></w:rPr><w:t>%s</w:t></w:r></w:p>`, xmlEsc(strings.TrimPrefix(line, "> "))))
			continue
		}
		b.WriteString(`<w:p><w:pPr><w:ind w:firstLine="480"/></w:pPr>`)
		writeInlineBoldRuns(b, line)
		b.WriteString(`</w:p>`)
	}
}

func writeInlineBoldRuns(b *strings.Builder, text string) {
	parts := strings.Split(text, "**")
	for idx, p := range parts {
		if p == "" {
			continue
		}
		if idx%2 == 1 {
			b.WriteString(fmt.Sprintf(`<w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">%s</w:t></w:r>`, xmlEsc(p)))
		} else {
			b.WriteString(fmt.Sprintf(`<w:r><w:t xml:space="preserve">%s</w:t></w:r>`, xmlEsc(p)))
		}
	}
}

func writeWordThreeLineTable(b *strings.Builder, rows [][]string) {
	b.WriteString(`<w:tbl><w:tblPr><w:tblW w:w="9000" w:type="dxa"/><w:tblBorders>
<w:top w:val="single" w:sz="12" w:color="1E1B4B"/>
<w:bottom w:val="single" w:sz="12" w:color="1E1B4B"/>
<w:left w:val="none"/><w:right w:val="none"/><w:insideV w:val="none"/><w:insideH w:val="none"/>
</w:tblBorders></w:tblPr>`)
	for rIdx, row := range rows {
		b.WriteString(`<w:tr>`)
		for _, cell := range row {
			b.WriteString(`<w:tc><w:tcPr>`)
			if rIdx == 0 {
				b.WriteString(`<w:tcBorders><w:bottom w:val="single" w:sz="6" w:color="1E1B4B"/></w:tcBorders>`)
			}
			b.WriteString(`</w:tcPr><w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="60" w:after="60"/></w:pPr><w:r>`)
			if rIdx == 0 {
				b.WriteString(`<w:rPr><w:b/><w:sz w:val="20"/></w:rPr>`)
			} else {
				b.WriteString(`<w:rPr><w:sz w:val="20"/></w:rPr>`)
			}
			b.WriteString(fmt.Sprintf(`<w:t>%s</w:t></w:r></w:p></w:tc>`, xmlEsc(cell)))
		}
		b.WriteString(`</w:tr>`)
	}
	b.WriteString(`</w:tbl>`)
}

// =============================================================================
// Native PowerPoint (.pptx) 16:9 Generator with Embedded Speaker Notes
// =============================================================================

type PptxSlide struct {
	Title   string
	Bullets []string
	Notes   string
}

type PptxDeck struct {
	Title    string
	Subtitle string
	Author   string
	Slides   []PptxSlide
}

// ParseOutlineToSlides splits a Markdown outline (## Slide N / ### Heading + bullet list)
// and optional speaker script into structured slides for BuildPptx.
func ParseOutlineToSlides(title, subtitle, outlineMD, scriptMD string) PptxDeck {
	deck := PptxDeck{Title: title, Subtitle: subtitle, Author: "AIRS AI Research Studio"}
	lines := strings.Split(strings.ReplaceAll(outlineMD, "\r\n", "\n"), "\n")

	var cur *PptxSlide
	for _, raw := range lines {
		l := strings.TrimSpace(raw)
		if l == "" {
			continue
		}
		if strings.HasPrefix(l, "## ") || strings.HasPrefix(l, "### ") {
			if cur != nil {
				deck.Slides = append(deck.Slides, *cur)
			}
			heading := strings.TrimSpace(strings.TrimLeft(l, "# "))
			cur = &PptxSlide{Title: heading}
			continue
		}
		if strings.HasPrefix(l, "# ") {
			if deck.Title == "" {
				deck.Title = strings.TrimSpace(strings.TrimPrefix(l, "# "))
			}
			continue
		}
		if cur == nil {
			cur = &PptxSlide{Title: "核心内容"}
		}
		bullet := strings.TrimSpace(strings.TrimLeft(l, "-*• "))
		bullet = strings.ReplaceAll(bullet, "**", "")
		if bullet != "" {
			cur.Bullets = append(cur.Bullets, bullet)
		}
	}
	if cur != nil {
		deck.Slides = append(deck.Slides, *cur)
	}
	if len(deck.Slides) == 0 {
		deck.Slides = append(deck.Slides, PptxSlide{
			Title:   "研究汇报要点",
			Bullets: []string{"研究背景与核心问题", "方法设计与关键创新", "实验结果与下一步计划"},
		})
	}

	// Attach speaker script chunks to slide notes
	scriptParas := make([]string, 0)
	for _, p := range strings.Split(strings.ReplaceAll(scriptMD, "\r\n", "\n"), "\n\n") {
		p = strings.TrimSpace(p)
		if p != "" {
			scriptParas = append(scriptParas, p)
		}
	}
	for i := range deck.Slides {
		if i < len(scriptParas) {
			deck.Slides[i].Notes = scriptParas[i]
		} else if len(scriptParas) > 0 && i == len(deck.Slides)-1 {
			deck.Slides[i].Notes = strings.Join(scriptParas[minInt(i, len(scriptParas)-1):], "\n")
		}
	}
	return deck
}

func minInt(a, b int) int {
	if a < b {
		return a
	}
	return b
}

// BuildPptx generates a 16:9 widescreen native .pptx file styled in AIRS violet-indigo.
func BuildPptx(deck PptxDeck) ([]byte, error) {
	var buf bytes.Buffer
	zw := zip.NewWriter(&buf)
	add := func(name, content string) error {
		w, err := zw.Create(name)
		if err != nil {
			return err
		}
		_, err = w.Write([]byte(content))
		return err
	}

	// Total slides = 1 cover + N content slides
	totalSlides := 1 + len(deck.Slides)

	// 1. [Content_Types].xml
	var ct strings.Builder
	ct.WriteString(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>
  <Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/>
  <Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/>
  <Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>`)
	for i := 1; i <= totalSlides; i++ {
		ct.WriteString(fmt.Sprintf(`
  <Override PartName="/ppt/slides/slide%d.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/>
  <Override PartName="/ppt/notesSlides/notesSlide%d.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.notesSlide+xml"/>`, i, i))
	}
	ct.WriteString("\n</Types>")
	if err := add("[Content_Types].xml", ct.String()); err != nil {
		return nil, err
	}

	// 2. _rels/.rels
	if err := add("_rels/.rels", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/>
</Relationships>`); err != nil {
		return nil, err
	}

	// 3. ppt/presentation.xml & ppt/_rels/presentation.xml.rels
	var sldIdLst strings.Builder
	var presRels strings.Builder
	presRels.WriteString(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="slideMasters/slideMaster1.xml"/>`)
	for i := 1; i <= totalSlides; i++ {
		rId := fmt.Sprintf("rId%d", i+1)
		sldIdLst.WriteString(fmt.Sprintf(`<p:sldId id="%d" r:id="%s"/>`, 255+i, rId))
		presRels.WriteString(fmt.Sprintf(`
  <Relationship Id="%s" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide%d.xml"/>`, rId, i))
	}
	presRels.WriteString("\n</Relationships>")

	presXML := fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<p:presentation xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
                xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
                xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">
  <p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>
  <p:sldIdLst>%s</p:sldIdLst>
  <p:sldSz cx="12192000" cy="6858000"/>
  <p:notesSz cx="6858000" cy="9144000"/>
</p:presentation>`, sldIdLst.String())
	if err := add("ppt/presentation.xml", presXML); err != nil {
		return nil, err
	}
	if err := add("ppt/_rels/presentation.xml.rels", presRels.String()); err != nil {
		return nil, err
	}

	// 4. Minimal SlideMaster, SlideLayout, Theme
	if err := add("ppt/slideMasters/slideMaster1.xml", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<p:sldMaster xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
             xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
             xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">
  <p:cSld><p:spTree>
    <p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>
    <p:grpSpPr/>
  </p:spTree></p:cSld>
  <p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>
  <p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst>
</p:sldMaster>`); err != nil {
		return nil, err
	}
	if err := add("ppt/slideMasters/_rels/slideMaster1.xml.rels", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="../theme/theme1.xml"/>
</Relationships>`); err != nil {
		return nil, err
	}
	if err := add("ppt/slideLayouts/slideLayout1.xml", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<p:sldLayout xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
             xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
             xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" type="blank">
  <p:cSld><p:spTree>
    <p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>
    <p:grpSpPr/>
  </p:spTree></p:cSld>
</p:sldLayout>`); err != nil {
		return nil, err
	}
	if err := add("ppt/slideLayouts/_rels/slideLayout1.xml.rels", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="../slideMasters/slideMaster1.xml"/>
</Relationships>`); err != nil {
		return nil, err
	}
	if err := add("ppt/theme/theme1.xml", `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="AIRS Theme">
  <a:themeElements>
    <a:clrScheme name="AIRS">
      <a:dk1><a:srgbClr val="1E1B4B"/></a:dk1><a:lt1><a:srgbClr val="FFFFFF"/></a:lt1>
      <a:dk2><a:srgbClr val="312E81"/></a:dk2><a:lt2><a:srgbClr val="F5F3FF"/></a:lt2>
      <a:accent1><a:srgbClr val="4F46E5"/></a:accent1><a:accent2><a:srgbClr val="6366F1"/></a:accent2>
      <a:accent3><a:srgbClr val="7C3AED"/></a:accent3><a:accent4><a:srgbClr val="0EA5E9"/></a:accent4>
      <a:accent5><a:srgbClr val="10B981"/></a:accent5><a:accent6><a:srgbClr val="F59E0B"/></a:accent6>
      <a:hlink><a:srgbClr val="4F46E5"/></a:hlink><a:folHlink><a:srgbClr val="7C3AED"/></a:folHlink>
    </a:clrScheme>
    <a:fontScheme name="AIRS"><a:majorFont><a:latin typeface="Microsoft YaHei"/><a:ea typeface="Microsoft YaHei"/><a:cs typeface="Microsoft YaHei"/></a:majorFont><a:minorFont><a:latin typeface="Microsoft YaHei"/><a:ea typeface="Microsoft YaHei"/><a:cs typeface="Microsoft YaHei"/></a:minorFont></a:fontScheme>
    <a:fmtScheme name="AIRS"><a:fillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:fillStyleLst><a:lnStyleLst><a:ln w="9525"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln></a:lnStyleLst><a:effectStyleLst><a:effectStyle><a:effectLst/></a:effectStyle></a:effectStyleLst><a:bgFillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:bgFillStyleLst></a:fmtScheme>
  </a:themeElements>
</a:theme>`); err != nil {
		return nil, err
	}

	// 5. Slide 1: AIRS Cover Slide
	coverXML := buildCoverSlideXML(deck.Title, deck.Subtitle, deck.Author)
	if err := add("ppt/slides/slide1.xml", coverXML); err != nil {
		return nil, err
	}
	if err := add("ppt/slides/_rels/slide1.xml.rels", slideRelsXML(1)); err != nil {
		return nil, err
	}
	if err := add("ppt/notesSlides/notesSlide1.xml", buildNotesXML("开场白：各位老师、同学大家好，今天我汇报的主题是《"+deck.Title+"》。")); err != nil {
		return nil, err
	}
	if err := add("ppt/notesSlides/_rels/notesSlide1.xml.rels", notesRelsXML(1)); err != nil {
		return nil, err
	}

	// 6. Content Slides
	for idx, s := range deck.Slides {
		slideNum := idx + 2
		if err := add(fmt.Sprintf("ppt/slides/slide%d.xml", slideNum), buildContentSlideXML(s.Title, s.Bullets, slideNum, totalSlides)); err != nil {
			return nil, err
		}
		if err := add(fmt.Sprintf("ppt/slides/_rels/slide%d.xml.rels", slideNum), slideRelsXML(slideNum)); err != nil {
			return nil, err
		}
		noteText := s.Notes
		if strings.TrimSpace(noteText) == "" {
			noteText = s.Title + "：" + strings.Join(s.Bullets, "；")
		}
		if err := add(fmt.Sprintf("ppt/notesSlides/notesSlide%d.xml", slideNum), buildNotesXML(noteText)); err != nil {
			return nil, err
		}
		if err := add(fmt.Sprintf("ppt/notesSlides/_rels/notesSlide%d.xml.rels", slideNum), notesRelsXML(slideNum)); err != nil {
			return nil, err
		}
	}

	if err := zw.Close(); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

func slideRelsXML(idx int) string {
	return fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/notesSlide" Target="../notesSlides/notesSlide%d.xml"/>
</Relationships>`, idx)
}

func notesRelsXML(idx int) string {
	return fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="../slides/slide%d.xml"/>
</Relationships>`, idx)
}

func buildNotesXML(note string) string {
	return fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<p:notes xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
         xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
         xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">
  <p:cSld><p:spTree>
    <p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>
    <p:grpSpPr/>
    <p:sp>
      <p:nvSpPr><p:cNvPr id="2" name="Notes"/><p:cNvSpPr/><p:nvPr><p:ph type="body" idx="1"/></p:nvPr></p:nvSpPr>
      <p:spPr/>
      <p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:r><a:t>%s</a:t></a:r></a:p></p:txBody>
    </p:sp>
  </p:spTree></p:cSld>
</p:notes>`, xmlEsc(note))
}

func buildCoverSlideXML(title, subtitle, author string) string {
	return fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
       xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
       xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">
  <p:cSld>
    <p:bg><p:bgPr><a:solidFill><a:srgbClr val="1E1B4B"/></a:solidFill><a:effectLst/></p:bgPr></p:bg>
    <p:spTree>
      <p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>
      <p:grpSpPr/>
      <p:sp>
        <p:nvSpPr><p:cNvPr id="2" name="AccentBar"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>
        <p:spPr><a:xfrm><a:off x="900000" y="1650000"/><a:ext cx="1400000" cy="90000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:solidFill><a:srgbClr val="818CF8"/></a:solidFill></p:spPr>
      </p:sp>
      <p:sp>
        <p:nvSpPr><p:cNvPr id="3" name="Title"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>
        <p:spPr><a:xfrm><a:off x="900000" y="1950000"/><a:ext cx="10300000" cy="2100000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>
        <p:txBody><a:bodyPr wrap="square"/><a:lstStyle/><a:p><a:r><a:rPr lang="zh-CN" sz="4000" b="1"><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill></a:rPr><a:t>%s</a:t></a:r></a:p></p:txBody>
      </p:sp>
      <p:sp>
        <p:nvSpPr><p:cNvPr id="4" name="Subtitle"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>
        <p:spPr><a:xfrm><a:off x="900000" y="4200000"/><a:ext cx="10300000" cy="900000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>
        <p:txBody><a:bodyPr wrap="square"/><a:lstStyle/><a:p><a:r><a:rPr lang="zh-CN" sz="2200"><a:solidFill><a:srgbClr val="C7D2FE"/></a:solidFill></a:rPr><a:t>%s</a:t></a:r></a:p></p:txBody>
      </p:sp>
      <p:sp>
        <p:nvSpPr><p:cNvPr id="5" name="Footer"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>
        <p:spPr><a:xfrm><a:off x="900000" y="5650000"/><a:ext cx="9000000" cy="450000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>
        <p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:r><a:rPr lang="zh-CN" sz="1500"><a:solidFill><a:srgbClr val="A5B4FC"/></a:solidFill></a:rPr><a:t>%s</a:t></a:r></a:p></p:txBody>
      </p:sp>
    </p:spTree>
  </p:cSld>
</p:sld>`, xmlEsc(title), xmlEsc(subtitle), xmlEsc(author))
}

func buildContentSlideXML(title string, bullets []string, slideNum, total int) string {
	var paras strings.Builder
	for _, bl := range bullets {
		paras.WriteString(fmt.Sprintf(`<a:p><a:pPr marL="280000" indent="-200000"><a:spcAft><a:spcPts val="1400"/></a:spcAft></a:pPr><a:r><a:rPr lang="zh-CN" sz="2100" b="1"><a:solidFill><a:srgbClr val="4F46E5"/></a:solidFill></a:rPr><a:t>▪  </a:t></a:r><a:r><a:rPr lang="zh-CN" sz="2100"><a:solidFill><a:srgbClr val="1E293B"/></a:solidFill></a:rPr><a:t>%s</a:t></a:r></a:p>`, xmlEsc(bl)))
	}
	if paras.Len() == 0 {
		paras.WriteString(`<a:p><a:r><a:rPr lang="zh-CN" sz="2000"><a:solidFill><a:srgbClr val="64748B"/></a:solidFill></a:rPr><a:t>（请补充本页核心图表或要点）</a:t></a:r></a:p>`)
	}
	return fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
       xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
       xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">
  <p:cSld>
    <p:bg><p:bgPr><a:solidFill><a:srgbClr val="F8F7FF"/></a:solidFill><a:effectLst/></p:bgPr></p:bg>
    <p:spTree>
      <p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>
      <p:grpSpPr/>
      <p:sp>
        <p:nvSpPr><p:cNvPr id="2" name="TopBar"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>
        <p:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="12192000" cy="1120000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:solidFill><a:srgbClr val="312E81"/></a:solidFill></p:spPr>
      </p:sp>
      <p:sp>
        <p:nvSpPr><p:cNvPr id="3" name="SlideTitle"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>
        <p:spPr><a:xfrm><a:off x="680000" y="210000"/><a:ext cx="10800000" cy="700000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>
        <p:txBody><a:bodyPr anchor="ctr"/><a:lstStyle/><a:p><a:r><a:rPr lang="zh-CN" sz="2800" b="1"><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill></a:rPr><a:t>%s</a:t></a:r></a:p></p:txBody>
      </p:sp>
      <p:sp>
        <p:nvSpPr><p:cNvPr id="4" name="ContentCard"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>
        <p:spPr><a:xfrm><a:off x="680000" y="1480000"/><a:ext cx="10832000" cy="4650000"/></a:xfrm><a:prstGeom prst="roundRect"><a:avLst/></a:prstGeom><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill></p:spPr>
        <p:txBody><a:bodyPr wrap="square" lIns="360000" tIns="320000" rIns="360000" bIns="240000"/><a:lstStyle/>%s</p:txBody>
      </p:sp>
      <p:sp>
        <p:nvSpPr><p:cNvPr id="5" name="PageNum"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>
        <p:spPr><a:xfrm><a:off x="9800000" y="6300000"/><a:ext cx="1700000" cy="360000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>
        <p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:pPr algn="r"/><a:r><a:rPr lang="en-US" sz="1300"><a:solidFill><a:srgbClr val="64748B"/></a:solidFill></a:rPr><a:t>AIRS · %d / %d</a:t></a:r></a:p></p:txBody>
      </p:sp>
    </p:spTree>
  </p:cSld>
</p:sld>`, xmlEsc(title), paras.String(), slideNum, total)
}
