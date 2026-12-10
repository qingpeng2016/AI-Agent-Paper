package service

import (
	"context"
	"encoding/json"
	"fmt"
	"sort"
	"strings"

	"github.com/qingpeng2016/fizzpay/conf"
	"gorm.io/gorm"
)

const flowDevMock = "dev_mock"

// PayinService 收款 OpenAPI 业务逻辑。
type PayinService struct {
	db    *gorm.DB
	route *ChannelRouter
}

func NewPayinService(db *gorm.DB) *PayinService {
	return &PayinService{db: db, route: NewChannelRouter(db)}
}

// CapabilityItem 对外 JSON（camelCase）。
type CapabilityItem struct {
	Flow        string          `json:"flow"`
	FlowDefault bool            `json:"flowDefault,omitempty"`
	Countries   []string        `json:"countries,omitempty"`
	Currencies  []string        `json:"currencies,omitempty"`
	AmountMin   *float64        `json:"amountMin,omitempty"`
	AmountMax   *float64        `json:"amountMax,omitempty"`
	PayerFields   []string        `json:"payerFields"`
	DocumentTypes []string        `json:"documentTypes"`
	Fees          []CapabilityFee `json:"fees,omitempty"`

	countryOpen   bool
	amountMaxOpen bool
	methodIDs     []int64
}

// CapabilityFee 费率摘要。
type CapabilityFee struct {
	Currency      string `json:"currency"`
	Bps           int    `json:"bps"`
	Fixed         float64 `json:"fixed"`
	FixedCurrency string `json:"fixedCurrency,omitempty"`
}

// CapabilitiesFilter 查询参数过滤。
type CapabilitiesFilter struct {
	Currency string
	Country  string
	Amount   int64
}

type methodRow struct {
	ID             int64  `gorm:"column:id"`
	Flows          string `gorm:"column:flows"`
	DefaultFlow    string `gorm:"column:default_flow"`
	Countries      string `gorm:"column:countries"`
	Currencies     string `gorm:"column:currencies"`
	RequiredFields string `gorm:"column:required_fields"`
	Documents      string `gorm:"column:documents"`
}

type feeRow struct {
	MethodID      int64  `gorm:"column:method_id"`
	Currency      string `gorm:"column:currency"`
	Bps           int    `gorm:"column:bps"`
	FixedMinor    int64  `gorm:"column:fixed_minor"`
	FixedCurrency string `gorm:"column:fixed_currency"`
}

// ListPaymentCapabilities 返回店铺已开通集成形态。
func (s *PayinService) ListPaymentCapabilities(ctx context.Context, shopID int64, filter CapabilitiesFilter) ([]CapabilityItem, error) {
	items, err := s.aggregateFromDB(ctx, shopID)
	if err != nil {
		return nil, err
	}
	items, err = s.alignCapabilitiesWithRoutes(ctx, shopID, items)
	if err != nil {
		return nil, err
	}
	if len(items) == 0 && conf.IsSandbox() {
		items = sandboxDefaults()
	}
	items = applyFilter(items, filter)
	items, err = s.filterByChannelRoutes(ctx, shopID, items, filter)
	if err != nil {
		return nil, err
	}
	sortCapabilities(items)
	for i := range items {
		if items[i].PayerFields == nil {
			items[i].PayerFields = []string{}
		}
		if items[i].DocumentTypes == nil {
			items[i].DocumentTypes = []string{}
		}
	}
	return items, nil
}

func capabilityPrimaryCurrency(it CapabilityItem) string {
	if len(it.Currencies) > 0 {
		return it.Currencies[0]
	}
	return "USD"
}

func minorAmountPtr(minor int64, currency string) *float64 {
	if minor <= 0 {
		return nil
	}
	v := MajorAmountFloat(minor, currency)
	return &v
}

