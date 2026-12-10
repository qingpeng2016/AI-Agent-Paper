package service

import (
	"fmt"
)

// AppendMerchantOrderIDs 商户可见的双单号（不含渠道信息）。
func AppendMerchantOrderIDs(out map[string]any, platformTradeNo, merchantOrderNo string) {
	out["id"] = platformTradeNo
	out["platformTradeNo"] = platformTradeNo
	out["merchantOrderNo"] = merchantOrderNo
	out["merchantReference"] = merchantOrderNo
}

// SanitizePayinExtraForMerchant 去掉可能暴露上游/渠道身份的字段。
func SanitizePayinExtraForMerchant(extra map[string]any) map[string]any {
	if extra == nil {
		return nil
	}
	allow := []string{"flow", "checkoutUrl", "qrContent", "paymentInfo", "sessionId", "expiresAt", "sandboxSimulated"}
	clean := make(map[string]any, len(allow))
	for _, k := range allow {
		if v, ok := extra[k]; ok && v != nil && fmt.Sprint(v) != "" {
			if k == "paymentInfo" {
				clean[k] = sanitizePaymentInfo(v)
				continue
			}
			clean[k] = v
		}
	}
	if len(clean) == 0 {
		return nil
	}
	return clean
}

func sanitizePaymentInfo(v any) any {
	m, ok := v.(map[string]any)
	if !ok {
		return v
	}
	out := make(map[string]any, len(m))
	for _, k := range []string{"type", "chain", "address", "fullCurrType", "currency", "amount", "expiresAt", "qrContent", "location"} {
		if val, ok := m[k]; ok {
			out[k] = val
		}
	}
	return out
}

func upstreamCallEvidence(request, response any) map[string]any {
	ev := map[string]any{}
	if request != nil {
		ev["upstreamRequest"] = request
	}
	if response != nil {
		ev["upstreamResponse"] = response
	}
	return ev
}

// SanitizeMerchantWebhookExtra 商户 Webhook data 中不得携带上游/渠道标识。
func SanitizeMerchantWebhookExtra(extra map[string]any) map[string]any {
	if extra == nil || len(extra) == 0 {
		return nil
	}
	deny := map[string]struct{}{
		"upstreamReference": {}, "upstreamStatus": {}, "batchId": {}, "prepayId": {},
		"provider": {}, "channel": {}, "channelReceiptNo": {}, "merchantTradeNo": {},
	}
	clean := make(map[string]any, len(extra))
	for k, v := range extra {
		if _, blocked := deny[k]; blocked {
			continue
		}
		clean[k] = v
	}
	if len(clean) == 0 {
		return nil
	}
	return clean
}

func mergeEvidence(base map[string]any, extra map[string]any) map[string]any {
	if base == nil {
		base = map[string]any{}
	}
	for k, v := range extra {
		base[k] = v
	}
	return base
}

func channelReceiptFromSandboxComplete(platformTrade string) string {
	body := RefBodyFromPlatformTrade(platformTrade)
	if body == "" {
		return ""
	}
	return SandboxChannelReceiptNo(body)
}

// PlatformTradeWhereSQL 用于 WHERE trade_no IN (?, ?)。
func PlatformTradeWhereArgs(input string) []string {
	c, l := PlatformTradeNoPair(input)
	if c == l {
		return []string{c}
	}
	return []string{c, l}
}
