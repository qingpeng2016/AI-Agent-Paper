package handler

import (
	"encoding/json"
	"io"
	"net/http"
	"strings"

	"github.com/qingpeng2016/fizzpay/application/openapi/service"
	"github.com/qingpeng2016/fizzpay/application/openapi/upstream/gatepay"
)

// GatePayCallback 接收 Gate Pay 全业务异步通知（收单、退款、链上提现、站内转账）。
// 地址与运营后台 Gate 平台 callback_url 一致：POST /api/v1/callbacks/gatepay
type GatePayCallback struct {
	Checkout *service.CheckoutService
	Payout   *service.PayoutService
}

func (h *GatePayCallback) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	body, err := io.ReadAll(io.LimitReader(r.Body, 1<<20))
	if err != nil {
		http.Error(w, "bad body", http.StatusBadRequest)
		return
	}
	cb, err := gatepay.ParseCallback(body)
	if err != nil {
		http.Error(w, "invalid payload", http.StatusBadRequest)
		return
	}

	// 按关联单号定位渠道客户端验签，兜底取活跃 Gate 渠道
	lookup := firstNonEmptyCallbackKey(
		cb.MerchantTradeNo, cb.PrepayID, cb.MerchantWithdrawID, cb.MerchantBatchNo, cb.BatchID, cb.RefundRequestID,
	)
	var gateClient *gatepay.Client
	if lookup != "" {
		gateClient, _ = h.Checkout.GateClientForMerchantReference(r.Context(), lookup)
	}
	if gateClient == nil {
		gateClient, err = h.Checkout.GateClientForAnyActiveGate(r.Context())
		if err != nil {
			http.Error(w, "gatepay client not configured", http.StatusInternalServerError)
			return
		}
	}
	if err := gateClient.VerifyCallbackHTTP(r, body); err != nil {
		http.Error(w, "invalid signature", http.StatusUnauthorized)
		return
	}

	bizUpper := strings.ToUpper(cb.BizType)
	statusUpper := strings.ToUpper(cb.BizStatus)
	switch {
	case strings.Contains(bizUpper, "REFUND") || cb.RefundRequestID != "":
		_ = h.Checkout.ApplyGateRefundCallback(r.Context(), cb)
	case strings.Contains(bizUpper, "WITHDRAW") || strings.Contains(bizUpper, "TRANSFER") || strings.Contains(bizUpper, "PAYOUT") ||
		cb.MerchantWithdrawID != "" || cb.MerchantBatchNo != "" || cb.BatchID != "":
		if h.Payout != nil {
			_ = h.Payout.ApplyGatePayoutCallback(r.Context(), cb)
		}
	default:
		if gatepay.GateSuccessStatuses(statusUpper) || gatepay.GateSuccessStatuses(cb.Status) {
			_ = h.Checkout.ApplyGatePaySuccess(r.Context(), cb.MerchantTradeNo, cb.PrepayID, cb.TxHash)
		} else if gatepay.GateClosedOrFailedStatuses(statusUpper) || gatepay.GateClosedOrFailedStatuses(cb.Status) {
			_ = h.Checkout.ApplyGatePayClosedOrFailed(r.Context(), cb.MerchantTradeNo, cb.PrepayID, cb.BizStatus)
		}
	}

	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(map[string]any{
		"returnCode":    "SUCCESS",
		"returnMessage": "",
		"respCode":      "SUCCESS",
		"respMsg":       "",
		"status":        "ok",
		"bizType":       cb.BizType,
		"bizStatus":     cb.BizStatus,
	})
}

func firstNonEmptyCallbackKey(vals ...string) string {
	for _, v := range vals {
		if s := strings.TrimSpace(v); s != "" {
			return s
		}
	}
	return ""
}
