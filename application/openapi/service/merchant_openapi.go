package service

import (
	"bytes"
	"context"
	"database/sql"
	"encoding/csv"
	"encoding/json"
	"errors"
	"fmt"
	"strconv"
	"strings"
	"time"

	"gorm.io/gorm"
)

// MerchantOpenAPI 商户 OpenAPI 完整数据库实现（收单列表、付款人 CRUD、争议、对账单生成与 CSV、单笔对账）。
type MerchantOpenAPI struct {
	db *gorm.DB
}

func NewMerchantOpenAPI(db *gorm.DB) *MerchantOpenAPI {
	return &MerchantOpenAPI{db: db}
}

// ---------- Payment Intents List & Payer ----------

func (m *MerchantOpenAPI) ListPaymentIntents(ctx context.Context, shopID, credID int64, limit int, cursor, statusFilter string) map[string]any {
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
		State     string         `gorm:"column:state"`
		Captured  int64          `gorm:"column:captured"`
		Refunded  int64          `gorm:"column:refunded"`
		Fee       int64          `gorm:"column:fee"`
		Method    string         `gorm:"column:method"`
		CreatedAt time.Time      `gorm:"column:created_at"`
		Channel   sql.NullString `gorm:"column:channel"`
		PayRef    sql.NullString `gorm:"column:payment_reference"`
	}
	q := `
SELECT o.id, o.trade_no, o.merchant_reference, o.currency, o.amount, o.state, o.captured, o.refunded, o.fee, o.method, o.created_at,
       d.channel, d.payment_reference
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
WHERE o.shop_id=? AND o.credential_id=? AND o.direction='payin'`
	args := []any{shopID, credID}
	if s := strings.ToUpper(strings.TrimSpace(statusFilter)); s != "" {
		q += ` AND o.state = ?`
		args = append(args, s)
	}
	if afterID > 0 {
		q += ` AND o.id < ?`
		args = append(args, afterID)
	}
	q += ` ORDER BY o.id DESC LIMIT ?`
	args = append(args, limit+1)

	var rows []row
	_ = m.db.WithContext(ctx).Raw(q, args...).Scan(&rows).Error
	hasMore := false
	nextCursor := ""
	if len(rows) > limit {
		hasMore = true
		rows = rows[:limit]
		nextCursor = strconv.FormatInt(rows[len(rows)-1].ID, 10)
	}
	items := make([]map[string]any, 0, len(rows))
	for _, r := range rows {
		item := map[string]any{
			"status":    strings.ToLower(r.State),
			"method":    r.Method,
			"createdAt": r.CreatedAt.UTC().Format(time.RFC3339),
		}
		AppendMerchantOrderIDs(item, r.TradeNo, r.Ref)
		for k, v := range PayinOrderAmountFields(r.Amount, r.Captured, r.Refunded, r.Fee, r.Currency) {
			item[k] = v
		}
		items = append(items, item)
	}
	out := map[string]any{"data": items, "hasMore": hasMore}
	if nextCursor != "" {
		out["nextCursor"] = nextCursor
	}
	return out
}

