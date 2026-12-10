package service

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"strconv"
	"strings"
	"time"

	"github.com/qingpeng2016/fizzpay/application/openapi/upstream/gatepay"
	"github.com/qingpeng2016/fizzpay/conf"
	"gorm.io/gorm"
)

// PayoutService 真实代付出款服务（支持 Gate Pay 链上提现、Gate UID 站内转账、及本地 mock 出款）。
type PayoutService struct {
	db     *gorm.DB
	router *ChannelRouter
}

func NewPayoutService(db *gorm.DB) *PayoutService {
	return &PayoutService{db: db, router: NewChannelRouter(db)}
}

// CreatePayout 创建一笔代付出款订单并冻结商户可用余额。
func (s *PayoutService) CreatePayout(ctx context.Context, shopID, credID int64, body map[string]any) (map[string]any, error) {
	ref, _ := body["merchantOrderNo"].(string)
	ref = strings.TrimSpace(ref)
	if ref == "" {
		if alt, _ := body["merchantReference"].(string); strings.TrimSpace(alt) != "" {
			ref = strings.TrimSpace(alt)
		}
	}
	amountObj, _ := body["amount"].(map[string]any)
	currency, _ := amountObj["currency"].(string)
	currency = strings.ToUpper(strings.TrimSpace(currency))
	value, err := ParseMajorAmount(amountObj["value"], currency)
	if err != nil {
		return nil, errors.New("INVALID_PAYOUT_REQUEST")
	}
	if ref == "" || len(ref) > 72 || currency == "" || len(currency) > 8 {
		return nil, errors.New("INVALID_PAYOUT_REQUEST")
	}

	ben, _ := body["beneficiary"].(map[string]any)
	if ben == nil {
		return nil, errors.New("BENEFICIARY_REQUIRED")
	}
	payoutType, _ := ben["type"].(string)
	payoutType = strings.ToLower(strings.TrimSpace(payoutType))
	address, _ := ben["address"].(string)
	address = strings.TrimSpace(address)
	chain, _ := ben["chain"].(string)
	chain = strings.TrimSpace(chain)
	memo, _ := ben["memo"].(string)
	memo = strings.TrimSpace(memo)
	benName, _ := ben["name"].(string)
	benName = strings.TrimSpace(benName)
	gateUID := parseInt64Flexible(ben["gateUid"])
	if gateUID == 0 {
		gateUID = parseInt64Flexible(ben["userId"])
	}

	if payoutType == "" {
		if gateUID > 0 {
			payoutType = "gate_uid"
		} else if address != "" {
			payoutType = "onchain"
		} else if w := strings.TrimSpace(strFromAny(ben["walletCode"])); w != "" {
			payoutType = "wallet"
		} else if b := strings.TrimSpace(strFromAny(ben["bankCode"])); b != "" {
			payoutType = "bank"
		}
	}
	switch payoutType {
	case "onchain":
		if address == "" || chain == "" {
			return nil, errors.New("BENEFICIARY_ADDRESS_AND_CHAIN_REQUIRED")
		}
	case "gate_uid":
		if gateUID <= 0 {
			return nil, errors.New("BENEFICIARY_GATE_UID_REQUIRED")
		}
	case "bank", "wallet":
		// BKPay 印尼银行卡 / 电子钱包出款
	default:
		return nil, errors.New("UNSUPPORTED_BENEFICIARY_TYPE")
	}

	// 幂等检查
	var existing struct {
		TradeNo      string `gorm:"column:trade_no"`
		Currency     string `gorm:"column:currency"`
		Amount       int64  `gorm:"column:amount"`
		CredentialID int64  `gorm:"column:credential_id"`
	}
	if err := s.db.WithContext(ctx).Raw(`
SELECT trade_no, currency, amount, COALESCE(credential_id, 0) AS credential_id
FROM fizzpay_order WHERE shop_id=? AND direction='payout' AND merchant_reference=? LIMIT 1`,
		shopID, ref).Scan(&existing).Error; err != nil {
		return nil, err
	}
	if existing.TradeNo != "" {
		if existing.CredentialID != credID || !strings.EqualFold(existing.Currency, currency) || existing.Amount != value {
			return nil, errors.New("MERCHANT_REFERENCE_CONFLICT")
		}
		return s.getPayout(ctx, shopID, credID, existing.TradeNo)
	}

	routeIn := resolveRouteInput(body, currency, value)
	routeIn.ShopID = shopID
	selected, err := s.router.RoutePayout(ctx, routeIn)
	if err != nil {
		if errors.Is(err, errNoChannel) {
			return nil, errors.New("NO_ROUTE_CHANNEL")
		}
		return nil, err
	}

	fee, err := QuoteFee(ctx, s.db, shopID, selected.MethodID, selected.ChannelID, currency, value)
	if err != nil {
		return nil, fmt.Errorf("FEE_QUOTE_FAILED: %w", err)
	}
	channelFee, err := QuoteChannelCost(ctx, s.db, selected.ChannelID, selected.MethodID, currency, value)
	if err != nil {
		return nil, fmt.Errorf("CHANNEL_COST_QUOTE_FAILED: %w", err)
	}
	totalFreeze := value + fee

	desc, _ := body["description"].(string)
	desc = strings.TrimSpace(desc)
	if desc == "" {
		if rmk, _ := body["remark"].(string); strings.TrimSpace(rmk) != "" {
			desc = strings.TrimSpace(rmk)
		}
	}

	benSnapshot := map[string]any{
		"type": payoutType,
		"name": benName,
	}
	partyHint := ""
	if payoutType == "onchain" {
		benSnapshot["chain"] = chain
		benSnapshot["address"] = address
		if memo != "" {
			benSnapshot["memo"] = memo
		}
		partyHint = chain + ":" + maskTail(address)
	} else {
		benSnapshot["gateUid"] = gateUID
		partyHint = fmt.Sprintf("UID:%d", gateUID)
	}
	if benName == "" {
		benName = partyHint
	}

	extra := map[string]any{
		"provider":    selected.Provider,
		"payoutType":  payoutType,
		"beneficiary": benSnapshot,
		"description": desc,
	}
	extraJSON, _ := json.Marshal(extra)

	tradeNo, channelReq, _ := NewPayoutRefs()
	methodCode := selected.MethodCode
	if methodCode == "" {
		methodCode = selected.Provider
	}

	var orderID int64
	err = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		if err := PostBalanceTx(tx, shopID, currency, map[string]int64{
			"available": -totalFreeze,
			"frozen":    totalFreeze,
		}, tradeNo, "PAYOUT_FREEZE"); err != nil {
			if errors.Is(err, ErrInsufficientBalance) {
				return errors.New("INSUFFICIENT_BALANCE")
			}
			return err
		}
		if err := tx.Exec(`
INSERT INTO fizzpay_order (shop_id, direction, trade_no, merchant_reference, currency, amount, fee, channel_fee, method, state, credential_id, created_at)
VALUES (?, 'payout', ?, ?, ?, ?, ?, ?, ?, 'PROCESSING', ?, UTC_TIMESTAMP())`,
			shopID, tradeNo, ref, currency, value, fee, channelFee, methodCode, credID).Error; err != nil {
			return err
		}
		if err := tx.Raw(`SELECT LAST_INSERT_ID()`).Scan(&orderID).Error; err != nil {
			return err
		}
		if err := tx.Exec(`
INSERT INTO fizzpay_order_detail (order_id, channel, channel_request_reference, party_name, party_hint, extra)
VALUES (?, ?, ?, ?, ?, ?)`,
			orderID, selected.ChannelCode, channelReq, truncateStr(benName, 120), truncateStr(partyHint, 120), string(extraJSON)).Error; err != nil {
			return err
		}
		InsertOrderEventTx(tx, orderID, "PAYOUT_CREATED", "创建出款单并冻结余额", FormatMinorDisplay(totalFreeze, currency))
		return nil
	})
	if err != nil {
		return nil, err
	}

	if conf.SandboxSimulatedPayout() {
		if err := s.finishSandboxSimulatedPayout(ctx, shopID, credID, orderID, tradeNo, ref, currency, value, fee, selected, extra); err != nil {
			return nil, err
		}
		return s.getPayout(ctx, shopID, credID, tradeNo)
	}

	chAdapter, adErr := LoadChannelAdapter(ctx, s.db, selected.ChannelID)
	if adErr != nil {
		return nil, errors.New("GATE_CHANNEL_NOT_CONFIGURED")
	}
	switch {
	case chAdapter.IsBkpay():
		if payoutType != "bank" && payoutType != "wallet" {
			_ = s.failPayoutAndUnfreeze(ctx, orderID, "UNSUPPORTED_BENEFICIARY_TYPE", payoutType)
			return nil, errors.New("UNSUPPORTED_BENEFICIARY_TYPE")
		}
		if err := s.submitBkPayPayout(ctx, orderID, tradeNo, currency, value, selected, ben, extra); err != nil {
			return nil, err
		}
	case chAdapter.IsGate():
		gateClient, gErr := gatepay.NewFromChannelID(ctx, s.db, selected.ChannelID)
		if gErr != nil {
			_ = s.failPayoutAndUnfreeze(ctx, orderID, "GATE_CHANNEL_NOT_CONFIGURED", gErr.Error())
			return nil, errors.New("GATE_CHANNEL_NOT_CONFIGURED")
		}
		decAmt := gatepay.MinorToDecimal(value, currency)
		var batchID string
		var upstreamErr error
		var upstreamReq any
		if payoutType == "onchain" {
			withdrawIn := gatepay.WithdrawInput{
				BatchID:            channelReq,
				MerchantWithdrawID: channelReq,
				Currency:           currency,
				Amount:             decAmt.String(),
				Chain:              chain,
				Address:            address,
				Memo:               memo,
				FeeType:            0,
			}
			upstreamReq = withdrawIn
			resp, err := gateClient.CreateBatchWithdraw(ctx, withdrawIn)
			upstreamErr = err
			if resp != nil {
				batchID = resp.BatchId
			}
		} else {
			name := desc
			if name == "" {
				name = "FizzPay Payout"
			}
			transferIn := gatepay.TransferInput{
				MerchantBatchNo: channelReq,
				Currency:        currency,
				UserID:          gateUID,
				Amount:          decAmt.String(),
				Name:            name,
				Description:     desc,
			}
			upstreamReq = transferIn
			resp, err := gateClient.CreateBatchTransfer(ctx, transferIn)
			upstreamErr = err
			if resp != nil {
				batchID = resp.BatchId
			}
		}
		if upstreamErr != nil {
			_ = s.failPayoutAndUnfreeze(ctx, orderID, "GATEPAY_PAYOUT_FAILED", upstreamErr.Error())
			return nil, fmt.Errorf("GATEPAY_PAYOUT: %w", upstreamErr)
		}
		if batchID == "" {
			batchID = tradeNo
		}
		extra["batchId"] = batchID
		extraRaw, _ := json.Marshal(extra)
		var whTask *WebhookDeliveryTask
		_ = s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
			_ = tx.Exec(`UPDATE fizzpay_order_detail SET payment_reference=?, extra=? WHERE order_id=?`, batchID, string(extraRaw), orderID).Error
			InsertOrderEventTx(tx, orderID, "PAYOUT_SUBMITTED", "已提交 Gate 出款", batchID)
			ev := mergeEvidence(upstreamCallEvidence(upstreamReq, map[string]any{"batchId": batchID}), map[string]any{
				"channelReceiptNo": batchID,
				"payoutType":       payoutType,
			})
			InsertChannelAttemptTx(tx, orderID, selected.ChannelCode, "gate", "gate_"+payoutType, channelReq, "PROCESSING", ev)
			whTask = EnqueueWebhookTx(
				tx, credID, shopID, orderID,
				tradeNo, ref, currency, value,
				"processing", "payout.processing", "payout.processing",
				map[string]any{"fee": MajorAmountFloat(fee, currency)},
			)
			return nil
		})
		if whTask != nil {
			DispatchWebhookAsync(s.db, whTask)
		}
	case chAdapter.IsMock():
		// 模拟出款直接完成解冻扣款
		if err := s.settlePayoutSuccess(ctx, orderID, "MOCK-"+tradeNo, map[string]any{"environment": "sandbox"}); err != nil {
			return nil, err
		}
	default:
		_ = s.failPayoutAndUnfreeze(ctx, orderID, "UNSUPPORTED_UPSTREAM_ADAPTER", chAdapter.AdapterCode)
		return nil, Errf("UNSUPPORTED_UPSTREAM_ADAPTER", "渠道绑定的上游接入不可用于出款", map[string]any{"adapterCode": chAdapter.AdapterCode})
	}

	return s.getPayout(ctx, shopID, credID, tradeNo)
}

