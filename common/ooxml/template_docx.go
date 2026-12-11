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

// BuildDocxFromTemplate injects a DocxDocument (including Three-Line Tables, equations, and embedded
// PNG charts) into a real uploaded university/journal .docx master template while preserving original
// styles, themes, headers, footers, numbering, and page margins (<w:sectPr>).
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

	tracker := newMediaTracker(500)
	var outBuf bytes.Buffer
	zw := zip.NewWriter(&outBuf)

	// Read all files first so document.xml runs before rels / content_types
	fileMap := map[string][]byte{}
	fileOrder := make([]string, 0, len(zr.File))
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
		fileMap[f.Name] = data
		fileOrder = append(fileOrder, f.Name)
	}

	origDoc, ok := fileMap["word/document.xml"]
	if !ok {
		return BuildDocx(doc)
	}
	fileMap["word/document.xml"] = replaceDocumentBodyWithMedia(origDoc, doc, tracker)

	// Inject PNG content type if media added
	if len(tracker.mediaFiles) > 0 {
		if ct, exists := fileMap["[Content_Types].xml"]; exists {
			s := string(ct)
			if !strings.Contains(strings.ToLower(s), `extension="png"`) {
				s = strings.Replace(s, "</Types>", `  <Default Extension="png" ContentType="image/png"/></Types>`, 1)
				fileMap["[Content_Types].xml"] = []byte(s)
			}
		}
		if rels, exists := fileMap["word/_rels/document.xml.rels"]; exists {
			s := string(rels)
			var add strings.Builder
			for _, r := range tracker.rels {
				add.WriteString(fmt.Sprintf(`  <Relationship Id="%s" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="%s"/>`, r.RelID, r.Target))
			}
			s = strings.Replace(s, "</Relationships>", add.String()+"</Relationships>", 1)
			fileMap["word/_rels/document.xml.rels"] = []byte(s)
		}
	}

	for _, name := range fileOrder {
		w, err := zw.Create(name)
		if err != nil {
			continue
		}
		_, _ = w.Write(fileMap[name])
	}
	for target, pngBytes := range tracker.mediaFiles {
		w, err := zw.Create("word/" + target)
		if err != nil {
			continue
		}
		_, _ = w.Write(pngBytes)
	}
	_ = zw.Close()
	return outBuf.Bytes(), nil
}

func replaceDocumentBodyWithMedia(origXML []byte, doc DocxDocument, tracker *mediaTracker) []byte {
	s := string(origXML)
	// Ensure drawing namespaces exist on <w:document ...> when charts are embedded
	if len(doc.Charts) > 0 && !strings.Contains(s, "xmlns:wp=") {
		s = strings.Replace(s, "<w:document ", `<w:document xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" `, 1)
	}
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
		renderMarkdownToWordWithMedia(&body, sec.BodyMD, doc.Charts, tracker)
	}

	if len(doc.References) > 0 {
		body.WriteString(`<w:p><w:pPr><w:pStyle w:val="Heading1"/><w:spacing w:before="260" w:after="120"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="28"/></w:rPr><w:t xml:space="preserve">参考文献 / References</w:t></w:r></w:p>`)
		for i, ref := range doc.References {
			body.WriteString(`<w:p><w:pPr><w:pStyle w:val="Normal"/><w:ind w:left="420" w:hanging="420"/><w:spacing w:after="80"/></w:pPr><w:r><w:t xml:space="preserve">`)
			if doc.ReferencesUnnumbered {
				body.WriteString(xmlEsc(ref))
			} else {
				body.WriteString(xmlEsc(fmt.Sprintf("[%d] %s", i+1, ref)))
			}
			body.WriteString(`</w:t></w:r></w:p>`)
		}
	}

	if preservedSectPr != "" {
		body.WriteString(preservedSectPr)
	}
	return []byte(s[:innerStart] + body.String() + s[closeIdx:])
}
