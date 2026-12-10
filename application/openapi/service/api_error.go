package service

import (
	"fmt"
	"regexp"
	"strings"
)

// APIError 商户 OpenAPI 结构化错误（Error() 仍为机器可读 code，供 handler 映射 HTTP 状态）。
type APIError struct {
	Code    string
	Message string
	Details map[string]any
}

func (e *APIError) Error() string {
	if e == nil {
		return ""
	}
	return e.Code
}

var apiErrorCodePattern = regexp.MustCompile(`^[A-Z][A-Z0-9_]*$`)

// IsAPIErrorCode 是否为全大写下划线错误码（与 errors.New("CODE") 约定一致）。
func IsAPIErrorCode(s string) bool {
	return apiErrorCodePattern.MatchString(strings.TrimSpace(s))
}

// Err 返回带默认说明文案的标准错误；details 可为 nil。
func Err(code string, details map[string]any) *APIError {
	return &APIError{
		Code:    code,
		Message: DefaultErrorMessage(code),
		Details: details,
	}
}

// Errf 自定义 message，仍使用标准 code。
func Errf(code, message string, details map[string]any) *APIError {
	msg := strings.TrimSpace(message)
	if msg == "" {
		msg = DefaultErrorMessage(code)
	}
	return &APIError{Code: code, Message: msg, Details: details}
}

// WrapOrCode 若 raw 已是全大写错误码则用之，否则归为 BAD_REQUEST 且 message 为原文。
func WrapOrCode(raw string) *APIError {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return Err("BAD_REQUEST", nil)
	}
	if apiErrorCodePattern.MatchString(raw) {
		return Err(raw, nil)
	}
	return &APIError{Code: "BAD_REQUEST", Message: raw, Details: nil}
}

// DefaultErrorMessage 各接口共用的错误说明（中文，便于联调排查）。
func DefaultErrorMessage(code string) string {
	if msg, ok := errorMessageCatalog[code]; ok {
		return msg
	}
	if strings.HasPrefix(code, "GATEPAY_") {
		return "上游支付渠道返回错误：" + code
	}
	return code
}