func (m *MerchantOpenAPI) GetIntentPayer(ctx context.Context, shopID, credID int64, trade string) (map[string]any, error) {
	var row struct {
		OrderID        int64          `gorm:"column:order_id"`
		Ref            string         `gorm:"column:merchant_reference"`
		PartyName      sql.NullString `gorm:"column:party_name"`
		PartyHint      sql.NullString `gorm:"column:party_hint"`
		PayerPublicID  sql.NullString `gorm:"column:public_id"`
		MerchantUserID sql.NullString `gorm:"column:merchant_user_id"`
		PayerName      sql.NullString `gorm:"column:payer_name"`
		PayerEmail     sql.NullString `gorm:"column:payer_email"`
		DocType        sql.NullString `gorm:"column:document_type"`
		DocNumber      sql.NullString `gorm:"column:document_number"`
		Address        sql.NullString `gorm:"column:address"`
		Metadata       sql.NullString `gorm:"column:metadata"`
	}
	err := m.db.WithContext(ctx).Raw(`
SELECT o.id AS order_id, o.merchant_reference,
       d.party_name, d.party_hint,
       p.public_id, COALESCE(NULLIF(d.merchant_user_id, ''), p.merchant_user_id) AS merchant_user_id,
       p.name AS payer_name, p.email AS payer_email,
       p.document_type, p.document_number, p.address, p.metadata
FROM fizzpay_order o
LEFT JOIN fizzpay_order_detail d ON d.order_id = o.id
LEFT JOIN fizzpay_payer p ON p.id = d.payer_id
WHERE o.shop_id=? AND o.credential_id=? AND o.trade_no=? AND o.direction='payin' LIMIT 1`,
		shopID, credID, trade).Scan(&row).Error
	if err != nil || row.OrderID == 0 {
		return nil, errors.New("NOT_FOUND")
	}
	out := map[string]any{
		"paymentIntentId":   trade,
		"merchantReference": row.Ref,
	}
	if row.PayerPublicID.Valid && row.PayerPublicID.String != "" {
		payer := map[string]any{
			"id":             row.PayerPublicID.String,
			"merchantUserId": row.MerchantUserID.String,
			"name":           row.PayerName.String,
			"email":          row.PayerEmail.String,
			"documentType":   row.DocType.String,
			"documentNumber": row.DocNumber.String,
			"address":        row.Address.String,
		}
		if row.Metadata.Valid && strings.TrimSpace(row.Metadata.String) != "" {
			var meta map[string]any
			if json.Unmarshal([]byte(row.Metadata.String), &meta) == nil {
				payer["metadata"] = meta
			}
		}
		out["payer"] = payer
		out["payerId"] = row.PayerPublicID.String
		out["merchantUserId"] = row.MerchantUserID.String
		out["name"] = row.PayerName.String
		out["email"] = row.PayerEmail.String
		if row.DocType.String != "" {
			out["documentType"] = row.DocType.String
		}
		if dn := row.DocNumber.String; len(dn) >= 4 {
			out["documentLast4"] = dn[len(dn)-4:]
		} else if dn != "" {
			out["documentLast4"] = dn
		}
	} else {
		out["name"] = row.PartyName.String
		out["hint"] = row.PartyHint.String
	}
	return out, nil
}

// ---------- Payers 真实 CRUD ----------

type payerRow struct {
	ID             int64          `gorm:"column:id"`
	PublicID       string         `gorm:"column:public_id"`
	MerchantUserID string         `gorm:"column:merchant_user_id"`
	Name           string         `gorm:"column:name"`
	Email          string         `gorm:"column:email"`
	DocumentType   string         `gorm:"column:document_type"`
	DocumentNumber string         `gorm:"column:document_number"`
	Address        string         `gorm:"column:address"`
	Metadata       sql.NullString `gorm:"column:metadata"`
	CreatedAt      time.Time      `gorm:"column:created_at"`
	UpdatedAt      time.Time      `gorm:"column:updated_at"`
}

func (p payerRow) toMap() map[string]any {
	out := map[string]any{
		"id":             p.PublicID,
		"merchantUserId": p.MerchantUserID,
		"name":           p.Name,
		"email":          p.Email,
		"documentType":   p.DocumentType,
		"documentNumber": p.DocumentNumber,
		"address":        p.Address,
		"createdAt":      p.CreatedAt.UTC().Format(time.RFC3339),
		"updatedAt":      p.UpdatedAt.UTC().Format(time.RFC3339),
	}
	if p.Metadata.Valid && strings.TrimSpace(p.Metadata.String) != "" {
		var meta map[string]any
		if json.Unmarshal([]byte(p.Metadata.String), &meta) == nil {
			out["metadata"] = meta
		}
	}
	return out
}

func (m *MerchantOpenAPI) ListPayers(ctx context.Context, shopID, credID int64, limit int, cursor, merchantUserID string) map[string]any {
	if limit <= 0 || limit > 100 {
		limit = 20
	}
	var afterID int64
	if cursor != "" {
		afterID, _ = strconv.ParseInt(cursor, 10, 64)
	}
	q := `
SELECT id, public_id, merchant_user_id, name, email, document_type, document_number, address, metadata, created_at, updated_at
FROM fizzpay_payer
WHERE shop_id=? AND credential_id=?`
	args := []any{shopID, credID}
	if uid := strings.TrimSpace(merchantUserID); uid != "" {
		q += ` AND merchant_user_id = ?`
		args = append(args, uid)
	}
	if afterID > 0 {
		q += ` AND id < ?`
		args = append(args, afterID)
	}
	q += ` ORDER BY id DESC LIMIT ?`
	args = append(args, limit+1)

	var rows []payerRow
	_ = m.db.WithContext(ctx).Raw(q, args...).Scan(&rows).Error
	hasMore := false
	nextCursor := ""
	if len(rows) > limit {
		hasMore = true
		rows = rows[:limit]
		nextCursor = strconv.FormatInt(rows[len(rows)-1].ID, 10)
	}
	items := make([]map[string]any, 0, len(rows))
	for _, r := range rows {
		items = append(items, r.toMap())
	}
	out := map[string]any{"data": items, "hasMore": hasMore}
	if nextCursor != "" {
		out["nextCursor"] = nextCursor
	}
	return out
}

