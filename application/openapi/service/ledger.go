package service

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"database/sql"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"strings"
	"time"

	"github.com/qingpeng2016/fizzpay/application/openapi/auth"
	"gorm.io/gorm"
)

// ErrInsufficientBalance 账户余额不足。
var ErrInsufficientBalance = errors.New("insufficient balance")

// BalanceRow 对应 fizzpay_balance。
type BalanceRow struct {
	ShopID        int64  `gorm:"column:shop_id"`
	Currency      string `gorm:"column:currency"`
	Available     int64  `gorm:"column:available"`
	Frozen        int64  `gorm:"column:frozen"`
	Rolling       int64  `gorm:"column:rolling"`
	FixedReserve  int64  `gorm:"column:fixed_reserve"`
	Receivable    int64  `gorm:"column:receivable"`
	CoverageStart string `gorm:"column:coverage_start"`
}

// ReserveRuleRow 对应 fizzpay_reserve_rule。
type ReserveRuleRow struct {
	ID          int64 `gorm:"column:id"`
	RollingBps  int64 `gorm:"column:rolling_bps"`
	HoldDays    int64 `gorm:"column:hold_days"`
	FixedTarget int64 `gorm:"column:fixed_target"`
	AutoFixed   int   `gorm:"column:auto_fixed"`
}

// WebhookDeliveryTask 事务提交后的异步推送任务。
type WebhookDeliveryTask struct {
	EventID      string
	CredentialID string
	Destination  string
	Payload      string
	Signature    string
}

var allowedBalanceComponents = map[string]bool{
	"available":  true,
	"frozen":     true,
	"receivable": true,
}

