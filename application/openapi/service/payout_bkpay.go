package service

import (
	"context"
	"database/sql"
	"encoding/json"
	"fmt"
	"strings"

	"github.com/qingpeng2016/fizzpay/application/openapi/upstream/bkpay"
	"gorm.io/gorm"
)

// ApplyBkPayPayoutCallback 代付异步通知。
func (s *PayoutService) ApplyBkPayPayoutCallback(ctx context.Context, form map[string]string, remark string) error {
	merchantOrderNo := strings.TrimSpace(form["merchantOrderNo"])
	if merchantOrderNo == "" {
		return nil
	}
	var orderID int64
	_ = s.db.WithContext(ctx).Raw(`
SELECT o.id FROM fizzpay_order o
WHERE o.direction='payout' AND o.trade_no=?
ORDER BY o.id DESC LIMIT 1`, merchantOrderNo).Scan(&orderID).Error
	if orderID == 0 {
		return nil
	}
	st := strings.TrimSpace(form["status"])
	orderNo := strings.TrimSpace(form["orderNo"])
	if tradeAmt := strings.TrimSpace(form["amt"]); tradeAmt != "" {
		var row struct {
			Amount   int64  `gorm:"column:amount"`
			Currency string `gorm:"column:currency"`
		}
		_ = s.db.WithContext(ctx).Raw(`SELECT amount, currency FROM fizzpay_order WHERE id=?`, orderID).Scan(&row).Error
		if row.Amount > 0 && !bkpayAmountMatchesMinor(tradeAmt, row.Amount, row.Currency) {
			return fmt.Errorf("AMOUNT_MISMATCH")
		}
	}
	if bkpay.PayoutSuccessStatus(st) {
		return s.settlePayoutSuccess(ctx, orderID, firstNonEmptyStr(orderNo, merchantOrderNo), map[string]any{
			"source":    "bkpay_callback",
			"orderNo":   orderNo,
			"remark":    remark,
			"bizStatus": st,
		})
	}
	if bkpay.PayoutFailedStatus(st) {
		note := strings.TrimSpace(remark)
		if note == "" || strings.EqualFold(note, "SUCCESS") {
			note = st
		}
		return s.failPayoutAndUnfreeze(ctx, orderID, st, note)
	}
	return nil
}

func (s *PayoutService) submitBkPayPayout(
	ctx context.Context,
	orderID int64,
	tradeNo, currency string,
	value int64,
	selected *SelectedChannel,
	ben map[string]any,
	extra map[string]any,
) error {
	client, err := bkpay.NewFromChannelID(ctx, s.db, selected.ChannelID)
	if err != nil {
		_ = s.failPayoutAndUnfreeze(ctx, orderID, "BKPAY_CHANNEL_NOT_CONFIGURED", err.Error())
		return err
	}
	in, err := bkpayPayoutInputFromBeneficiary(tradeNo, currency, value, ben)
	if err != nil {
		_ = s.failPayoutAndUnfreeze(ctx, orderID, "INVALID_BENEFICIARY", err.Error())
		return err
	}
	data, err := client.CreatePayout(ctx, in)
	if err != nil {
		_ = s.failPayoutAndUnfreeze(ctx, orderID, "BKPAY_PAYOUT_FAILED", err.Error())
		return fmt.Errorf("BKPAY_PAYOUT: %w", err)
	}
	orderNo := ""
	if data != nil {
		orderNo = strings.TrimSpace(data["orderNo"])
	}
	if orderNo == "" {
		orderNo = tradeNo
	}
	extra["bkpayOrderNo"] = orderNo
	extraRaw, _ := json.Marshal(extra)
	var whTask *WebhookDeliveryTask
	_ = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		_ = tx.Exec(`UPDATE fizzpay_order_detail SET payment_reference=?, extra=? WHERE order_id=?`, orderNo, string(extraRaw), orderID).Error
		InsertOrderEventTx(tx, orderID, "PAYOUT_SUBMITTED", "已提交 BKPay 代付", orderNo)
		InsertChannelAttemptTx(tx, orderID, selected.ChannelCode, "bkpay", "bkpay_"+in.Type, orderNo, "PROCESSING", map[string]any{
			"orderNo":    orderNo,
			"payoutType": in.Type,
		})
		var ord struct {
			ShopID       int64         `gorm:"column:shop_id"`
			CredentialID sql.NullInt64 `gorm:"column:credential_id"`
			Ref          string        `gorm:"column:merchant_reference"`
			Fee          int64         `gorm:"column:fee"`
		}
		_ = tx.Raw(`SELECT shop_id, credential_id, merchant_reference, fee FROM fizzpay_order WHERE id=?`, orderID).Scan(&ord).Error
		credID := int64(0)
		if ord.CredentialID.Valid {
			credID = ord.CredentialID.Int64
		}
		whTask = EnqueueWebhookTx(
			tx, credID, ord.ShopID, orderID,
			tradeNo, ord.Ref, currency, value,
			"processing", "payout.processing", "payout.processing",
			map[string]any{"orderNo": orderNo, "feeMinor": ord.Fee},
		)
		return nil
	})
	if whTask != nil {
		DispatchWebhookAsync(s.db, whTask)
	}
	return nil
}

func bkpayPayoutInputFromBeneficiary(tradeNo, currency string, value int64, ben map[string]any) (bkpay.PayoutCreateInput, error) {
	typ := strings.ToLower(strings.TrimSpace(strFromAny(ben["type"])))
	name := strings.TrimSpace(strFromAny(ben["name"]))
	email := strings.TrimSpace(strFromAny(ben["email"]))
	phone := normalizeIDPhone(strFromAny(ben["phone"]))
	if typ == "" {
		if strings.TrimSpace(strFromAny(ben["walletCode"])) != "" || strings.TrimSpace(strFromAny(ben["acctWalletCode"])) != "" {
			typ = "wallet"
		} else {
			typ = "bank"
		}
	}
	in := bkpay.PayoutCreateInput{
		MerchantOrderNo: tradeNo,
		AmountMinor:     value,
		Currency:        currency,
		Type:            typ,
		AcctName:        name,
		AcctEmail:       email,
		AcctPhone:       phone,
	}
	if typ == "bank" {
		in.BankCode = firstNonEmptyStr(
			strFromAny(ben["bankCode"]),
			strFromAny(ben["bank_code"]),
		)
		in.AcctBankNo = firstNonEmptyStr(
			strFromAny(ben["accountNumber"]),
			strFromAny(ben["acctBankNo"]),
			strFromAny(ben["account"]),
		)
		if in.AcctName == "" || in.AcctEmail == "" || in.AcctPhone == "" || in.BankCode == "" || in.AcctBankNo == "" {
			return in, fmt.Errorf("bank beneficiary incomplete")
		}
		return in, nil
	}
	in.AcctWalletCode = strings.ToLower(firstNonEmptyStr(
		strFromAny(ben["walletCode"]),
		strFromAny(ben["acctWalletCode"]),
	))
	in.AcctWalletNo = firstNonEmptyStr(
		strFromAny(ben["walletNo"]),
		strFromAny(ben["acctWalletNo"]),
		strFromAny(ben["accountNumber"]),
	)
	if in.AcctName == "" || in.AcctEmail == "" || in.AcctPhone == "" || in.AcctWalletCode == "" || in.AcctWalletNo == "" {
		return in, fmt.Errorf("wallet beneficiary incomplete")
	}
	return in, nil
}