func (m *MerchantOpenAPI) CreatePayer(ctx context.Context, shopID, credID int64, body map[string]any) (map[string]any, error) {
	merchantUserID, _ := body["merchantUserId"].(string)
	merchantUserID = strings.TrimSpace(merchantUserID)
	if merchantUserID == "" || len(merchantUserID) > 80 {
		return nil, errors.New("INVALID_MERCHANT_USER_ID")
	}
	name := truncateStr(strings.TrimSpace(strFromAny(body["name"])), 120)
	email := truncateStr(strings.TrimSpace(strFromAny(body["email"])), 160)
	docType := truncateStr(strings.TrimSpace(strFromAny(body["documentType"])), 24)
	docNumber := truncateStr(strings.TrimSpace(strFromAny(body["documentNumber"])), 80)
	if docObj, ok := body["document"].(map[string]any); ok {
		if docType == "" {
			docType = truncateStr(strings.TrimSpace(strFromAny(docObj["type"])), 24)
		}
		if docNumber == "" {
			docNumber = truncateStr(strings.TrimSpace(strFromAny(docObj["value"])), 80)
		}
		if docNumber == "" {
			docNumber = truncateStr(strings.TrimSpace(strFromAny(docObj["number"])), 80)
		}
	}
	address := truncateStr(strings.TrimSpace(strFromAny(body["address"])), 255)

	var metaArg any
	if meta, ok := body["metadata"]; ok && meta != nil {
		if raw, err := json.Marshal(meta); err == nil {
			metaArg = string(raw)
		}
	}

	// 检查重复
	var existingPublicID string
	_ = m.db.WithContext(ctx).Raw(`
SELECT public_id FROM fizzpay_payer WHERE credential_id=? AND merchant_user_id=? LIMIT 1`,
		credID, merchantUserID).Scan(&existingPublicID).Error
	if existingPublicID != "" {
		return nil, errors.New("PAYER_ALREADY_EXISTS")
	}

	publicID := "PY-" + strings.ToUpper(randHex(9))
	if err := m.db.WithContext(ctx).Exec(`
INSERT INTO fizzpay_payer(public_id, shop_id, credential_id, merchant_user_id, name, email, document_type, document_number, address, metadata, created_at, updated_at)
VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())`,
		publicID, shopID, credID, merchantUserID, name, email, docType, docNumber, address, metaArg).Error; err != nil {
		return nil, err
	}
	return m.GetPayer(ctx, shopID, credID, publicID)
}

func (m *MerchantOpenAPI) GetPayer(ctx context.Context, shopID, credID int64, publicID string) (map[string]any, error) {
	var row payerRow
	err := m.db.WithContext(ctx).Raw(`
SELECT id, public_id, merchant_user_id, name, email, document_type, document_number, address, metadata, created_at, updated_at
FROM fizzpay_payer
WHERE shop_id=? AND credential_id=? AND public_id=? LIMIT 1`, shopID, credID, publicID).Scan(&row).Error
	if err != nil || row.ID == 0 {
		return nil, errors.New("NOT_FOUND")
	}
	return row.toMap(), nil
}