// finishSandboxSimulatedPayout 沙盒：跳过 Gate，模拟受理并完成出款，向凭证 webhook_url 投递 processing / succeeded。
func (s *PayoutService) finishSandboxSimulatedPayout(
	ctx context.Context,
	shopID, credID, orderID int64,
	tradeNo, ref, currency string,
	value, fee int64,
	selected *SelectedChannel,
	extra map[string]any,
) error {
	batchID := "SANDBOX-" + tradeNo
	txHash := "MOCK-" + tradeNo
	extra["sandboxSimulated"] = true
	extra["batchId"] = batchID
	extra["environment"] = "sandbox"
	extraRaw, _ := json.Marshal(extra)

	var whProcessing *WebhookDeliveryTask
	err := s.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		if err := tx.Exec(`UPDATE fizzpay_order_detail SET payment_reference=?, extra=? WHERE order_id=?`, batchID, string(extraRaw), orderID).Error; err != nil {
			return err
		}
		InsertOrderEventTx(tx, orderID, "PAYOUT_SUBMITTED", "沙盒模拟出款已受理", batchID)
		InsertOrderEventTx(tx, orderID, "SANDBOX_PAYOUT_SIMULATED", "沙盒跳过 Gate，自动完成", "")
		InsertChannelAttemptTx(tx, orderID, selected.ChannelCode, selected.Provider, "payout", batchID, "PROCESSING", map[string]any{
			"sandboxSimulated": true,
			"batchId":          batchID,
		})
		whProcessing = EnqueueWebhookTx(
			tx, credID, shopID, orderID,
			tradeNo, ref, currency, value,
			"processing", "payout.processing", "payout.processing",
			map[string]any{"fee": MajorAmountFloat(fee, currency), "sandboxSimulated": true},
		)
		return nil
	})
	if err != nil {
		_ = s.failPayoutAndUnfreeze(ctx, orderID, "SANDBOX_PAYOUT_FAILED", err.Error())
		return err
	}
	if whProcessing != nil {
		DispatchWebhookAsync(s.db, whProcessing)
	}
	return s.settlePayoutSuccess(ctx, orderID, txHash, map[string]any{
		"environment":        "sandbox",
		"sandboxSimulated":   true,
		"batchId":            batchID,
	})
}

