package gatepay

import (
	"testing"

	"github.com/shopspring/decimal"
)

func TestAddressCreateBodyDirectOrder(t *testing.T) {
	body := AddressCreateBody(CheckoutOrderInput{
		MerchantTradeNo: "PROBE-1",
		Currency:        "btc",
		OrderAmount:     decimal.RequireFromString("1.00"),
		Chain:           "BTC",
		MerchantUserID:  10001,
		OrderExpireTime: 1796896543518,
		SuccessURL:      "https://example.com/ok",
		CancelURL:       "https://example.com/cancel",
		GoodsName:       "FizzPay 联调测试",
		GoodsDetail:     "ops-admin-probe",
	})
	if _, ok := body["payCurrency"]; ok {
		t.Fatal("direct order includes payCurrency")
	}
	if _, ok := body["actualCurrency"]; ok {
		t.Fatal("direct order includes actualCurrency")
	}
	if body["fullCurrType"] != "BTC" || body["chain"] != "BTC" || body["currency"] != "BTC" {
		t.Fatalf("currency/chain: %+v", body)
	}
	if body["merchantUserId"] != int64(10001) || body["orderExpireTime"] != int64(1796896543518) {
		t.Fatalf("ids: %+v", body)
	}
	bsc := AddressCreateBody(CheckoutOrderInput{Currency: "BTC", Chain: "bsc", OrderAmount: decimal.New(21, -1)})
	if bsc["fullCurrType"] != "BTC_BSC" || bsc["merchantUserId"] != int64(10001) {
		t.Fatalf("bsc: %+v", bsc)
	}
}

func TestMinorToDecimal(t *testing.T) {
	if got := MinorToDecimal(1050, "USDT").String(); got != "10.5" {
		t.Fatalf("USDT 1050 expected 10.5, got %s", got)
	}
	if got := MinorToDecimal(500, "JPY").String(); got != "500" {
		t.Fatalf("JPY 500 expected 500, got %s", got)
	}
}

func TestParseCallbackAllBizTypes(t *testing.T) {
	// Payin callback with stringified data
	payinBody := []byte(`{"bizType":"PAY","bizStatus":"PAY_SUCCESS","data":"{\"merchantTradeNo\":\"ORD-1001\",\"prepayId\":\"PP-1\",\"txHash\":\"0xabc\"}"}`)
	cb, err := ParseCallback(payinBody)
	if err != nil {
		t.Fatalf("parse payin: %v", err)
	}
	if cb.BizType != "PAY" || !GateSuccessStatuses(cb.BizStatus) || cb.MerchantTradeNo != "ORD-1001" || cb.PrepayID != "PP-1" || cb.TxHash != "0xabc" {
		t.Fatalf("unexpected payin cb: %+v", cb)
	}

	// Refund callback
	refundBody := []byte(`{"bizType":"REFUND","bizStatus":"REFUND_SUCCESS","data":{"refundRequestId":"RF-123","refundGateId":"GR-99","status":"SUCCESS"}}`)
	rcb, err := ParseCallback(refundBody)
	if err != nil {
		t.Fatalf("parse refund: %v", err)
	}
	if rcb.RefundRequestID != "RF-123" || rcb.RefundGateID != "GR-99" || !GateSuccessStatuses(rcb.BizStatus) {
		t.Fatalf("unexpected refund cb: %+v", rcb)
	}

	// Withdraw callback
	wdBody := []byte(`{"bizType":"WITHDRAW","bizStatus":"WITHDRAW_FAIL","data":"{\"batch_id\":\"B-1\",\"merchant_withdraw_id\":\"PO-ABC\",\"tx_id\":\"tx9\"}"}`)
	wcb, err := ParseCallback(wdBody)
	if err != nil {
		t.Fatalf("parse withdraw: %v", err)
	}
	if wcb.BatchID != "B-1" || wcb.MerchantWithdrawID != "PO-ABC" || !GateClosedOrFailedStatuses(wcb.BizStatus) {
		t.Fatalf("unexpected withdraw cb: %+v", wcb)
	}
}
