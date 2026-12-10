package service

import (
	"context"
	"fmt"
	"strings"

	"gorm.io/gorm"
)

const (
	AdapterCodeMockPayin        = "internal.mock.payin"
	AdapterCodeGateOpenPlatform = "gate.openplatform.v1"
	AdapterCodeBkPayOpenAPI     = "bkpay.openapi.v1"
)

// ChannelAdapter 渠道绑定的上游适配器（运行时按 code 分发，不靠渠道名称）。
type ChannelAdapter struct {
	ChannelID         int64
	AdapterID         int64
	AdapterCode       string
	ProviderFamily    string
	CredentialProfile string
}

func (a ChannelAdapter) IsMock() bool {
	if strings.EqualFold(a.AdapterCode, AdapterCodeMockPayin) {
		return true
	}
	return strings.EqualFold(strings.TrimSpace(a.ProviderFamily), "mock")
}

func (a ChannelAdapter) IsGate() bool {
	if strings.EqualFold(a.AdapterCode, AdapterCodeGateOpenPlatform) {
		return true
	}
	return strings.EqualFold(strings.TrimSpace(a.ProviderFamily), "gate")
}

func (a ChannelAdapter) IsBkpay() bool {
	if strings.EqualFold(a.AdapterCode, AdapterCodeBkPayOpenAPI) {
		return true
	}
	return strings.EqualFold(strings.TrimSpace(a.ProviderFamily), "bkpay")
}

// LoadChannelAdapter 读取渠道适配器；无 FK 时按 legacy provider 回退。
func LoadChannelAdapter(ctx context.Context, db *gorm.DB, channelID int64) (ChannelAdapter, error) {
	if channelID <= 0 {
		return ChannelAdapter{}, fmt.Errorf("invalid channel id")
	}
	var row struct {
		ChannelID         int64  `gorm:"column:channel_id"`
		Provider          string `gorm:"column:provider"`
		AdapterID         int64  `gorm:"column:adapter_id"`
		AdapterCode       string `gorm:"column:adapter_code"`
		ProviderFamily    string `gorm:"column:provider_family"`
		CredentialProfile string `gorm:"column:credential_profile"`
	}
	err := db.WithContext(ctx).Raw(`
SELECT c.id AS channel_id, c.provider,
       COALESCE(a.id, 0) AS adapter_id,
       COALESCE(a.code, '') AS adapter_code,
       COALESCE(NULLIF(a.provider_family, ''), LOWER(c.provider)) AS provider_family,
       COALESCE(NULLIF(a.credential_profile, ''), '') AS credential_profile
FROM fizzpay_channel c
LEFT JOIN fizzpay_upstream_adapter a ON a.id = c.upstream_adapter_id AND a.state = 'ACTIVE'
WHERE c.id = ? LIMIT 1`, channelID).Scan(&row).Error
	if err != nil || row.ChannelID == 0 {
		return ChannelAdapter{}, fmt.Errorf("channel not found")
	}
	code := strings.TrimSpace(row.AdapterCode)
	family := strings.ToLower(strings.TrimSpace(row.ProviderFamily))
	profile := strings.TrimSpace(row.CredentialProfile)
	if code == "" {
		switch family {
		case "mock":
			code = AdapterCodeMockPayin
			if profile == "" {
				profile = "none"
			}
		case "gate":
			code = AdapterCodeGateOpenPlatform
			if profile == "" {
				profile = "gate_openplatform"
			}
		case "bkpay":
			code = AdapterCodeBkPayOpenAPI
			if profile == "" {
				profile = "bkpay_openapi"
			}
		default:
			return ChannelAdapter{}, fmt.Errorf("upstream adapter not configured")
		}
	}
	return ChannelAdapter{
		ChannelID:         row.ChannelID,
		AdapterID:         row.AdapterID,
		AdapterCode:       code,
		ProviderFamily:    family,
		CredentialProfile: profile,
	}, nil
}

// ProviderFamilyForChannel 订单 extra / attempt 用的简短供应商标识。
func ProviderFamilyForChannel(ctx context.Context, db *gorm.DB, channelID int64) string {
	ad, err := LoadChannelAdapter(ctx, db, channelID)
	if err != nil {
		return ""
	}
	return ad.ProviderFamily
}