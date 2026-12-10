package service

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"strconv"
	"strings"

	"github.com/shopspring/decimal"
)

// MinorUnitExponent 币种面额小数位（账本仍用最小单位整数存储）。
func MinorUnitExponent(currency string) int32 {
	if strings.EqualFold(strings.TrimSpace(currency), "JPY") {
		return 0
	}
	return 2
}

// ParseMajorAmount 将 API 面额（10、10.5、"10.00"）转为库内最小单位。
func ParseMajorAmount(v any, currency string) (int64, error) {
	currency = strings.ToUpper(strings.TrimSpace(currency))
	if currency == "" {
		return 0, errors.New("INVALID_AMOUNT_OR_REFERENCE")
	}
	exp := MinorUnitExponent(currency)
	dec, err := decimalFromAny(v)
	if err != nil || dec.IsNegative() || dec.IsZero() {
		return 0, errors.New("INVALID_AMOUNT_OR_REFERENCE")
	}
	if exp == 0 {
		if !dec.Equal(dec.Truncate(0)) {
			return 0, errors.New("INVALID_AMOUNT_OR_REFERENCE")
		}
	} else if dec.Exponent() < -int32(exp) {
		return 0, errors.New("INVALID_AMOUNT_OR_REFERENCE")
	}
	minor := dec.Shift(exp).Round(0)
	if !minor.IsInteger() || minor.IsNegative() || minor.IsZero() {
		return 0, errors.New("INVALID_AMOUNT_OR_REFERENCE")
	}
	i := minor.IntPart()
	if i > 1_000_000_000_000 {
		return 0, errors.New("INVALID_AMOUNT_OR_REFERENCE")
	}
	return i, nil
}

func decimalFromAny(v any) (decimal.Decimal, error) {
	switch t := v.(type) {
	case nil:
		return decimal.Zero, errors.New("missing")
	case json.Number:
		return decimal.NewFromString(t.String())
	case float64:
		return decimal.NewFromFloat(t), nil
	case float32:
		return decimal.NewFromFloat32(t), nil
	case int64:
		return decimal.NewFromInt(t), nil
	case int:
		return decimal.NewFromInt(int64(t)), nil
	case int32:
		return decimal.NewFromInt(int64(t)), nil
	case string:
		s := strings.TrimSpace(t)
		if s == "" {
			return decimal.Zero, errors.New("empty")
		}
		return decimal.NewFromString(s)
	default:
		return decimal.NewFromString(strings.TrimSpace(fmt.Sprint(v)))
	}
}

// MajorAmountFloat API 响应中的面额数字（10 表示 10.00）。
func MajorAmountFloat(minor int64, currency string) float64 {
	exp := MinorUnitExponent(currency)
	if exp == 0 {
		return float64(minor)
	}
	d := decimal.New(minor, -exp)
	f, _ := d.Float64()
	if math.IsNaN(f) || math.IsInf(f, 0) {
		return 0
	}
	return f
}

// AmountPair OpenAPI 标准 amount 对象。
func AmountPair(minor int64, currency string) map[string]any {
	return map[string]any{
		"value":    MajorAmountFloat(minor, currency),
		"currency": strings.ToUpper(strings.TrimSpace(currency)),
	}
}

// PayinOrderAmountFields 收款单金额相关对外字段。
func PayinOrderAmountFields(amount, captured, refunded, fee int64, currency string) map[string]any {
	return map[string]any{
		"amount":    AmountPair(amount, currency),
		"captured":  MajorAmountFloat(captured, currency),
		"refunded":  MajorAmountFloat(refunded, currency),
		"fee":       MajorAmountFloat(fee, currency),
	}
}

// ParseMajorAmountQuery 解析 ?amount= 查询参数（面额）。
func ParseMajorAmountQuery(raw, currency string) (int64, error) {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return 0, errors.New("empty")
	}
	return ParseMajorAmount(raw, currency)
}

// FormatMajorAmountString 导出/CSV 用面额字符串（无千分位）。
func FormatMajorAmountString(minor int64, currency string) string {
	exp := MinorUnitExponent(currency)
	if exp == 0 {
		return strconv.FormatInt(minor, 10)
	}
	return decimal.New(minor, -exp).StringFixed(int32(exp))
}

// TransformStatementSnapshotForAPI 将账单快照中的金额字段转为面额。
func TransformStatementSnapshotForAPI(snap map[string]any, currency string) map[string]any {
	if snap == nil {
		return map[string]any{}
	}
	out := make(map[string]any, len(snap))
	for k, v := range snap {
		out[k] = v
	}
	if totals, ok := out["totals"].(map[string]any); ok {
		converted := make(map[string]any, len(totals))
		for comp, raw := range totals {
			tot, ok := raw.(map[string]any)
			if !ok {
				converted[comp] = raw
				continue
			}
			row := make(map[string]any, len(tot))
			for field, val := range tot {
				switch field {
				case "opening", "increase", "decrease", "closing":
					row[field] = MajorAmountFloat(asInt64(val), currency)
				default:
					row[field] = val
				}
			}
			converted[comp] = row
		}
		out["totals"] = converted
	}
	if entries, ok := out["entries"].([]any); ok {
		converted := make([]any, 0, len(entries))
		for _, item := range entries {
			ent, ok := item.(map[string]any)
			if !ok {
				converted = append(converted, item)
				continue
			}
			row := make(map[string]any, len(ent))
			for field, val := range ent {
				switch field {
				case "delta", "before_amount", "after_amount":
					row[field] = MajorAmountFloat(asInt64(val), currency)
				default:
					row[field] = val
				}
			}
			converted = append(converted, row)
		}
		out["entries"] = converted
	}
	return out
}

func asInt64(v any) int64 {
	switch t := v.(type) {
	case float64:
		return int64(t)
	case int64:
		return t
	case int:
		return int64(t)
	case json.Number:
		i, _ := t.Int64()
		return i
	default:
		return 0
	}
}