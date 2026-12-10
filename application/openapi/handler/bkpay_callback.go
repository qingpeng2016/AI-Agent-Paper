package handler

import (
	"net/http"
	"net/url"
	"strings"

	"github.com/qingpeng2016/fizzpay/application/openapi/service"
	"github.com/qingpeng2016/fizzpay/application/openapi/upstream/bkpay"
)

type bkpayCallbackHandler struct {
	Checkout *service.CheckoutService
	Payout   *service.PayoutService
	payin    bool
}

// BKPayPayinCallback POST /api/v1/callbacks/bkpay/payin
type BKPayPayinCallback struct {
	Checkout *service.CheckoutService
}

func (h *BKPayPayinCallback) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	(&bkpayCallbackHandler{Checkout: h.Checkout, payin: true}).ServeHTTP(w, r)
}

// BKPayPayoutCallback POST /api/v1/callbacks/bkpay/payout
type BKPayPayoutCallback struct {
	Checkout *service.CheckoutService
	Payout   *service.PayoutService
}

func (h *BKPayPayoutCallback) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	(&bkpayCallbackHandler{Checkout: h.Checkout, Payout: h.Payout, payin: false}).ServeHTTP(w, r)
}

func (h *bkpayCallbackHandler) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	clientIP := bkpay.ClientIPFromRemoteAddr(r.RemoteAddr)
	if fwd := strings.TrimSpace(r.Header.Get("X-Forwarded-For")); fwd != "" {
		if i := strings.Index(fwd, ","); i > 0 {
			clientIP = strings.TrimSpace(fwd[:i])
		} else {
			clientIP = fwd
		}
	}
	if !bkpay.IsAllowedCallbackIP(clientIP, nil) {
		http.Error(w, "forbidden", http.StatusForbidden)
		return
	}
	if err := r.ParseForm(); err != nil {
		http.Error(w, "bad body", http.StatusBadRequest)
		return
	}
	form := map[string]string{}
	for k, vals := range r.PostForm {
		if len(vals) > 0 {
			form[k] = vals[0]
		}
	}
	merchantID := strings.TrimSpace(form["merchantId"])
	client, err := h.Checkout.BkPayClientForMerchantID(r.Context(), merchantID)
	if err != nil {
		client, err = h.Checkout.BkPayClientForAnyActive(r.Context())
		if err != nil {
			http.Error(w, "bkpay not configured", http.StatusInternalServerError)
			return
		}
	}
	if !client.VerifyCallbackForm(form) {
		http.Error(w, "invalid signature", http.StatusUnauthorized)
		return
	}
	if h.payin {
		_ = h.Checkout.ApplyBkPayPayinCallback(r.Context(), form)
	} else if h.Payout != nil {
		remark := decodeBkPayRemark(r.Header.Get("X-BKPAY-REMARK"))
		_ = h.Payout.ApplyBkPayPayoutCallback(r.Context(), form, remark)
	}
	plainText(w, "success")
}

func plainText(w http.ResponseWriter, body string) {
	w.Header().Set("Content-Type", "text/plain; charset=utf-8")
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write([]byte(body))
}

func decodeBkPayRemark(raw string) string {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return "SUCCESS"
	}
	if decoded, err := url.QueryUnescape(raw); err == nil {
		return decoded
	}
	return raw
}