func (m *MerchantOpenAPI) UpdatePayer(ctx context.Context, shopID, credID int64, publicID string, body map[string]any) (map[string]any, error) {
	var existing payerRow
	err := m.db.WithContext(ctx).Raw(`
SELECT id, public_id, merchant_user_id, name, email, document_type, document_number, address, metadata, created_at, updated_at
FROM fizzpay_payer
WHERE shop_id=? AND credential_id=? AND public_id=? LIMIT 1`, shopID, credID, publicID).Scan(&existing).Error
	if err != nil || existing.ID == 0 {
		return nil, errors.New("NOT_FOUND")
	}
	sets := []string{}
	args := []any{}
	if v, ok := body["name"]; ok {
		sets = append(sets, "name=?")
		args = append(args, truncateStr(strings.TrimSpace(strFromAny(v)), 120))
	}
	if v, ok := body["email"]; ok {
		sets = append(sets, "email=?")
		args = append(args, truncateStr(strings.TrimSpace(strFromAny(v)), 160))
	}
	if v, ok := body["documentType"]; ok {
		sets = append(sets, "document_type=?")
		args = append(args, truncateStr(strings.TrimSpace(strFromAny(v)), 24))
	}
	if v, ok := body["documentNumber"]; ok {
		sets = append(sets, "document_number=?")
		args = append(args, truncateStr(strings.TrimSpace(strFromAny(v)), 80))
	}
	if docObj, ok := body["document"].(map[string]any); ok {
		if v, ok := docObj["type"]; ok {
			sets = append(sets, "document_type=?")
			args = append(args, truncateStr(strings.TrimSpace(strFromAny(v)), 24))
		}
		if v, ok := docObj["value"]; ok {
			sets = append(sets, "document_number=?")
			args = append(args, truncateStr(strings.TrimSpace(strFromAny(v)), 80))
		} else if v, ok := docObj["number"]; ok {
			sets = append(sets, "document_number=?")
			args = append(args, truncateStr(strings.TrimSpace(strFromAny(v)), 80))
		}
	}
	if v, ok := body["address"]; ok {
		sets = append(sets, "address=?")
		args = append(args, truncateStr(strings.TrimSpace(strFromAny(v)), 255))
	}
	if v, ok := body["metadata"]; ok {
		if v == nil {
			sets = append(sets, "metadata=NULL")
		} else if raw, err := json.Marshal(v); err == nil {
			sets = append(sets, "metadata=?")
			args = append(args, string(raw))
		}
	}
	if len(sets) > 0 {
		sets = append(sets, "updated_at=UTC_TIMESTAMP()")
		args = append(args, existing.ID)
		if err := m.db.WithContext(ctx).Exec(`UPDATE fizzpay_payer SET `+strings.Join(sets, ", ")+` WHERE id=?`, args...).Error; err != nil {
			return nil, err
		}
	}
	return m.GetPayer(ctx, shopID, credID, publicID)
}

// ---------- Disputes ----------

func (m *MerchantOpenAPI) ListDisputes(ctx context.Context, shopID int64) map[string]any {
	type row struct {
		ID              string    `gorm:"column:id"`
		PaymentIntentID string    `gorm:"column:paymentIntentId"`
		Currency        string    `gorm:"column:currency"`
		AmountMinor     int64     `gorm:"column:amountMinor"`
		FeeMinor        int64     `gorm:"column:feeMinor"`
		ReasonCode      string    `gorm:"column:reasonCode"`
		Status          string    `gorm:"column:status"`
		EvidenceDue     time.Time `gorm:"column:evidenceDue"`
		OpenedAt        time.Time `gorm:"column:openedAt"`
	}
	var rows []row
	_ = m.db.WithContext(ctx).Raw(`
SELECT d.provider_ref AS id, o.trade_no AS paymentIntentId, o.currency,
       d.amount AS amountMinor, d.fee AS feeMinor, d.reason_code AS reasonCode,
       LOWER(d.state) AS status, d.evidence_due AS evidenceDue, d.opened_at AS openedAt
FROM fizzpay_dispute d
JOIN fizzpay_order o ON o.id=d.order_id
WHERE o.shop_id=?
ORDER BY d.id DESC LIMIT 50`, shopID).Scan(&rows).Error
	items := make([]map[string]any, 0, len(rows))
	for _, r := range rows {
		items = append(items, map[string]any{
			"id":              r.ID,
			"paymentIntentId": r.PaymentIntentID,
			"currency":        r.Currency,
			"amount":          MajorAmountFloat(r.AmountMinor, r.Currency),
			"fee":             MajorAmountFloat(r.FeeMinor, r.Currency),
			"reasonCode":      r.ReasonCode,
			"status":          r.Status,
			"evidenceDueBy":   r.EvidenceDue.UTC().Format(time.RFC3339),
			"createdAt":       r.OpenedAt.UTC().Format(time.RFC3339),
		})
	}
	return map[string]any{"data": items}
}

func (m *MerchantOpenAPI) GetDispute(ctx context.Context, shopID int64, id string) (map[string]any, error) {
	var r struct {
		ID              string    `gorm:"column:id"`
		PaymentIntentID string    `gorm:"column:paymentIntentId"`
		Currency        string    `gorm:"column:currency"`
		AmountMinor     int64     `gorm:"column:amountMinor"`
		FeeMinor        int64     `gorm:"column:feeMinor"`
		ReasonCode      string    `gorm:"column:reasonCode"`
		Status          string    `gorm:"column:status"`
		EvidenceDue     time.Time `gorm:"column:evidenceDue"`
		OpenedAt        time.Time `gorm:"column:openedAt"`
	}
	err := m.db.WithContext(ctx).Raw(`
SELECT d.provider_ref AS id, o.trade_no AS paymentIntentId, o.currency,
       d.amount AS amountMinor, d.fee AS feeMinor, d.reason_code AS reasonCode,
       LOWER(d.state) AS status, d.evidence_due AS evidenceDue, d.opened_at AS openedAt
FROM fizzpay_dispute d
JOIN fizzpay_order o ON o.id=d.order_id
WHERE o.shop_id=? AND d.provider_ref=? LIMIT 1`, shopID, id).Scan(&r).Error
	if err != nil || r.ID == "" {
		return nil, errors.New("NOT_FOUND")
	}
	return map[string]any{
		"id":              r.ID,
		"paymentIntentId": r.PaymentIntentID,
		"currency":        r.Currency,
		"amount":          MajorAmountFloat(r.AmountMinor, r.Currency),
		"fee":             MajorAmountFloat(r.FeeMinor, r.Currency),
		"reasonCode":      r.ReasonCode,
		"status":          r.Status,
		"evidenceDueBy":   r.EvidenceDue.UTC().Format(time.RFC3339),
		"createdAt":       r.OpenedAt.UTC().Format(time.RFC3339),
	}, nil
}

