package handler

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"regexp"
	"strconv"
	"strings"

	"github.com/qingpeng2016/fizzpay/application/openapi/auth"
	"github.com/qingpeng2016/fizzpay/application/openapi/service"
	"github.com/qingpeng2016/fizzpay/application/openapi/signing"
	"gorm.io/gorm"
)

var (
	platformPayinID          = `(?:FPIN-PI-[A-F0-9]{18}|PI-[A-F0-9]{18})`
	platformRefundID         = `(?:FPIN-RF-[A-F0-9]{18}|RF-[A-F0-9]{18})`
	piPattern                = regexp.MustCompile(`^payment_intents/` + platformPayinID + `$`)
	piCancelPattern          = regexp.MustCompile(`^payment_intents/` + platformPayinID + `/cancel$`)
	piSandboxCompletePattern = regexp.MustCompile(`^payment_intents/` + platformPayinID + `/sandbox/complete$`)
	piPayerPattern           = regexp.MustCompile(`^payment_intents/` + platformPayinID + `/payer$`)
	piRefundPath             = regexp.MustCompile(`^payment_intents/` + platformPayinID + `/refunds$`)
	refundGetPattern         = regexp.MustCompile(`^refunds/` + platformRefundID + `$`)
	stmtVersionCSVPat        = regexp.MustCompile(`^statements/version/(\d+)/csv$`)
)

// Gateway 商户 OpenAPI 统一入口（完整真实实现）。1
type Gateway struct {
	DB       *gorm.DB
	Payin    *service.PayinService
	Checkout *service.CheckoutService
	Payout   *service.PayoutService
	API      *service.MerchantOpenAPI
}

