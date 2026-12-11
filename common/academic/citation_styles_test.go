package academic

import (
	"strings"
	"testing"
)

func testRefs() []RefEntry {
	return []RefEntry{
		{Key: "vaswani2017", AuthorsYear: "Vaswani et al., 2017", Title: "Attention Is All You Need", VenueTags: "pdf-import, NeurIPS"},
		{Key: "he2016", AuthorsYear: "He, Zhang, Ren, Sun 2016", Title: "Deep Residual Learning", VenueTags: "CVPR"},
		{Key: "li2024", AuthorsYear: "李明, 王芳 2024", Title: "基于大模型的学术核验研究", VenueTags: "软件学报"},
		{Key: "solo2020", AuthorsYear: "Smith 2020", Title: "A Solo Study", VenueTags: ""},
	}
}

func TestNumericStylesOrderByFirstAppearance(t *testing.T) {
	body := "先[@he2016]后[@vaswani2017]，再引[@he2016; @solo2020]。未知[@ghost]。"
	for _, st := range []string{StyleGBT7714, StyleIEEE, StyleVancouver} {
		r := RenderCitations(st, []string{body}, testRefs())
		got := r.Bodies[0]
		if !strings.Contains(got, "先[1]后[2]") {
			t.Fatalf("%s: first-appearance numbering wrong: %s", st, got)
		}
		if !strings.Contains(got, "[1,3]") {
			t.Fatalf("%s: multi-key group wrong: %s", st, got)
		}
		if !strings.Contains(got, "[@ghost]") {
			t.Fatalf("%s: unresolved key must stay visible: %s", st, got)
		}
		if len(r.References) != 3 {
			t.Fatalf("%s: only cited refs expected, got %d", st, len(r.References))
		}
		if strings.Contains(strings.Join(r.References, "\n"), "(@") {
			t.Fatalf("%s: internal key suffix leaked", st)
		}
		if len(r.Unresolved) != 1 || r.Unresolved[0] != "ghost" {
			t.Fatalf("%s: unresolved list wrong: %v", st, r.Unresolved)
		}
	}
}

func TestRangeCompression(t *testing.T) {
	refs := []RefEntry{}
	body := ""
	for _, k := range []string{"a1", "a2", "a3", "a4"} {
		refs = append(refs, RefEntry{Key: k, AuthorsYear: "Au " + k + " 2020", Title: "T" + k})
		body += "[@" + k + "]"
	}
	r := RenderCitations(StyleIEEE, []string{"见[@a1; @a2; @a3; @a4]"}, refs)
	if !strings.Contains(r.Bodies[0], "[1-4]") {
		t.Fatalf("expected range compression: %s", r.Bodies[0])
	}
}

func TestAuthorYearStyles(t *testing.T) {
	body := "[@vaswani2017] [@he2016] [@li2024] [@solo2020]"
	cases := map[string][]string{
		StyleAPA:     {"(Vaswani et al., 2017)", "(He et al., 2016)", "(李明、王芳, 2024)", "(Smith, 2020)"},
		StyleMLA:     {"(Vaswani et al.)", "(He et al.)", "(Smith)"},
		StyleChicago: {"(Vaswani et al. 2017)", "(Smith 2020)"},
	}
	for st, wants := range cases {
		r := RenderCitations(st, []string{body}, testRefs())
		if !r.AuthorYear {
			t.Fatalf("%s should be author-year", st)
		}
		for _, w := range wants {
			if !strings.Contains(r.Bodies[0], w) {
				t.Fatalf("%s: want %q in %q", st, w, r.Bodies[0])
			}
		}
		// 作者-年份制参考文献按作者字母序，不加序号
		if len(r.References) != 4 {
			t.Fatalf("%s: refs %d", st, len(r.References))
		}
		if strings.HasPrefix(r.References[0], "[") {
			t.Fatalf("%s: author-year refs must be unnumbered: %s", st, r.References[0])
		}
	}
}

func TestReferenceEntryShapes(t *testing.T) {
	e := testRefs()[0]
	if got := FormatReferenceEntry(StyleAPA, e); got != "Vaswani et al. (2017). Attention Is All You Need. NeurIPS." {
		t.Fatalf("apa: %s", got)
	}
	if got := FormatReferenceEntry(StyleIEEE, e); got != `Vaswani et al., "Attention Is All You Need," NeurIPS, 2017.` {
		t.Fatalf("ieee: %s", got)
	}
	if got := FormatReferenceEntry(StyleVancouver, e); got != "Vaswani et al. Attention Is All You Need. NeurIPS. 2017." {
		t.Fatalf("vancouver: %s", got)
	}
	if got := FormatReferenceEntry(StyleGBT7714, testRefs()[2]); !strings.Contains(got, "[") || strings.Contains(got, "(@") {
		t.Fatalf("gbt: %s", got)
	}
}

func TestNoCitationFallsBackToAllRefs(t *testing.T) {
	r := RenderCitations(StyleAPA, []string{"没有任何引用"}, testRefs())
	if len(r.References) != 4 {
		t.Fatalf("expected all refs when nothing cited, got %d", len(r.References))
	}
}

func TestNormalizeStyle(t *testing.T) {
	if NormalizeCitationStyle("", "zh") != StyleGBT7714 || NormalizeCitationStyle("", "en") != StyleIEEE {
		t.Fatal("language default wrong")
	}
	if NormalizeCitationStyle("APA", "zh") != StyleAPA {
		t.Fatal("explicit style must win")
	}
}

func TestLastFirstAuthorFormats(t *testing.T) {
	e := RefEntry{Key: "v", AuthorsYear: "Vaswani, Ashish et al., 2017", Title: "Attention Is All You Need", VenueTags: "NeurIPS"}
	want := map[string]string{
		StyleAPA:       "Vaswani, A., et al. (2017). Attention Is All You Need. NeurIPS.",
		StyleVancouver: "Vaswani A, et al. Attention Is All You Need. NeurIPS. 2017.",
		StyleIEEE:      `A. Vaswani, et al., "Attention Is All You Need," NeurIPS, 2017.`,
		StyleMLA:       `Vaswani, Ashish, et al. "Attention Is All You Need." NeurIPS, 2017.`,
	}
	for st, w := range want {
		if got := FormatReferenceEntry(st, e); got != w {
			t.Errorf("%s:\n got  %s\n want %s", st, got, w)
		}
	}
	if got := FormatReferenceEntry(StyleGBT7714, e); strings.Contains(got, "..") || !strings.Contains(got, "Vaswani A, et al.") {
		t.Errorf("gbt: %s", got)
	}
	// 单作者 “姓, 名” 不能被当成两位作者
	single := RefEntry{Key: "s", AuthorsYear: "Smith, John, 2020", Title: "Solo"}
	if got := inTextAuthorYear(StyleAPA, single); got != "Smith, 2020" {
		t.Errorf("single author in-text: %s", got)
	}
}
