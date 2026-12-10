package service

import (
	"context"
	"crypto/rand"
	"database/sql"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"net/url"
	"strings"
	"time"

	"github.com/qingpeng2016/fizzpay/application/openapi/upstream/gatepay"
	"github.com/qingpeng2016/fizzpay/conf"
	"gorm.io/gorm"
)

// CheckoutService 托管收银台与收款信息服务：真实对接 Gate Pay 与本地 mock 会话。
type CheckoutService struct {
	db     *gorm.DB
	router *ChannelRouter
}

func NewCheckoutService(db *gorm.DB) *CheckoutService {
	return &CheckoutService{db: db, router: NewChannelRouter(db)}
}

func wantsMockCheckout(body map[string]any) bool {
	raw, ok := body["paymentMethodTypes"]
	if !ok {
		return false
	}
	switch t := raw.(type) {
	case []any:
		for _, v := range t {
			if strings.EqualFold(fmt.Sprint(v), "mock") {
				return true
			}
		}
	case []string:
		for _, v := range t {
			if strings.EqualFold(v, "mock") {
				return true
			}
		}
	}
	return false
}

func (s *CheckoutService) CreatePaymentOrder(ctx context.Context, shopID, credID int64, body map[string]any) (map[string]any, error) {
	ref, _ := body["merchantReference"].(string)
	ref = strings.TrimSpace(ref)
	if ref == "" {
		if alt, _ := body["merchantOrderNo"].(string); strings.TrimSpace(alt) != "" {
			ref = strings.TrimSpace(alt)
		}
	}
	amountObj, _ := body["amount"].(map[string]any)
	currency, _ := amountObj["currency"].(string)
	currency = strings.ToUpper(strings.TrimSpace(currency))
	value, err := ParseMajorAmount(amountObj["value"], currency)
	if err != nil {
		return nil, errors.New("INVALID_AMOUNT_OR_REFERENCE")
	}
	successURL, _ := body["successUrl"].(string)
	cancelURL, _ := body["cancelUrl"].(string)
	locale, _ := body["locale"].(string)
	if locale == "" {
		locale = "zh-CN"
	}
	if ref == "" || len(ref) > 72 || currency == "" || len(currency) > 8 {
		return nil, errors.New("INVALID_AMOUNT_OR_REFERENCE")
	}
	if locale != "zh-CN" && locale != "en-US" {
		return nil, errors.New("INVALID_CHECKOUT_SESSION")
	}

	routeIn := resolveRouteInput(body, currency, value)
	routeIn.ShopID = shopID
	selected, err := s.router.RoutePayin(ctx, routeIn)
	if err != nil {
		if errors.Is(err, errNoChannel) && conf.SandboxSimulatedPayin() {
			selected, err = s.router.RoutePayinSandboxFallback(ctx, shopID, routeIn)
		}
		if err != nil {
			if errors.Is(err, errNoChannel) {
				return nil, errors.New("NO_ROUTE_CHANNEL")
			}
			return nil, err
		}
	}

	// hosted_checkout 与 dev_mock 需要合法的回跳地址；payment_info 若提供则校验，不提供允许为空。
	if selected.Flow != flowPaymentInfo {
		if !validReturnURL(successURL) || !validReturnURL(cancelURL) {
			return nil, errors.New("INVALID_AMOUNT_OR_REFERENCE")
		}
	} else {
		if successURL != "" && !validReturnURL(successURL) {
			return nil, errors.New("INVALID_AMOUNT_OR_REFERENCE")
		}
		if cancelURL != "" && !validReturnURL(cancelURL) {
			return nil, errors.New("INVALID_AMOUNT_OR_REFERENCE")
		}
	}

	// 幂等复用同一 merchantReference 的已有订单
	if existingTrade, existingErr := s.findExistingPayinOrder(ctx, shopID, credID, ref, currency, value); existingErr != nil {
		return nil, existingErr
	} else if existingTrade != "" {
		return s.getOrder(ctx, credID, existingTrade)
	}

	// 计费（与 PHP PaymentConfiguration::quoteFee 一致）
	fee, err := QuoteFee(ctx, s.db, shopID, selected.MethodID, selected.ChannelID, currency, value)
	if err != nil {
		return nil, fmt.Errorf("FEE_QUOTE_FAILED: %w", err)
	}
	channelFee, err := QuoteChannelCost(ctx, s.db, selected.ChannelID, selected.MethodID, currency, value)
	if err != nil {
		return nil, fmt.Errorf("CHANNEL_COST_QUOTE_FAILED: %w", err)
	}

	payerID, partyName, partyHint, merchantUserID, payerData, err := s.resolveOrderPayerForOrder(ctx, shopID, credID, body)
	if err != nil {
		return nil, err
	}
	reqFields, reqDocs, err := MergedPayerRequirements(ctx, s.db, selected.MethodID, selected.ChannelID)
	if err != nil {
		return nil, err
	}
	if err := ValidatePayerRequirements(reqFields, reqDocs, payerData); err != nil {
		return nil, err
	}

	methodCode := selected.MethodCode
	if methodCode == "" {
		methodCode = selected.Provider
	}
	country := strings.ToUpper(strings.TrimSpace(routeIn.Country))
	if len(country) != 2 {
		country = ""
	}

	trade, channelReq, _ := NewPayinRefs()
	var orderID int64
	err = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		if err := tx.Exec(`
INSERT INTO fizzpay_order (shop_id, direction, trade_no, merchant_reference, currency, amount, fee, channel_fee, method, state, credential_id, created_at)
VALUES (?, 'payin', ?, ?, ?, ?, ?, ?, ?, 'REQUIRES_CONFIRMATION', ?, UTC_TIMESTAMP())`,
			shopID, trade, ref, currency, value, fee, channelFee, methodCode, credID).Error; err != nil {
			return err
		}
		if err := tx.Raw(`SELECT LAST_INSERT_ID()`).Scan(&orderID).Error; err != nil {
			return err
		}
		var countryArg, partyNameArg, partyHintArg, payerArg, merchantUserArg any
		if country != "" {
			countryArg = country
		}
		if partyName != "" {
			partyNameArg = partyName
		}
		if partyHint != "" {
			partyHintArg = partyHint
		}
		if payerID > 0 {
			payerArg = payerID
		}
		if merchantUserID != "" {
			merchantUserArg = merchantUserID
		}
		if err := tx.Exec(`
INSERT INTO fizzpay_order_detail (order_id, country, channel, channel_request_reference, party_name, party_hint, payer_id, merchant_user_id)
VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
			orderID, countryArg, selected.ChannelCode, channelReq, partyNameArg, partyHintArg, payerArg, merchantUserArg).Error; err != nil {
			return err
		}
		InsertOrderEventTx(tx, orderID, "CREATED", "创建收款订单", FormatMinorDisplay(value, currency))
		return nil
	})
	if err != nil {
		return nil, err
	}

	if conf.SandboxSimulatedPayin() {
		return s.finishSandboxSimulatedPayin(ctx, credID, orderID, trade, currency, value, selected, body)
	}

	chAdapter, adErr := LoadChannelAdapter(ctx, s.db, selected.ChannelID)
	if adErr != nil {
		return nil, Errf("GATE_CHANNEL_NOT_CONFIGURED", adErr.Error(), nil)
	}
	switch {
	case chAdapter.IsGate():
		gateClient, err := s.gateClientForChannel(ctx, selected.ChannelID)
		if err != nil {
			s.markOrderFailed(ctx, orderID, selected.ChannelCode, "gate", "GATE_CHANNEL_NOT_CONFIGURED", err.Error())
			return nil, errors.New("GATE_CHANNEL_NOT_CONFIGURED")
		}
		return s.finishGatePaymentOrder(ctx, credID, orderID, trade, ref, currency, value, successURL, cancelURL, selected, body, gateClient)
	case chAdapter.IsBkpay():
		bkClient, err := s.bkpayClientForChannel(ctx, selected.ChannelID)
		if err != nil {
			s.markOrderFailed(ctx, orderID, selected.ChannelCode, "bkpay", "BKPAY_CHANNEL_NOT_CONFIGURED", err.Error())
			return nil, errors.New("BKPAY_CHANNEL_NOT_CONFIGURED")
		}
		return s.finishBkPayPaymentOrder(ctx, credID, orderID, trade, ref, currency, value, successURL, selected, body, payerData, bkClient)
	case chAdapter.IsMock():
		// 本地 mock 托管收银台
		token, expiresAt, err := s.openSession(ctx, shopID, credID, orderID, successURL, cancelURL, locale)
		if err != nil {
			return nil, err
		}
		base := conf.GetCheckoutBaseURL()
		checkoutPath := "/fizzpay/checkout/index.html?token=" + token
		checkoutURL := checkoutPath
		if base != "" {
			checkoutURL = base + checkoutPath
		}
		extra := map[string]any{
			"flow":        selected.Flow,
			"provider":    "mock",
			"sessionId":   token,
			"checkoutUrl": checkoutURL,
			"expiresAt":   expiresAt.UTC().Format(time.RFC3339),
		}
		s.saveOrderExtra(ctx, orderID, "", extra)
		order, err := s.getOrder(ctx, credID, trade)
		if err != nil {
			return nil, err
		}
		order["sessionId"] = token
		order["checkoutUrl"] = checkoutURL
		order["expiresAt"] = expiresAt.UTC().Format(time.RFC3339)
		return order, nil
	default:
		return nil, Errf("UNSUPPORTED_UPSTREAM_ADAPTER", "渠道绑定的上游接入不可用于收款", map[string]any{
			"adapterCode": chAdapter.AdapterCode,
		})
	}
}

func (s *CheckoutService) findExistingPayinOrder(ctx context.Context, shopID, credID int64, ref, currency string, value int64) (string, error) {
	var existing struct {
		TradeNo      string `gorm:"column:trade_no"`
		Currency     string `gorm:"column:currency"`
		Amount       int64  `gorm:"column:amount"`
		CredentialID int64  `gorm:"column:credential_id"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT trade_no, currency, amount, COALESCE(credential_id, 0) AS credential_id
FROM fizzpay_order
WHERE shop_id=? AND direction='payin' AND merchant_reference=?
LIMIT 1`, shopID, ref).Scan(&existing).Error
	if err != nil {
		return "", err
	}
	if existing.TradeNo == "" {
		return "", nil
	}
	if existing.CredentialID != credID || !strings.EqualFold(existing.Currency, currency) || existing.Amount != value {
		return "", errors.New("MERCHANT_REFERENCE_CONFLICT")
	}
	return existing.TradeNo, nil
}

func (s *CheckoutService) resolveOrderPayerForOrder(ctx context.Context, shopID, credID int64, body map[string]any) (int64, string, string, string, OrderPayerData, error) {
	var data OrderPayerData
	var payerID int64
	partyHint := ""
	resolvedMerchantUserID := ""

	loadByID := func(id int64) bool {
		var p struct {
			ID             int64  `gorm:"column:id"`
			Name           string `gorm:"column:name"`
			Email          string `gorm:"column:email"`
			DocumentType   string `gorm:"column:document_type"`
			DocumentNumber string `gorm:"column:document_number"`
			Address        string `gorm:"column:address"`
			MerchantUserID string `gorm:"column:merchant_user_id"`
		}
		if err := s.db.WithContext(ctx).Raw(`
SELECT id, name, email, document_type, document_number, address, merchant_user_id
FROM fizzpay_payer WHERE shop_id=? AND credential_id=? AND id=? LIMIT 1`,
			shopID, credID, id).Scan(&p).Error; err != nil || p.ID == 0 {
			return false
		}
		payerID = p.ID
		data.Name = strings.TrimSpace(p.Name)
		data.Email = strings.TrimSpace(p.Email)
		data.Address = strings.TrimSpace(p.Address)
		data.DocumentType = strings.TrimSpace(p.DocumentType)
		data.DocumentNumber = strings.TrimSpace(p.DocumentNumber)
		if resolvedMerchantUserID == "" {
			resolvedMerchantUserID = strings.TrimSpace(p.MerchantUserID)
		}
		partyHint = strings.TrimSpace(p.MerchantUserID)
		return true
	}

	payerPublicID := strings.TrimSpace(strFromAny(body["payerId"]))
	if payerPublicID != "" {
		var id int64
		_ = s.db.WithContext(ctx).Raw(`
SELECT id FROM fizzpay_payer WHERE shop_id=? AND credential_id=? AND public_id=? LIMIT 1`,
			shopID, credID, payerPublicID).Scan(&id).Error
		if id > 0 && loadByID(id) {
			if payerObj, ok := body["payer"].(map[string]any); ok {
				overlayPayerFromMap(&data, payerObj)
			}
			return payerID, partyDisplayName(data), partyHint, resolvedMerchantUserID, data, nil
		}
	}

	var payerObj map[string]any
	if po, ok := body["payer"].(map[string]any); ok {
		payerObj = po
	}
	merchantUserID := strings.TrimSpace(strFromAny(body["merchantUserId"]))
	if merchantUserID == "" && payerObj != nil {
		merchantUserID = strings.TrimSpace(strFromAny(payerObj["merchantUserId"]))
	}
	if merchantUserID != "" {
		resolvedMerchantUserID = merchantUserID
		partyHint = merchantUserID
		mu, err := ensureMerchantUserForOrder(ctx, s.db, shopID, merchantUserID, body, payerObj)
		if err != nil {
			return 0, "", "", "", data, err
		}
		data = mu.orderPayerData()
		pid, err := EnsurePayerForMerchantUser(ctx, s.db, shopID, credID, mu)
		if err != nil {
			return 0, "", "", "", data, err
		}
		payerID = pid
		if payerObj != nil {
			overlayPayerFromMap(&data, payerObj)
		}
		return payerID, partyDisplayName(data), partyHint, resolvedMerchantUserID, data, nil
	}
	if payerObj != nil {
		overlayPayerFromMap(&data, payerObj)
	}
	return payerID, partyDisplayName(data), partyHint, resolvedMerchantUserID, data, nil
}

func partyDisplayName(p OrderPayerData) string {
	if n := strings.TrimSpace(p.Name); n != "" {
		return n
	}
	return strings.TrimSpace(p.Email)
}

func (s *CheckoutService) markOrderFailed(ctx context.Context, orderID int64, channelCode, provider, code, note string) {
	_ = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		_ = tx.Exec(`UPDATE fizzpay_order SET state='PAYMENT_FAILED' WHERE id=? AND state NOT IN ('SUCCEEDED','CANCELED')`, orderID).Error
		InsertOrderEventTx(tx, orderID, code, "上游下单失败", note)
		InsertChannelAttemptTx(tx, orderID, channelCode, provider, provider, "", "FAILED", map[string]any{"error": note})
		return nil
	})
}

func (s *CheckoutService) saveOrderExtra(ctx context.Context, orderID int64, paymentRef string, extra map[string]any) {
	raw, _ := json.Marshal(extra)
	if paymentRef != "" {
		_ = s.db.WithContext(ctx).Exec(`
UPDATE fizzpay_order_detail SET payment_reference=?, extra=? WHERE order_id=?`,
			paymentRef, string(raw), orderID).Error
		return
	}
	_ = s.db.WithContext(ctx).Exec(`
UPDATE fizzpay_order_detail SET extra=? WHERE order_id=?`,
		string(raw), orderID).Error
}

func (s *CheckoutService) gateClientForChannel(ctx context.Context, channelID int64) (*gatepay.Client, error) {
	return gatepay.NewFromChannelID(ctx, s.db, channelID)
}

// GateClientForMerchantReference 回调验签：按订单绑定的渠道 code 加载凭证。
func (s *CheckoutService) GateClientForMerchantReference(ctx context.Context, merchantRef string) (*gatepay.Client, error) {
	var channelCode string
	_ = s.db.WithContext(ctx).Raw(`
SELECT d.channel FROM fizzpay_order o
JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.merchant_reference=? OR o.trade_no=? OR d.payment_reference=?
ORDER BY o.id DESC LIMIT 1`, merchantRef, merchantRef, merchantRef).Scan(&channelCode).Error
	channelCode = strings.TrimSpace(channelCode)
	if channelCode == "" {
		return nil, Errf("GATE_CHANNEL_NOT_CONFIGURED", "订单未绑定上游收款渠道", nil)
	}
	return gatepay.NewFromChannelCode(ctx, s.db, channelCode)
}

// GateClientForAnyActiveGate 回调兜底验签：查找激活的 gate 渠道。
func (s *CheckoutService) GateClientForAnyActiveGate(ctx context.Context) (*gatepay.Client, error) {
	var id int64
	_ = s.db.WithContext(ctx).Raw(`
SELECT c.id FROM fizzpay_channel c
LEFT JOIN fizzpay_upstream_adapter a ON a.id = c.upstream_adapter_id
WHERE c.state='ACTIVE'
  AND (a.code='gate.openplatform.v1' OR (c.upstream_adapter_id IS NULL AND LOWER(c.provider)='gate'))
ORDER BY c.priority, c.id LIMIT 1`).Scan(&id).Error
	if id <= 0 {
		return nil, Err("GATE_CHANNEL_NOT_CONFIGURED", nil)
	}
	return gatepay.NewFromChannelID(ctx, s.db, id)
}

func (s *CheckoutService) finishGatePaymentOrder(
	ctx context.Context,
	credID, orderID int64,
	trade, ref, currency string,
	value int64,
	successURL, cancelURL string,
	selected *SelectedChannel,
	body map[string]any,
	gateClient *gatepay.Client,
) (map[string]any, error) {
	goodsName, goodsDetail := "FizzPay Order", ""
	if g, ok := body["goods"].(map[string]any); ok {
		if v, _ := g["goodsName"].(string); strings.TrimSpace(v) != "" {
			goodsName = v
		}
		if v, _ := g["goodsDetail"].(string); v != "" {
			goodsDetail = v
		}
	}
	if desc, _ := body["description"].(string); strings.TrimSpace(desc) != "" && goodsName == "FizzPay Order" {
		goodsName = strings.TrimSpace(desc)
	}

	chain, _ := body["chain"].(string)
	chain = strings.TrimSpace(chain)
	fullCurrType, _ := body["fullCurrType"].(string)
	fullCurrType = strings.TrimSpace(fullCurrType)
	if pi, ok := body["paymentInfo"].(map[string]any); ok {
		if chain == "" {
			if v, _ := pi["chain"].(string); strings.TrimSpace(v) != "" {
				chain = strings.TrimSpace(v)
			}
		}
		if fullCurrType == "" {
			if v, _ := pi["fullCurrType"].(string); strings.TrimSpace(v) != "" {
				fullCurrType = strings.TrimSpace(v)
			}
		}
	}

	amount := gatepay.MinorToDecimal(value, currency)
	var payerID int64
	_ = s.db.WithContext(ctx).Raw(`SELECT COALESCE(payer_id, 0) FROM fizzpay_order_detail WHERE order_id=? LIMIT 1`, orderID).Scan(&payerID).Error
	if payerID <= 0 {
		payerID = orderID
	}
	var channelReq string
	_ = s.db.WithContext(ctx).Raw(`SELECT channel_request_reference FROM fizzpay_order_detail WHERE order_id=? LIMIT 1`, orderID).Scan(&channelReq).Error
	channelReq = strings.TrimSpace(channelReq)
	if channelReq == "" {
		body := RefBodyFromPlatformTrade(trade)
		channelReq = NewChannelRequestNo(RefActionPI, body)
		_ = s.db.WithContext(ctx).Exec(`UPDATE fizzpay_order_detail SET channel_request_reference=? WHERE order_id=?`, channelReq, orderID).Error
	}
	in := gatepay.CheckoutOrderInput{
		MerchantTradeNo: channelReq,
		Currency:        currency,
		OrderAmount:     amount,
		SuccessURL:      successURL,
		CancelURL:       cancelURL,
		GoodsName:       goodsName,
		GoodsDetail:     goodsDetail,
		Chain:           chain,
		FullCurrType:    fullCurrType,
		MerchantUserID:  payerID,
		OrderExpireTime: time.Now().Add(time.Hour).UnixMilli(),
	}

	// 形态一：收款信息 (payment_info) — 带 chain 走 Web3 地址收款，否则走 Native 扫码收款
	if selected.Flow == flowPaymentInfo {
		if chain != "" {
			resp, err := gateClient.CreateAddressOrder(ctx, in)
			if err != nil {
				s.markOrderFailed(ctx, orderID, selected.ChannelCode, "gate", "UPSTREAM_ERROR", err.Error())
				return nil, fmt.Errorf("GATEPAY_ADDRESS: %w", err)
			}
			expires := gatepay.ExpireAtFromMillis(resp.ExpireTime)
			paymentInfo := map[string]any{
				"type":         "address",
				"chain":        resp.ChainInfo.ChainType,
				"address":      resp.ChainInfo.Address,
				"fullCurrType": resp.ChainInfo.FullCurrType,
				"currency":     currency,
				"amount":       amount.String(),
				"expiresAt":    expires.UTC().Format(time.RFC3339),
			}
			extra := map[string]any{
				"flow":        flowPaymentInfo,
				"paymentType": "address",
				"provider":    "gate",
				"prepayId":    resp.PrepayID,
				"paymentInfo": paymentInfo,
				"expiresAt":   expires.UTC().Format(time.RFC3339),
			}
			_ = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
				raw, _ := json.Marshal(extra)
				_ = tx.Exec(`UPDATE fizzpay_order_detail SET payment_reference=?, extra=? WHERE order_id=?`, resp.PrepayID, string(raw), orderID).Error
				InsertOrderEventTx(tx, orderID, "UPSTREAM_CREATED", "已获取链上收款地址", resp.ChainInfo.Address)
				InsertChannelAttemptTx(tx, orderID, selected.ChannelCode, "gate", "gate_address", channelReq, "CREATED", mergeEvidence(upstreamCallEvidence(in, resp), map[string]any{
					"channelReceiptNo": resp.PrepayID,
					"chain":            resp.ChainInfo.ChainType,
					"address":          resp.ChainInfo.Address,
				}))
				return nil
			})
			return s.getOrder(ctx, credID, trade)
		}

		// Native 扫码收款信息
		resp, err := gateClient.CreateNativeOrder(ctx, in)
		if err != nil {
			s.markOrderFailed(ctx, orderID, selected.ChannelCode, "gate", "UPSTREAM_ERROR", err.Error())
			return nil, fmt.Errorf("GATEPAY_NATIVE: %w", err)
		}
		expires := gatepay.ExpireAtFromMillis(resp.ExpireTime)
		paymentInfo := map[string]any{
			"type":      "qr",
			"qrContent": resp.QrContent,
			"location":  resp.Location,
			"currency":  currency,
			"amount":    amount.String(),
			"expiresAt": expires.UTC().Format(time.RFC3339),
		}
		extra := map[string]any{
			"flow":        flowPaymentInfo,
			"paymentType": "qr",
			"provider":    "gate",
			"prepayId":    resp.PrepayID,
			"qrContent":   resp.QrContent,
			"checkoutUrl": resp.Location,
			"paymentInfo": paymentInfo,
			"expiresAt":   expires.UTC().Format(time.RFC3339),
		}
		_ = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
			raw, _ := json.Marshal(extra)
			_ = tx.Exec(`UPDATE fizzpay_order_detail SET payment_reference=?, extra=? WHERE order_id=?`, resp.PrepayID, string(raw), orderID).Error
			InsertOrderEventTx(tx, orderID, "UPSTREAM_CREATED", "已获取扫码收款信息", resp.PrepayID)
			InsertChannelAttemptTx(tx, orderID, selected.ChannelCode, "gate", "gate_native", channelReq, "CREATED", mergeEvidence(upstreamCallEvidence(in, resp), map[string]any{
				"channelReceiptNo": resp.PrepayID,
				"location":         resp.Location,
			}))
			return nil
		})
		return s.getOrder(ctx, credID, trade)
	}

	// 形态二：托管收银台 (hosted_checkout)
	resp, err := gateClient.CreateCheckoutOrder(ctx, in)
	if err != nil {
		s.markOrderFailed(ctx, orderID, selected.ChannelCode, "gate", "UPSTREAM_ERROR", err.Error())
		return nil, fmt.Errorf("GATEPAY_CHECKOUT: %w", err)
	}
	if resp == nil || strings.TrimSpace(resp.Location) == "" {
		s.markOrderFailed(ctx, orderID, selected.ChannelCode, "gate", "UPSTREAM_ERROR", "empty checkout location")
		return nil, errors.New("GATEPAY_EMPTY_LOCATION")
	}
	prepay := resp.PrepayID
	expires := gatepay.ExpireAtFromMillis(resp.ExpireTime)
	extra := map[string]any{
		"flow":        flowHostedCheckout,
		"paymentType": "checkout",
		"provider":    "gate",
		"prepayId":    prepay,
		"checkoutUrl": resp.Location,
		"expiresAt":   expires.UTC().Format(time.RFC3339),
	}
	if resp.QrContent != "" {
		extra["qrContent"] = resp.QrContent
	}
	_ = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		raw, _ := json.Marshal(extra)
		_ = tx.Exec(`UPDATE fizzpay_order_detail SET payment_reference=?, extra=? WHERE order_id=?`, prepay, string(raw), orderID).Error
		InsertOrderEventTx(tx, orderID, "UPSTREAM_CREATED", "已创建 Gate 收银台", prepay)
		InsertChannelAttemptTx(tx, orderID, selected.ChannelCode, "gate", "gate_checkout", channelReq, "CREATED", mergeEvidence(upstreamCallEvidence(in, resp), map[string]any{
			"channelReceiptNo": prepay,
			"location":         resp.Location,
		}))
		return nil
	})
	return s.getOrder(ctx, credID, trade)
}

func (s *CheckoutService) openSession(ctx context.Context, shopID, credID, orderID int64, success, cancel, locale string) (string, time.Time, error) {
	brandJSON := []byte(`{"display_name":"Sandbox Store","color":"#196e5c","locale":"zh-CN"}`)
	if conf.IsSandbox() {
		var snap string
		_ = s.db.WithContext(ctx).Raw(`
SELECT CONCAT('{"display_name":', JSON_QUOTE(display_name), ',"color":', JSON_QUOTE(color),
  ',"locale":', JSON_QUOTE(locale), ',"support_email":', JSON_QUOTE(IFNULL(support_email,'')),
  ',"support_url":', JSON_QUOTE(IFNULL(support_url,'')), '}')
FROM fizzpay_checkout_brand WHERE shop_id=? LIMIT 1`, shopID).Scan(&snap).Error
		if snap != "" {
			brandJSON = []byte(snap)
		}
	} else {
		var snap string
		if err := s.db.WithContext(ctx).Raw(`SELECT display_name FROM fizzpay_checkout_brand WHERE shop_id=?`, shopID).Scan(&snap).Error; err != nil || snap == "" {
			return "", time.Time{}, Err("MERCHANT_CHECKOUT_BRAND_MISSING", nil)
		}
	}
	token := randHex(24)
	csrf := randHex(16)
	expires := time.Now().UTC().Add(30 * time.Minute)
	err := s.db.WithContext(ctx).Exec(`
INSERT INTO fizzpay_checkout_session
(token, submitted_csrf, order_id, credential_id, success_url, cancel_url, locale, brand_snapshot, expires_at, state, created_at)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'OPEN', UTC_TIMESTAMP())`,
		token, csrf, orderID, credID, success, cancel, locale, string(brandJSON), expires).Error
	if err != nil {
		return "", time.Time{}, err
	}
	return token, expires, nil
}

func (s *CheckoutService) getOrder(ctx context.Context, credID int64, trade string) (map[string]any, error) {
	tradeKeys := PlatformTradeWhereArgs(trade)
	var row struct {
		ID        int64          `gorm:"column:id"`
		TradeNo   string         `gorm:"column:trade_no"`
		Ref       string         `gorm:"column:merchant_reference"`
		Currency  string         `gorm:"column:currency"`
		Amount    int64          `gorm:"column:amount"`
		State     string         `gorm:"column:state"`
		Captured  int64          `gorm:"column:captured"`
		Refunded  int64          `gorm:"column:refunded"`
		Fee       int64          `gorm:"column:fee"`
		Method    string         `gorm:"column:method"`
		CreatedAt time.Time      `gorm:"column:created_at"`
		Channel   sql.NullString `gorm:"column:channel"`
		PayRef    sql.NullString `gorm:"column:payment_reference"`
		Extra     sql.NullString `gorm:"column:extra"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT o.id, o.trade_no, o.merchant_reference, o.currency, o.amount, o.state, o.captured, o.refunded, o.fee, o.method, o.created_at,
       d.channel, d.payment_reference, d.extra
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.credential_id=? AND o.trade_no IN (?, ?) AND o.direction='payin' LIMIT 1`,
		credID, tradeKeys[0], tradeKeys[len(tradeKeys)-1]).Scan(&row).Error
	if err != nil || row.TradeNo == "" {
		return nil, errors.New("NOT_FOUND")
	}
	out := map[string]any{
		"status":    strings.ToLower(row.State),
		"method":    row.Method,
		"createdAt": row.CreatedAt.UTC().Format(time.RFC3339),
	}
	AppendMerchantOrderIDs(out, row.TradeNo, row.Ref)
	for k, v := range PayinOrderAmountFields(row.Amount, row.Captured, row.Refunded, row.Fee, row.Currency) {
		out[k] = v
	}
	if row.Extra.Valid && strings.TrimSpace(row.Extra.String) != "" {
		var extra map[string]any
		if json.Unmarshal([]byte(row.Extra.String), &extra) == nil {
			if clean := SanitizePayinExtraForMerchant(extra); clean != nil {
				for k, v := range clean {
					out[k] = v
				}
			}
		}
	}
	return out, nil
}

func (s *CheckoutService) GetOrder(ctx context.Context, credID int64, trade string) (map[string]any, error) {
	_ = s.syncGateOrder(ctx, trade)
	return s.getOrder(ctx, credID, trade)
}

func (s *CheckoutService) syncGateOrder(ctx context.Context, trade string) error {
	var row struct {
		ID         int64          `gorm:"column:id"`
		Channel    sql.NullString `gorm:"column:channel"`
		Ref        string         `gorm:"column:merchant_reference"`
		ChannelReq sql.NullString `gorm:"column:channel_request_reference"`
		State      string         `gorm:"column:state"`
		Prepay     sql.NullString `gorm:"column:payment_reference"`
		Extra      sql.NullString `gorm:"column:extra"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT o.id, d.channel, o.merchant_reference, d.channel_request_reference, o.state, d.payment_reference, d.extra
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.trade_no=? AND o.direction='payin' LIMIT 1`, trade).Scan(&row).Error
	if err != nil || row.ID == 0 || !row.Channel.Valid || strings.TrimSpace(row.Channel.String) == "" {
		return err
	}
	if row.State == "SUCCEEDED" || row.State == "CANCELED" || row.State == "PAYMENT_FAILED" {
		return nil
	}
	gateClient, err := gatepay.NewFromChannelCode(ctx, s.db, row.Channel.String)
	if err != nil {
		return err
	}
	prepay := ""
	if row.Prepay.Valid {
		prepay = row.Prepay.String
	}
	var extra map[string]any
	if row.Extra.Valid {
		_ = json.Unmarshal([]byte(row.Extra.String), &extra)
	}
	// 地址支付走 QueryAddressOrder，其它走 QueryOrder
	var upstreamStatus string
	var txID string
	gateMerchantNo := strings.TrimSpace(row.ChannelReq.String)
	if gateMerchantNo == "" {
		gateMerchantNo = row.Ref
	}
	if extra["paymentType"] == "address" {
		resp, err := gateClient.QueryAddressOrder(ctx, gateMerchantNo, prepay)
		if err != nil || resp == nil {
			return err
		}
		upstreamStatus = resp.Status
		txID = resp.TransactionID
	} else {
		resp, err := gateClient.QueryOrder(ctx, gateMerchantNo, prepay)
		if err != nil || resp == nil {
			return err
		}
		upstreamStatus = resp.Status
		txID = resp.TransactionID
	}

	if gatepay.GateSuccessStatuses(upstreamStatus) {
		return s.settlePayinSuccess(ctx, row.ID, firstNonEmptyStr(txID, prepay, gateMerchantNo), "gate", map[string]any{
			"source":         "gate_query_sync",
			"upstreamStatus": upstreamStatus,
			"transactionId":  txID,
			"prepayId":       prepay,
		})
	}
	if gatepay.GateClosedOrFailedStatuses(upstreamStatus) {
		return s.applyPayinClosedOrFailed(ctx, row.ID, upstreamStatus, "gate_query_sync")
	}
	return nil
}

// SettlePayinOpts 收单成功入账可选行为。
type SettlePayinOpts struct {
	SkipWebhook  bool
	WebhookData  map[string]any // 合并进 payment_intent.succeeded 载荷（如沙盒标记）
}

// finishSandboxSimulatedPayin 沙盒：跳过上游开单，订单待支付；入账与 Webhook 由 SandboxCompletePayin 触发。
func (s *CheckoutService) finishSandboxSimulatedPayin(
	ctx context.Context,
	credID, orderID int64,
	trade, currency string,
	value int64,
	selected *SelectedChannel,
	body map[string]any,
) (map[string]any, error) {
	chain := strings.TrimSpace(fmt.Sprint(body["chain"]))
	expiresAt := time.Now().UTC().Add(30 * time.Minute).Format(time.RFC3339)
	refBody := RefBodyFromPlatformTrade(trade)
	channelRef := NewChannelRequestNo(RefActionPI, refBody)
	extra := map[string]any{
		"flow":             selected.Flow,
		"provider":         selected.Provider,
		"sandboxSimulated": true,
		"expiresAt":        expiresAt,
	}
	switch selected.Flow {
	case flowPaymentInfo:
		if chain != "" {
			extra["paymentType"] = "address"
			amountStr := gatepay.MinorToDecimal(value, currency).String()
			extra["paymentInfo"] = map[string]any{
				"type":      "address",
				"chain":     chain,
				"address":   "SANDBOX-MOCK-ADDRESS-" + trade,
				"currency":  currency,
				"amount":    amountStr,
				"expiresAt": expiresAt,
			}
		} else {
			extra["paymentType"] = "qr"
			extra["qrContent"] = "sandbox://mock-qr/" + trade
			extra["paymentInfo"] = map[string]any{
				"type":      "qr",
				"qrContent": "sandbox://mock-qr/" + trade,
				"currency":  currency,
				"expiresAt": expiresAt,
			}
		}
	default:
		base := strings.TrimRight(conf.GetCheckoutBaseURL(), "/")
		checkoutURL := "/fizzpay/checkout/index.html?sandboxTrade=" + trade
		if base != "" {
			checkoutURL = base + checkoutURL
		}
		extra["checkoutUrl"] = checkoutURL
	}
	s.saveOrderExtra(ctx, orderID, channelRef, extra)
	_ = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		_ = tx.Exec(`UPDATE fizzpay_order SET state='REQUIRES_ACTION' WHERE id=? AND state NOT IN ('SUCCEEDED','CANCELED','PAYMENT_FAILED')`, orderID).Error
		note := "沙盒待支付，可调用 sandbox/complete 模拟付款成功"
		if selected.Flow == flowPaymentInfo {
			InsertOrderEventTx(tx, orderID, "UPSTREAM_CREATED", "沙盒收款信息已就绪", channelRef)
		} else {
			InsertOrderEventTx(tx, orderID, "UPSTREAM_CREATED", "沙盒收银台已就绪", channelRef)
		}
		InsertOrderEventTx(tx, orderID, "SANDBOX_AWAITING_PAYMENT", note, "")
		InsertChannelAttemptTx(tx, orderID, selected.ChannelCode, selected.Provider, selected.Provider, channelRef, "CREATED", map[string]any{
			"sandboxSimulated": true,
			"flow":             selected.Flow,
		})
		return nil
	})
	return s.getOrder(ctx, credID, trade)
}

func payinExtraSandboxSimulated(extra sql.NullString) bool {
	if !extra.Valid || strings.TrimSpace(extra.String) == "" {
		return false
	}
	var m map[string]any
	if json.Unmarshal([]byte(extra.String), &m) != nil {
		return false
	}
	v, ok := m["sandboxSimulated"]
	if !ok {
		return false
	}
	switch t := v.(type) {
	case bool:
		return t
	case string:
		return strings.EqualFold(t, "true") || t == "1"
	default:
		return false
	}
}

func payinStateSandboxCompletable(state string) bool {
	switch state {
	case "REQUIRES_CONFIRMATION", "REQUIRES_ACTION", "PROCESSING", "REQUIRES_CAPTURE":
		return true
	default:
		return false
	}
}

func providerFromOrderExtra(extra sql.NullString, fallback string) string {
	if extra.Valid && strings.TrimSpace(extra.String) != "" {
		var m map[string]any
		if json.Unmarshal([]byte(extra.String), &m) == nil {
			if p := strings.TrimSpace(fmt.Sprint(m["provider"])); p != "" && p != "<nil>" {
				return p
			}
		}
	}
	if fallback != "" {
		return fallback
	}
	return "sandbox"
}

// SandboxCompletePayin 沙盒：模拟付款成功（入账 + payment_intent.succeeded）；已终态订单仅补发 Webhook（幂等）。
func (s *CheckoutService) SandboxCompletePayin(ctx context.Context, shopID, credID int64, trade string) (map[string]any, error) {
	if !conf.IsSandbox() {
		return nil, errors.New("SANDBOX_ONLY")
	}
	trade = strings.TrimSpace(trade)
	var row struct {
		ID           int64          `gorm:"column:id"`
		TradeNo      string         `gorm:"column:trade_no"`
		Ref          string         `gorm:"column:merchant_reference"`
		Currency     string         `gorm:"column:currency"`
		Amount       int64          `gorm:"column:amount"`
		Fee          int64          `gorm:"column:fee"`
		State        string         `gorm:"column:state"`
		CredentialID sql.NullInt64  `gorm:"column:credential_id"`
		PayRef       sql.NullString `gorm:"column:payment_reference"`
		Extra        sql.NullString `gorm:"column:extra"`
		Channel      sql.NullString `gorm:"column:channel"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT o.id, o.trade_no, o.merchant_reference, o.currency, o.amount, o.fee, o.state, o.credential_id,
       d.payment_reference, d.extra, d.channel
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.trade_no=? AND o.direction='payin' LIMIT 1`, shopID, trade).Scan(&row).Error
	if err != nil || row.ID == 0 {
		return nil, errors.New("NOT_FOUND")
	}
	if row.CredentialID.Valid && row.CredentialID.Int64 != credID {
		return nil, errors.New("NOT_FOUND")
	}
	if !payinExtraSandboxSimulated(row.Extra) {
		return nil, errors.New("SANDBOX_SIMULATED_ORDER_ONLY")
	}
	switch row.State {
	case "CANCELED", "PAYMENT_FAILED":
		return nil, errors.New("ORDER_NOT_SUCCEEDED")
	}

	webhookPayload := map[string]any{
		"captured": MajorAmountFloat(row.Amount, row.Currency),
		"fee":      MajorAmountFloat(row.Fee, row.Currency),
		"sandboxComplete": true,
	}
	channelRef := channelReceiptFromSandboxComplete(row.TradeNo)
	if row.PayRef.Valid && strings.TrimSpace(row.PayRef.String) != "" {
		channelRef = strings.TrimSpace(row.PayRef.String)
	}
	provider := providerFromOrderExtra(row.Extra, "")

	if payinStateSandboxCompletable(row.State) {
		evidence := map[string]any{
			"sandboxSimulated": true,
			"sandboxComplete":  true,
		}
		if err := s.settlePayinSuccess(ctx, row.ID, channelRef, provider, evidence, SettlePayinOpts{
			WebhookData: webhookPayload,
		}); err != nil {
			return nil, err
		}
		out, err := s.getOrder(ctx, credID, trade)
		if err != nil {
			return nil, err
		}
		out["webhook"] = map[string]any{"status": "dispatched"}
		return out, nil
	}

	if row.State != "SUCCEEDED" {
		return nil, errors.New("ORDER_NOT_SUCCEEDED")
	}

	var delivered int64
	_ = s.db.WithContext(ctx).Raw(`
SELECT COUNT(1) FROM fizzpay_webhook_event
WHERE order_id=? AND event_type='payment_intent.succeeded' AND state='DELIVERED'`, row.ID).Scan(&delivered).Error
	if delivered > 0 {
		out, _ := s.getOrder(ctx, credID, trade)
		if out == nil {
			out = map[string]any{"id": trade}
		}
		out["webhook"] = map[string]any{"status": "already_delivered"}
		return out, nil
	}
	var webhookTask *WebhookDeliveryTask
	err = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		webhookTask = EnqueueWebhookTx(
			tx, credID, shopID, row.ID,
			row.TradeNo, row.Ref, row.Currency, row.Amount,
			"succeeded", "payment_intent.succeeded", "payment_intent.succeeded",
			webhookPayload,
		)
		return nil
	})
	if err != nil {
		return nil, err
	}
	if webhookTask != nil {
		DispatchWebhookAsync(s.db, webhookTask)
	}
	out, err := s.getOrder(ctx, credID, trade)
	if err != nil {
		return nil, err
	}
	out["webhook"] = map[string]any{"status": "dispatched"}
	return out, nil
}

// settlePayinSuccess 统一收单成功入账事务（计账本、扣手续费、更新状态、写事件与渠道流水、推送商户 Webhook）。
func (s *CheckoutService) settlePayinSuccess(ctx context.Context, orderID int64, channelRef, provider string, evidence map[string]any, opts ...SettlePayinOpts) error {
	skipWebhook := false
	if len(opts) > 0 {
		skipWebhook = opts[0].SkipWebhook
	}
	var webhookTask *WebhookDeliveryTask
	err := s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		var order struct {
			ID           int64          `gorm:"column:id"`
			ShopID       int64          `gorm:"column:shop_id"`
			TradeNo      string         `gorm:"column:trade_no"`
			Ref          string         `gorm:"column:merchant_reference"`
			Currency     string         `gorm:"column:currency"`
			Amount       int64          `gorm:"column:amount"`
			Fee          int64          `gorm:"column:fee"`
			State        string         `gorm:"column:state"`
			CredentialID sql.NullInt64  `gorm:"column:credential_id"`
			Channel      sql.NullString `gorm:"column:channel"`
		}
		if err := tx.Raw(`
SELECT o.id, o.shop_id, o.trade_no, o.merchant_reference, o.currency, o.amount, o.fee, o.state, o.credential_id, d.channel
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.id=? AND o.direction='payin' FOR UPDATE`, orderID).Scan(&order).Error; err != nil {
			return err
		}
		if order.ID == 0 || order.State == "SUCCEEDED" || order.State == "CANCELED" {
			return nil
		}
		// 锁商户行，与 PHP CheckoutFlow::capture 一致
		_ = tx.Exec(`SELECT id FROM team_shop WHERE id=? FOR UPDATE`, order.ShopID).Error

		bal, err := LockBalanceTx(tx, order.ShopID, order.Currency)
		if err != nil {
			return err
		}
		net := order.Amount - order.Fee
		if net < 0 {
			net = 0
		}
		debt := minInt64(net, bal.Receivable)
		changes := map[string]int64{
			"receivable": -debt,
			"available":  order.Amount - debt,
		}
		if err := PostBalanceTx(tx, order.ShopID, order.Currency, changes, order.TradeNo, "PAYMENT_CAPTURE"); err != nil {
			return err
		}
		if order.Fee > 0 {
			if err := PostBalanceTx(tx, order.ShopID, order.Currency, map[string]int64{"available": -order.Fee}, order.TradeNo, "PAYMENT_FEE"); err != nil {
				return err
			}
		}
		if err := tx.Exec(`UPDATE fizzpay_order SET state='SUCCEEDED', captured=amount WHERE id=?`, order.ID).Error; err != nil {
			return err
		}
		if channelRef != "" {
			_ = tx.Exec(`UPDATE fizzpay_order_detail SET payment_reference=COALESCE(NULLIF(payment_reference,''), ?) WHERE order_id=?`, channelRef, order.ID).Error
		}
		InsertOrderEventTx(tx, order.ID, "PAYMENT_CAPTURE", "收款成功并入账", FormatMinorDisplay(order.Amount, order.Currency))
		chCode := ""
		if order.Channel.Valid {
			chCode = order.Channel.String
		}
		InsertChannelAttemptTx(tx, order.ID, chCode, provider, provider, channelRef, "COMPLETED", evidence)
		if !skipWebhook && order.CredentialID.Valid && order.CredentialID.Int64 > 0 {
			whData := map[string]any{
				"captured": MajorAmountFloat(order.Amount, order.Currency),
				"fee":      MajorAmountFloat(order.Fee, order.Currency),
			}
			if len(opts) > 0 && len(opts[0].WebhookData) > 0 {
				for k, v := range opts[0].WebhookData {
					whData[k] = v
				}
			}
			webhookTask = EnqueueWebhookTx(
				tx, order.CredentialID.Int64, order.ShopID, order.ID,
				order.TradeNo, order.Ref, order.Currency, order.Amount,
				"succeeded", "payment_intent.succeeded", "payment_intent.succeeded",
				whData,
			)
		}
		return nil
	})
	if err == nil && webhookTask != nil {
		DispatchWebhookAsync(s.db, webhookTask)
	}
	return err
}

func (s *CheckoutService) applyPayinClosedOrFailed(ctx context.Context, orderID int64, upstreamStatus, source string) error {
	upper := strings.ToUpper(strings.TrimSpace(upstreamStatus))
	targetState := "PAYMENT_FAILED"
	eventCode := "PAYMENT_FAILED"
	eventLabel := "支付失败"
	webhookType := "payment_intent.payment_failed"
	webhookStatus := "payment_failed"
	if strings.Contains(upper, "CLOSE") || strings.Contains(upper, "CANCEL") || strings.Contains(upper, "EXPIRE") {
		targetState = "CANCELED"
		eventCode = "PAYMENT_CANCELED"
		eventLabel = "订单已关闭/过期"
		webhookType = "payment_intent.canceled"
		webhookStatus = "canceled"
	}

	var webhookTask *WebhookDeliveryTask
	err := s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		var order struct {
			ID           int64          `gorm:"column:id"`
			ShopID       int64          `gorm:"column:shop_id"`
			TradeNo      string         `gorm:"column:trade_no"`
			Ref          string         `gorm:"column:merchant_reference"`
			Currency     string         `gorm:"column:currency"`
			Amount       int64          `gorm:"column:amount"`
			State        string         `gorm:"column:state"`
			CredentialID sql.NullInt64  `gorm:"column:credential_id"`
			Channel      sql.NullString `gorm:"column:channel"`
		}
		if err := tx.Raw(`
SELECT o.id, o.shop_id, o.trade_no, o.merchant_reference, o.currency, o.amount, o.state, o.credential_id, d.channel
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.id=? AND o.direction='payin' FOR UPDATE`, orderID).Scan(&order).Error; err != nil {
			return err
		}
		if order.ID == 0 || order.State == "SUCCEEDED" || order.State == targetState {
			return nil
		}
		if err := tx.Exec(`UPDATE fizzpay_order SET state=? WHERE id=?`, targetState, order.ID).Error; err != nil {
			return err
		}
		_ = tx.Exec(`UPDATE fizzpay_checkout_session SET state='CANCELLED' WHERE order_id=? AND state IN ('OPEN','CHALLENGE','PROCESSING')`, order.ID).Error
		InsertOrderEventTx(tx, order.ID, eventCode, eventLabel, upstreamStatus)
		chCode := ""
		if order.Channel.Valid {
			chCode = order.Channel.String
		}
		InsertChannelAttemptTx(tx, order.ID, chCode, "gate", "gate", order.Ref, targetState, map[string]any{
			"source":         source,
			"upstreamStatus": upstreamStatus,
		})
		if order.CredentialID.Valid && order.CredentialID.Int64 > 0 {
			webhookTask = EnqueueWebhookTx(
				tx, order.CredentialID.Int64, order.ShopID, order.ID,
				order.TradeNo, order.Ref, order.Currency, order.Amount,
				webhookStatus, webhookType, webhookType,
				map[string]any{"upstreamStatus": upstreamStatus},
			)
		}
		return nil
	})
	if err == nil && webhookTask != nil {
		DispatchWebhookAsync(s.db, webhookTask)
	}
	return err
}

// ApplyGatePaySuccess 由 Gate 异步回调触发收单成功入账（修复原 method='gate' 过滤 bug，走完整账本与回调）。
func (s *CheckoutService) ApplyGatePaySuccess(ctx context.Context, merchantTradeNo, prepayID, txHash string) error {
	var orderID int64
	_ = s.db.WithContext(ctx).Raw(`
SELECT o.id FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.direction='payin' AND (
  (? <> '' AND o.merchant_reference = ?)
  OR (? <> '' AND d.payment_reference = ?)
  OR (? <> '' AND d.channel_request_reference = ?)
)
ORDER BY o.id DESC LIMIT 1`, merchantTradeNo, merchantTradeNo, prepayID, prepayID, merchantTradeNo, merchantTradeNo).Scan(&orderID).Error
	if orderID == 0 {
		return errors.New("ORDER_NOT_FOUND")
	}
	return s.settlePayinSuccess(ctx, orderID, firstNonEmptyStr(txHash, prepayID, merchantTradeNo), "gate", map[string]any{
		"source":          "gate_callback",
		"merchantTradeNo": merchantTradeNo,
		"prepayId":        prepayID,
		"txHash":          txHash,
	})
}

// ApplyGatePayClosedOrFailed 由 Gate 异步回调触发关闭/失败处理。
func (s *CheckoutService) ApplyGatePayClosedOrFailed(ctx context.Context, merchantTradeNo, prepayID, bizStatus string) error {
	var orderID int64
	_ = s.db.WithContext(ctx).Raw(`
SELECT o.id FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.direction='payin' AND (
  (? <> '' AND o.merchant_reference = ?)
  OR (? <> '' AND d.payment_reference = ?)
  OR (? <> '' AND d.channel_request_reference = ?)
)
ORDER BY o.id DESC LIMIT 1`, merchantTradeNo, merchantTradeNo, prepayID, prepayID, merchantTradeNo, merchantTradeNo).Scan(&orderID).Error
	if orderID == 0 {
		return nil
	}
	return s.applyPayinClosedOrFailed(ctx, orderID, bizStatus, "gate_callback")
}

// CancelPaymentIntent 主动取消未支付的收款意图（若为 Gate 渠道同步调用上游 CloseOrder）。
func (s *CheckoutService) CancelPaymentIntent(ctx context.Context, shopID, credID int64, trade, reason string) (map[string]any, error) {
	var row struct {
		ID         int64          `gorm:"column:id"`
		TradeNo    string         `gorm:"column:trade_no"`
		Ref        string         `gorm:"column:merchant_reference"`
		ChannelReq sql.NullString `gorm:"column:channel_request_reference"`
		State      string         `gorm:"column:state"`
		Channel    sql.NullString `gorm:"column:channel"`
		Prepay     sql.NullString `gorm:"column:payment_reference"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT o.id, o.trade_no, o.merchant_reference, d.channel_request_reference, o.state, d.channel, d.payment_reference
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.credential_id=? AND o.trade_no=? AND o.direction='payin' LIMIT 1`,
		shopID, credID, trade).Scan(&row).Error
	if err != nil || row.ID == 0 {
		return nil, errors.New("NOT_FOUND")
	}
	if row.State == "CANCELED" {
		return s.getOrder(ctx, credID, trade)
	}
	if row.State == "SUCCEEDED" {
		return nil, errors.New("ORDER_ALREADY_SUCCEEDED")
	}

	// 如果是 Gate 渠道订单，同步调用上游关单接口
	if row.Channel.Valid && strings.TrimSpace(row.Channel.String) != "" {
		if gateClient, err := gatepay.NewFromChannelCode(ctx, s.db, row.Channel.String); err == nil {
			prepay := ""
			if row.Prepay.Valid {
				prepay = row.Prepay.String
			}
			gateMerchantNo := strings.TrimSpace(row.ChannelReq.String)
			if gateMerchantNo == "" {
				gateMerchantNo = row.Ref
			}
			_, closeErr := gateClient.CloseOrder(ctx, gateMerchantNo, prepay)
			if closeErr != nil {
				// 某些状态（如上游已关闭/已过期）允许继续落本地取消，但如果上游已支付则需同步后报错
				if syncErr := s.syncGateOrder(ctx, trade); syncErr == nil {
					var latestState string
					_ = s.db.WithContext(ctx).Raw(`SELECT state FROM fizzpay_order WHERE id=?`, row.ID).Scan(&latestState).Error
					if latestState == "SUCCEEDED" {
						return nil, errors.New("ORDER_ALREADY_SUCCEEDED")
					}
				}
			}
		}
	}

	note := strings.TrimSpace(reason)
	if note == "" {
		note = "MERCHANT_CANCELED"
	}
	if err := s.applyPayinClosedOrFailed(ctx, row.ID, "CANCELED", "merchant_cancel:"+note); err != nil {
		return nil, err
	}
	return s.getOrder(ctx, credID, trade)
}

func (s *CheckoutService) SessionByToken(ctx context.Context, token string) (map[string]any, error) {
	type sess struct {
		Token      string
		State      string
		CSRF       string `gorm:"column:submitted_csrf"`
		ExpiresAt  time.Time
		SuccessURL string `gorm:"column:success_url"`
		CancelURL  string `gorm:"column:cancel_url"`
		Brand      []byte `gorm:"column:brand_snapshot"`
		TradeNo    string
		Ref        string `gorm:"column:merchant_reference"`
		Currency   string
		Amount     int64
		ShopName   string `gorm:"column:shop_name"`
	}
	var srow sess
	err := s.db.WithContext(ctx).Raw(`
SELECT c.token, c.state, c.submitted_csrf, c.expires_at, c.success_url, c.cancel_url, c.brand_snapshot,
       o.trade_no, o.merchant_reference, o.currency, o.amount, ts.name AS shop_name
FROM fizzpay_checkout_session c
JOIN fizzpay_order o ON o.id = c.order_id
JOIN team_shop ts ON ts.id = o.shop_id
WHERE c.token = ? LIMIT 1`, token).Scan(&srow).Error
	if err != nil || srow.Token == "" {
		return nil, errors.New("NOT_FOUND")
	}
	var brand map[string]any
	_ = json.Unmarshal(srow.Brand, &brand)
	return map[string]any{
		"token": srow.Token, "state": srow.State, "csrf": srow.CSRF,
		"expiresAt": srow.ExpiresAt, "successUrl": srow.SuccessURL, "cancelUrl": srow.CancelURL,
		"tradeNo": srow.TradeNo, "merchantReference": srow.Ref,
		"currency": srow.Currency, "amount": srow.Amount, "shopName": srow.ShopName,
		"brand": brand,
	}, nil
}

func (s *CheckoutService) Advance(ctx context.Context, token, csrf, action string, challenge bool) error {
	sess, err := s.SessionByToken(ctx, token)
	if err != nil {
		return Err("CHECKOUT_SESSION_INVALID", nil)
	}
	if sess["csrf"] != csrf {
		return Err("CHECKOUT_SESSION_INVALID", nil)
	}
	state, _ := sess["state"].(string)
	switch action {
	case "cancel":
		return s.db.WithContext(ctx).Exec(`UPDATE fizzpay_checkout_session SET state='CANCELLED' WHERE token=?`, token).Error
	case "confirm":
		if state != "OPEN" {
			return Err("PAYMENT_ACTION_NOT_ALLOWED", nil)
		}
		if challenge {
			_ = s.db.Exec(`UPDATE fizzpay_checkout_session SET state='CHALLENGE' WHERE token=?`, token).Error
			return nil
		}
		_ = s.db.Exec(`UPDATE fizzpay_checkout_session SET state='PROCESSING', ready_at=UTC_TIMESTAMP()+INTERVAL 2 SECOND WHERE token=?`, token).Error
		return s.db.Exec(`UPDATE fizzpay_order SET state='PROCESSING' WHERE trade_no=?`, sess["tradeNo"]).Error
	case "challenge":
		return s.db.Exec(`UPDATE fizzpay_checkout_session SET state='PROCESSING', ready_at=UTC_TIMESTAMP()+INTERVAL 2 SECOND WHERE token=?`, token).Error
	case "settle":
		return s.capture(ctx, token, sess["tradeNo"].(string))
	}
	return Err("PAYMENT_ACTION_NOT_ALLOWED", nil)
}

func (s *CheckoutService) capture(ctx context.Context, token, tradeNo string) error {
	var orderID int64
	if err := s.db.WithContext(ctx).Raw(`SELECT id FROM fizzpay_order WHERE trade_no=? AND direction='payin' LIMIT 1`, tradeNo).Scan(&orderID).Error; err != nil || orderID == 0 {
		return errors.New("ORDER_NOT_FOUND")
	}
	if err := s.settlePayinSuccess(ctx, orderID, "MOCK-"+tradeNo, "mock", map[string]any{"environment": "sandbox", "token": token}); err != nil {
		return err
	}
	return s.db.WithContext(ctx).Exec(`UPDATE fizzpay_checkout_session SET state='SUCCEEDED' WHERE token=?`, token).Error
}

func randHex(n int) string {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

func int64FromAny(v any) int64 {
	switch t := v.(type) {
	case float64:
		return int64(t)
	case json.Number:
		i, _ := t.Int64()
		return i
	case int64:
		return t
	case int:
		return int64(t)
	default:
		return 0
	}
}

func validReturnURL(raw string) bool {
	u, err := url.Parse(raw)
	return err == nil && (u.Scheme == "http" || u.Scheme == "https") && u.Host != ""
}

func minInt64(a, b int64) int64 {
	if a < b {
		return a
	}
	return b
}

func firstNonEmptyStr(vals ...string) string {
	for _, v := range vals {
		if s := strings.TrimSpace(v); s != "" {
			return s
		}
	}
	return ""
}

// ---------- Refunds ----------

func (s *CheckoutService) RefundsList(ctx context.Context, shopID, credID int64, trade string) ([]map[string]any, error) {
	tradeKeys := PlatformTradeWhereArgs(trade)
	type refundRow struct {
		ID                 string    `gorm:"column:id"`
		UpstreamReference  string    `gorm:"column:upstreamReference"`
		Amount             int64     `gorm:"column:amount"`
		Currency           string    `gorm:"column:currency"`
		Reason             string    `gorm:"column:reason"`
		Status             string    `gorm:"column:status"`
		CreatedAt          time.Time `gorm:"column:createdAt"`
	}
	var raw []refundRow
	err := s.db.WithContext(ctx).Raw(`
SELECT r.reference AS id, r.upstream_reference AS upstreamReference, r.amount AS amount, o.currency AS currency,
       r.reason AS reason, r.state AS status, r.created_at AS createdAt
FROM fizzpay_refund r JOIN fizzpay_order o ON o.id=r.order_id
WHERE o.shop_id=? AND o.credential_id=? AND o.trade_no IN (?, ?)
ORDER BY r.id DESC LIMIT 100`, shopID, credID, tradeKeys[0], tradeKeys[len(tradeKeys)-1]).Scan(&raw).Error
	rows := make([]map[string]any, 0, len(raw))
	for _, r := range raw {
		rows = append(rows, map[string]any{
			"id":               r.ID,
			"platformRefundNo": r.ID,
			"amount":           MajorAmountFloat(r.Amount, r.Currency),
			"currency":            r.Currency,
			"reason":              r.Reason,
			"status":              r.Status,
			"createdAt":           r.CreatedAt.UTC().Format(time.RFC3339),
		})
	}
	return rows, err
}

// RefundOptions 发起退款时的可选参数（兼容原路退与指定退到链上/Gate UID）。
type RefundOptions struct {
	AmountMajor      any
	Reason           string
	RefundStyle      int
	RefundPayChannel int
	RefundToGateUID  int64
	RefundAddress    string
	RefundChain      string
	RefundBearType   int
	Memo             string
}

func (s *CheckoutService) Refund(ctx context.Context, shopID, credID int64, trade string, opts RefundOptions) (map[string]any, error) {
	reason := strings.TrimSpace(opts.Reason)
	if reason == "" || len([]rune(reason)) > 120 {
		return nil, errors.New("INVALID_REFUND_REASON")
	}

	var order struct {
		ID       int64          `gorm:"column:id"`
		TradeNo  string         `gorm:"column:trade_no"`
		Ref      string         `gorm:"column:merchant_reference"`
		Captured int64          `gorm:"column:captured"`
		Refunded int64          `gorm:"column:refunded"`
		Currency string         `gorm:"column:currency"`
		State    string         `gorm:"column:state"`
		Channel  sql.NullString `gorm:"column:channel"`
		Prepay   sql.NullString `gorm:"column:payment_reference"`
		Extra    sql.NullString `gorm:"column:extra"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT o.id, o.trade_no, o.merchant_reference, o.captured, o.refunded, o.currency, o.state, d.channel, d.payment_reference, d.extra
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.credential_id=? AND o.trade_no=? AND o.direction='payin' LIMIT 1`,
		shopID, credID, trade).Scan(&order).Error
	if err != nil || order.ID == 0 || order.State != "SUCCEEDED" || order.Captured <= 0 {
		return nil, errors.New("ORDER_NOT_CAPTURED")
	}

	var disputeHeld int64
	_ = s.db.WithContext(ctx).Raw(`
SELECT COALESCE(SUM(amount), 0) FROM fizzpay_dispute
WHERE order_id=? AND state NOT IN ('COMPLETED','ACCEPTED','VOIDED','WON','LOST')`, order.ID).Scan(&disputeHeld).Error
	remaining := order.Captured - order.Refunded - disputeHeld
	amt := remaining
	if opts.AmountMajor != nil {
		parsed, err := ParseMajorAmount(opts.AmountMajor, order.Currency)
		if err != nil || parsed <= 0 {
			return nil, errors.New("INVALID_REFUND")
		}
		amt = parsed
	}
	if amt <= 0 || amt > remaining {
		return nil, errors.New("REFUND_EXCEEDS_CAPTURED")
	}

	// 预先检查余额是否充足，避免先向 Gate 退完钱本地余额不够
	var avail int64
	_ = s.db.WithContext(ctx).Raw(`SELECT COALESCE(available, 0) FROM fizzpay_balance WHERE shop_id=? AND currency=?`, shopID, order.Currency).Scan(&avail).Error
	if avail < amt {
		return nil, errors.New("INSUFFICIENT_BALANCE")
	}

	refundID, _, _ := NewRefundRefs()
	upstreamRef := ""
	refundState := "succeeded"

	sandboxSimulated := payinExtraSandboxSimulated(order.Extra)
	prepay := ""
	if order.Prepay.Valid {
		prepay = strings.TrimSpace(order.Prepay.String)
	}
	if sandboxSimulated || strings.HasPrefix(prepay, "SANDBOX-") {
		if !conf.IsSandbox() {
			return nil, errors.New("SANDBOX_SIMULATED_ORDER_ONLY")
		}
		upstreamRef = "SANDBOX-" + refundID
	} else if order.Channel.Valid && strings.TrimSpace(order.Channel.String) != "" {
		// 真实 Gate 渠道订单：调用 Gate Pay V2 退款接口
		if gateClient, gErr := gatepay.NewFromChannelCode(ctx, s.db, order.Channel.String); gErr == nil {
			if prepay == "" {
				return nil, errors.New("UPSTREAM_PREPAY_ID_MISSING")
			}
			decAmt := gatepay.MinorToDecimal(amt, order.Currency)
			resp, err := gateClient.CreateRefundV2(ctx, gatepay.RefundV2Input{
				RefundRequestID:  refundID,
				PrepayID:         prepay,
				RefundAmount:     decAmt.String(),
				RefundReason:     reason,
				RefundStyle:      opts.RefundStyle,
				RefundPayChannel: opts.RefundPayChannel,
				RefundToGateUID:  opts.RefundToGateUID,
				RefundAddress:    opts.RefundAddress,
				RefundChain:      opts.RefundChain,
				RefundBearType:   opts.RefundBearType,
				Memo:             opts.Memo,
			})
			if err != nil {
				return nil, fmt.Errorf("GATEPAY_REFUND: %w", err)
			}
			if resp != nil {
				if resp.ErrMsg != "" && resp.RefundGateID == "" {
					return nil, fmt.Errorf("GATEPAY_REFUND: %s", resp.ErrMsg)
				}
				upstreamRef = firstNonEmptyStr(resp.RefundGateID, resp.RefundRequestID)
			}
			refundState = "processing"
		}
	}

	var webhookTask *WebhookDeliveryTask
	err = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		// 事务内再次加锁复核可退余额
		var locked struct {
			Captured int64
			Refunded int64
		}
		if err := tx.Raw(`SELECT captured, refunded FROM fizzpay_order WHERE id=? FOR UPDATE`, order.ID).Scan(&locked).Error; err != nil {
			return err
		}
		if amt > locked.Captured-locked.Refunded-disputeHeld {
			return errors.New("REFUND_EXCEEDS_CAPTURED")
		}
		if err := PostBalanceTx(tx, shopID, order.Currency, map[string]int64{"available": -amt}, refundID, "PAYMENT_REFUND"); err != nil {
			if errors.Is(err, ErrInsufficientBalance) {
				return errors.New("INSUFFICIENT_BALANCE")
			}
			return err
		}
		if err := tx.Exec(`UPDATE fizzpay_order SET refunded=refunded+? WHERE id=?`, amt, order.ID).Error; err != nil {
			return err
		}
		if err := tx.Exec(`
INSERT INTO fizzpay_refund (order_id, reference, upstream_reference, amount, reason, state, created_at)
VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())`,
			order.ID, refundID, upstreamRef, amt, reason, refundState).Error; err != nil {
			return err
		}
		label := "退款成功"
		whType := "payment_intent.refund_succeeded"
		if refundState == "processing" {
			label = "退款处理中"
		}
		InsertOrderEventTx(tx, order.ID, "REFUND-"+refundID, label, FormatMinorDisplay(amt, order.Currency))
		if order.Channel.Valid && order.Channel.String != "" {
			InsertChannelAttemptTx(tx, order.ID, order.Channel.String, "refund", "refund", firstNonEmptyStr(upstreamRef, refundID), strings.ToUpper(refundState), map[string]any{
				"refundId":          refundID,
				"upstreamReference": upstreamRef,
				"amount": MajorAmountFloat(amt, order.Currency),
			})
		}
		webhookTask = EnqueueWebhookTx(
			tx, credID, shopID, order.ID,
			order.TradeNo, order.Ref, order.Currency, amt,
			refundState, whType, refundID,
			map[string]any{"refundId": refundID, "upstreamReference": upstreamRef},
		)
		return nil
	})
	if err != nil {
		return nil, err
	}
	if webhookTask != nil {
		DispatchWebhookAsync(s.db, webhookTask)
	}
	return map[string]any{
		"id":               refundID,
		"platformRefundNo": refundID,
		"tradeNo":          order.TradeNo,
		"platformTradeNo":  order.TradeNo,
		"amount":           MajorAmountFloat(amt, order.Currency),
		"currency":         order.Currency,
		"status":           refundState,
		"reason":           reason,
	}, nil
}

// GetRefund 查询单笔退款（若为 Gate 退款且处理中，主动调 QueryRefundV2 同步状态）。
func (s *CheckoutService) GetRefund(ctx context.Context, shopID, credID int64, refundRef string) (map[string]any, error) {
	var row struct {
		ID          int64          `gorm:"column:id"`
		OrderID     int64          `gorm:"column:order_id"`
		TradeNo     string         `gorm:"column:trade_no"`
		Currency    string         `gorm:"column:currency"`
		Reference   string         `gorm:"column:reference"`
		UpstreamRef string         `gorm:"column:upstream_reference"`
		Amount      int64          `gorm:"column:amount"`
		Reason      string         `gorm:"column:reason"`
		State       string         `gorm:"column:state"`
		CreatedAt   time.Time      `gorm:"column:created_at"`
		Channel     sql.NullString `gorm:"column:channel"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT r.id, r.order_id, o.trade_no, o.currency, r.reference, r.upstream_reference, r.amount, r.reason, r.state, r.created_at, d.channel