func (s *PayoutService) ListPayouts(ctx context.Context, shopID, credID int64, limit int, cursor string) ([]map[string]any, string, error) {
	if limit <= 0 || limit > 100 {
		limit = 20
	}
	var afterID int64
	if cursor != "" {
		afterID, _ = strconv.ParseInt(cursor, 10, 64)
	}
	type row struct {
		ID        int64          `gorm:"column:id"`
		TradeNo   string         `gorm:"column:trade_no"`
		Ref       string         `gorm:"column:merchant_reference"`
		Currency  string         `gorm:"column:currency"`
		Amount    int64          `gorm:"column:amount"`
		Fee       int64          `gorm:"column:fee"`
		State     string         `gorm:"column:state"`
		CreatedAt time.Time      `gorm:"column:created_at"`
		PayRef    sql.NullString `gorm:"column:payment_reference"`
		Extra     sql.NullString `gorm:"column:extra"`
	}
	var rows []row
	q := `
SELECT o.id, o.trade_no, o.merchant_reference, o.currency, o.amount, o.fee, o.state, o.created_at,
       d.payment_reference, d.extra
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.direction='payout' AND (o.credential_id=? OR o.credential_id IS NULL)`
	args := []any{shopID, credID}
	if afterID > 0 {
		q += ` AND o.id < ?`
		args = append(args, afterID)
	}
	q += ` ORDER BY o.id DESC LIMIT ?`
	args = append(args, limit+1)
	if err := s.db.WithContext(ctx).Raw(q, args...).Scan(&rows).Error; err != nil {
		return nil, "", err
	}
	nextCursor := ""
	if len(rows) > limit {
		rows = rows[:limit]
		nextCursor = strconv.FormatInt(rows[len(rows)-1].ID, 10)
	}
	items := make([]map[string]any, 0, len(rows))
	for _, r := range rows {
		items = append(items, buildPayoutResponse(r.TradeNo, r.Ref, r.Currency, r.Amount, r.Fee, r.State, r.CreatedAt, r.PayRef.String, r.Extra.String))
	}
	return items, nextCursor, nil
}

