package service

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"strconv"
	"strings"
	"time"

	"gorm.io/gorm"
)

const merchantUserBatchMax = 200

// MerchantUserRow 商户侧用户 KYC 档案（店铺维度，非凭证维度）。
type MerchantUserRow struct {
	ID             int64          `gorm:"column:id"`
	MerchantUserID string         `gorm:"column:merchant_user_id"`
	Name           string         `gorm:"column:name"`
	Email          string         `gorm:"column:email"`
	Phone          string         `gorm:"column:phone"`
	DocumentType   string         `gorm:"column:document_type"`
	DocumentNumber string         `gorm:"column:document_number"`
	Address        string         `gorm:"column:address"`
	Metadata       sql.NullString `gorm:"column:metadata"`
	CreatedAt      time.Time      `gorm:"column:created_at"`
	UpdatedAt      time.Time      `gorm:"column:updated_at"`
}

func (m *MerchantUserRow) toMap() map[string]any {
	out := map[string]any{
		"merchantUserId": m.MerchantUserID,
		"name":           m.Name,
		"email":          m.Email,
		"phone":          m.Phone,
		"documentType":   m.DocumentType,
		"documentNumber": m.DocumentNumber,
		"address":        m.Address,
		"createdAt":      m.CreatedAt.UTC().Format(time.RFC3339),
		"updatedAt":      m.UpdatedAt.UTC().Format(time.RFC3339),
	}
	if m.Metadata.Valid && strings.TrimSpace(m.Metadata.String) != "" {
		var meta map[string]any
		if json.Unmarshal([]byte(m.Metadata.String), &meta) == nil {
			out["metadata"] = meta
		}
	}
	return out
}

func (m MerchantUserRow) orderPayerData() OrderPayerData {
	return OrderPayerData{
		Name:           strings.TrimSpace(m.Name),
		Email:          strings.TrimSpace(m.Email),
		Address:        strings.TrimSpace(m.Address),
		DocumentType:   strings.TrimSpace(m.DocumentType),
		DocumentNumber: strings.TrimSpace(m.DocumentNumber),
	}
}

func parseMerchantUserBody(body map[string]any) (merchantUserID, name, email, phone, docType, docNumber, address string, metaArg any, err error) {
	merchantUserID = strings.TrimSpace(strFromAny(body["merchantUserId"]))
	if merchantUserID == "" || len(merchantUserID) > 80 {
		return "", "", "", "", "", "", "", nil, errors.New("INVALID_MERCHANT_USER_ID")
	}
	name = truncateStr(strings.TrimSpace(strFromAny(body["name"])), 120)
	email = truncateStr(strings.TrimSpace(strFromAny(body["email"])), 160)
	phone = truncateStr(strings.TrimSpace(strFromAny(body["phone"])), 32)
	docType = truncateStr(strings.TrimSpace(strFromAny(body["documentType"])), 24)
	docNumber = truncateStr(strings.TrimSpace(strFromAny(body["documentNumber"])), 80)
	if docObj, ok := body["document"].(map[string]any); ok {
		if docType == "" {
			docType = truncateStr(strings.TrimSpace(strFromAny(docObj["type"])), 24)
		}
		if docNumber == "" {
			docNumber = truncateStr(strings.TrimSpace(strFromAny(docObj["value"])), 80)
			if docNumber == "" {
				docNumber = truncateStr(strings.TrimSpace(strFromAny(docObj["number"])), 80)
			}
		}
	}
	address = truncateStr(strings.TrimSpace(strFromAny(body["address"])), 255)
	if meta, ok := body["metadata"]; ok && meta != nil {
		if raw, e := json.Marshal(meta); e == nil {
			metaArg = string(raw)
		}
	}
	return merchantUserID, name, email, phone, docType, docNumber, address, metaArg, nil
}

func merchantUserProfilePresent(body map[string]any) bool {
	if body == nil {
		return false
	}
	if v := strings.TrimSpace(strFromAny(body["name"])); v != "" {
		return true
	}
	if v := strings.TrimSpace(strFromAny(body["email"])); v != "" {
		return true
	}
	if v := strings.TrimSpace(strFromAny(body["phone"])); v != "" {
		return true
	}
	if v := strings.TrimSpace(strFromAny(body["address"])); v != "" {
		return true
	}
	if v := strings.TrimSpace(strFromAny(body["documentType"])); v != "" {
		return true
	}
	if v := strings.TrimSpace(strFromAny(body["documentNumber"])); v != "" {
		return true
	}
	if docObj, ok := body["document"].(map[string]any); ok {
		if strings.TrimSpace(strFromAny(docObj["type"])) != "" || strings.TrimSpace(strFromAny(docObj["value"])) != "" || strings.TrimSpace(strFromAny(docObj["number"])) != "" {
			return true
		}
	}
	return false
}

