package service

import (
	"regexp"
	"strings"
)

const (
	RefActionPI = "PI"
	RefActionPO = "PO"
	RefActionRF = "RF"
)

var (
	platformTradePattern = regexp.MustCompile(`^(?:FPIN-)?(PI|PO|RF)-([A-F0-9]{18})$`)
)

// NewRefBody 18 位大写十六进制主体（与历史 PI-/PO-/RF- 随机段一致）。
func NewRefBody() string {
	return strings.ToUpper(randHex(9))
}

// NewPlatformTradeNo 平台对商户单号：FPIN-{action}-{body}。
func NewPlatformTradeNo(action, body string) string {
	action = strings.ToUpper(strings.TrimSpace(action))
	body = strings.TrimSpace(strings.ToUpper(body))
	if body == "" {
		body = NewRefBody()
	}
	return "FPIN-" + action + "-" + body
}

// NewChannelRequestNo 平台上送渠道单号：FPOUT-{action}-{body}。
func NewChannelRequestNo(action, body string) string {
	action = strings.ToUpper(strings.TrimSpace(action))
	body = strings.TrimSpace(strings.ToUpper(body))
	if body == "" {
		body = NewRefBody()
	}
	return "FPOUT-" + action + "-" + body
}

// NewPayinRefs 创建收款用平台号与渠道请求号（共享同一 body）。
func NewPayinRefs() (platformTrade, channelRequest, body string) {
	body = NewRefBody()
	return NewPlatformTradeNo(RefActionPI, body), NewChannelRequestNo(RefActionPI, body), body
}

// NewPayoutRefs 出款。
func NewPayoutRefs() (platformTrade, channelRequest, body string) {
	body = NewRefBody()
	return NewPlatformTradeNo(RefActionPO, body), NewChannelRequestNo(RefActionPO, body), body
}

// NewRefundRefs 退款。
func NewRefundRefs() (platformTrade, channelRequest, body string) {
	body = NewRefBody()
	return NewPlatformTradeNo(RefActionRF, body), NewChannelRequestNo(RefActionRF, body), body
}

// NormalizePlatformTradeNo 将 PI-/FPIN-PI- 等规范为 FPIN-{action}-{body}。
func NormalizePlatformTradeNo(id string) string {
	id = strings.TrimSpace(strings.ToUpper(id))
	m := platformTradePattern.FindStringSubmatch(id)
	if len(m) != 3 {
		return id
	}
	return "FPIN-" + m[1] + "-" + m[2]
}

// LegacyPlatformTradeNo FPIN-PI-XXX → PI-XXX，便于查询历史数据。
func LegacyPlatformTradeNo(canonical string) string {
	canonical = NormalizePlatformTradeNo(canonical)
	m := platformTradePattern.FindStringSubmatch(canonical)
	if len(m) != 3 {
		return ""
	}
	return m[1] + "-" + m[2]
}

// PlatformTradeNoPair 返回规范号与遗留号（若不同）。
func PlatformTradeNoPair(input string) (canonical, legacy string) {
	canonical = NormalizePlatformTradeNo(input)
	legacy = LegacyPlatformTradeNo(canonical)
	if legacy == "" || legacy == canonical {
		legacy = canonical
	}
	return canonical, legacy
}

// SandboxChannelReceiptNo 沙盒渠道回执号。
func SandboxChannelReceiptNo(body string) string {
	body = strings.TrimSpace(strings.ToUpper(body))
	if body == "" {
		body = NewRefBody()
	}
	return "SANDBOX-RCPT-" + body
}

// RefBodyFromPlatformTrade 从平台交易号解析 body。
func RefBodyFromPlatformTrade(platformTrade string) string {
	m := platformTradePattern.FindStringSubmatch(NormalizePlatformTradeNo(platformTrade))
	if len(m) != 3 {
		return ""
	}
	return m[2]
}

// MatchPlatformTradePath 匹配 payment_intents 路径中的 id。
func MatchPlatformTradePath(segment string) (string, bool) {
	segment = strings.TrimSpace(strings.ToUpper(segment))
	if segment == "" {
		return "", false
	}
	if platformTradePattern.MatchString(segment) {
		return NormalizePlatformTradeNo(segment), true
	}
	return "", false
}