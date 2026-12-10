package service

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"strings"

	"github.com/qingpeng2016/fizzpay/application/openapi/upstream/bkpay"
	"github.com/shopspring/decimal"
	"gorm.io/gorm"
)

func (s *CheckoutService) bkpayClientForChannel(ctx context.Context, channelID int64) (*bkpay.Client, error) {
	return bkpay.NewFromChannelID(ctx, s.db, channelID)
}

// BkPayClientForMerchantID 回调按 merchantId 加载渠道。
func (s *CheckoutService) BkPayClientForMerchantID(ctx context.Context, merchantID string) (*bkpay.Client, error) {
	return bkpay.NewFromMerchantID(ctx, s.db, merchantID)
}

// BkPayClientForAnyActive 回调兜底：任一激活 BKPay 渠道。
func (s *CheckoutService) BkPayClientForAnyActive(ctx context.Context) (*bkpay.Client, error) {
	var id int64
	_ = s.db.WithContext(ctx).Raw(`
SELECT c.id FROM fizzpay_channel c
LEFT JOIN fizzpay_upstream_adapter a ON a.id = c.upstream_adapter_id
WHERE c.state='ACTIVE'
  AND (a.code='bkpay.openapi.v1' OR (c.upstream_adapter_id IS NULL AND LOWER(c.provider)='bkpay'))
ORDER BY c.priority, c.id LIMIT 1`).Scan(&id).Error
	if id <= 0 {
		return nil, errors.New("BKPAY_CHANNEL_NOT_CONFIGURED")
	}
	return bkpay.NewFromChannelID(ctx, s.db, id)
}

func (s *CheckoutService) finishBkPayPaymentOrder(
	ctx context.Context,
	credID, orderID int64,
	trade, ref, currency string,
	value int64,
	successURL string,
	selected *SelectedChannel,
	body map[string]any,
	payer OrderPayerData,
	client *bkpay.Client,
) (map[string]any, error) {
	_ = ref
	goodsName := "FizzPay Order"
	if g, ok := body["goods"].(map[string]any); ok {
		if v, _ := g["goodsName"].(string); strings.TrimSpace(v) != "" {
			goodsName = v
		}
	}
	if desc, _ := body["description"].(string); strings.TrimSpace(desc) != "" && goodsName == "FizzPay Order" {
		goodsName = strings.TrimSpace(desc)
	}
	payName := strings.TrimSpace(payer.Name)
	if payName == "" {
		payName = "John Doe"
	}
	payEmail := strings.TrimSpace(payer.Email)
	if payEmail == "" {
		payEmail = "user@gmail.com"
	}
	payPhone := payerPhoneFromBody(body)
	if payPhone == "" {
		payPhone = "81234567890"
	}
	tradeType := "QRIS"
	if code := strings.ToUpper(strings.TrimSpace(selected.MethodCode)); code != "" && code != "QRIS" {
		tradeType = code
	}
	cashier := selected.Flow != flowPaymentInfo
	in := bkpay.PayinCreateInput{
		MerchantPayNo: trade,
		TradeType:     tradeType,
		AmountMinor:   value,
		Currency:      currency,
		GoodsName:     goodsName,
		PayUserName:   payName,
		PayUserPhone:  payPhone,
		PayUserEmail:  payEmail,
		Cashier:       cashier,
		FrontBackURL:  strings.TrimSpace(successURL),
	}
	resp, err := client.CreatePayin(ctx, in)
	if err != nil {
		s.markOrderFailed(ctx, orderID, selected.ChannelCode, "bkpay", "UPSTREAM_ERROR", err.Error())
		return nil, fmt.Errorf("BKPAY_CREATE: %w", err)
	}
	payURL := strings.TrimSpace(resp.URL)
	extra := map[string]any{
		"flow":        selected.Flow,
		"provider":    "bkpay",
		"prepayId":    resp.PayNo,
		"tradeType":   resp.TradeType,
		"paymentType": "qr",
	}
	if cashier {
		extra["paymentType"] = "hosted"
		extra["checkoutUrl"] = payURL
	} else {
		extra["paymentInfo"] = map[string]any{
			"type":      "qr",
			"qrContent": payURL,
			"currency":  currency,
			"amount":    resp.TradeAmt,
		}
		extra["qrContent"] = payURL
	}
	_ = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		raw, _ := json.Marshal(extra)
		_ = tx.Exec(`UPDATE fizzpay_order_detail SET payment_reference=?, extra=? WHERE order_id=?`, resp.PayNo, string(raw), orderID).Error
		InsertOrderEventTx(tx, orderID, "UPSTREAM_CREATED", "已提交 BKPay 收款单", resp.PayNo)
		InsertChannelAttemptTx(tx, orderID, selected.ChannelCode, "bkpay", "bkpay_"+strings.ToLower(tradeType), resp.PayNo, "CREATED", map[string]any{
			"payNo":     resp.PayNo,
			"tradeType": resp.TradeType,
			"urlKind":   extra["paymentType"],
		})
		return nil
	})
	_ = s.db.WithContext(ctx).Exec(`UPDATE fizzpay_order SET state='REQUIRES_ACTION' WHERE id=? AND state='REQUIRES_CONFIRMATION'`, orderID)
	return s.getOrder(ctx, credID, trade)
}

