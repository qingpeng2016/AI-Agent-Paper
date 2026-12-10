package service

import (
	"testing"
)

func TestComputeRequestDigestCanonical(t *testing.T) {
	d1 := ComputeRequestDigest([]byte(`{"b":2,"a":1}`))
	d2 := ComputeRequestDigest([]byte(`{ "a": 1, "b": 2 }`))
	d3 := ComputeRequestDigest([]byte(`{"a":1,"b":3}`))
	if d1 != d2 {
		t.Fatalf("canonical json digest mismatch: %s != %s", d1, d2)
	}
	if d1 == d3 {
		t.Fatalf("different payloads should produce different digests")
	}
}

func TestNormalizeStatementRange(t *testing.T) {
	c, s, e, err := normalizeStatementRange("daily", "2026-12-01", "2026-12-03")
	if err != nil || c != "DAILY" || s != "2026-12-01" || e != "2026-12-01" {
		t.Fatalf("daily failed: %s %s %s %v", c, s, e, err)
	}
	c, s, e, err = normalizeStatementRange("MONTHLY", "2026-11-15", "")
	if err != nil || c != "MONTHLY" || s != "2026-11-01" || e != "2026-11-30" {
		t.Fatalf("monthly failed: %s %s %s %v", c, s, e, err)
	}
	if _, _, _, err := normalizeStatementRange("CUSTOM", "2026-12-03", "2026-12-01"); err == nil {
		t.Fatalf("expected error for reversed custom date range")
	}
}

func TestOrderRefNormalization(t *testing.T) {
	legacy := "PI-480A591A16BB265800"
	want := "FPIN-PI-480A591A16BB265800"
	if got := NormalizePlatformTradeNo(legacy); got != want {
		t.Fatalf("normalize legacy: got %s want %s", got, want)
	}
	if LegacyPlatformTradeNo(want) != legacy {
		t.Fatalf("legacy round-trip failed")
	}
	p, c, b := NewPayinRefs()
	if p != NewPlatformTradeNo(RefActionPI, b) || c != NewChannelRequestNo(RefActionPI, b) {
		t.Fatalf("payin refs mismatch")
	}
}

func TestSafeCSVCellAndFormatMinor(t *testing.T) {
	if got := safeCSVCell("=SUM(A1)"); got != "'=SUM(A1)" {
		t.Fatalf("formula not escaped: %s", got)
	}
	if got := safeCSVCell("PI-123"); got != "PI-123" {
		t.Fatalf("normal cell altered: %s", got)
	}
	if got := FormatMinorDisplay(12345, "USDT"); got != "USDT 123.45" {
		t.Fatalf("unexpected display: %s", got)
	}
	if got := FormatMinorDisplay(100000, "USDT"); got != "USDT 1,000.00" {
		t.Fatalf("unexpected grouped display: %s", got)
	}
	if got := FormatMinorDisplay(500, "JPY"); got != "¥ 500" {
		t.Fatalf("unexpected jpy display: %s", got)
	}
}
