package ooxml

import (
	"fmt"
	"regexp"
	"strconv"
	"strings"
)

var (
	chartBracketRe = regexp.MustCompile(`^\[\[chart:(\d+)\]\]$`)
	chartMdImgRe   = regexp.MustCompile(`^!\[[^\]]*\]\(chart:(\d+)\)$`)
)

func parseChartToken(line string) uint64 {
	t := strings.TrimSpace(line)
	if m := chartBracketRe.FindStringSubmatch(t); len(m) == 2 {
		v, _ := strconv.ParseUint(m[1], 10, 64)
		return v
	}
	if m := chartMdImgRe.FindStringSubmatch(t); len(m) == 2 {
		v, _ := strconv.ParseUint(m[1], 10, 64)
		return v
	}
	return 0
}

// writeWordInlinePNG emits a valid WordprocessingML <w:drawing><wp:inline> picture + centered caption.
// Image dimensions: 5.4 inches x 2.92 inches (4937760 x 2674620 EMUs, matches 960x520 aspect ratio).
func writeWordInlinePNG(b *strings.Builder, relID string, figNum int, caption string) {
	const cx, cy = 4937760, 2674620
	docPrID := 100 + figNum
	b.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="160" w:after="60"/></w:pPr><w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="%d" cy="%d"/><wp:docPr id="%d" name="Figure %d"/><a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="%d" name="chart_%d.png"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="%s"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="%d" cy="%d"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>`,
		cx, cy, docPrID, figNum, docPrID, figNum, relID, cx, cy))
	if strings.TrimSpace(caption) != "" {
		b.WriteString(fmt.Sprintf(`<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="160"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="334155"/></w:rPr><w:t xml:space="preserve">图 %d  %s</w:t></w:r></w:p>`,
			figNum, xmlEsc(strings.TrimSpace(caption))))
	}
}

// writeWordEquationParagraph renders a centered Cambria Math academic equation with equation number (N).
func writeWordEquationParagraph(b *strings.Builder, eqText string, eqNo int) {
	b.WriteString(`<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="120" w:after="120"/></w:pPr>`)
	b.WriteString(`<w:r><w:rPr><w:rFonts w:ascii="Cambria Math" w:hAnsi="Cambria Math"/><w:i/><w:sz w:val="24"/></w:rPr><w:t xml:space="preserve">`)
	b.WriteString(xmlEsc(eqText))
	b.WriteString(fmt.Sprintf(`</w:t></w:r><w:r><w:rPr><w:sz w:val="22"/><w:color w:val="475569"/></w:rPr><w:t xml:space="preserve">      (%d)</w:t></w:r></w:p>`, eqNo))
}