func (g *Gateway) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	signPath, resource := normalizePath(r.URL.Path)
	if r.Method == http.MethodGet && resource == "platform-keys" {
		servePlatformKeys(w, r)
		return
	}
	if r.Method == http.MethodGet && resource == "payment_capabilities" {
		g.serveCapabilities(w, r, signPath)
		return
	}
	req, err := auth.AuthenticateRequest(r.Context(), g.DB, r, signPath)
	if err != nil {
		writeAuthError(w, err)
		return
	}
	if !allowCredentialScope(resource, req.Payin, req.Payout) {
		writeError(w, http.StatusForbidden, "FORBIDDEN_CREDENTIAL_SCOPE")
		return
	}

	// 写操作真实幂等检查（fizzpay_api_request）
	var idemOp, idemKey, idemDigest string
	if (r.Method == http.MethodPost || r.Method == http.MethodPatch) && strings.TrimSpace(req.Idempotency) != "" {
		idemOp = r.Method + " " + resource
		idemKey = strings.TrimSpace(req.Idempotency)
		bodyBytes, _ := json.Marshal(req.Body)
		idemDigest = service.ComputeRequestDigest(bodyBytes)
		rec, err := service.CheckIdempotency(r.Context(), g.DB, req.CredentialID, idemOp, idemKey, idemDigest)
		if errors.Is(err, service.ErrIdempotencyConflict) {
			writeError(w, http.StatusConflict, "IDEMPOTENCY_CONFLICT")
			return
		}
		if err == nil && rec.Found {
			w.Header().Set("Content-Type", "application/json; charset=utf-8")
			w.Header().Set("Cache-Control", "no-store")
			w.Header().Set("X-Idempotency-Replayed", "true")
			signing.SignResponse(w.Header(), rec.ResultJSON)
			w.WriteHeader(rec.HTTPStatus)
			_, _ = w.Write(rec.ResultJSON)
			return
		}
	}

	respondJSON := func(status int, payload any) {
		data, err := json.Marshal(payload)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "ENCODE_ERROR")
			return
		}
		if idemKey != "" {
			service.SaveIdempotency(r.Context(), g.DB, req.CredentialID, idemOp, idemKey, idemDigest, status, data)
		}
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		signing.SignResponse(w.Header(), data)
		w.WriteHeader(status)
		_, _ = w.Write(data)
	}

	limit := parsePositiveInt(r.URL.Query().Get("limit"), 20, 100)
	cursor := strings.TrimSpace(r.URL.Query().Get("cursor"))
	statusFilter := strings.TrimSpace(r.URL.Query().Get("status"))
	merchantUserFilter := strings.TrimSpace(r.URL.Query().Get("merchantUserId"))

	switch {
	// ---------- Payin / Payment Orders / Payment Intents ----------
	case r.Method == http.MethodPost && resource == "payment_orders":
		res, err := g.Checkout.CreatePaymentOrder(r.Context(), req.ShopID, req.CredentialID, req.Body)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodGet && resource == "payment_intents":
		respondJSON(http.StatusOK, g.API.ListPaymentIntents(r.Context(), req.ShopID, req.CredentialID, limit, cursor, statusFilter))

	case r.Method == http.MethodGet && piPattern.MatchString(resource):
		trade := service.NormalizePlatformTradeNo(piPattern.FindStringSubmatch(resource)[1])
		res, err := g.Checkout.GetOrder(r.Context(), req.CredentialID, trade)
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodPost && piCancelPattern.MatchString(resource):
		trade := service.NormalizePlatformTradeNo(piCancelPattern.FindStringSubmatch(resource)[1])
		reason, _ := req.Body["reason"].(string)
		res, err := g.Checkout.CancelPaymentIntent(r.Context(), req.ShopID, req.CredentialID, trade, reason)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodPost && piSandboxCompletePattern.MatchString(resource):
		trade := service.NormalizePlatformTradeNo(piSandboxCompletePattern.FindStringSubmatch(resource)[1])
		res, err := g.Checkout.SandboxCompletePayin(r.Context(), req.ShopID, req.CredentialID, trade)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodGet && piPayerPattern.MatchString(resource):
		trade := service.NormalizePlatformTradeNo(piPayerPattern.FindStringSubmatch(resource)[1])
		res, err := g.API.GetIntentPayer(r.Context(), req.ShopID, req.CredentialID, trade)
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		respondJSON(http.StatusOK, res)

	// ---------- Refunds ----------
	case r.Method == http.MethodGet && piRefundPath.MatchString(resource):
		trade := service.NormalizePlatformTradeNo(piRefundPath.FindStringSubmatch(resource)[1])
		data, _ := g.Checkout.RefundsList(r.Context(), req.ShopID, req.CredentialID, trade)
		respondJSON(http.StatusOK, map[string]any{"data": data})

	case r.Method == http.MethodPost && piRefundPath.MatchString(resource):
		trade := service.NormalizePlatformTradeNo(piRefundPath.FindStringSubmatch(resource)[1])
		opts := service.RefundOptions{
			Reason:           strFromBody(req.Body["reason"]),
			RefundStyle:      int(int64FromBody(req.Body["refundStyle"])),
			RefundPayChannel: int(int64FromBody(req.Body["refundPayChannel"])),
			RefundToGateUID:  int64FromBody(req.Body["refundToGateUid"]),
			RefundAddress:    strFromBody(req.Body["refundAddress"]),
			RefundChain:      strFromBody(req.Body["refundChain"]),
			RefundBearType:   int(int64FromBody(req.Body["refundBearType"])),
			Memo:             strFromBody(req.Body["memo"]),
		}
		if v, ok := req.Body["amount"]; ok && v != nil {
			opts.AmountMajor = v
		}
		res, err := g.Checkout.Refund(r.Context(), req.ShopID, req.CredentialID, trade, opts)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodGet && strings.HasPrefix(resource, "refunds/"):
		id := strings.TrimPrefix(resource, "refunds/")
		res, err := g.Checkout.GetRefund(r.Context(), req.ShopID, req.CredentialID, id)
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		respondJSON(http.StatusOK, res)

	// ---------- Payouts ----------
	case r.Method == http.MethodGet && resource == "payouts":
		items, nextCursor, err := g.Payout.ListPayouts(r.Context(), req.ShopID, req.CredentialID, limit, cursor)
		if err != nil {
			writeError(w, http.StatusInternalServerError, "INTERNAL_ERROR")
			return
		}
		out := map[string]any{"data": items, "hasMore": nextCursor != ""}
		if nextCursor != "" {
			out["nextCursor"] = nextCursor
		}
		respondJSON(http.StatusOK, out)

	case r.Method == http.MethodPost && resource == "payouts":
		res, err := g.Payout.CreatePayout(r.Context(), req.ShopID, req.CredentialID, req.Body)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodGet && strings.HasPrefix(resource, "payouts/") && strings.HasSuffix(resource, "/beneficiary"):
		id := strings.TrimPrefix(strings.TrimSuffix(resource, "/beneficiary"), "payouts/")
		res, err := g.Payout.GetPayoutBeneficiary(r.Context(), req.ShopID, req.CredentialID, id)
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodGet && strings.HasPrefix(resource, "payouts/"):
		id := strings.TrimPrefix(resource, "payouts/")
		res, err := g.Payout.GetPayout(r.Context(), req.ShopID, req.CredentialID, id)
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		respondJSON(http.StatusOK, res)

	// ---------- Disputes ----------
	case r.Method == http.MethodGet && resource == "disputes":
		respondJSON(http.StatusOK, g.API.ListDisputes(r.Context(), req.ShopID))

	case r.Method == http.MethodGet && strings.HasPrefix(resource, "disputes/"):
		res, err := g.API.GetDispute(r.Context(), req.ShopID, strings.TrimPrefix(resource, "disputes/"))
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodPost && strings.HasPrefix(resource, "disputes/") && strings.HasSuffix(resource, "/accept"):
		id := strings.TrimPrefix(strings.TrimSuffix(resource, "/accept"), "disputes/")
		res, err := g.API.AcceptDispute(r.Context(), req.ShopID, id)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	// ---------- 商户用户 KYC（店铺维度，支持批量导入） ----------
	case r.Method == http.MethodPost && resource == "merchant_users/batch":
		res, err := g.API.BatchUpsertMerchantUsers(r.Context(), req.ShopID, req.Body)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodGet && resource == "merchant_users":
		respondJSON(http.StatusOK, g.API.ListMerchantUsers(r.Context(), req.ShopID, limit, cursor, merchantUserFilter))

	case r.Method == http.MethodGet && strings.HasPrefix(resource, "merchant_users/"):
		uid := strings.TrimPrefix(resource, "merchant_users/")
		if uid == "" || strings.Contains(uid, "/") {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		res, err := g.API.GetMerchantUser(r.Context(), req.ShopID, uid)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	// ---------- Payers (真实数据库 CRUD) ----------
	case r.Method == http.MethodGet && resource == "payers":
		respondJSON(http.StatusOK, g.API.ListPayers(r.Context(), req.ShopID, req.CredentialID, limit, cursor, merchantUserFilter))

	case r.Method == http.MethodPost && resource == "payers":
		res, err := g.API.CreatePayer(r.Context(), req.ShopID, req.CredentialID, req.Body)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodGet && strings.HasPrefix(resource, "payers/"):
		id := strings.TrimPrefix(resource, "payers/")
		res, err := g.API.GetPayer(r.Context(), req.ShopID, req.CredentialID, id)
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodPatch && strings.HasPrefix(resource, "payers/"):
		id := strings.TrimPrefix(resource, "payers/")
		res, err := g.API.UpdatePayer(r.Context(), req.ShopID, req.CredentialID, id, req.Body)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	// ---------- Statements & Reconciliation ----------
	case r.Method == http.MethodPost && resource == "statements":
		res, err := g.API.PostStatements(r.Context(), req.ShopID, req.Body)
		if err != nil {
			writeServiceError(w, err)
			return
		}
		respondJSON(http.StatusOK, res)

	case r.Method == http.MethodGet && stmtVersionCSVPat.MatchString(resource):
		m := stmtVersionCSVPat.FindStringSubmatch(resource)
		stmtID, _ := strconv.ParseInt(m[1], 10, 64)
		csvText, filename, err := g.API.StatementCSV(r.Context(), req.ShopID, stmtID)
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		w.Header().Set("Content-Type", "text/csv; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		w.Header().Set("Content-Disposition", fmt.Sprintf(`attachment; filename="%s"`, filename))
		csvBytes := []byte(csvText)
		signing.SignResponse(w.Header(), csvBytes)
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write(csvBytes)

	case r.Method == http.MethodGet && (resource == "statements" || strings.HasPrefix(resource, "statements/")):
		sub := strings.TrimPrefix(resource, "statements")
		sub = strings.TrimPrefix(sub, "/")
		res, err := g.API.StatementsList(r.Context(), req.ShopID, sub)
		if err != nil {
			writeError(w, http.StatusNotFound, "NOT_FOUND")
			return
		}
		respondJSON(http.StatusOK, res)

	default:
		writeError(w, http.StatusMethodNotAllowed, "METHOD_NOT_ALLOWED")
	}
}

func (g *Gateway) serveCapabilities(w http.ResponseWriter, r *http.Request, signPath string) {
	req, err := auth.AuthenticateRequest(r.Context(), g.DB, r, signPath)
	if err != nil {
		writeAuthError(w, err)
		return
	}
	if !req.Payin {
		writeError(w, http.StatusForbidden, "FORBIDDEN_CREDENTIAL_SCOPE")
		return
	}
	filter := service.CapabilitiesFilter{
		Currency: strings.ToUpper(strings.TrimSpace(r.URL.Query().Get("currency"))),
		Country:  strings.ToUpper(strings.TrimSpace(r.URL.Query().Get("country"))),
	}
	if amountRaw := strings.TrimSpace(r.URL.Query().Get("amount")); amountRaw != "" {
		cur := strings.ToUpper(strings.TrimSpace(r.URL.Query().Get("currency")))
		if cur != "" {
			if amount, err := service.ParseMajorAmountQuery(amountRaw, cur); err == nil && amount >= 0 {
				filter.Amount = amount
			}
		}
	}
	data, err := g.Payin.ListPaymentCapabilities(r.Context(), req.ShopID, filter)
	if err != nil {
		writeError(w, http.StatusInternalServerError, "INTERNAL_ERROR")
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"data": data})
}