func payerPhoneFromBody(body map[string]any) string {
	if po, ok := body["payer"].(map[string]any); ok {
		for _, key := range []string{"phone", "mobile", "payUserPhone"} {
			if v := strings.TrimSpace(strFromAny(po[key])); v != "" {
				return normalizeIDPhone(v)
			}
		}
	}
	for _, key := range []string{"payUserPhone", "phone"} {
		if v := strings.TrimSpace(strFromAny(body[key])); v != "" {
			return normalizeIDPhone(v)
		}
	}
	return ""
}

func normalizeIDPhone(s string) string {
	s = strings.TrimSpace(s)
	s = strings.TrimPrefix(s, "+62")
	s = strings.TrimPrefix(s, "62")
	return strings.TrimSpace(s)
}

// ApplyBkPayPayinCallback 代收异步通知。
func (s *CheckoutService) ApplyBkPayPayinCallback(ctx context.Context, form map[string]string) error {
	merchantPayNo := strings.TrimSpace(form["merchantPayNo"])
	if merchantPayNo == "" {
		return nil
	}
	tradeStatus := strings.TrimSpace(form["tradeStatus"])
	payNo := strings.TrimSpace(form["payNo"])
	var row struct {
		ID       int64  `gorm:"column:id"`
		Amount   int64  `gorm:"column:amount"`
		Currency string `gorm:"column:currency"`
	}
	_ = s.db.WithContext(ctx).Raw(`
SELECT o.id, o.amount, o.currency FROM fizzpay_order o
WHERE o.direction='payin' AND o.trade_no=?
ORDER BY o.id DESC LIMIT 1`, merchantPayNo).Scan(&row).Error
	if row.ID == 0 {
		return errors.New("ORDER_NOT_FOUND")
	}
	if tradeAmt := strings.TrimSpace(form["tradeAmt"]); tradeAmt != "" {
		if !bkpayAmountMatchesMinor(tradeAmt, row.Amount, row.Currency) {
			return errors.New("AMOUNT_MISMATCH")
		}
	}
	if bkpay.PayinSuccessStatus(tradeStatus) {
		return s.settlePayinSuccess(ctx, row.ID, firstNonEmptyStr(payNo, merchantPayNo), "bkpay", map[string]any{
			"source":        "bkpay_callback",
			"merchantPayNo": merchantPayNo,
			"payNo":         payNo,
			"tradeAmt":      form["tradeAmt"],
			"actualAmt":     form["actualAmt"],
		})
	}
	if bkpay.PayinFailedStatus(tradeStatus) {
		return s.applyPayinClosedOrFailed(ctx, row.ID, tradeStatus, "bkpay_callback")
	}
	return nil
}

func bkpayAmountMatchesMinor(amt string, minor int64, currency string) bool {
	d, err := decimal.NewFromString(strings.TrimSpace(amt))
	if err != nil {
		return false
	}
	var expect decimal.Decimal
	if strings.EqualFold(currency, "JPY") {
		expect = decimal.New(minor, 0)
	} else {
		expect = decimal.New(minor, -2)
	}
	return d.Equal(expect)
}