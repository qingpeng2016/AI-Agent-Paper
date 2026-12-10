package bkpay

import (
	"strings"

	"github.com/shopspring/decimal"
)

// MinorToAmountString BKPay 金额：元，保留 2 位小数（IDR 等同 USD 最小单位进制）。
func MinorToAmountString(minor int64, currency string) string {
	if strings.EqualFold(strings.TrimSpace(currency), "JPY") {
		return decimal.New(minor, 0).StringFixed(2)
	}
	return decimal.New(minor, -2).StringFixed(2)
}