func writeAuthError(w http.ResponseWriter, err error) {
	apiErr := service.WrapOrCode(err.Error())
	writeAPIError(w, http.StatusUnauthorized, apiErr)
}

func writeServiceError(w http.ResponseWriter, err error) {
	var apiErr *service.APIError
	if errors.As(err, &apiErr) {
		writeAPIError(w, httpStatusForCode(apiErr.Code), apiErr)
		return
	}
	raw := strings.TrimSpace(err.Error())
	code := raw
	if !service.IsAPIErrorCode(raw) {
		apiErr = service.WrapOrCode(raw)
		writeAPIError(w, http.StatusBadRequest, apiErr)
		return
	}
	writeAPIError(w, httpStatusForCode(code), service.Err(code, nil))
}

func httpStatusForCode(code string) int {
	switch code {
	case "NOT_FOUND", "ORDER_NOT_FOUND", "MERCHANT_USER_NOT_FOUND", "SANDBOX_ONLY":
		return http.StatusNotFound
	case "MERCHANT_REFERENCE_CONFLICT", "PAYER_ALREADY_EXISTS", "ORDER_ALREADY_SUCCEEDED", "ORDER_NOT_SUCCEEDED", "SANDBOX_SIMULATED_ORDER_ONLY":
		return http.StatusConflict
	case "INSUFFICIENT_BALANCE":
		return http.StatusUnprocessableEntity
	default:
		if strings.HasPrefix(code, "GATEPAY_") {
			return http.StatusBadGateway
		}
		return http.StatusBadRequest
	}
}