func (m *MerchantOpenAPI) AcceptDispute(ctx context.Context, shopID int64, id string) (map[string]any, error) {
	err := m.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		var d struct {
			ID           int64  `gorm:"column:id"`
			OrderID      int64  `gorm:"column:order_id"`
			State        string `gorm:"column:state"`
			FrozenAmount int64  `gorm:"column:frozen_amount"`
			Amount       int64  `gorm:"column:amount"`
			Currency     string `gorm:"column:currency"`
		}
		if err := tx.Raw(`
SELECT d.id, d.order_id, d.state, d.frozen_amount, d.amount, o.currency
FROM fizzpay_dispute d JOIN fizzpay_order o ON o.id=d.order_id
WHERE o.shop_id=? AND d.provider_ref=? FOR UPDATE`, shopID, id).Scan(&d).Error; err != nil {
			return err
		}
		if d.ID == 0 {
			return errors.New("NOT_FOUND")
		}
		if d.State == "COMPLETED" || d.State == "ACCEPTED" || d.State == "WON" || d.State == "LOST" {
			return nil
		}
		if !isPendingDisputeState(d.State) {
			return errors.New("NOT_FOUND")
		}
		if err := settleDisputeBalancesTx(tx, shopID, d.Currency, d.ID, d.FrozenAmount, d.Amount); err != nil {
			return err
		}
		if err := tx.Exec(`UPDATE fizzpay_dispute SET state='COMPLETED', resolved_at=UTC_TIMESTAMP() WHERE id=?`, d.ID).Error; err != nil {
			return err
		}
		InsertOrderEventTx(tx, d.OrderID, "DISPUTE-ACCEPT-"+id, "商户接受争议", id)
		return nil
	})
	if err != nil {
		return nil, err
	}
	return map[string]any{"id": id, "status": "accepted"}, nil
}

// ---------- Statements 对账单（与 PHP Statements.php 完全同构） ----------

type statementComponentTotal struct {
	Opening    int64 `json:"opening"`
	Increase   int64 `json:"increase"`
	Decrease   int64 `json:"decrease"`
	Closing    int64 `json:"closing"`
	Consistent bool  `json:"consistent"`
}

type statementLedgerEntry struct {
	Reference    string `json:"reference"`
	Event        string `json:"event"`
	Component    string `json:"component"`
	Delta        int64  `json:"delta"`
	BeforeAmount int64  `json:"before_amount"`
	AfterAmount  int64  `json:"after_amount"`
	CreatedAt    string `json:"created_at"`
}

type statementSnapshot struct {
	Totals     map[string]*statementComponentTotal `json:"totals"`
	Entries    []statementLedgerEntry              `json:"entries"`
	References map[string]int64                    `json:"references"`
	Coverage   *string                             `json:"coverage"`
}

var statementComponentLabels = map[string]string{
	"available":  "可用余额",
	"frozen":     "交易冻结中",
	"receivable": "应收欠款",
}

var statementComponentOrder = []string{"available", "frozen", "receivable"}