func (s *PayoutService) GetPayout(ctx context.Context, shopID, credID int64, tradeNo string) (map[string]any, error) {
	_ = s.syncGatePayout(ctx, shopID, tradeNo)
	return s.getPayout(ctx, shopID, credID, tradeNo)
}

func (s *PayoutService) getPayout(ctx context.Context, shopID, credID int64, tradeNo string) (map[string]any, error) {
	tradeKeys := PlatformTradeWhereArgs(tradeNo)
	var r struct {
		ID        int64          `gorm:"column:id"`
		TradeNo   string         `gorm:"column:trade_no"`
		Ref       string         `gorm:"column:merchant_reference"`
		Currency  string         `gorm:"column:currency"`
		Amount    int64          `gorm:"column:amount"`
		Fee       int64          `gorm:"column:fee"`
		State     string         `gorm:"column:state"`
		CreatedAt time.Time      `gorm:"column:created_at"`
		PayRef    sql.NullString `gorm:"column:payment_reference"`
		Extra     sql.NullString `gorm:"column:extra"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT o.id, o.trade_no, o.merchant_reference, o.currency, o.amount, o.fee, o.state, o.created_at,
       d.payment_reference, d.extra
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.direction='payout' AND (o.credential_id=? OR o.credential_id IS NULL) AND o.trade_no IN (?, ?) LIMIT 1`,
		shopID, credID, tradeKeys[0], tradeKeys[len(tradeKeys)-1]).Scan(&r).Error
	if err != nil || r.ID == 0 {
		return nil, errors.New("NOT_FOUND")
	}
	return buildPayoutResponse(r.TradeNo, r.Ref, r.Currency, r.Amount, r.Fee, r.State, r.CreatedAt, r.PayRef.String, r.Extra.String), nil
}

