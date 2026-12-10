package service

import "testing"

func TestParseMajorAmount(t *testing.T) {
	minor, err := ParseMajorAmount(10, "USDT")
	if err != nil || minor != 1000 {
		t.Fatalf("10 USDT => 1000 minor, got %d err %v", minor, err)
	}
	minor, err = ParseMajorAmount(10.5, "USD")
	if err != nil || minor != 1050 {
		t.Fatalf("10.5 USD => 1050, got %d", minor)
	}
	minor, err = ParseMajorAmount("100", "CNY")
	if err != nil || minor != 10000 {
		t.Fatalf("100 CNY => 10000, got %d", minor)
	}
	minor, err = ParseMajorAmount(500, "JPY")
	if err != nil || minor != 500 {
		t.Fatalf("500 JPY => 500, got %d", minor)
	}
	if _, err := ParseMajorAmount(10.5, "JPY"); err == nil {
		t.Fatal("JPY should reject decimals")
	}
}

func TestMajorAmountFloat(t *testing.T) {
	if got := MajorAmountFloat(1000, "USDT"); got != 10 {
		t.Fatalf("expected 10, got %v", got)
	}
	if got := MajorAmountFloat(10000, "USDT"); got != 100 {
		t.Fatalf("expected 100, got %v", got)
	}
}