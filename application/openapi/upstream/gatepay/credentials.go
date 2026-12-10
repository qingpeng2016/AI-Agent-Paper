package gatepay

import (
	"context"
	"fmt"
	"strings"

	"github.com/qingpeng2016/fizzpay/application/openapi/auth"
	"gorm.io/gorm"
)

const (
	gateBaseURLProduction = "https://openplatform.gateapi.io"
	gateBaseURLSandbox    = "https://openplatform-sandbox.gateapi.io"
)

func gateDefaultBaseURL(upstreamEnv string) string {
	if strings.EqualFold(strings.TrimSpace(upstreamEnv), "production") {
		return gateBaseURLProduction
	}
	return gateBaseURLSandbox
}

func gateResolveBaseURL(apiBase, upstreamEnv string) string {
	env := strings.ToLower(strings.TrimSpace(upstreamEnv))
	if env == "" {
		env = "sandbox"
	}
	base := strings.TrimRight(strings.TrimSpace(apiBase), "/")
	if base == "" {
		return gateDefaultBaseURL(env)
	}
	if env == "sandbox" && base == gateBaseURLProduction {
		return gateBaseURLSandbox
	}
	if env == "production" && base == gateBaseURLSandbox {
		return gateBaseURLProduction
	}
	return base
}

type gateChannelRow struct {
	ID              int64   `gorm:"column:id"`
	Provider        string  `gorm:"column:provider"`
	PublicClient    string  `gorm:"column:public_client"`
	EncryptedSecret *string `gorm:"column:encrypted_secret"`
	APIBaseURL      string  `gorm:"column:api_base_url"`
	UpstreamEnv     string  `gorm:"column:upstream_env"`
}

type gatePlatformRow struct {
	APIBaseURL  string `gorm:"column:api_base_url"`
	UpstreamEnv string `gorm:"column:upstream_env"`
	CallbackURL string `gorm:"column:callback_url"`
}

func resolvePlatform(ctx context.Context, db *gorm.DB) gatePlatformRow {
	var row gatePlatformRow
	_ = db.WithContext(ctx).Raw(`
SELECT api_base_url, upstream_env, callback_url
FROM fizzpay_upstream_platform WHERE provider='gate' LIMIT 1`).Scan(&row).Error
	if strings.TrimSpace(row.APIBaseURL) == "" {
		row.APIBaseURL = gateDefaultBaseURL(row.UpstreamEnv)
	} else {
		row.APIBaseURL = gateResolveBaseURL(row.APIBaseURL, row.UpstreamEnv)
	}
	if strings.TrimSpace(row.UpstreamEnv) == "" {
		row.UpstreamEnv = "sandbox"
	}
	return row
}

func gateBaseURL(channelURL, platformURL, channelEnv, platformEnv string) string {
	ch := strings.TrimSpace(channelURL)
	plat := strings.TrimSpace(platformURL)
	env := strings.TrimSpace(channelEnv)
	if env == "" {
		env = strings.TrimSpace(platformEnv)
	}
	if ch != "" {
		return gateResolveBaseURL(ch, env)
	}
	if plat != "" {
		return gateResolveBaseURL(plat, env)
	}
	return gateDefaultBaseURL(env)
}

func gateCallbackURL(platformURL string) string {
	return strings.TrimSpace(platformURL)
}

// NewFromChannelID 从 fizzpay_channel 解密 Payment API Secret，并合并平台级 Base URL / 回调。
func NewFromChannelID(ctx context.Context, db *gorm.DB, channelID int64) (*Client, error) {
	if channelID <= 0 {
		return nil, fmt.Errorf("invalid channel id")
	}
	var ch gateChannelRow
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
		if adapterCode != "gate.openplatform.v1" {
			return nil, fmt.Errorf("channel adapter is not gate openplatform")
		}
	} else if prov != "gate" {
		return nil, fmt.Errorf("channel provider is not gate")
	}
	clientID := strings.TrimSpace(ch.PublicClient)
	if clientID == "" {
		return nil, fmt.Errorf("gate client_id missing")
	}
	if ch.EncryptedSecret == nil || strings.TrimSpace(*ch.EncryptedSecret) == "" {
		return nil, fmt.Errorf("gate payment api secret missing")
	}
	secret, err := auth.DecryptTeamSealed(strings.TrimSpace(*ch.EncryptedSecret))
	if err != nil {
		return nil, fmt.Errorf("decrypt channel secret: %w", err)
	}
	platform := resolvePlatform(ctx, db)
	base := gateBaseURL(ch.APIBaseURL, platform.APIBaseURL, ch.UpstreamEnv, platform.UpstreamEnv)
	callback := gateCallbackURL(platform.CallbackURL)
	return newHTTPClient(base, clientID, secret, callback)
}

// NewFromChannelCode 按渠道 code 加载（回调验签等场景）。
func NewFromChannelCode(ctx context.Context, db *gorm.DB, channelCode string) (*Client, error) {
	channelCode = strings.TrimSpace(channelCode)
	if channelCode == "" {
		return nil, fmt.Errorf("channel code required")
	}
	var id int64
	err := db.WithContext(ctx).Raw(`SELECT id FROM fizzpay_channel WHERE code=? LIMIT 1`, channelCode).Scan(&id).Error
	if err != nil || id == 0 {
		return nil, fmt.Errorf("channel not found")
	}
	return NewFromChannelID(ctx, db, id)
}