var errorMessageCatalog = map[string]string{
	"BAD_REQUEST":                        "请求参数或业务校验未通过",
	"NOT_FOUND":                          "资源不存在或无权访问",
	"ORDER_NOT_FOUND":                    "订单不存在",
	"METHOD_NOT_ALLOWED":                 "HTTP 方法不允许",
	"INTERNAL_ERROR":                     "服务内部错误",
	"ENCODE_ERROR":                       "响应编码失败",
	"FORBIDDEN_CREDENTIAL_SCOPE":         "当前 API 凭证无此接口权限",
	"IDEMPOTENCY_CONFLICT":               "幂等键与先前请求体不一致",
	"SIGNING_KEY_UNAVAILABLE":            "平台签名密钥暂不可用",

	"INVALID_CREDENTIAL":                 "API 凭证无效或已禁用",
	"INVALID_TIMESTAMP":                  "请求时间戳无效或超出允许窗口",
	"INVALID_REQUEST":                    "请求头或鉴权参数不完整",
	"INVALID_SIGNATURE":                  "请求签名验证失败",
	"INVALID_ENVELOPE":                   "请求体解密或封装格式无效",
	"NONCE_REPLAY":                       "Nonce 已被使用，请更换后重试",

	"INVALID_AMOUNT_OR_REFERENCE":        "金额、币种或商户订单号不合法",
	"INVALID_CHECKOUT_SESSION":           "收银台会话参数无效（如缺少 successUrl / cancelUrl）",
	"NO_ROUTE_CHANNEL":                   "当前币种/国家/金额无可用支付路由",
	"GATE_CHANNEL_NOT_CONFIGURED":        "商户未配置可用的上游收款渠道",
	"UNSUPPORTED_UPSTREAM_ADAPTER":       "渠道未绑定可执行的上游接入适配器",
	"MERCHANT_REFERENCE_CONFLICT":        "merchantReference 与已有订单冲突",
	"PAYER_FIELDS_REQUIRED":              "付款人资料未满足当前路由要求的必填字段",
	"INVALID_PAYER_DOCUMENT_TYPE":        "付款人证件类型不在允许范围内",
	"ORDER_ALREADY_SUCCEEDED":            "订单已成功，不可重复操作",
	"ORDER_NOT_SUCCEEDED":                "订单尚未支付成功",
	"SANDBOX_ONLY":                       "仅沙盒环境可用",
	"SANDBOX_SIMULATED_ORDER_ONLY":       "仅支持沙盒模拟订单",
	"INVALID_REFUND_REASON":              "退款原因无效",
	"ORDER_NOT_CAPTURED":                 "订单未入账，无法退款",
	"REFUND_EXCEEDS_CAPTURED":            "退款金额超过可退金额",
	"INSUFFICIENT_BALANCE":               "商户余额不足",
	"UPSTREAM_PREPAY_ID_MISSING":         "缺少上游预支付单号，无法退款",

	"INVALID_PAYOUT_REQUEST":             "出款请求参数不合法",
	"BENEFICIARY_REQUIRED":               "须指定收款方 beneficiary",
	"BENEFICIARY_ADDRESS_AND_CHAIN_REQUIRED": "链上出款须填写 beneficiary 地址与 chain",
	"BENEFICIARY_GATE_UID_REQUIRED":      "Gate 账户出款须填写 beneficiary gateUid",
	"UNSUPPORTED_BENEFICIARY_TYPE":       "不支持的收款方类型",

	"INVALID_MERCHANT_USER_ID":           "merchantUserId 格式无效",
	"MERCHANT_USER_NOT_FOUND":            "未找到该商户用户 KYC 档案，请先批量导入或创建",
	"INVALID_BATCH":                      "批量请求须为非空 users 数组",
	"BATCH_TOO_LARGE":                    "单批 users 条数超过上限",
	"PAYER_ALREADY_EXISTS":               "该 merchantUserId 的付款人档案已存在",

	"INVALID_STATEMENT_CYCLE":            "账单周期类型无效",
	"INVALID_STATEMENT_DATE":             "账单日期无效",
	"INVALID_STATEMENT_DATE_RANGE":       "账单起止日期无效",
	"INVALID_STATEMENT_CURRENCY":         "账单币种无效",

	"CHECKOUT_SESSION_INVALID":           "收银台会话无效，请刷新页面后重试",
	"PAYMENT_ACTION_NOT_ALLOWED":         "当前支付状态不允许执行该操作",
	"MERCHANT_CHECKOUT_BRAND_MISSING":    "请在运营后台配置该商户的收银台品牌",
}

func payerFieldsRequiredErr(missing, requiredFields, documentTypes []string) *APIError {
	missing = append([]string(nil), missing...)
	requiredFields = append([]string(nil), requiredFields...)
	documentTypes = append([]string(nil), documentTypes...)
	msg := "付款人资料未满足路由要求"
	if len(missing) > 0 {
		msg = fmt.Sprintf("付款人资料缺少必填项：%s（可先调 GET /v1/payment_capabilities 查看 payerFields、documentTypes）",
			strings.Join(missing, ", "))
	}
	return Errf("PAYER_FIELDS_REQUIRED", msg, map[string]any{
		"missingFields":   missing,
		"requiredFields":  requiredFields,
		"documentTypes":   documentTypes,
	})
}

func invalidPayerDocumentTypeErr(got string, allowed []string) *APIError {
	allowed = append([]string(nil), allowed...)
	msg := fmt.Sprintf("证件类型 %q 不在允许范围：%s", strings.TrimSpace(got), strings.Join(allowed, ", "))
	return Errf("INVALID_PAYER_DOCUMENT_TYPE", msg, map[string]any{
		"documentType":       strings.TrimSpace(got),
		"allowedDocumentTypes": allowed,
	})
}