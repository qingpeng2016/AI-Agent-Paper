package service

import (
	"context"
	"encoding/json"
	"sort"
	"strings"

	"gorm.io/gorm"
)

// OrderPayerData 开单时用于校验的付款人有效资料（档案 + 内联合并后）。
type OrderPayerData struct {
	Name           string
	Email          string
	Address        string
	DocumentType   string
	DocumentNumber string
}

// MergedPayerRequirements 支付方式与上游渠道付款资料要求（并集，与 payment_capabilities 一致）。
func MergedPayerRequirements(ctx context.Context, db *gorm.DB, methodID, channelID int64) (fields []string, documentTypes []string, err error) {
	var methodRow struct {
		RequiredFields string `gorm:"column:required_fields"`
		Documents      string `gorm:"column:documents"`
	}
	if err := db.WithContext(ctx).Raw(
		`SELECT required_fields, documents FROM fizzpay_payment_method WHERE id=?`, methodID,
	).Scan(&methodRow).Error; err != nil {
		return nil, nil, err
	}
	var methodFields, methodDocs []string
	_ = json.Unmarshal([]byte(methodRow.RequiredFields), &methodFields)
	_ = json.Unmarshal([]byte(methodRow.Documents), &methodDocs)

	ch, err := loadChannelPayerPolicyDB(ctx, db, channelID)
	if err != nil {
		return nil, nil, err
	}
	fields = mergePolicyStringLists(methodFields, ch.Fields)
	documentTypes = mergePolicyStringLists(methodDocs, ch.Documents)
	normalizePayerFieldKeys(&fields)
	finalizePayerPolicy(&fields, &documentTypes)
	return fields, documentTypes, nil
}

func loadChannelPayerPolicyDB(ctx context.Context, db *gorm.DB, channelID int64) (channelPayerPolicy, error) {
	var row struct {
		RequiredFields string `gorm:"column:required_fields"`
		Documents      string `gorm:"column:documents"`
	}
	if err := db.WithContext(ctx).Raw(
		`SELECT required_fields, documents FROM fizzpay_channel WHERE id=?`, channelID,
	).Scan(&row).Error; err != nil {
		return channelPayerPolicy{}, err
	}
	var pol channelPayerPolicy
	_ = json.Unmarshal([]byte(row.RequiredFields), &pol.Fields)
	_ = json.Unmarshal([]byte(row.Documents), &pol.Documents)
	return pol, nil
}

func mergePolicyStringLists(lists ...[]string) []string {
	merged := []string{}
	seen := map[string]struct{}{}
	for _, list := range lists {
		for _, item := range list {
			item = strings.TrimSpace(item)
			if item == "" {
				continue
			}
			key := strings.ToUpper(item)
			if _, ok := seen[key]; ok {
				continue
			}
			seen[key] = struct{}{}
			merged = append(merged, item)
		}
	}
	sort.Strings(merged)
	return merged
}

func normalizePayerFieldKeys(fields *[]string) {
	out := (*fields)[:0]
	seen := map[string]struct{}{}
	for _, f := range *fields {
		f = strings.ToLower(strings.TrimSpace(f))
		if f == "" {
			continue
		}
		if _, ok := seen[f]; ok {
			continue
		}
		seen[f] = struct{}{}
		out = append(out, f)
	}
	*fields = out
	sort.Strings(*fields)
}

// ValidatePayerRequirements 按合并后的策略校验；空策略不校验。
func ValidatePayerRequirements(fields, documentTypes []string, p OrderPayerData) error {
	if len(fields) == 0 && len(documentTypes) == 0 {
		return nil
	}
	var missing []string
	fieldSatisfied := func(key string) bool {
		switch key {
		case "name":
			return strings.TrimSpace(p.Name) != ""
		case "email":
			return strings.TrimSpace(p.Email) != ""
		case "address":
			return strings.TrimSpace(p.Address) != ""
		case "document":
			return strings.TrimSpace(p.DocumentType) != "" && strings.TrimSpace(p.DocumentNumber) != ""
		default:
			return true
		}
	}
	for _, f := range fields {
		key := strings.ToLower(strings.TrimSpace(f))
		if key == "" {
			continue
		}
		if !fieldSatisfied(key) {
			missing = append(missing, key)
		}
	}
	dt := strings.TrimSpace(p.DocumentType)
	dn := strings.TrimSpace(p.DocumentNumber)
	if len(documentTypes) > 0 {
		if dt == "" {
			if !containsString(missing, "documentType") {
				missing = append(missing, "documentType")
			}
		}
		if dn == "" {
			if !containsString(missing, "documentNumber") {
				missing = append(missing, "documentNumber")
			}
		}
	}
	if len(missing) > 0 {
		return payerFieldsRequiredErr(missing, fields, documentTypes)
	}
	if len(documentTypes) > 0 {
		ok := false
		for _, allowed := range documentTypes {
			if strings.EqualFold(dt, strings.TrimSpace(allowed)) {
				ok = true
				break
			}
		}
		if !ok {
			return invalidPayerDocumentTypeErr(dt, documentTypes)
		}
	}
	return nil
}

func containsString(ss []string, want string) bool {
	for _, s := range ss {
		if s == want {
			return true
		}
	}
	return false
}

func overlayPayerFromMap(dst *OrderPayerData, m map[string]any) {
	if v := strings.TrimSpace(strFromAny(m["name"])); v != "" {
		dst.Name = v
	}
	if v := strings.TrimSpace(strFromAny(m["email"])); v != "" {
		dst.Email = v
	}
	if v := strings.TrimSpace(strFromAny(m["address"])); v != "" {
		dst.Address = v
	}
	if v := strings.TrimSpace(strFromAny(m["documentType"])); v != "" {
		dst.DocumentType = v
	}
	if v := strings.TrimSpace(strFromAny(m["documentNumber"])); v != "" {
		dst.DocumentNumber = v
	}
}