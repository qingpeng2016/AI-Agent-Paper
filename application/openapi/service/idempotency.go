package service

import (
	"context"
	"crypto/sha256"
	"database/sql"
	"encoding/hex"
	"encoding/json"
	"errors"
	"strings"

	"gorm.io/gorm"
)

// ErrIdempotencyConflict 同一 Idempotency-Key 用于不同请求体。
var ErrIdempotencyConflict = errors.New("idempotency key conflict")

// IdempotencyRecord 幂等重放结果。
type IdempotencyRecord struct {
	Found      bool
	HTTPStatus int
	ResultJSON []byte
}

// ComputeRequestDigest 计算请求明文体的 SHA-256 十六进制摘要。
func ComputeRequestDigest(rawBody []byte) string {
	// 规范化 JSON（如果可解析）确保字段顺序不影响幂等摘要；否则直接哈希原文。
	var v any
	if len(rawBody) > 0 && json.Unmarshal(rawBody, &v) == nil {
		if canonical, err := json.Marshal(v); err == nil {
			sum := sha256.Sum256(canonical)
			return hex.EncodeToString(sum[:])
		}
	}
	sum := sha256.Sum256(rawBody)
	return hex.EncodeToString(sum[:])
}

// CheckIdempotency 查询是否已有相同幂等记录。
func CheckIdempotency(ctx context.Context, db *gorm.DB, credentialID int64, operation, requestKey, digest string) (IdempotencyRecord, error) {
	requestKey = strings.TrimSpace(requestKey)
	if db == nil || credentialID <= 0 || requestKey == "" {
		return IdempotencyRecord{}, nil
	}
	if len(requestKey) > 80 {
		requestKey = requestKey[:80]
	}
	if len(operation) > 80 {
		operation = operation[:80]
	}
	var row struct {
		Digest     string         `gorm:"column:digest"`
		HTTPStatus int            `gorm:"column:http_status"`
		Result     sql.NullString `gorm:"column:result"`
	}
	err := db.WithContext(ctx).Raw(`
SELECT digest, http_status, result
FROM fizzpay_api_request
WHERE credential_id=? AND operation=? AND request_key=?
LIMIT 1`, credentialID, operation, requestKey).Scan(&row).Error
	if err != nil {
		return IdempotencyRecord{}, err
	}
	if row.Digest == "" {
		return IdempotencyRecord{}, nil
	}
	if !strings.EqualFold(row.Digest, digest) {
		return IdempotencyRecord{}, ErrIdempotencyConflict
	}
	if !row.Result.Valid || strings.TrimSpace(row.Result.String) == "" {
		return IdempotencyRecord{}, nil
	}
	st := row.HTTPStatus
	if st <= 0 {
		st = 200
	}
	return IdempotencyRecord{
		Found:      true,
		HTTPStatus: st,
		ResultJSON: []byte(row.Result.String),
	}, nil
}

// SaveIdempotency 保存 2xx 成功响应以便重放。
func SaveIdempotency(ctx context.Context, db *gorm.DB, credentialID int64, operation, requestKey, digest string, httpStatus int, resultJSON []byte) {
	requestKey = strings.TrimSpace(requestKey)
	if db == nil || credentialID <= 0 || requestKey == "" || httpStatus < 200 || httpStatus >= 300 {
		return
	}
	if len(requestKey) > 80 {
		requestKey = requestKey[:80]
	}
	if len(operation) > 80 {
		operation = operation[:80]
	}
	_ = db.WithContext(ctx).Exec(`
INSERT INTO fizzpay_api_request(credential_id, operation, request_key, digest, http_status, result, created_at)
VALUES(?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE http_status=VALUES(http_status), result=VALUES(result)`,
		credentialID, operation, requestKey, digest, httpStatus, string(resultJSON)).Error
}