// alignCapabilitiesWithRoutes 用渠道路由结果覆盖币种/国家/金额，并只保留可路由币种的费率（与 PHP shopFlowSummaries 一致）。
func (s *PayinService) alignCapabilitiesWithRoutes(ctx context.Context, shopID int64, items []CapabilityItem) ([]CapabilityItem, error) {
	if len(items) == 0 {
		return items, nil
	}
	for i := range items {
		it := &items[i]
		curSet := map[string]struct{}{}
		countrySet := map[string]struct{}{}
		countryOpen := false
		var amountMinMinor *int64
		var amountMaxMinor *int64
		amountMaxOpen := false
		channelPolicyCache := map[int64]channelPayerPolicy{}
		for _, mid := range it.methodIDs {
			rows, err := s.route.simulateMethod(ctx, shopID, mid, it.Flow, "", "", 0)
			if err != nil {
				return nil, err
			}
			for _, row := range rows {
				if row.Match != "候选" {
					continue
				}
				if row.ChannelID > 0 {
					pol, ok := channelPolicyCache[row.ChannelID]
					if !ok {
						pol, err = s.loadChannelPayerPolicy(ctx, row.ChannelID)
						if err != nil {
							return nil, err
						}
						channelPolicyCache[row.ChannelID] = pol
					}
					mergeStrings(&it.PayerFields, pol.Fields)
					mergeStrings(&it.DocumentTypes, pol.Documents)
				}
				if c := strings.ToUpper(strings.TrimSpace(row.Currency)); c != "" {
					curSet[c] = struct{}{}
				}
				if co := strings.ToUpper(strings.TrimSpace(row.Country)); co == "" {
					countryOpen = true
				} else {
					countrySet[co] = struct{}{}
				}
				min := row.Minimum
				if amountMinMinor == nil || min < *amountMinMinor {
					v := min
					amountMinMinor = &v
				}
				if row.Maximum == nil {
					amountMaxOpen = true
				} else if !amountMaxOpen {
					m := *row.Maximum
					if amountMaxMinor == nil || m > *amountMaxMinor {
						v := m
						amountMaxMinor = &v
					}
				}
			}
		}
		finalizePayerPolicy(&it.PayerFields, &it.DocumentTypes)
		it.Currencies = it.Currencies[:0]
		for c := range curSet {
			it.Currencies = append(it.Currencies, c)
		}
		it.countryOpen = countryOpen
		it.Countries = it.Countries[:0]
		if !countryOpen {
			for c := range countrySet {
				it.Countries = append(it.Countries, c)
			}
		}
		it.amountMaxOpen = amountMaxOpen
		cur := capabilityPrimaryCurrency(*it)
		if amountMinMinor != nil {
			it.AmountMin = minorAmountPtr(*amountMinMinor, cur)
		} else {
			it.AmountMin = nil
		}
		if amountMaxOpen {
			it.AmountMax = nil
		} else if amountMaxMinor != nil {
			it.AmountMax = minorAmountPtr(*amountMaxMinor, cur)
		} else {
			it.AmountMax = nil
		}
		if len(it.Currencies) > 0 {
			byCur := map[string]CapabilityFee{}
			for _, fee := range it.Fees {
				if !containsFold(it.Currencies, fee.Currency) {
					continue
				}
				byCur[strings.ToUpper(fee.Currency)] = fee
			}
			for _, cur := range it.Currencies {
				if _, ok := byCur[cur]; ok {
					continue
				}
				for _, mid := range it.methodIDs {
					if fee, ok := s.lookupShopMethodFee(ctx, shopID, mid, cur); ok {
						byCur[cur] = fee
						break
					}
				}
			}
			it.Fees = it.Fees[:0]
			for _, cur := range it.Currencies {
				if fee, ok := byCur[cur]; ok {
					it.Fees = append(it.Fees, fee)
				}
			}
		}
	}
	return items, nil
}

func (s *PayinService) lookupShopMethodFee(ctx context.Context, shopID, methodID int64, currency string) (CapabilityFee, bool) {
	currency = strings.ToUpper(strings.TrimSpace(currency))
	if currency == "" {
		return CapabilityFee{}, false
	}
	var row feeRow
	err := s.db.WithContext(ctx).Raw(`
SELECT method_id, currency, bps, fixed_minor, fixed_currency
FROM fizzpay_shop_fee
WHERE shop_id=? AND method_id=? AND channel_id=0 AND currency=? AND starts_at<=UTC_TIMESTAMP()
ORDER BY starts_at DESC, id DESC LIMIT 1`, shopID, methodID, currency).Scan(&row).Error
	if err == nil && row.Currency != "" {
		return CapabilityFee{
			Currency:      row.Currency,
			Bps:           row.Bps,
			Fixed:         MajorAmountFloat(row.FixedMinor, row.FixedCurrency),
			FixedCurrency: row.FixedCurrency,
		}, true
	}
	var tpl struct {
		Bps        int   `gorm:"column:bps"`
		FixedMinor int64 `gorm:"column:fixed_minor"`
	}
	err = s.db.WithContext(ctx).Raw(`
SELECT f.bps, f.fixed_minor
FROM fizzpay_fee_template f
JOIN fizzpay_plan_shop ps ON ps.plan_id = f.plan_id
WHERE ps.shop_id=? AND f.method_id=? AND f.currency='' LIMIT 1`, shopID, methodID).Scan(&tpl).Error
	if err != nil || tpl.Bps == 0 && tpl.FixedMinor == 0 {
		return CapabilityFee{}, false
	}
	return CapabilityFee{
		Currency:      currency,
		Bps:           tpl.Bps,
		Fixed:         MajorAmountFloat(tpl.FixedMinor, currency),
		FixedCurrency: currency,
	}, true
}