func buildPayoutResponse(tradeNo, ref, currency string, amount, fee int64, state string, createdAt time.Time, payRef, extraStr string) map[string]any {
	out := map[string]any{
		"amount":    AmountPair(amount, currency),
		"fee":       MajorAmountFloat(fee, currency),
		"status":    strings.ToLower(state),
		"createdAt": createdAt.UTC().Format(time.RFC3339),
	}
	AppendMerchantOrderIDs(out, tradeNo, ref)
	_ = payRef
	if strings.TrimSpace(extraStr) != "" {
		var extra map[string]any
		if json.Unmarshal([]byte(extraStr), &extra) == nil {
			if ben, ok := extra["beneficiary"]; ok && ben != nil {
				out["beneficiary"] = ben
			}
			if tx, ok := extra["txHash"]; ok && fmt.Sprint(tx) != "" {
				out["txHash"] = tx
			}
			if pt, ok := extra["payoutType"]; ok && fmt.Sprint(pt) != "" {
				out["payoutType"] = pt
			}
		}
	}
	return out
}

func (s *PayoutService) GetPayoutBeneficiary(ctx context.Context, shopID, credID int64, tradeNo string) (map[string]any, error) {
	var r struct {
		ID        int64          `gorm:"column:id"`
		PartyName sql.NullString `gorm:"column:party_name"`
		PartyHint sql.NullString `gorm:"column:party_hint"`
		Extra     sql.NullString `gorm:"column:extra"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT o.id, d.party_name, d.party_hint, d.extra
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.direction='payout' AND (o.credential_id=? OR o.credential_id IS NULL) AND o.trade_no=? LIMIT 1`,
		shopID, credID, tradeNo).Scan(&r).Error
	if err != nil || r.ID == 0 {
		return nil, errors.New("NOT_FOUND")
	}
	if r.Extra.Valid && strings.TrimSpace(r.Extra.String) != "" {
		var extra map[string]any
		if json.Unmarshal([]byte(r.Extra.String), &extra) == nil {
			if ben, ok := extra["beneficiary"].(map[string]any); ok {
				ben["payoutId"] = tradeNo
				return ben, nil
			}
		}
	}
	return map[string]any{
		"payoutId": tradeNo,
		"name":     r.PartyName.String,
		"hint":     r.PartyHint.String,
	}, nil
}