FROM fizzpay_refund r
JOIN fizzpay_order o ON o.id = r.order_id
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.credential_id=? AND r.reference=? LIMIT 1`, shopID, credID, refundRef).Scan(&row).Error
	if err != nil || row.ID == 0 {
		return nil, errors.New("NOT_FOUND")
	}

	// Gate 渠道且非终态，主动查单同步
	if row.State == "processing" && row.Channel.Valid && strings.TrimSpace(row.Channel.String) != "" {
		if gateClient, err := gatepay.NewFromChannelCode(ctx, s.db, row.Channel.String); err == nil {
			if resp, err := gateClient.QueryRefundV2(ctx, row.Reference); err == nil && resp != nil {
				if resp.GateRefundID != "" && row.UpstreamRef == "" {
					row.UpstreamRef = resp.GateRefundID
				}
				if gatepay.GateSuccessStatuses(resp.Status) {
					row.State = "succeeded"
					_ = s.db.WithContext(ctx).Exec(`UPDATE fizzpay_refund SET state='succeeded', upstream_reference=? WHERE id=?`, row.UpstreamRef, row.ID).Error
				} else if gatepay.GateClosedOrFailedStatuses(resp.Status) {
					_ = s.markRefundFailedAndRevert(ctx, row.ID, row.UpstreamRef, resp.RefundFailReason)
					row.State = "failed"
				}
			}
		}
	}

	return map[string]any{
		"id":                row.Reference,
		"platformRefundNo":  row.Reference,
		"paymentIntentId":   row.TradeNo,
		"platformTradeNo":   row.TradeNo,
		"tradeNo":           row.TradeNo,
		"amount":            MajorAmountFloat(row.Amount, row.Currency),
		"currency":          row.Currency,
		"status":            row.State,
		"reason":            row.Reason,
		"createdAt":         row.CreatedAt.UTC().Format(time.RFC3339),
	}, nil
}

// ApplyGateRefundCallback 处理 Gate 退款异步回调。
func (s *CheckoutService) ApplyGateRefundCallback(ctx context.Context, cb gatepay.CallbackData) error {
	ref := strings.TrimSpace(cb.RefundRequestID)
	if ref == "" {
		return nil
	}
	var row struct {
		ID    int64  `gorm:"column:id"`
		State string `gorm:"column:state"`
	}
	_ = s.db.WithContext(ctx).Raw(`SELECT id, state FROM fizzpay_refund WHERE reference=? LIMIT 1`, ref).Scan(&row).Error
	if row.ID == 0 {
		return nil
	}
	st := firstNonEmptyStr(cb.BizStatus, cb.Status)
	if gatepay.GateSuccessStatuses(st) {
		return s.db.WithContext(ctx).Exec(`UPDATE fizzpay_refund SET state='succeeded', upstream_reference=COALESCE(NULLIF(?, ''), upstream_reference) WHERE id=?`, cb.RefundGateID, row.ID).Error
	}
	if gatepay.GateClosedOrFailedStatuses(st) {
		return s.markRefundFailedAndRevert(ctx, row.ID, cb.RefundGateID, st)
	}
	return nil
}

// markRefundFailedAndRevert 退款上游失败时，退回商户可用余额并回滚 fizzpay_order.refunded。
func (s *CheckoutService) markRefundFailedAndRevert(ctx context.Context, refundRowID int64, upstreamRef, reason string) error {
	return s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		var r struct {
			ID        int64  `gorm:"column:id"`
			OrderID   int64  `gorm:"column:order_id"`
			ShopID    int64  `gorm:"column:shop_id"`
			Currency  string `gorm:"column:currency"`
			Reference string `gorm:"column:reference"`
			Amount    int64  `gorm:"column:amount"`
			State     string `gorm:"column:state"`
		}
		if err := tx.Raw(`
SELECT r.id, r.order_id, o.shop_id, o.currency, r.reference, r.amount, r.state
FROM fizzpay_refund r JOIN fizzpay_order o ON o.id=r.order_id
WHERE r.id=? FOR UPDATE`, refundRowID).Scan(&r).Error; err != nil {
			return err
		}
		if r.ID == 0 || r.State == "failed" {
			return nil
		}
		if err := tx.Exec(`UPDATE fizzpay_refund SET state='failed', upstream_reference=COALESCE(NULLIF(?, ''), upstream_reference) WHERE id=?`, upstreamRef, r.ID).Error; err != nil {
			return err
		}
		if err := tx.Exec(`UPDATE fizzpay_order SET refunded=GREATEST(0, refunded-?) WHERE id=?`, r.Amount, r.OrderID).Error; err != nil {
			return err
		}
		if err := PostBalanceTx(tx, r.ShopID, r.Currency, map[string]int64{"available": r.Amount}, r.Reference, "PAYMENT_REFUND_REVERT"); err != nil {
			return err
		}
		InsertOrderEventTx(tx, r.OrderID, "REFUND-FAIL-"+r.Reference, "退款失败已冲正", reason)
		return nil
	})
}
