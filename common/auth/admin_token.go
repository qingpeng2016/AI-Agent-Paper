package auth

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"fmt"
	"strconv"
	"strings"
	"time"
)

const (
	AdminTokenSecret = "ai-agent-paper-admin-signing-key-v1"
	AdminTokenTTL    = 168 * time.Hour
	AdminTokenCookie = "airs_admin_token"
)

type AdminClaims struct {
	AdminID  uint
	Username string
	Role     string
}

func IssueAdminToken(adminID uint, username, role string) (string, error) {
	exp := time.Now().Add(AdminTokenTTL).Unix()
	payload := fmt.Sprintf("%d:%s:%s:%d", adminID, username, role, exp)
	mac := hmac.New(sha256.New, []byte(AdminTokenSecret))
	_, _ = mac.Write([]byte(payload))
	sig := hex.EncodeToString(mac.Sum(nil))
	raw := payload + ":" + sig
	return base64.RawURLEncoding.EncodeToString([]byte(raw)), nil
}

func ParseAdminToken(token string) (*AdminClaims, error) {
	dec, err := base64.RawURLEncoding.DecodeString(token)
	if err != nil {
		return nil, ErrInvalidToken
	}
	parts := strings.Split(string(dec), ":")
	if len(parts) != 5 {
		return nil, ErrInvalidToken
	}
	id64, err := strconv.ParseUint(parts[0], 10, 64)
	if err != nil {
		return nil, ErrInvalidToken
	}
	exp, err := strconv.ParseInt(parts[3], 10, 64)
	if err != nil || time.Now().Unix() > exp {
		return nil, ErrInvalidToken
	}
	payload := strings.Join(parts[:4], ":")
	mac := hmac.New(sha256.New, []byte(AdminTokenSecret))
	_, _ = mac.Write([]byte(payload))
	expected := hex.EncodeToString(mac.Sum(nil))
	if !hmac.Equal([]byte(expected), []byte(parts[4])) {
		return nil, ErrInvalidToken
	}
	return &AdminClaims{
		AdminID:  uint(id64),
		Username: parts[1],
		Role:     parts[2],
	}, nil
}