func (s *PayoutService) syncGatePayout(ctx context.Context, shopID int64, tradeNo string) error {
	var row struct {
		ID      int64          `gorm:"column:id"`
		State   string         `gorm:"column:state"`
		Channel sql.NullString `gorm:"column:channel"`
		BatchID sql.NullString `gorm:"column:payment_reference"`
		Extra   sql.NullString `gorm:"column:extra"`
	}
	err := s.db.WithContext(ctx).Raw(`
SELECT o.id, o.state, d.channel, d.payment_reference, d.extra
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.direction='payout' AND o.trade_no=? LIMIT 1`, shopID, tradeNo).Scan(&row).Error
	if err != nil || row.ID == 0 || row.State != "PROCESSING" || !row.Channel.Valid || strings.TrimSpace(row.Channel.String) == "" {
		return err
	}
	gateClient, err := gatepay.NewFromChannelCode(ctx, s.db, row.Channel.String)
	if err != nil {
		return err
	}
	var extra map[string]any
	if row.Extra.Valid {
		_ = json.Unmarshal([]byte(row.Extra.String), &extra)
	}
	batchID := firstNonEmptyStr(row.BatchID.String, tradeNo)
	payoutType, _ := extra["payoutType"].(string)

	var upstreamStatus, txHash, errMsg string
	if payoutType == "gate_uid" {
		resp, err := gateClient.QueryBatchTransfer(ctx, batchID, tradeNo)
		if err != nil || resp == nil {
			return err
		}
		upstreamStatus = resp.Status
		if len(resp.OrdersList) > 0 {
			if resp.OrdersList[0].Status != "" {
				upstreamStatus = resp.OrdersList[0].Status
			}
			txHash = resp.OrdersList[0].TransactionId
		}
	} else {
		resp, err := gateClient.QueryBatchWithdraw(ctx, batchID)
		if err != nil || resp == nil {
			return err
		}
		upstreamStatus = resp.Status
		if len(resp.WithdrawList) > 0 {
			sub := resp.WithdrawList[0]
			if sub.Status != "" {
				upstreamStatus = sub.Status
			}
			txHash = sub.TxID
			errMsg = sub.ErrMsg
		}
	}

	if gatepay.GateSuccessStatuses(upstreamStatus) {
		return s.settlePayoutSuccess(ctx, row.ID, firstNonEmptyStr(txHash, batchID), map[string]any{
			"source":         "gate_query_sync",
			"upstreamStatus": upstreamStatus,
			"txHash":         txHash,
		})
	}
	if gatepay.GateClosedOrFailedStatuses(upstreamStatus) {
		return s.failPayoutAndUnfreeze(ctx, row.ID, upstreamStatus, firstNonEmptyStr(errMsg, upstreamStatus))
	}
	return nil
}

// ApplyGatePayoutCallback 处理 Gate 提现 / 站内转账异步回调。
func (s *PayoutService) ApplyGatePayoutCallback(ctx context.Context, cb gatepay.CallbackData) error {
	lookup := firstNonEmptyStr(cb.MerchantWithdrawID, cb.MerchantBatchNo, cb.BatchID, cb.MerchantTradeNo)
	if lookup == "" {
		return nil
	}
	var orderID int64
	_ = s.db.WithContext(ctx).Raw(`
SELECT o.id FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.direction='payout' AND (o.trade_no=? OR o.merchant_reference=? OR d.payment_reference=?)
ORDER BY o.id DESC LIMIT 1`, lookup, lookup, firstNonEmptyStr(cb.BatchID, lookup)).Scan(&orderID).Error
	if orderID == 0 {
		return nil
	}
	st := firstNonEmptyStr(cb.BizStatus, cb.Status)
	if gatepay.GateSuccessStatuses(st) {
		return s.settlePayoutSuccess(ctx, orderID, firstNonEmptyStr(cb.TxHash, cb.BatchID, lookup), map[string]any{
			"source":    "gate_callback",
			"bizType":   cb.BizType,
			"bizStatus": cb.BizStatus,
			"txHash":    cb.TxHash,
		})
	}
	if gatepay.GateClosedOrFailedStatuses(st) {
		return s.failPayoutAndUnfreeze(ctx, orderID, st, cb.RawData)
	}
	return nil
}

