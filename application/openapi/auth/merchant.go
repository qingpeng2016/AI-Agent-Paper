package auth

import (
	"context"
	"crypto"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"errors"
	"fmt"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"time"

	"gorm.io/gorm"
)

var (
	ErrInvalidCredential = errors.New("INVALID_CREDENTIAL")
	ErrInvalidTimestamp  = errors.New("INVALID_TIMESTAMP")
	ErrInvalidRequest    = errors.New("INVALID_REQUEST")
	ErrInvalidSignature  = errors.New("INVALID_SIGNATURE")
	ErrNonceReplay       = errors.New("NONCE_REPLAY")
)

var (
	keyIDPattern     = regexp.MustCompile(`^[a-f0-9]{32}$`)
	merchantPattern  = regexp.MustCompile(`^[a-zA-Z0-9_-]{1,48}$`)
	timestampPattern = regexp.MustCompile(`^[0-9]{10}$`)
	noncePattern     = regexp.MustCompile(`^[a-fA-F0-9]{24,64}$`)
	idempotencyPattern = regexp.MustCompile(`^[a-zA-Z0-9_.:-]{0,80}$`)
)

// MerchantContext is the authenticated API caller.
type MerchantContext struct {
	ShopID       int64
	CredentialID int64
	KeyID        string
	MerchantNo   string
	Payin        bool
	Payout       bool
}

type credentialRow struct {
	RsaPublic string `gorm:"column:rsa_public"`
	ShopID    int64  `gorm:"column:shop_id"`
	ID        int64  `gorm:"column:id"`
}

// AuthenticateGET verifies FinConnectX headers for GET (empty body).
func AuthenticateGET(ctx context.Context, db *gorm.DB, r *http.Request, path string) (*MerchantContext, error) {
	get := func(name string) string {
		return strings.TrimSpace(r.Header.Get("X-Finconnectx-" + name))
	}
	keyID := get("Key-Id")
	merchant := get("Merchant-No")
	timestamp := get("Timestamp")
	nonce := get("Nonce")
	idempotency := strings.TrimSpace(r.Header.Get("Idempotency-Key"))
	sigB64 := get("Signature")

	if !keyIDPattern.MatchString(keyID) || !merchantPattern.MatchString(merchant) {
		return nil, ErrInvalidCredential
	}
	if !timestampPattern.MatchString(timestamp) {
		return nil, ErrInvalidTimestamp
	}
	sec, err := strconv.ParseInt(timestamp, 10, 64)
	if err != nil || abs(time.Now().Unix()-sec) > 300 {
		return nil, ErrInvalidTimestamp
	}
	if !noncePattern.MatchString(nonce) || !idempotencyPattern.MatchString(idempotency) {
		return nil, ErrInvalidRequest
	}
	if r.Method != http.MethodGet && idempotency == "" {
		return nil, ErrInvalidRequest
	}

	bodyHash := sha256.Sum256(nil)
	canonical := strings.Join([]string{
		strings.ToUpper(r.Method),
		path,
		merchant,
		keyID,
		timestamp,
		strings.ToLower(nonce),
		idempotency,
		fmt.Sprintf("%x", bodyHash),
	}, "\n")

	var row credentialRow
	const q = `
SELECT k.rsa_public, c.id, c.shop_id
FROM fizzpay_key_version k
JOIN fizzpay_credential c ON c.id = k.credential_id
JOIN team_shop m ON m.id = c.shop_id
LEFT JOIN fizzpay_shop_settings s ON s.shop_id = c.shop_id
WHERE k.key_id = ? AND k.state = 'ACTIVE' AND c.state = 'ACTIVE' AND c.payin = 1
  AND m.code = ? AND COALESCE(s.credentials_enabled, 1) = 1
LIMIT 1`
	if err := db.WithContext(ctx).Raw(q, keyID, merchant).Scan(&row).Error; err != nil {
		return nil, err
	}
	if row.RsaPublic == "" || row.ID == 0 {
		return nil, ErrInvalidCredential
	}

	sig, err := base64.StdEncoding.DecodeString(sigB64)
	if err != nil {
		return nil, ErrInvalidSignature
	}
	pub, err := parseRSAPublicKey(row.RsaPublic)
	if err != nil {
		return nil, ErrInvalidCredential
	}
	hash := sha256.Sum256([]byte(canonical))
	if err := rsa.VerifyPKCS1v15(pub, crypto.SHA256, hash[:], sig); err != nil {
		return nil, ErrInvalidSignature
	}

	if err := db.WithContext(ctx).Exec(
		`INSERT INTO fizzpay_api_nonce (key_id, nonce) VALUES (?, ?)`,
		keyID, strings.ToLower(nonce),
	).Error; err != nil {
		if isDupeKey(err) {
			return nil, ErrNonceReplay
		}
		return nil, err
	}

	return &MerchantContext{
		ShopID:       row.ShopID,
		CredentialID: row.ID,
		KeyID:        keyID,
		MerchantNo:   merchant,
	}, nil
}

func abs(x int64) int64 {
	if x < 0 {
		return -x
	}
	return x
}

func parseRSAPublicKey(pemOrDER string) (*rsa.PublicKey, error) {
	pemOrDER = strings.TrimSpace(pemOrDER)
	if strings.HasPrefix(pemOrDER, "-----") {
		block, _ := pem.Decode([]byte(pemOrDER))
		if block == nil {
			return nil, errors.New("bad pem")
		}
		pub, err := x509.ParsePKIXPublicKey(block.Bytes)
		if err != nil {
			return nil, err
		}
		k, ok := pub.(*rsa.PublicKey)
		if !ok {
			return nil, errors.New("not rsa")
		}
		return k, nil
	}
	return nil, errors.New("unsupported key format")
}

func isDupeKey(err error) bool {
	return err != nil && strings.Contains(err.Error(), "1062")
}