func normalizeStatementRange(cycle, startStr, endStr string) (string, string, string, error) {
	c := strings.ToUpper(strings.TrimSpace(cycle))
	if c == "" {
		c = "CUSTOM"
	}
	if c != "DAILY" && c != "MONTHLY" && c != "CUSTOM" {
		return "", "", "", errors.New("INVALID_STATEMENT_CYCLE")
	}
	from, err := time.Parse("2006-01-02", strings.TrimSpace(startStr))
	if err != nil {
		return "", "", "", errors.New("INVALID_STATEMENT_DATE")
	}
	today := time.Now().UTC().Truncate(24 * time.Hour)
	if from.After(today) {
		return "", "", "", errors.New("INVALID_STATEMENT_DATE")
	}
	var to time.Time
	switch c {
	case "DAILY":
		to = from
	case "MONTHLY":
		from = time.Date(from.Year(), from.Month(), 1, 0, 0, 0, 0, time.UTC)
		to = from.AddDate(0, 1, -1)
	case "CUSTOM":
		to, err = time.Parse("2006-01-02", strings.TrimSpace(endStr))
		if err != nil {
			return "", "", "", errors.New("INVALID_STATEMENT_DATE")
		}
	}
	if from.After(to) || to.Sub(from) > 365*24*time.Hour {
		return "", "", "", errors.New("INVALID_STATEMENT_DATE_RANGE")
	}
	return c, from.Format("2006-01-02"), to.Format("2006-01-02"), nil
}

func (m *MerchantOpenAPI) StatementsList(ctx context.Context, shopID int64, resource string) (map[string]any, error) {
	resource = strings.TrimSpace(resource)
	// GET /v1/statements/version/{id}
	if strings.HasPrefix(resource, "version/") {
		idStr := strings.TrimPrefix(resource, "version/")
		idStr = strings.TrimSuffix(idStr, "/csv")
		stmtID, err := strconv.ParseInt(idStr, 10, 64)
		if err != nil || stmtID <= 0 {
			return nil, errors.New("NOT_FOUND")
		}
		return m.GetStatementVersion(ctx, shopID, stmtID)
	}
	type row struct {
		ID       int64  `gorm:"column:id"`
		Version  int    `gorm:"column:version"`
		Currency string `gorm:"column:currency"`
		Cycle    string `gorm:"column:cycle"`
		Starts   string `gorm:"column:starts"`
		Ends     string `gorm:"column:ends"`
		Status   string `gorm:"column:status"`
		Cutoff   string `gorm:"column:cutoff"`
	}
	var rows []row
	if resource != "" && len(resource) >= 2 && len(resource) <= 8 {
		_ = m.db.WithContext(ctx).Raw(`
SELECT id, version, currency, cycle, DATE_FORMAT(starts,'%Y-%m-%d') AS starts, DATE_FORMAT(ends,'%Y-%m-%d') AS ends, status, DATE_FORMAT(cutoff,'%Y-%m-%d %H:%i:%s') AS cutoff
FROM fizzpay_statement
WHERE shop_id=? AND currency=?
ORDER BY ends DESC, version DESC, id DESC LIMIT 100`, shopID, strings.ToUpper(resource)).Scan(&rows).Error
	} else {
		_ = m.db.WithContext(ctx).Raw(`
SELECT id, version, currency, cycle, DATE_FORMAT(starts,'%Y-%m-%d') AS starts, DATE_FORMAT(ends,'%Y-%m-%d') AS ends, status, DATE_FORMAT(cutoff,'%Y-%m-%d %H:%i:%s') AS cutoff
FROM fizzpay_statement
WHERE shop_id=?
ORDER BY id DESC LIMIT 50`, shopID).Scan(&rows).Error
	}
	items := make([]map[string]any, 0, len(rows))
	for _, r := range rows {
		items = append(items, map[string]any{
			"id":       r.ID,
			"version":  r.Version,
			"currency": r.Currency,
			"cycle":    r.Cycle,
			"start":    r.Starts,
			"end":      r.Ends,
			"status":   r.Status,
			"cutoff":   r.Cutoff,
		})
	}
	return map[string]any{"data": items}, nil
}

func (m *MerchantOpenAPI) GetStatementVersion(ctx context.Context, shopID, stmtID int64) (map[string]any, error) {
	var r struct {
		ID       int64  `gorm:"column:id"`
		Version  int    `gorm:"column:version"`
		Currency string `gorm:"column:currency"`
		Cycle    string `gorm:"column:cycle"`
		Starts   string `gorm:"column:starts"`
		Ends     string `gorm:"column:ends"`
		Status   string `gorm:"column:status"`
		Cutoff   string `gorm:"column:cutoff"`
		Snapshot string `gorm:"column:snapshot"`
	}
	err := m.db.WithContext(ctx).Raw(`
SELECT id, version, currency, cycle, DATE_FORMAT(starts,'%Y-%m-%d') AS starts, DATE_FORMAT(ends,'%Y-%m-%d') AS ends,
       status, DATE_FORMAT(cutoff,'%Y-%m-%d %H:%i:%s') AS cutoff, snapshot
FROM fizzpay_statement
WHERE shop_id=? AND id=? LIMIT 1`, shopID, stmtID).Scan(&r).Error
	if err != nil || r.ID == 0 {
		return nil, errors.New("NOT_FOUND")
	}
	var snap map[string]any
	_ = json.Unmarshal([]byte(r.Snapshot), &snap)
	return map[string]any{
		"id":       r.ID,
		"version":  r.Version,
		"currency": r.Currency,
		"cycle":    r.Cycle,
		"start":    r.Starts,
		"end":      r.Ends,
		"status":   r.Status,
		"cutoff":   r.Cutoff,
		"data":     TransformStatementSnapshotForAPI(snap, r.Currency),
	}, nil
}