func allowCredentialScope(resource string, payin, payout bool) bool {
	switch {
	case resource == "payouts" || strings.HasPrefix(resource, "payouts/"):
		return payout
	case resource == "statements" || strings.HasPrefix(resource, "statements/"):
		return payin && payout
	default:
		return payin
	}
}

func normalizePath(path string) (signPath, resource string) {
	signPath = path
	if strings.HasPrefix(path, "/fizzpay/v1/") {
		signPath = strings.TrimPrefix(path, "/fizzpay")
		resource = strings.TrimPrefix(path, "/fizzpay/v1/")
		return signPath, resource
	}
	resource = strings.TrimPrefix(path, "/v1/")
	return signPath, resource
}

func parsePositiveInt(raw string, def, max int) int {
	n, err := strconv.Atoi(strings.TrimSpace(raw))
	if err != nil || n <= 0 {
		return def
	}
	if n > max {
		return max
	}
	return n
}

func int64FromBody(v any) int64 {
	switch t := v.(type) {
	case float64:
		return int64(t)
	case int64:
		return t
	case int:
		return int64(t)
	case json.Number:
		i, _ := t.Int64()
		return i
	case string:
		i, _ := strconv.ParseInt(strings.TrimSpace(t), 10, 64)
		return i
	default:
		return 0
	}
}

func strFromBody(v any) string {
	if s, ok := v.(string); ok {
		return s
	}
	return ""
}
