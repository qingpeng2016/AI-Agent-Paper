package bkpay

import (
	"net"
	"strings"
)

// DefaultCallbackIPs BKPay 文档报备的异步回调来源 IP（可在运营侧扩展）。
var DefaultCallbackIPs = []string{
	"47.237.79.111",
	"47.237.143.194",
	"8.219.251.167",
	"47.84.129.238",
}

// ClientIPFromRemoteAddr 解析 RemoteAddr 中的 IP（忽略端口）。
func ClientIPFromRemoteAddr(remoteAddr string) string {
	host, _, err := net.SplitHostPort(strings.TrimSpace(remoteAddr))
	if err != nil {
		return strings.TrimSpace(remoteAddr)
	}
	return host
}

// IsAllowedCallbackIP 校验回调来源是否在白名单内。
func IsAllowedCallbackIP(clientIP string, allowlist []string) bool {
	ip := strings.TrimSpace(clientIP)
	if ip == "" {
		return false
	}
	if len(allowlist) == 0 {
		allowlist = DefaultCallbackIPs
	}
	parsed := net.ParseIP(ip)
	if parsed == nil {
		return false
	}
	for _, allowed := range allowlist {
		allowed = strings.TrimSpace(allowed)
		if allowed == "" {
			continue
		}
		if strings.Contains(allowed, "/") {
			_, cidr, err := net.ParseCIDR(allowed)
			if err == nil && cidr.Contains(parsed) {
				return true
			}
			continue
		}
		if a := net.ParseIP(allowed); a != nil && a.Equal(parsed) {
			return true
		}
	}
	return false
}