// StatementCSV 输出与 PHP Statements::csv 完全一致的 UTF-8 BOM CSV。
func (m *MerchantOpenAPI) StatementCSV(ctx context.Context, shopID, stmtID int64) (string, string, error) {
	var r struct {
		ID       int64  `gorm:"column:id"`
		Version  int    `gorm:"column:version"`
		Currency string `gorm:"column:currency"`
		Starts   string `gorm:"column:starts"`
		Ends     string `gorm:"column:ends"`
		Cutoff   string `gorm:"column:cutoff"`
		Snapshot string `gorm:"column:snapshot"`
	}
	err := m.db.WithContext(ctx).Raw(`
SELECT id, version, currency, DATE_FORMAT(starts,'%Y-%m-%d') AS starts, DATE_FORMAT(ends,'%Y-%m-%d') AS ends,
       DATE_FORMAT(cutoff,'%Y-%m-%d %H:%i:%s') AS cutoff, snapshot
FROM fizzpay_statement WHERE shop_id=? AND id=? LIMIT 1`, shopID, stmtID).Scan(&r).Error
	if err != nil || r.ID == 0 {
		return "", "", errors.New("NOT_FOUND")
	}
	var snap statementSnapshot
	_ = json.Unmarshal([]byte(r.Snapshot), &snap)

	var buf bytes.Buffer
	buf.WriteString("\xEF\xBB\xBF")
	w := csv.NewWriter(&buf)
	_ = w.Write([]string{"币种", "账单版本", "截止时间 UTC"})
	_ = w.Write([]string{r.Currency, strconv.Itoa(r.Version), r.Cutoff})
	_ = w.Write([]string{"余额类别", "期初", "增加", "减少", "期末"})
	for _, code := range statementComponentOrder {
		tot := snap.Totals[code]
		if tot == nil {
			tot = &statementComponentTotal{}
		}
		_ = w.Write([]string{
			statementComponentLabels[code],
			FormatMajorAmountString(tot.Opening, r.Currency),
			FormatMajorAmountString(tot.Increase, r.Currency),
			FormatMajorAmountString(tot.Decrease, r.Currency),
			FormatMajorAmountString(tot.Closing, r.Currency),
		})
	}
	_ = w.Write([]string{"时间 UTC", "业务参考号", "余额类别", "操作", "变动前", "变动", "变动后"})
	for _, e := range snap.Entries {
		_ = w.Write([]string{
			e.CreatedAt,
			safeCSVCell(e.Reference),
			e.Component,
			safeCSVCell(e.Event),
			FormatMajorAmountString(e.BeforeAmount, r.Currency),
			FormatMajorAmountString(e.Delta, r.Currency),
			FormatMajorAmountString(e.AfterAmount, r.Currency),
		})
	}
	w.Flush()
	filename := fmt.Sprintf("statement-%s-%s-%s-v%d.csv", r.Currency, r.Starts, r.Ends, r.Version)
	return buf.String(), filename, nil
}

func safeCSVCell(s string) string {
	if s == "" {
		return s
	}
	switch s[0] {
	case '=', '+', '-', '@', '\t', '\r':
		return "'" + s
	}
	return s
}