func (s *PayinService) filterByChannelRoutes(ctx context.Context, shopID int64, items []CapabilityItem, f CapabilitiesFilter) ([]CapabilityItem, error) {
	if len(items) == 0 {
		return items, nil
	}
	routable, err := s.route.RoutableFlows(ctx, shopID, f.Currency, f.Country, f.Amount)
	if err != nil {
		return nil, err
	}
	if len(routable) == 0 {
		if conf.IsSandbox() {
			return items, nil
		}
		return nil, nil
	}
	out := make([]CapabilityItem, 0, len(items))
	for _, it := range items {
		if _, ok := routable[it.Flow]; ok {
			out = append(out, it)
		}
	}
	return out, nil
}

func (s *PayinService) aggregateFromDB(ctx context.Context, shopID int64) ([]CapabilityItem, error) {
	const q = `
SELECT m.id, m.flows, m.default_flow, m.countries, m.currencies, m.required_fields, m.documents
FROM fizzpay_payment_method m
LEFT JOIN fizzpay_shop_method_display d ON d.method_id = m.id AND d.shop_id = ?
WHERE m.active = 1 AND UPPER(m.kind) = 'PAYIN'
  AND EXISTS (
    SELECT 1 FROM fizzpay_plan_shop p
    JOIN fizzpay_plan_method pm ON pm.plan_id = p.plan_id
    WHERE p.shop_id = ? AND pm.method_id = m.id
  )
  AND COALESCE(d.visible, 1) = 1
ORDER BY COALESCE(d.sort_order, m.sort_order), m.id`
	var methods []methodRow
	if err := s.db.WithContext(ctx).Raw(q, shopID, shopID).Scan(&methods).Error; err != nil {
		return nil, err
	}
	groups := map[string]*CapabilityItem{}
	for _, m := range methods {
		var flows []string
		_ = json.Unmarshal([]byte(m.Flows), &flows)
		if !methodHasIntegrationFlow(flows) {
			continue
		}
		countries := parseStringList(m.Countries)
		currencies := parseStringList(m.Currencies)
		var payerFields []string
		var documentTypes []string
		_ = json.Unmarshal([]byte(m.RequiredFields), &payerFields)
		_ = json.Unmarshal([]byte(m.Documents), &documentTypes)
		for _, flow := range flows {
			if flow == "" || flow == flowDevMock {
				continue
			}
			g, ok := groups[flow]
			if !ok {
				g = &CapabilityItem{Flow: flow, PayerFields: []string{}, DocumentTypes: []string{}}
				groups[flow] = g
			}
			if m.DefaultFlow == flow {
				g.FlowDefault = true
			}
			g.methodIDs = appendUniqueInt64(g.methodIDs, m.ID)
			mergeStrings(&g.Countries, countries)
			mergeStrings(&g.Currencies, currencies)
			mergeStrings(&g.PayerFields, payerFields)
			mergeStrings(&g.DocumentTypes, documentTypes)
			if len(countries) == 0 {
				g.countryOpen = true
			}
			floor := MajorAmountFloat(1, "USD")
			if g.AmountMin == nil || floor < *g.AmountMin {
				g.AmountMin = &floor
			}
		}
	}
	var feeRows []feeRow
	_ = s.db.WithContext(ctx).Raw(`
SELECT method_id, currency, bps, fixed_minor, fixed_currency
FROM fizzpay_shop_fee
WHERE shop_id = ? AND channel_id = 0 AND starts_at <= UTC_TIMESTAMP()
ORDER BY method_id, currency, starts_at DESC, id DESC`, shopID).Scan(&feeRows).Error
	seenFee := map[string]struct{}{}
	for _, fr := range feeRows {
		g := findGroupByMethod(groups, fr.MethodID)
		if g == nil {
			continue
		}
		key := fmt.Sprintf("%s:%d:%s", fr.Currency, fr.Bps, g.Flow)
		if _, ok := seenFee[key]; ok {
			continue
		}
		seenFee[key] = struct{}{}
		g.Fees = append(g.Fees, CapabilityFee{
			Currency:      fr.Currency,
			Bps:           fr.Bps,
			Fixed:         MajorAmountFloat(fr.FixedMinor, fr.FixedCurrency),
			FixedCurrency: fr.FixedCurrency,
		})
	}
	out := make([]CapabilityItem, 0, len(groups))
	for _, g := range groups {
		finalizePayerPolicy(&g.PayerFields, &g.DocumentTypes)
		sort.Strings(g.Countries)
		sort.Strings(g.Currencies)
		sort.Strings(g.PayerFields)
		sort.Strings(g.DocumentTypes)
		out = append(out, *g)
	}
	return out, nil
}

