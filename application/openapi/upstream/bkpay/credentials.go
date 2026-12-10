package bkpay

import (
	"context"
	"fmt"
	"strings"

	"github.com/qingpeng2016/fizzpay/application/openapi/auth"
	"gorm.io/gorm"
)

const (
	baseURLProduction = "https://prod.bkpay888.com/api"
)

func defaultBaseURL(upstreamEnv string) string {
	_ = upstreamEnv
	return baseURLProduction
}

func resolveBaseURL(apiBase, upstreamEnv string) string {
	base := strings.TrimRight(strings.TrimSpace(apiBase), "/")
	if base == "" {
		return defaultBaseURL(upstreamEnv)
	}
	return base
}

type channelRow struct {
	ID              int64   `gorm:"column:id"`
	Provider        string  `gorm:"column:provider"`
	PublicClient    string  `gorm:"column:public_client"`
	EncryptedSecret *string `gorm:"column:encrypted_secret"`
	APIBaseURL      string  `gorm:"column:api_base_url"`
	UpstreamEnv     string  `gorm:"column:upstream_env"`
}

type platformRow struct {
	APIBaseURL  string `gorm:"column:api_base_url"`
	UpstreamEnv string `gorm:"column:upstream_env"`
	CallbackURL string `gorm:"column:callback_url"`
}

func resolvePlatform(ctx context.Context, db *gorm.DB) platformRow {
	var row platformRow
	_ = db.WithContext(ctx).Raw(`
SELECT api_base_url, upstream_env, callback_url
FROM fizzpay_upstream_platform WHERE provider='bkpay' LIMIT 1`).Scan(&row).Error
	if strings.TrimSpace(row.APIBaseURL) == "" {
		row.APIBaseURL = defaultBaseURL(row.UpstreamEnv)
	} else {
		row.APIBaseURL = resolveBaseURL(row.APIBaseURL, row.UpstreamEnv)
	}
	if strings.TrimSpace(row.UpstreamEnv) == "" {
		row.UpstreamEnv = "production"
	}
	return row
}

func notifyURL(base, suffix string) string {
	base = strings.TrimRight(strings.TrimSpace(base), "/")
	if base == "" {
		return ""
	}
	suffix = strings.TrimPrefix(strings.TrimSpace(suffix), "/")
	if suffix == "" {
		return base
	}
	if strings.HasSuffix(base, suffix) {
		return base
	}
	return base + "/" + suffix
}

// NewFromChannelID 从 fizzpay_channel 加载 BKPay 凭证。
func NewFromChannelID(ctx context.Context, db *gorm.DB, channelID int64) (*Client, error) {
	if channelID <= 0 {
		return nil, fmt.Errorf("invalid channel id")
	}
	var ch channelRow
	err := db.WithContext(ctx).Raw(`
SELECT id, provider, public_client, encrypted_secret, api_base_url, upstream_env
FROM fizzpay_channel WHERE id=? LIMIT 1`, channelID).Scan(&ch).Error
	if err != nil || ch.ID == 0 {
		return nil, fmt.Errorf("channel not found")
	}
	var adapterCode string
	_ = db.WithContext(ctx).Raw(`
SELECT COALESCE(a.code, '') FROM fizzpay_channel c
LEFT JOIN fizzpay_upstream_adapter a ON a.id = c.upstream_adapter_id
WHERE c.id=? LIMIT 1`, channelID).Scan(&adapterCode).Error
	adapterCode = strings.TrimSpace(adapterCode)
	prov := strings.ToLower(strings.TrimSpace(ch.Provider))
	if adapterCode != "" {
		if adapterCode != "bkpay.openapi.v1" {
			return nil, fmt.Errorf("channel adapter is not bkpay openapi")
		}
	} else if prov != "bkpay" {
		return nil, fmt.Errorf("channel provider is not bkpay")
	}
	merchantID := strings.TrimSpace(ch.PublicClient)
	if merchantID == "" {
		return nil, fmt.Errorf("bkpay merchantId missing")
	}
	if ch.EncryptedSecret == nil || strings.TrimSpace(*ch.EncryptedSecret) == "" {
		return nil, fmt.Errorf("bkpay api key missing")
	}
	secret, err := auth.DecryptTeamSealed(strings.TrimSpace(*ch.EncryptedSecret))
	if err != nil {
		return nil, fmt.Errorf("decrypt channel secret: %w", err)
	}
	platform := resolvePlatform(ctx, db)
	env := strings.TrimSpace(ch.UpstreamEnv)
	if env == "" {
		env = platform.UpstreamEnv
	}
	base := resolveBaseURL(ch.APIBaseURL, env)
	if strings.TrimSpace(ch.APIBaseURL) == "" {
		base = resolveBaseURL(platform.APIBaseURL, env)
	}
	cbBase := strings.TrimSpace(platform.CallbackURL)
	return &Client{
		baseURL:        base,
		merchantID:     merchantID,
		secretKey:      secret,
		payinNotifyURL: notifyURL(cbBase, "payin"),
		payoutNotifyURL: notifyURL(cbBase, "payout"),
	}, nil
}

// NewFromChannelCode 按渠道 code 加载客户端。
func NewFromChannelCode(ctx context.Context, db *gorm.DB, channelCode string) (*Client, error) {
	channelCode = strings.TrimSpace(channelCode)
	if channelCode == "" {
		return nil, fmt.Errorf("invalid channel code")
	}
	var id int64
	_ = db.WithContext(ctx).Raw(`SELECT id FROM fizzpay_channel WHERE code=? LIMIT 1`, channelCode).Scan(&id).Error
	if id <= 0 {
		return nil, fmt.Errorf("channel not found")
	}
	return NewFromChannelID(ctx, db, id)
}

// NewFromMerchantID 回调验签：按 merchantId 匹配渠道。
func NewFromMerchantID(ctx context.Context, db *gorm.DB, merchantID string) (*Client, error) {
	merchantID = strings.TrimSpace(merchantID)
	if merchantID == "" {
		return nil, fmt.Errorf("merchantId empty")
	}
	var id int64
	_ = db.WithContext(ctx).Raw(`
SELECT c.id FROM fizzpay_channel c
LEFT JOIN fizzpay_upstream_adapter a ON a.id = c.upstream_adapter_id
WHERE c.state='ACTIVE' AND c.public_client=?
  AND (a.code='bkpay.openapi.v1' OR (c.upstream_adapter_id IS NULL AND LOWER(c.provider)='bkpay'))
ORDER BY c.priority, c.id LIMIT 1`, merchantID).Scan(&id).Error
	if id <= 0 {
		return nil, fmt.Errorf("bkpay channel not found for merchantId")
	}
	return NewFromChannelID(ctx, db, id)
}