func randomHex(nBytes int) string {
	b := make([]byte, nBytes)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

// minorDisplaySymbols 与 PHP Money::SYMBOLS 一致（符号/代码 + 空格 + 金额）。
var minorDisplaySymbols = map[string]string{
	"BRL": "R$", "CNY": "¥", "USD": "US$", "EUR": "€", "GBP": "£",
	"HKD": "HK$", "JPY": "¥", "SGD": "S$", "AUD": "A$", "MXN": "MX$",
	"USDT": "USDT", "USDC": "USDC", "BTC": "BTC", "ETH": "ETH", "TRX": "TRX", "DOGE": "DOGE",
}

func formatGroupedInt(n int64) string {
	negative := n < 0
	if negative {
		n = -n
	}
	s := strconv.FormatInt(n, 10)
	if len(s) <= 3 {
		if negative {
			return "-" + s
		}
		return s
	}
	var parts []string
	for len(s) > 3 {
		parts = append([]string{s[len(s)-3:]}, parts...)
		s = s[:len(s)-3]
	}
	if s != "" {
		parts = append([]string{s}, parts...)
	}
	out := strings.Join(parts, ",")
	if negative {
		return "-" + out
	}
	return out
}

func FormatMinorDisplay(minor int64, currency string) string {
	cur := strings.ToUpper(strings.TrimSpace(currency))
	symbol := minorDisplaySymbols[cur]
	if symbol == "" {
		symbol = cur
	}
	neg := minor < 0
	abs := minor
	if neg {
		abs = -abs
	}
	sign := ""
	if neg {
		sign = "-"
	}
	if cur == "JPY" {
		return sign + symbol + " " + formatGroupedInt(abs)
	}
	whole := abs / 100
	frac := abs % 100
	return fmt.Sprintf("%s%s %s.%02d", sign, symbol, formatGroupedInt(whole), frac)
}

// QuoteFee 与 PHP PaymentConfiguration::quoteFee 保持完全一致。
func QuoteFee(ctx context.Context, db *gorm.DB, shopID, methodID, channelID int64, currency string, amount int64) (int64, error) {
	if amount <= 0 || methodID <= 0 {
		return 0, nil
	}
	var fee struct {
		ID            int64  `gorm:"column:id"`
		Bps           int64  `gorm:"column:bps"`
		FixedMinor    int64  `gorm:"column:fixed_minor"`
		FixedCurrency string `gorm:"column:fixed_currency"`
	}
	currency = strings.ToUpper(strings.TrimSpace(currency))
	if channelID > 0 {
		err := db.WithContext(ctx).Raw(`
SELECT id, bps, fixed_minor, fixed_currency
FROM fizzpay_shop_fee
WHERE shop_id=? AND method_id=? AND channel_id=? AND currency=? AND starts_at<=UTC_TIMESTAMP()
ORDER BY starts_at DESC, id DESC
LIMIT 1`, shopID, methodID, channelID, currency).Scan(&fee).Error
		if err != nil {
			return 0, err
		}
	}
	if fee.ID == 0 {
		err := db.WithContext(ctx).Raw(`
SELECT id, bps, fixed_minor, fixed_currency
FROM fizzpay_shop_fee
WHERE shop_id=? AND method_id=? AND channel_id=0 AND currency=? AND starts_at<=UTC_TIMESTAMP()
ORDER BY starts_at DESC, id DESC
LIMIT 1`, shopID, methodID, currency).Scan(&fee).Error
		if err != nil {
			return 0, err
		}
	}
	if fee.ID == 0 {
		var tpl struct {
			Bps        int64 `gorm:"column:bps"`
			FixedMinor int64 `gorm:"column:fixed_minor"`
		}
		err := db.WithContext(ctx).Raw(`
SELECT f.bps, f.fixed_minor
FROM fizzpay_fee_template f
JOIN fizzpay_plan_shop ps ON ps.plan_id = f.plan_id
WHERE ps.shop_id=? AND f.method_id=? AND f.currency='' LIMIT 1`, shopID, methodID).Scan(&tpl).Error
		if err != nil || (tpl.Bps == 0 && tpl.FixedMinor == 0) {
			return 0, nil
		}
		fee.Bps = tpl.Bps
		fee.FixedMinor = tpl.FixedMinor
		fee.FixedCurrency = currency
	}
	fixed := fee.FixedMinor
	if fixed != 0 && !strings.EqualFold(fee.FixedCurrency, currency) {
		var rateStr string
		err := db.WithContext(ctx).Raw(`
SELECT rate FROM fizzpay_fx_rate
WHERE sell_currency=? AND buy_currency=? AND effective_at<=UTC_TIMESTAMP()
ORDER BY effective_at DESC, id DESC LIMIT 1`, fee.FixedCurrency, currency).Scan(&rateStr).Error
		if err != nil || strings.TrimSpace(rateStr) == "" {
			return 0, fmt.Errorf("missing fx rate from %s to %s", fee.FixedCurrency, currency)
		}
		num := 100
		if strings.EqualFold(currency, "JPY") {
			num = 1
		}
		den := 100
		if strings.EqualFold(fee.FixedCurrency, "JPY") {
			den = 1
		}
		var converted int64
		if err := db.WithContext(ctx).Raw(
			`SELECT ROUND(CAST(? AS DECIMAL(24,0)) * CAST(? AS DECIMAL(20,10)) * ? / ?)`,
			fixed, rateStr, num, den,
		).Scan(&converted).Error; err != nil {
			return 0, err
		}
		fixed = converted
	}
	bpsPart := int64(0)
	if fee.Bps > 0 {
		bpsPart = (amount*fee.Bps + 9999) / 10000
	}
	total := fixed + bpsPart
	if total < 0 || total > amount {
		return 0, fmt.Errorf("calculated fee %d exceeds amount %d", total, amount)
	}
	return total, nil
}

// QuoteChannelCost 按 fizzpay_channel_cost 计算渠道成本（与 PHP quoteChannelCost 一致）。
func QuoteChannelCost(ctx context.Context, db *gorm.DB, channelID, methodID int64, currency string, amount int64) (int64, error) {
	if channelID <= 0 || amount <= 0 {
		return 0, nil
	}
	currency = strings.ToUpper(strings.TrimSpace(currency))
	var fee struct {
		Bps           int64  `gorm:"column:bps"`
		FixedMinor    int64  `gorm:"column:fixed_minor"`
		FixedCurrency string `gorm:"column:fixed_currency"`
	}
	err := db.WithContext(ctx).Raw(`
SELECT bps, fixed_minor, fixed_currency
FROM fizzpay_channel_cost
WHERE channel_id=? AND method_id=? AND currency=? AND starts_at<=UTC_TIMESTAMP()
ORDER BY starts_at DESC, id DESC LIMIT 1`, channelID, methodID, currency).Scan(&fee).Error
	if err != nil {
		return 0, err
	}
	if fee.Bps == 0 && fee.FixedMinor == 0 {
		_ = db.WithContext(ctx).Raw(`
SELECT bps, fixed_minor, fixed_currency
FROM fizzpay_channel_cost
WHERE channel_id=? AND method_id=0 AND currency=? AND starts_at<=UTC_TIMESTAMP()
ORDER BY starts_at DESC, id DESC LIMIT 1`, channelID, currency).Scan(&fee).Error
	}
	return quoteFromRateParts(ctx, db, fee.Bps, fee.FixedMinor, fee.FixedCurrency, currency, amount, false)
}

func quoteFromRateParts(ctx context.Context, db *gorm.DB, bps, fixedMinor int64, fixedCurrency, currency string, amount int64, capToAmount bool) (int64, error) {
	if bps == 0 && fixedMinor == 0 {
		return 0, nil
	}
	fixed := fixedMinor
	if fixed != 0 && fixedCurrency != "" && !strings.EqualFold(fixedCurrency, currency) {
		var rateStr string
		err := db.WithContext(ctx).Raw(`
SELECT rate FROM fizzpay_fx_rate
WHERE sell_currency=? AND buy_currency=? AND effective_at<=UTC_TIMESTAMP()
ORDER BY effective_at DESC, id DESC LIMIT 1`, fixedCurrency, currency).Scan(&rateStr).Error
		if err != nil || strings.TrimSpace(rateStr) == "" {
			return 0, fmt.Errorf("missing fx rate from %s to %s", fixedCurrency, currency)
		}
		num := 100
		if strings.EqualFold(currency, "JPY") {
			num = 1
		}
		den := 100
		if strings.EqualFold(fixedCurrency, "JPY") {
			den = 1
		}
		var converted int64
		if err := db.WithContext(ctx).Raw(
			`SELECT ROUND(CAST(? AS DECIMAL(24,0)) * CAST(? AS DECIMAL(20,10)) * ? / ?)`,
			fixed, rateStr, num, den,
		).Scan(&converted).Error; err != nil {
			return 0, err
		}
		fixed = converted
	}
	bpsPart := int64(0)
	if bps > 0 {
		bpsPart = (amount*bps + 9999) / 10000
	}
	total := fixed + bpsPart
	if capToAmount && (total < 0 || total > amount) {
		return 0, fmt.Errorf("calculated fee %d exceeds amount %d", total, amount)
	}
	if total < 0 {
		return 0, nil
	}
	return total, nil
}

// LockBalanceTx 确保商户某币种余额行存在并加行锁。
func LockBalanceTx(tx *gorm.DB, shopID int64, currency string) (BalanceRow, error) {
	if err := tx.Exec(`
INSERT INTO fizzpay_balance(shop_id, currency, coverage_start)
VALUES(?, ?, UTC_DATE())
ON DUPLICATE KEY UPDATE coverage_start=coverage_start`, shopID, currency).Error; err != nil {
		return BalanceRow{}, err
	}
	var row BalanceRow
	if err := tx.Raw(`
SELECT shop_id, currency, available, frozen, rolling, fixed_reserve, receivable, DATE_FORMAT(coverage_start, '%Y-%m-%d') AS coverage_start
FROM fizzpay_balance WHERE shop_id=? AND currency=? FOR UPDATE`, shopID, currency).Scan(&row).Error; err != nil {
		return BalanceRow{}, err
	}
	return row, nil
}

// PostBalanceTx 在事务内变更余额并写入 fizzpay_ledger_entry（与 PHP Finance::post 同构）。
func PostBalanceTx(tx *gorm.DB, shopID int64, currency string, changes map[string]int64, reference, event string) error {
	bal, err := LockBalanceTx(tx, shopID, currency)
	if err != nil {
		return err
	}
	// 确定性顺序处理各组件，避免死锁/非确定流水顺序
	order := []string{"receivable", "available", "frozen"}
	for _, comp := range order {
		delta, ok := changes[comp]
		if !ok || delta == 0 {
			continue
		}
		if !allowedBalanceComponents[comp] {
			return fmt.Errorf("invalid balance component: %s", comp)
		}
		// 幂等检查：若该 (shop_id, currency, component, reference, event) 已入账则跳过
		var exists int
		if err := tx.Raw(`
SELECT 1 FROM fizzpay_ledger_entry
WHERE shop_id=? AND currency=? AND component=? AND reference=? AND event=? LIMIT 1`,
			shopID, currency, comp, reference, event).Scan(&exists).Error; err != nil {
			return err
		}
		if exists == 1 {
			continue
		}
		var before int64
		switch comp {
		case "available":
			before = bal.Available
		case "frozen":
			before = bal.Frozen
		case "rolling":
			before = bal.Rolling
		case "fixed_reserve":
			before = bal.FixedReserve
		case "receivable":
			before = bal.Receivable
		}
		after := before + delta
		if after < 0 {
			return fmt.Errorf("%w: component=%s before=%d delta=%d", ErrInsufficientBalance, comp, before, delta)
		}
		if err := tx.Exec(fmt.Sprintf("UPDATE fizzpay_balance SET %s=? WHERE shop_id=? AND currency=?", comp), after, shopID, currency).Error; err != nil {
			return err
		}
		if err := tx.Exec(`
INSERT INTO fizzpay_ledger_entry(shop_id, currency, component, reference, event, delta, before_amount, after_amount, created_at)
VALUES(?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())`,
			shopID, currency, comp, reference, event, delta, before, after).Error; err != nil {
			return err
		}
		switch comp {
		case "available":
			bal.Available = after
		case "frozen":
			bal.Frozen = after
		case "rolling":
			bal.Rolling = after
		case "fixed_reserve":
			bal.FixedReserve = after
		case "receivable":
			bal.Receivable = after
		}
	}
	return nil
}

func isPendingDisputeState(state string) bool {
	switch strings.ToUpper(strings.TrimSpace(state)) {
	case "PENDING", "OPEN", "EVIDENCE":
		return true
	default:
		return false
	}
}

func settleDisputeBalancesTx(tx *gorm.DB, shopID int64, currency string, disputeID, freeze, deduct int64) error {
	if freeze <= 0 && deduct <= 0 {
		return nil
	}
	ref := fmt.Sprintf("DISPUTE-%d", disputeID)
	var legacyDeduct int64
	_ = tx.Raw(`SELECT COALESCE(SUM(-delta),0) FROM fizzpay_ledger_entry WHERE reference=? AND event=? AND component='available' AND delta<0`,
		ref, "争议开立扣款").Scan(&legacyDeduct).Error
	if freeze > 0 {
		if err := PostBalanceTx(tx, shopID, currency, map[string]int64{"frozen": -freeze, "available": freeze}, ref, "争议冻结归还"); err != nil {
			return err
		}
	}
	if deduct > 0 {
		if err := PostBalanceTx(tx, shopID, currency, map[string]int64{"available": -deduct}, ref, "争议扣除"); err != nil {
			return err
		}
	}
	if legacyDeduct > 0 {
		return PostBalanceTx(tx, shopID, currency, map[string]int64{"available": legacyDeduct}, ref, "争议开立已扣冲回")
	}
	return nil
}

// LoadActiveReserveRuleTx 查询当前生效的保证金规则。
func LoadActiveReserveRuleTx(tx *gorm.DB, shopID int64, currency string) (*ReserveRuleRow, error) {
	var row ReserveRuleRow
	err := tx.Raw(`
SELECT id, rolling_bps, hold_days, fixed_target, auto_fixed
FROM fizzpay_reserve_rule
WHERE shop_id=? AND currency=? AND starts_at<=UTC_TIMESTAMP()
ORDER BY starts_at DESC, id DESC LIMIT 1`, shopID, currency).Scan(&row).Error
	if err != nil {
		return nil, err
	}
	if row.ID == 0 {
		return nil, nil
	}
	return &row, nil
}

// InsertOrderEventTx 幂等写入 fizzpay_order_event。
func InsertOrderEventTx(tx *gorm.DB, orderID int64, code, label, note string) {
	if len(code) > 50 {
		code = code[:50]
	}
	if len(note) > 255 {
		note = note[:255]
	}
	_ = tx.Exec(`
INSERT INTO fizzpay_order_event(order_id, event_code, label, note, occurred_at)
VALUES(?, ?, ?, ?, UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE event_code=event_code`, orderID, code, label, note).Error
}

// InsertChannelAttemptTx 写入一次渠道尝试记录，自动递增 sequence_no。
func InsertChannelAttemptTx(tx *gorm.DB, orderID int64, channelCode, provider, product, channelRef, state string, evidence map[string]any) {
	var maxSeq int
	_ = tx.Raw(`SELECT COALESCE(MAX(sequence_no), 0) FROM fizzpay_channel_attempt WHERE order_id=?`, orderID).Scan(&maxSeq).Error
	if len(channelRef) > 90 {
		channelRef = channelRef[:90]
	}
	if channelRef == "" {
		channelRef = fmt.Sprintf("ATT-%d-%d", orderID, maxSeq+1)
	}
	if channelCode == "" {
		channelCode = "default"
	}
	if provider == "" {
		provider = "unknown"
	}
	if product == "" {
		product = provider
	}
	var evBytes []byte
	if evidence != nil {
		evBytes, _ = json.Marshal(evidence)
	}
	var evArg any
	if len(evBytes) > 0 {
		evArg = string(evBytes)
	}
	_ = tx.Exec(`
INSERT INTO fizzpay_channel_attempt(order_id, sequence_no, channel, provider, product, channel_reference, state, evidence, created_at)
VALUES(?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())`,
		orderID, maxSeq+1, channelCode, provider, product, channelRef, state, evArg).Error
}

// EnqueueWebhookTx 在事务内按凭证配置入队一条商户 Webhook，并返回待异步投递任务。
func EnqueueWebhookTx(
	tx *gorm.DB,
	credentialID, shopID, orderID int64,
	tradeNo, merchantRef, currency string,
	amountMinor int64,
	status, eventType, sourceRef string,
	extra map[string]any,
) *WebhookDeliveryTask {
	if credentialID <= 0 || orderID <= 0 || eventType == "" {
		return nil
	}
	var cred struct {
		PublicID      string         `gorm:"column:public_id"`
		WebhookURL    string         `gorm:"column:webhook_url"`
		Subscriptions string         `gorm:"column:subscriptions"`
		WebhookSecret sql.NullString `gorm:"column:webhook_secret"`
	}
	err := tx.Raw(`
SELECT public_id, webhook_url, subscriptions, webhook_secret
FROM fizzpay_credential
WHERE id=? AND shop_id=? AND state='ACTIVE' LIMIT 1`, credentialID, shopID).Scan(&cred).Error
	if err != nil || cred.PublicID == "" {
		return nil
	}
	dest := strings.TrimSpace(cred.WebhookURL)
	if dest == "" || !cred.WebhookSecret.Valid || strings.TrimSpace(cred.WebhookSecret.String) == "" {
		return nil
	}
	var subs []string
	_ = json.Unmarshal([]byte(cred.Subscriptions), &subs)
	subscribed := false
	for _, s := range subs {
		if s == eventType || s == "*" {
			subscribed = true
			break
		}
	}
	if !subscribed {
		return nil
	}
	secret, err := auth.DecryptTeamSealed(strings.TrimSpace(cred.WebhookSecret.String))
	if err != nil || secret == "" {
		return nil
	}
	if sourceRef == "" {
		sourceRef = eventType
	}
	if len(sourceRef) > 80 {
		sourceRef = sourceRef[:80]
	}

	eventID := randomHex(16)
	data := map[string]any{
		"tradeNo":         tradeNo,
		"merchantOrderNo": merchantRef,
		"currency":        currency,
		"amount":          MajorAmountFloat(amountMinor, currency),
		"status":          status,
	}
	if clean := SanitizeMerchantWebhookExtra(extra); clean != nil {
		for k, v := range clean {
			data[k] = v
		}
	}
	payloadMap := map[string]any{
		"id":   eventID,
		"type": eventType,
		"data": data,
	}
	payloadBytes, err := json.Marshal(payloadMap)
	if err != nil {
		return nil
	}
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write(payloadBytes)
	sig := hex.EncodeToString(mac.Sum(nil))

	res := tx.Exec(`
INSERT INTO fizzpay_webhook_event(event_id, order_id, credential_id, event_type, source_reference, payload, signature, destination, created_at, next_attempt_at)
VALUES(?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE event_id=event_id`,
		eventID, orderID, credentialID, eventType, sourceRef, string(payloadBytes), sig, dest)
	if res.Error != nil || res.RowsAffected == 0 {
		return nil
	}
	return &WebhookDeliveryTask{
		EventID:      eventID,
		CredentialID: cred.PublicID,
		Destination:  dest,
		Payload:      string(payloadBytes),
		Signature:    sig,
	}
}

// DispatchWebhookAsync 事务提交后后台尝试投递一次商户 Webhook，并更新投递状态。
func DispatchWebhookAsync(db *gorm.DB, task *WebhookDeliveryTask) {
	if db == nil || task == nil || task.Destination == "" {
		return
	}
	go func(t WebhookDeliveryTask) {
		ctx, cancel := context.WithTimeout(context.Background(), 8*time.Second)
		defer cancel()

		req, err := http.NewRequestWithContext(ctx, http.MethodPost, t.Destination, bytes.NewBufferString(t.Payload))
		if err != nil {
			_ = db.Exec(`UPDATE fizzpay_webhook_event SET attempts=attempts+1, next_attempt_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND WHERE event_id=?`, t.EventID).Error
			return
		}
		req.Header.Set("Content-Type", "application/json")
		req.Header.Set("X-Finconnectx-Credential-Id", t.CredentialID)
		req.Header.Set("X-Finconnectx-Event-Id", t.EventID)
		req.Header.Set("X-Finconnectx-Signature", t.Signature)

		// 直连不走系统代理，避免 localhost / 127.0.0.1 被本地代理劫持
		client := &http.Client{
			Timeout: 8 * time.Second,
			Transport: &http.Transport{
				Proxy: nil,
			},
		}
		resp, err := client.Do(req)
		if err != nil {
			_ = db.Exec(`UPDATE fizzpay_webhook_event SET attempts=attempts+1, next_attempt_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND WHERE event_id=?`, t.EventID).Error
			return
		}
		_, _ = io.Copy(io.Discard, resp.Body)
		_ = resp.Body.Close()
		if resp.StatusCode >= 200 && resp.StatusCode < 300 {
			_ = db.Exec(`UPDATE fizzpay_webhook_event SET state='DELIVERED', attempts=attempts+1 WHERE event_id=?`, t.EventID).Error
		} else {
			_ = db.Exec(`UPDATE fizzpay_webhook_event SET attempts=attempts+1, next_attempt_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND WHERE event_id=?`, t.EventID).Error
		}
	}(*task)
}
