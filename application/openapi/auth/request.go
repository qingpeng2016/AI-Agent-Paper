package auth

import (
	"context"
	"crypto"
	"crypto/aes"
	"crypto/cipher"
	"crypto/rsa"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"strings"
	"time"

	"github.com/qingpeng2016/fizzpay/conf"
	"golang.org/x/crypto/nacl/secretbox"
	"gorm.io/gorm"
)

var ErrInvalidEnvelope = errors.New("INVALID_ENVELOPE")

type RequestContext struct {
	MerchantContext
	Body         map[string]any
	Idempotency  string
	OperationKey string
}

type credentialKeyRow struct {
	RsaPublic    string `gorm:"column:rsa_public"`
	EncryptedAES string `gorm:"column:encrypted_aes"`
	ShopID       int64  `gorm:"column:shop_id"`
	ID           int64  `gorm:"column:id"`
	Payin        bool   `gorm:"column:payin"`
	Payout       bool   `gorm:"column:payout"`
	Currencies   string `gorm:"column:currencies"`
}

// AuthenticateRequest verifies merchant signatures; GET body empty, POST AES or sandbox JSON.
func AuthenticateRequest(ctx context.Context, db *gorm.DB, r *http.Request, signPath string) (*RequestContext, error) {
	rawBody, err := io.ReadAll(io.LimitReader(r.Body, 65537))
	if err != nil {
		return nil, ErrInvalidRequest
	}
	if len(rawBody) > 65536 {
		return nil, ErrInvalidRequest
	}

	get := func(name string) string {
		return strings.TrimSpace(r.Header.Get("X-Finconnectx-" + name))
	}
	keyID := get("Key-Id")
	merchant := get("Merchant-No")
	timestamp := get("Timestamp")
	nonce := get("Nonce")
	idempotency := strings.TrimSpace(r.Header.Get("Idempotency-Key"))
	sigB64 := get("Signature")
	method := strings.ToUpper(r.Method)

	if err := validateHeaders(method, keyID, merchant, timestamp, nonce, idempotency); err != nil {
		return nil, err
	}

	bodyHash := sha256.Sum256(rawBody)
	canonical := strings.Join([]string{
		method, signPath, merchant, keyID, timestamp, strings.ToLower(nonce), idempotency,
		fmtHex(bodyHash[:]),
	}, "\n")

	row, err := loadCredential(ctx, db, keyID, merchant)
	if err != nil {
		return nil, err
	}

	sig, err := base64.StdEncoding.DecodeString(sigB64)
	if err != nil {
		return nil, ErrInvalidSignature
	}
	pub, err := parseRSAPublicKey(row.RsaPublic)
	if err != nil {
		return nil, ErrInvalidCredential
	}
	sum := sha256.Sum256([]byte(canonical))
	if err := rsa.VerifyPKCS1v15(pub, crypto.SHA256, sum[:], sig); err != nil {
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

	var body map[string]any
	if method == http.MethodGet {
		body = map[string]any{}
	} else {
		body, err = decodePOSTBody(row.EncryptedAES, rawBody, r.Header.Get("Content-Type"))
		if err != nil {
			return nil, err
		}
	}

	return &RequestContext{
		MerchantContext: MerchantContext{
			ShopID: row.ShopID, CredentialID: row.ID, KeyID: keyID, MerchantNo: merchant,
			Payin: row.Payin, Payout: row.Payout,
		},
		Body:        body,
		Idempotency: idempotency,
	}, nil
}

func validateHeaders(method, keyID, merchant, timestamp, nonce, idempotency string) error {
	if !keyIDPattern.MatchString(keyID) || !merchantPattern.MatchString(merchant) {
		return ErrInvalidCredential
	}
	if !timestampPattern.MatchString(timestamp) {
		return ErrInvalidTimestamp
	}
	sec, err := parseInt10(timestamp)
	if err != nil || abs(timeNowUnix()-sec) > 300 {
		return ErrInvalidTimestamp
	}
	if !noncePattern.MatchString(nonce) || !idempotencyPattern.MatchString(idempotency) {
		return ErrInvalidRequest
	}
	if method != http.MethodGet && idempotency == "" {
		return ErrInvalidRequest
	}
	return nil
}

func loadCredential(ctx context.Context, db *gorm.DB, keyID, merchant string) (*credentialKeyRow, error) {
	var row credentialKeyRow
	const q = `
SELECT k.encrypted_aes, k.rsa_public, c.id, c.shop_id, c.payin, c.payout, COALESCE(s.currencies, '[]') AS currencies
FROM fizzpay_key_version k
JOIN fizzpay_credential c ON c.id = k.credential_id
JOIN team_shop m ON m.id = c.shop_id
LEFT JOIN fizzpay_shop_settings s ON s.shop_id = c.shop_id
WHERE k.key_id = ? AND k.state = 'ACTIVE' AND c.state = 'ACTIVE' AND (c.payin = 1 OR c.payout = 1)
  AND m.code = ? AND COALESCE(s.credentials_enabled, 1) = 1
LIMIT 1`
	if err := db.WithContext(ctx).Raw(q, keyID, merchant).Scan(&row).Error; err != nil {
		return nil, err
	}
	if row.RsaPublic == "" || row.ID == 0 {
		return nil, ErrInvalidCredential
	}
	return &row, nil
}

func decodePOSTBody(encryptedAES string, raw []byte, contentType string) (map[string]any, error) {
	if conf.IsSandbox() && strings.HasPrefix(strings.ToLower(contentType), "application/json") {
		var m map[string]any
		if err := json.Unmarshal(raw, &m); err != nil || m == nil {
			return nil, ErrInvalidEnvelope
		}
		return m, nil
	}
	aesKey, err := decryptMerchantAES(encryptedAES)
	if err != nil {
		return nil, ErrInvalidEnvelope
	}
	envelope, err := base64.StdEncoding.DecodeString(string(raw))
	if err != nil || len(envelope) < 29 {
		return nil, ErrInvalidEnvelope
	}
	iv := envelope[:12]
	tag := envelope[len(envelope)-16:]
	ciphertext := envelope[12 : len(envelope)-16]
	block, err := aes.NewCipher(aesKey)
	if err != nil {
		return nil, ErrInvalidEnvelope
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return nil, ErrInvalidEnvelope
	}
	plain, err := gcm.Open(nil, iv, append(ciphertext, tag...), nil)
	if err != nil {
		return nil, ErrInvalidEnvelope
	}
	var m map[string]any
	if err := json.Unmarshal(plain, &m); err != nil || m == nil {
		return nil, ErrInvalidEnvelope
	}
	return m, nil
}

func decryptMerchantAES(sealed string) ([]byte, error) {
	raw, err := base64.StdEncoding.DecodeString(sealed)
	if err != nil || len(raw) < 40 {
		return nil, err
	}
	key, err := teamMFAKey()
	if err != nil {
		return nil, err
	}
	var k [32]byte
	copy(k[:], key)
	var nonce [24]byte
	copy(nonce[:], raw[:24])
	opened, ok := secretbox.Open(nil, raw[24:], &nonce, &k)
	if !ok {
		return nil, errors.New("aes unwrap failed")
	}
	if len(opened) == 32 {
		return opened, nil
	}
	// PHP Credentials::newVersion 写入的是 base64_encode(32字节)
	if decoded, err := base64.StdEncoding.DecodeString(strings.TrimSpace(string(opened))); err == nil && len(decoded) == 32 {
		return decoded, nil
	}
	return nil, errors.New("aes unwrap failed")
}

func fmtHex(b []byte) string {
	const hexdigits = "0123456789abcdef"
	out := make([]byte, len(b)*2)
	for i, v := range b {
		out[i*2] = hexdigits[v>>4]
		out[i*2+1] = hexdigits[v&0x0f]
	}
	return string(out)
}

func parseInt10(s string) (int64, error) {
	var v int64
	for _, c := range s {
		if c < '0' || c > '9' {
			return 0, errors.New("bad")
		}
		v = v*10 + int64(c-'0')
	}
	return v, nil
}

func timeNowUnix() int64 {
	return time.Now().Unix()
}