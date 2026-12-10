package bkpay

import "testing"

func TestSign_docExample(t *testing.T) {
	secret := "9ef17c3a8c3b4a9a8f5699dd93794e25"
	params := map[string]string{
		"merchantId":    "M1556393447172176",
		"merchantPayNo": "T20260730001",
		"tradeType":     "VA",
		"amt":           "10000.00",
		"currency":      "IDR",
		"notifyUrl":     "https://merchant.com/notify",
		"goodsName":     "Recharge",
		"payUserName":   "John Doe",
		"payUserPhone":  "81234567890",
		"payUserEmail":  "user@gmail.com",
	}
	got := Sign(params, secret)
	params["sign"] = got
	if !Verify(params, secret) {
		t.Fatal("verify failed")
	}
	if got == "" {
		t.Fatal("empty sign")
	}
}