// PostStatements 按账本流水真实生成对账单快照（与 PHP Statements::generate 同构）。
func (m *MerchantOpenAPI) PostStatements(ctx context.Context, shopID int64, body map[string]any) (map[string]any, error) {
	currency := strings.ToUpper(strings.TrimSpace(strFromAny(body["currency"])))
	cycleIn := strFromAny(body["cycle"])
	startIn := strFromAny(body["start"])
	endIn := strFromAny(body["end"])
	newVersion, _ := body["newVersion"].(bool)

	if currency == "" || len(currency) > 8 {
		return nil, errors.New("INVALID_STATEMENT_CURRENCY")
	}
	cycle, startDate, endDate, err := normalizeStatementRange(cycleIn, startIn, endIn)
	if err != nil {
		return nil, err
	}

	var stmtID int64
	err = m.db.WithContext(ctx).Transaction(func(tx *gorm.DB) error {
		_ = tx.Exec(`SELECT id FROM team_shop WHERE id=? FOR UPDATE`, shopID).Error
		var prev struct {
			ID      int64  `gorm:"column:id"`
			Version int    `gorm:"column:version"`
			Status  string `gorm:"column:status"`
		}
		_ = tx.Raw(`
SELECT id, version, status FROM fizzpay_statement
WHERE shop_id=? AND currency=? AND cycle=? AND starts=? AND ends=?
ORDER BY version DESC LIMIT 1 FOR UPDATE`, shopID, currency, cycle, startDate, endDate).Scan(&prev).Error

		nowUTC := time.Now().UTC()
		nowStr := nowUTC.Format("2006-01-02 15:04:05")
		endOfRange := endDate + " 23:59:59"
		cutoff := nowStr
		if endOfRange < cutoff {
			cutoff = endOfRange
		}
		status := "PROVISIONAL"
		if endDate < nowUTC.Format("2006-01-02") {
			status = "FINAL"
		}
		if prev.ID > 0 && !newVersion && prev.Status == status {
			stmtID = prev.ID
			return nil
		}

		// 计算各组件期初余额
		type openRow struct {
			Component   string `gorm:"column:component"`
			AfterAmount int64  `gorm:"column:after_amount"`
		}
		var openings []openRow
		_ = tx.Raw(`
SELECT component, after_amount FROM (
  SELECT component, after_amount,
         ROW_NUMBER() OVER (PARTITION BY component ORDER BY created_at DESC, id DESC) AS rn
  FROM fizzpay_ledger_entry
  WHERE shop_id=? AND currency=? AND created_at<?
) ranked WHERE rn=1`, shopID, currency, startDate+" 00:00:00").Scan(&openings).Error
		openingMap := map[string]int64{}
		for _, o := range openings {
			openingMap[o.Component] = o.AfterAmount
		}

		// 查询周期内流水
		var entries []statementLedgerEntry
		_ = tx.Raw(`
SELECT reference, event, component, delta, before_amount, after_amount,
       DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s') AS created_at
FROM fizzpay_ledger_entry
WHERE shop_id=? AND currency=? AND created_at>=? AND created_at<=?
ORDER BY created_at ASC, id ASC`, shopID, currency, startDate+" 00:00:00", cutoff).Scan(&entries).Error
		if entries == nil {
			entries = []statementLedgerEntry{}
		}

		var cov sql.NullString
		_ = tx.Raw(`SELECT DATE_FORMAT(coverage_start,'%Y-%m-%d') FROM fizzpay_balance WHERE shop_id=? AND currency=? LIMIT 1`, shopID, currency).Scan(&cov).Error
		var covPtr *string
		if cov.Valid && cov.String != "" {
			s := cov.String
			covPtr = &s
		}

		totals := map[string]*statementComponentTotal{}
		for _, comp := range statementComponentOrder {
			op := openingMap[comp]
			totals[comp] = &statementComponentTotal{
				Opening:    op,
				Closing:    op,
				Consistent: true,
			}
		}
		refs := map[string]int64{}
		for _, e := range entries {
			tot, ok := totals[e.Component]
			if !ok {
				continue
			}
			tot.Consistent = tot.Consistent && tot.Closing == e.BeforeAmount && tot.Closing+e.Delta == e.AfterAmount
			if e.Delta > 0 {
				tot.Increase += e.Delta
			} else if e.Delta < 0 {
				tot.Decrease += -e.Delta
			}
			tot.Closing = e.AfterAmount
			if e.Component == "available" {
				refs[e.Reference] += e.Delta
			}
		}

		snap := statementSnapshot{
			Totals:     totals,
			Entries:    entries,
			References: refs,
			Coverage:   covPtr,
		}
		snapJSON, err := json.Marshal(snap)
		if err != nil {
			return err
		}
		version := prev.Version + 1
		if err := tx.Exec(`
INSERT INTO fizzpay_statement(shop_id, currency, cycle, starts, ends, version, status, cutoff, snapshot)
VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)`,
			shopID, currency, cycle, startDate, endDate, version, status, cutoff, string(snapJSON)).Error; err != nil {
			return err
		}
		return tx.Raw(`SELECT LAST_INSERT_ID()`).Scan(&stmtID).Error
	})
	if err != nil {
		return nil, err
	}
	return m.GetStatementVersion(ctx, shopID, stmtID)
}

func strFromAny(v any) string {
	if s, ok := v.(string); ok {
		return s
	}
	if v == nil {
		return ""
	}
	return fmt.Sprint(v)
}