func (s *PayoutService) settlePayoutSuccess(ctx context.Context, orderID int64, txHash string, evidence map[string]any) error {
	var whTask *WebhookDeliveryTask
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
			Extra        sql.NullString `gorm:"column:extra"`
		}
		if err := tx.Raw(`
SELECT o.id, o.shop_id, o.trade_no, o.merchant_reference, o.currency, o.amount, o.fee, o.state, o.credential_id, d.channel, d.extra
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.id=? AND o.direction='payout' FOR UPDATE`, orderID).Scan(&order).Error; err != nil {
			return err
		}
		if order.ID == 0 || order.State == "SUCCEEDED" || order.State == "FAILED" {
			return nil
		}
		if err := PostBalanceTx(tx, order.ShopID, order.Currency, map[string]int64{"frozen": -order.Amount}, order.TradeNo, "PAYOUT_SETTLE"); err != nil {
			return err
		}
		if order.Fee > 0 {
			if err := PostBalanceTx(tx, order.ShopID, order.Currency, map[string]int64{"frozen": -order.Fee}, order.TradeNo, "PAYOUT_FEE"); err != nil {
				return err
			}
		}
		if err := tx.Exec(`UPDATE fizzpay_order SET state='SUCCEEDED', captured=amount WHERE id=?`, order.ID).Error; err != nil {
			return err
		}
		if txHash != "" {
			extra := map[string]any{}
			if order.Extra.Valid && order.Extra.String != "" {
				_ = json.Unmarshal([]byte(order.Extra.String), &extra)
			}
			extra["txHash"] = txHash
			raw, _ := json.Marshal(extra)
			_ = tx.Exec(`UPDATE fizzpay_order_detail SET extra=? WHERE order_id=?`, string(raw), order.ID).Error
		}
		InsertOrderEventTx(tx, order.ID, "PAYOUT_SUCCEEDED", "出款成功", txHash)
		InsertChannelAttemptTx(tx, order.ID, order.Channel.String, "payout", "payout", txHash, "COMPLETED", evidence)
		if order.CredentialID.Valid && order.CredentialID.Int64 > 0 {
			whTask = EnqueueWebhookTx(
				tx, order.CredentialID.Int64, order.ShopID, order.ID,
				order.TradeNo, order.Ref, order.Currency, order.Amount,
				"succeeded", "payout.succeeded", "payout.succeeded",
				map[string]any{"fee": MajorAmountFloat(order.Fee, order.Currency), "txHash": txHash},
			)
		}
		return nil
	})
	if err == nil && whTask != nil {
		DispatchWebhookAsync(s.db, whTask)
	}
	return err
}

func (s *PayoutService) failPayoutAndUnfreeze(ctx context.Context, orderID int64, code, reason string) error {
	var whTask *WebhookDeliveryTask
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
WHERE o.id=? AND o.direction='payout' FOR UPDATE`, orderID).Scan(&order).Error; err != nil {
			return err
		}
		if order.ID == 0 || order.State == "SUCCEEDED" || order.State == "FAILED" {
			return nil
		}
		total := order.Amount + order.Fee
		if err := PostBalanceTx(tx, order.ShopID, order.Currency, map[string]int64{
			"frozen":    -total,
			"available": total,
		}, order.TradeNo, "PAYOUT_RELEASE"); err != nil {
			return err
		}
		if err := tx.Exec(`UPDATE fizzpay_order SET state='FAILED' WHERE id=?`, order.ID).Error; err != nil {
			return err
		}
		InsertOrderEventTx(tx, order.ID, "PAYOUT_FAILED", "出款失败已解冻退回", reason)
		InsertChannelAttemptTx(tx, order.ID, order.Channel.String, "payout", "payout", order.TradeNo, "FAILED", map[string]any{
			"code":   code,
			"reason": reason,
		})
		if order.CredentialID.Valid && order.CredentialID.Int64 > 0 {
			whTask = EnqueueWebhookTx(
				tx, order.CredentialID.Int64, order.ShopID, order.ID,
				order.TradeNo, order.Ref, order.Currency, order.Amount,
				"failed", "payout.failed", "payout.failed",
				map[string]any{"reason": reason},
			)
		}
		return nil
	})
	if err == nil && whTask != nil {
		DispatchWebhookAsync(s.db, whTask)
	}
	return err
}

func parseInt64Flexible(v any) int64 {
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

func maskTail(s string) string {
	s = strings.TrimSpace(s)
	if len(s) <= 8 {
		return s
	}
	return s[:4] + "..." + s[len(s)-4:]
}

func truncateStr(s string, max int) string {
	r := []rune(s)
	if len(r) <= max {
		return s
	}
	return string(r[:max])
}