type channelPayerPolicy struct {
	Fields    []string
	Documents []string
}

func (s *PayinService) loadChannelPayerPolicy(ctx context.Context, channelID int64) (channelPayerPolicy, error) {
	return loadChannelPayerPolicyDB(ctx, s.db, channelID)
}

func finalizePayerPolicy(fields, documents *[]string) {
	if len(*documents) == 0 {
		return
	}
	hasDocument := false
	for _, f := range *fields {
		if strings.EqualFold(f, "document") {
			hasDocument = true
			break
		}
	}
	if !hasDocument {
		*fields = append(*fields, "document")
	}
	sort.Strings(*fields)
	sort.Strings(*documents)
}

func methodHasIntegrationFlow(flows []string) bool {
	for _, f := range flows {
		if f != "" && f != flowDevMock {
			return true
		}
	}
	return false
}

func findGroupByMethod(groups map[string]*CapabilityItem, methodID int64) *CapabilityItem {
	for _, g := range groups {
		for _, id := range g.methodIDs {
			if id == methodID {
				return g
			}
		}
	}
	return nil
}

func sandboxDefaults() []CapabilityItem {
	min := MajorAmountFloat(100, "CNY")
	return []CapabilityItem{
		{
			Flow:          "hosted_checkout",
			FlowDefault:   true,
			Countries:     []string{"CN"},
			Currencies:    []string{"CNY"},
			AmountMin:     &min,
			PayerFields:   []string{"name"},
			DocumentTypes: []string{},
			Fees:          []CapabilityFee{{Currency: "CNY", Bps: 60, Fixed: 0}},
		},
		{
			Flow:          "payment_info",
			Currencies:    []string{"CNY"},
			AmountMin:     &min,
			PayerFields:   []string{},
			DocumentTypes: []string{},
		},
	}
}

func applyFilter(items []CapabilityItem, f CapabilitiesFilter) []CapabilityItem {
	if f.Currency == "" && f.Country == "" && f.Amount <= 0 {
		return items
	}
	out := make([]CapabilityItem, 0, len(items))
	for _, it := range items {
		if f.Currency != "" && len(it.Currencies) > 0 && !containsFold(it.Currencies, f.Currency) {
			continue
		}
		if f.Country != "" && len(it.Countries) > 0 && !containsFold(it.Countries, f.Country) {
			continue
		}
		if f.Amount > 0 {
			cur := capabilityPrimaryCurrency(it)
			if it.AmountMin != nil {
				minMinor, err := ParseMajorAmount(*it.AmountMin, cur)
				if err != nil || f.Amount < minMinor {
					continue
				}
			}
			if it.AmountMax != nil {
				maxMinor, err := ParseMajorAmount(*it.AmountMax, cur)
				if err != nil || f.Amount > maxMinor {
					continue
				}
			}
		}
		out = append(out, it)
	}
	return out
}

func containsFold(list []string, v string) bool {
	v = strings.ToUpper(v)
	for _, s := range list {
		if strings.ToUpper(s) == v {
			return true
		}
	}
	return false
}

func parseStringList(raw string) []string {
	if raw == "" {
		return nil
	}
	var list []string
	_ = json.Unmarshal([]byte(raw), &list)
	return list
}

func mergeStrings(dst *[]string, add []string) {
	for _, a := range add {
		*dst = appendUnique(*dst, strings.ToUpper(strings.TrimSpace(a)))
	}
}

func appendUnique(dst []string, v string) []string {
	if v == "" {
		return dst
	}
	for _, x := range dst {
		if x == v {
			return dst
		}
	}
	return append(dst, v)
}

func appendUniqueInt64(dst []int64, v int64) []int64 {
	for _, x := range dst {
		if x == v {
			return dst
		}
	}
	return append(dst, v)
}

func sortCapabilities(items []CapabilityItem) {
	sort.SliceStable(items, func(i, j int) bool {
		if items[i].FlowDefault != items[j].FlowDefault {
			return items[i].FlowDefault && !items[j].FlowDefault
		}
		return items[i].Flow < items[j].Flow
	})
}