func mergeMerchantUserBody(merchantUserID string, body map[string]any, payerObj map[string]any) map[string]any {
	merged := map[string]any{"merchantUserId": merchantUserID}
	if payerObj != nil {
		for k, v := range payerObj {
			merged[k] = v
		}
	}
	if body == nil {
		return merged
	}
	for _, key := range []string{"name", "email", "phone", "address", "documentType", "documentNumber", "document", "metadata"} {
		if _, ok := merged[key]; ok {
			continue
		}
		if v, ok := body[key]; ok && v != nil {
			merged[key] = v
		}
	}
	return merged
}

func upsertMerchantUser(ctx context.Context, db *gorm.DB, shopID int64, body map[string]any) (MerchantUserRow, error) {
	uid, name, email, phone, docType, docNumber, address, metaArg, err := parseMerchantUserBody(body)
	if err != nil {
		return MerchantUserRow{}, err
	}
	var existingID int64
	_ = db.WithContext(ctx).Raw(
		`SELECT id FROM fizzpay_merchant_user WHERE shop_id=? AND merchant_user_id=? LIMIT 1`,
		shopID, uid,
	).Scan(&existingID).Error
	if existingID > 0 {
		if err := db.WithContext(ctx).Exec(`
UPDATE fizzpay_merchant_user SET name=?, email=?, phone=?, document_type=?, document_number=?, address=?, metadata=?, updated_at=UTC_TIMESTAMP()
WHERE id=?`,
			name, email, phone, docType, docNumber, address, metaArg, existingID).Error; err != nil {
			return MerchantUserRow{}, err
		}
	} else {
		if err := db.WithContext(ctx).Exec(`
INSERT INTO fizzpay_merchant_user(shop_id, merchant_user_id, name, email, phone, document_type, document_number, address, metadata, created_at, updated_at)
VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())`,
			shopID, uid, name, email, phone, docType, docNumber, address, metaArg).Error; err != nil {
			return MerchantUserRow{}, err
		}
	}
	return loadMerchantUser(ctx, db, shopID, uid)
}

func ensureMerchantUserForOrder(ctx context.Context, db *gorm.DB, shopID int64, merchantUserID string, body map[string]any, payerObj map[string]any) (MerchantUserRow, error) {
	row, err := loadMerchantUser(ctx, db, shopID, merchantUserID)
	if err == nil {
		return row, nil
	}
	if err.Error() != "MERCHANT_USER_NOT_FOUND" {
		return MerchantUserRow{}, err
	}
	merged := mergeMerchantUserBody(merchantUserID, body, payerObj)
	if !merchantUserProfilePresent(merged) {
		return MerchantUserRow{}, errors.New("MERCHANT_USER_NOT_FOUND")
	}
	return upsertMerchantUser(ctx, db, shopID, merged)
}

func loadMerchantUser(ctx context.Context, db *gorm.DB, shopID int64, merchantUserID string) (MerchantUserRow, error) {
	var row MerchantUserRow
	err := db.WithContext(ctx).Raw(`
SELECT id, merchant_user_id, name, email, phone, document_type, document_number, address, metadata, created_at, updated_at
FROM fizzpay_merchant_user
WHERE shop_id=? AND merchant_user_id=? LIMIT 1`, shopID, merchantUserID).Scan(&row).Error
	if err != nil || row.ID == 0 {
		return MerchantUserRow{}, errors.New("MERCHANT_USER_NOT_FOUND")
	}
	return row, nil
}

// EnsurePayerForMerchantUser 将店铺用户 KYC 同步为当前凭证下的 fizzpay_payer（下单关联 payer_id）。
func EnsurePayerForMerchantUser(ctx context.Context, db *gorm.DB, shopID, credID int64, mu MerchantUserRow) (int64, error) {
	var existingID int64
	row := db.WithContext(ctx).Raw(`
SELECT id FROM fizzpay_payer WHERE credential_id=? AND merchant_user_id=? LIMIT 1`,
		credID, mu.MerchantUserID).Row()
	if err := row.Scan(&existingID); err != nil && !errors.Is(err, sql.ErrNoRows) {
		return 0, err
	}

	metaArg := any(nil)
	if mu.Metadata.Valid && strings.TrimSpace(mu.Metadata.String) != "" {
		metaArg = mu.Metadata.String
	}

	if existingID > 0 {
		_ = db.WithContext(ctx).Exec(`
UPDATE fizzpay_payer SET name=?, email=?, document_type=?, document_number=?, address=?, metadata=?, updated_at=UTC_TIMESTAMP()
WHERE id=?`,
			mu.Name, mu.Email, mu.DocumentType, mu.DocumentNumber, mu.Address, metaArg, existingID).Error
		return existingID, nil
	}

	publicID := "PY-" + strings.ToUpper(randHex(9))
	if err := db.WithContext(ctx).Exec(`
INSERT INTO fizzpay_payer(public_id, shop_id, credential_id, merchant_user_id, name, email, document_type, document_number, address, metadata, created_at, updated_at)
VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())`,
		publicID, shopID, credID, mu.MerchantUserID, mu.Name, mu.Email, mu.DocumentType, mu.DocumentNumber, mu.Address, metaArg).Error; err != nil {
		return 0, err
	}
	_ = db.WithContext(ctx).Raw(`SELECT id FROM fizzpay_payer WHERE public_id=? LIMIT 1`, publicID).Scan(&existingID).Error
	return existingID, nil
}

