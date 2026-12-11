package ooxml

import (
	"archive/zip"
	"bytes"
	"fmt"
	"io"
	"os"
	"regexp"
	"strings"
)

var sectPrRe = regexp.MustCompile(`(?s)<w:sectPr\b[^>]*>.*?</w:sectPr>`)

// BuildDocxFromTemplate injects a DocxDocument into a real uploaded university/journal .docx
// master template while preserving original styles, themes, headers, footers, numbering, and
// page margins (<w:sectPr>). Transparently falls back to BuildDocx if templatePath is empty/missing.
func BuildDocxFromTemplate(templatePath string, doc DocxDocument) ([]byte, error) {
	if strings.TrimSpace(templatePath) == "" {
		return BuildDocx(doc)
	}
	rawTemplate, err := os.ReadFile(templatePath)
	if err != nil || len(rawTemplate) < 64 {
		return BuildDocx(doc)
	}
	zr, err := zip.NewReader(bytes.NewReader(rawTemplate), int64(len(rawTemplate)))
	if err != nil {
		return BuildDocx(doc)
	}

	var outBuf bytes.Buffer
	zw := zip.NewWriter(&outBuf)

	foundDocXML := false
	for _, f := range zr.File {
		rc, err := f.Open()
		if err != nil {
			continue
		}
		data, err := io.ReadAll(rc)
		_ = rc.Close()
		if err != nil {
			continue
		}

		if f.Name == "word/document.xml" {
			foundDocXML = true
			data = replaceDocumentBody(data, doc)
		}

		hdr := f.FileHeader
		hdr.Method = zip.Deflate
		w, err := zw.CreateHeader(&hdr)
		if err != nil {
			continue
		}
		_, _ = w.Write(data)
	}
	_ = zw.Close()

	if !foundDocXML {
		return BuildDocx(doc)
	}
	return outBuf.Bytes(), nil
}

func replaceDocumentBody(origXML []byte, doc DocxDocument) []byte {
	s := string(origXML)
	openIdx := strings.Index(s, "<w:body")
	closeIdx := strings.LastIndex(s, "</w:body>")
	if openIdx < 0 || closeIdx < 0 || closeIdx <= openIdx {
		return origXML
	}
	bodyTagEnd := strings.Index(s[openIdx:], ">")
	if bodyTagEnd < 0 {
		return origXML
	}
	innerStart := openIdx + bodyTagEnd + 1
	origInner := s[innerStart:closeIdx]

	preservedSectPr := ""
	matches := sectPrRe.FindAllString(origInner, -1)
	if len(matches) > 0 {
		preservedSectPr = matches[len(matches)-1]
	}

	var body strings.Builder
	body.WriteString(`<w:p><w:pPr><w:pStyle w:val="Title"/><w:jc w:val="center"/><w:spacing w:after="200"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="36"/></w:rPr><w:t xml:space="preserve">`)
	body.WriteString(xmlEsc(doc.Title))
	body.WriteString(`</w:t></w:r></w:p>`)
	if strings.TrimSpace(doc.Subtitle) != "" {
		body.WriteString(`<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="280"/></w:pPr><w:r><w:rPr><w:color w:val="555555"/><w:sz w:val="20"/></w:rPr><w:t xml:space="preserve">`)
		body.WriteString(xmlEsc(doc.Subtitle))
		body.WriteString(`</w:t></w:r></w:p>`)
	}

	for _, sec := range doc.Sections {
		if strings.TrimSpace(sec.Title) != "" {
			body.WriteString(`<w:p><w:pPr><w:pStyle w:val="Heading1"/><w:spacing w:before="240" w:after="120"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="28"/></w:rPr><w:t xml:space="preserve">`)
			body.WriteString(xmlEsc(sec.Title))
			body.WriteString(`</w:t></w:r></w:p>`)
		}
		for _, p := range strings.Split(sec.BodyMD, "\n") {
			t := strings.TrimSpace(p)
			if t == "" {
				continue
			}
			body.WriteString(`<w:p><w:pPr><w:pStyle w:val="Normal"/><w:spacing w:line="360" w:lineRule="auto" w:after="100"/></w:pPr><w:r><w:t xml:space="preserve">`)
			body.WriteString(xmlEsc(t))
			body.WriteString(`</w:t></w:r></w:p>`)
		}
	}

	if len(doc.References) > 0 {
		body.WriteString(`<w:p><w:pPr><w:pStyle w:val="Heading1"/><w:spacing w:before="260" w:after="120"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="28"/></w:rPr><w:t xml:space="preserve">参考文献 / References</w:t></w:r></w:p>`)
		for i, ref := range doc.References {
			body.WriteString(`<w:p><w:pPr><w:pStyle w:val="Normal"/><w:spacing w:after="80"/></w:pPr><w:r><w:t xml:space="preserve">`)
			body.WriteString(xmlEsc(fmt.Sprintf("[%d] %s", i+1, ref)))
			body.WriteString(`</w:t></w:r></w:p>`)
		}
	}

	if preservedSectPr != "" {
		body.WriteString(preservedSectPr)
	}
	return []byte(s[:innerStart] + body.String() + s[closeIdx:])
}
