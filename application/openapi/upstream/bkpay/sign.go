package bkpay

import (
	"crypto/md5"
	"encoding/hex"
	"fmt"
	"sort"
	"strings"
)

// Sign MD5 签名：非空参数 key=value& 按字典序拼接，末尾 key=密钥，结果大写。
func Sign(params map[string]string, secretKey string) string {
	parts := make([]string, 0, len(params))
	for k, v := range params {
		if k == "sign" || strings.TrimSpace(v) == "" {
			continue
		}
		parts = append(parts, k+"="+v+"&")
	}
	sort.Slice(parts, func(i, j int) bool {
		return strings.ToLower(parts[i]) < strings.ToLower(parts[j])
	})
	stringSignTemp := strings.Join(parts, "") + "key=" + strings.TrimSpace(secretKey)
	sum := md5.Sum([]byte(stringSignTemp))
	return strings.ToUpper(hex.EncodeToString(sum[:]))
}

// Verify 校验签名（大小写不敏感）。
func Verify(params map[string]string, secretKey string) bool {
	received := strings.TrimSpace(params["sign"])
	if received == "" {
		return false
	}
	return strings.EqualFold(Sign(params, secretKey), received)
}

// VerifyAny 将回调/响应 data 转为字符串 map 后验签。
func VerifyAny(params map[string]any, secretKey string) bool {
	flat := FlattenParams(params)
	return Verify(flat, secretKey)
}

// FlattenParams 将平台 data / 表单参数展平为签名字符串 map。
func FlattenParams(params map[string]any) map[string]string {
	out := make(map[string]string, len(params))
	for k, v := range params {
		if k == "sign" {
			if s, ok := v.(string); ok {
				out[k] = s
			}
			continue
		}
		s := strings.TrimSpace(fmt.Sprint(v))
		if s == "" || s == "<nil>" {
			continue
		}
		out[k] = s
	}
	return out
}