func (m *MerchantOpenAPI) BatchUpsertMerchantUsers(ctx context.Context, shopID int64, body map[string]any) (map[string]any, error) {
	rawList, ok := body["users"].([]any)
	if !ok || len(rawList) == 0 {
		return nil, errors.New("INVALID_BATCH")
	}
	if len(rawList) > merchantUserBatchMax {
		return nil, errors.New("BATCH_TOO_LARGE")
	}

	type itemResult struct {
		MerchantUserID string `json:"merchantUserId"`
		Status         string `json:"status"`
	}
	results := make([]itemResult, 0, len(rawList))
	var created, updated int

	for _, raw := range rawList {
		item, ok := raw.(map[string]any)
		if !ok {
			return nil, errors.New("INVALID_BATCH")
		}
		uid, name, email, phone, docType, docNumber, address, metaArg, err := parseMerchantUserBody(item)
		if err != nil {
			return nil, err
		}

		var existingID int64
		_ = m.db.WithContext(ctx).Raw(
			`SELECT id FROM fizzpay_merchant_user WHERE shop_id=? AND merchant_user_id=? LIMIT 1`,
			shopID, uid,
		).Scan(&existingID).Error

		if existingID > 0 {
			if err := m.db.WithContext(ctx).Exec(`
UPDATE fizzpay_merchant_user SET name=?, email=?, phone=?, document_type=?, document_number=?, address=?, metadata=?, updated_at=UTC_TIMESTAMP()
WHERE id=?`,
				name, email, phone, docType, docNumber, address, metaArg, existingID).Error; err != nil {
				return nil, err
			}
			updated++
			results = append(results, itemResult{MerchantUserID: uid, Status: "updated"})
		} else {
			if err := m.db.WithContext(ctx).Exec(`
INSERT INTO fizzpay_merchant_user(shop_id, merchant_user_id, name, email, phone, document_type, document_number, address, metadata, created_at, updated_at)
VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())`,
				shopID, uid, name, email, phone, docType, docNumber, address, metaArg).Error; err != nil {
				return nil, err
			}
			created++
			results = append(results, itemResult{MerchantUserID: uid, Status: "created"})
		}
	}

	return map[string]any{
		"created": created,
		"updated": updated,
		"results": results,
	}, nil
}

func (m *MerchantOpenAPI) GetMerchantUser(ctx context.Context, shopID int64, merchantUserID string) (map[string]any, error) {
	uid := strings.TrimSpace(merchantUserID)
	if uid == "" {
		return nil, errors.New("INVALID_MERCHANT_USER_ID")
	}
	row, err := loadMerchantUser(ctx, m.db, shopID, uid)
	if err != nil {
		return nil, err
	}
	return row.toMap(), nil
}

func (m *MerchantOpenAPI) ListMerchantUsers(ctx context.Context, shopID int64, limit int, cursor, merchantUserID string) map[string]any {
	if limit <= 0 || limit > 100 {
		limit = 20
	}
	var afterID int64
	if cursor != "" {
		afterID, _ = parseInt64(cursor)
	}
	q := `
SELECT id, merchant_user_id, name, email, phone, document_type, document_number, address, metadata, created_at, updated_at
FROM fizzpay_merchant_user WHERE shop_id=?`
	args := []any{shopID}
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

	var rows []MerchantUserRow
	_ = m.db.WithContext(ctx).Raw(q, args...).Scan(&rows).Error
	hasMore := false
	nextCursor := ""
	if len(rows) > limit {
		hasMore = true
		rows = rows[:limit]
		nextCursor = int64ToStr(rows[len(rows)-1].ID)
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

func parseInt64(s string) (int64, error) {
	return strconv.ParseInt(strings.TrimSpace(s), 10, 64)
}

func int64ToStr(v int64) string {
	return strconv.FormatInt(v, 10)
}