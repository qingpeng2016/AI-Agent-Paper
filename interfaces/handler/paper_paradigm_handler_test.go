package handler

import "testing"

func testBase() []chapterDef {
	return []chapterDef{
		{"abstract", "Abstract", 1}, {"intro", "1. Introduction", 2}, {"related", "2. Related Work", 3},
		{"method", "3. Methodology", 4}, {"experiments", "4. Experiments", 5}, {"conclusion", "5. Conclusion", 6},
	}
}

func keysOf(c []chapterDef) []string {
	out := make([]string, len(c))
	for i, x := range c {
		out[i] = x.Key
	}
	return out
}

func TestApplyParadigmClinical(t *testing.T) {
	p := paradigmRow{ChapterPlan: `{"drop":["related"],"overrides":{"method":{"zh":"对象与方法","en":"Participants and Methods"},"experiments":{"zh":"结果","en":"Results"}},"extra":[{"key":"ethics","after":"method","zh":"伦理","en":"Ethics"},{"key":"discussion","after":"experiments","zh":"讨论","en":"Discussion"}]}`}
	got := applyParadigmChapters(testBase(), p, "en")
	want := []string{"abstract", "intro", "method", "ethics", "experiments", "discussion", "conclusion"}
	if len(got) != len(want) {
		t.Fatalf("got %v", keysOf(got))
	}
	for i, k := range want {
		if got[i].Key != k || got[i].Order != i+1 {
			t.Fatalf("pos %d: want %s got %+v", i, k, got[i])
		}
	}
	if got[2].Title != "2. Participants and Methods" || got[4].Title != "4. Results" || got[6].Title != "6. Conclusion" {
		t.Fatalf("overrides/renumber wrong: %+v", got)
	}
	zh := applyParadigmChapters(testBase(), p, "zh")
	if zh[2].Title != "2. 对象与方法" || zh[3].Title != "3. 伦理" {
		t.Fatalf("zh titles wrong: %+v", zh)
	}
}

func TestApplyParadigmArgumentativeDropsExperimentSections(t *testing.T) {
	p := paradigmRow{ChapterPlan: `{"drop":["method","experiments"],"extra":[{"key":"argument","after":"related","zh":"核心论证","en":"Core Argument"},{"key":"objections","after":"argument","zh":"反驳与回应","en":"Objections and Replies"}]}`}
	got := keysOf(applyParadigmChapters(testBase(), p, "zh"))
	want := []string{"abstract", "intro", "related", "argument", "objections", "conclusion"}
	if len(got) != len(want) {
		t.Fatalf("got %v", got)
	}
	for i := range want {
		if got[i] != want[i] {
			t.Fatalf("got %v want %v", got, want)
		}
	}
}

func TestApplyParadigmUnknownAnchorGoesBeforeConclusion(t *testing.T) {
	p := paradigmRow{ChapterPlan: `{"extra":[{"key":"x","after":"nope","zh":"X","en":"X"}]}`}
	got := keysOf(applyParadigmChapters(testBase(), p, "en"))
	if got[len(got)-1] != "conclusion" || got[len(got)-2] != "x" {
		t.Fatalf("got %v", got)
	}
}

func TestApplyParadigmEmptyPlanKeepsBase(t *testing.T) {
	got := applyParadigmChapters(testBase(), paradigmRow{ChapterPlan: `{}`}, "en")
	if len(got) != 6 || got[0].Key != "abstract" {
		t.Fatalf("base changed: %+v", got)
	}
}

func TestRenumberKeepsAbstractUnnumbered(t *testing.T) {
	p := paradigmRow{ChapterPlan: `{"drop":["experiments"]}`}
	got := applyParadigmChapters(testBase(), p, "en")
	if got[0].Title != "Abstract" || got[1].Title != "1. Introduction" || got[len(got)-1].Title != "4. Conclusion" {
		t.Fatalf("renumber wrong: %+v", got)
	}
}

func TestRenumberChineseThesisStyle(t *testing.T) {
	base := []chapterDef{
		{"abstract", "中英文摘要与关键词", 1}, {"intro", "第一章 绪论", 2}, {"related", "第二章 国内外研究现状", 3},
		{"method", "第三章 核心方法", 4}, {"experiments", "第四章 实验", 5}, {"conclusion", "第五章 总结", 6},
	}
	p := paradigmRow{ChapterPlan: `{"drop":["related"]}`}
	got := applyParadigmChapters(base, p, "zh")
	if got[2].Title != "第二章 核心方法" || got[len(got)-1].Title != "第四章 总结" {
		t.Fatalf("zh renumber wrong: %+v", got)
	}
}
