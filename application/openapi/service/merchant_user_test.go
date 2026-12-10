package service

import (
	"testing"
)

func TestParseMerchantUserBody(t *testing.T) {
	t.Parallel()
	_, _, _, _, _, _, _, _, err := parseMerchantUserBody(map[string]any{})
	if err == nil || err.Error() != "INVALID_MERCHANT_USER_ID" {
		t.Fatalf("expected INVALID_MERCHANT_USER_ID, got %v", err)
	}

	uid, name, email, phone, dt, dn, addr, _, err := parseMerchantUserBody(map[string]any{
		"merchantUserId": "u1",
		"name":           "N",
		"email":          "a@b.c",
		"phone":          "123",
		"document":       map[string]any{"type": "cpf", "value": "99"},
		"address":        "addr",
	})
	if err != nil {
		t.Fatal(err)
	}
	if uid != "u1" || name != "N" || email != "a@b.c" || phone != "123" || dt != "cpf" || dn != "99" || addr != "addr" {
		t.Fatalf("unexpected parse: %+v", []string{uid, name, email, phone, dt, dn, addr})
	}
}

func TestMerchantUserOrderPayerData(t *testing.T) {
	t.Parallel()
	mu := MerchantUserRow{
		Name: " A ", Email: "e", DocumentType: "cpf", DocumentNumber: "1", Address: "x",
	}
	p := mu.orderPayerData()
	if p.Name != "A" || p.DocumentType != "cpf" {
		t.Fatalf("trim failed: %+v", p)
	}
}
