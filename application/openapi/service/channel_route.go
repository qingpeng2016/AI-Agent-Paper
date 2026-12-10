package service

import (
	"context"
	"crypto/rand"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"strings"

	"gorm.io/gorm"
)

var errNoChannel = errors.New("NO_ROUTE_CHANNEL")

// ChannelRouter 与 PHP PaymentConfiguration::simulate + CheckoutFlow::choose 对齐。
type ChannelRouter struct {
	db *gorm.DB
}

func NewChannelRouter(db *gorm.DB) *ChannelRouter {
	return &ChannelRouter{db: db}
}

// RouteInput 开单时的路由上下文。
type RouteInput struct {
	ShopID     int64
	MethodCode string // 如 mock；空则按 flow 在已开通方式中解析
	Flow       string
	Currency   string
	Country    string
	Amount     int64
}

// SelectedChannel 命中的一条上游渠道。
type SelectedChannel struct {
	ChannelID    int64
	ChannelCode  string
	Provider     string
	AdapterCode  string
	MethodID     int64
	MethodCode   string
	Flow         string
	Priority     int
	Weight       int
}

type simulateRow struct {
	CapabilityID int64 `gorm:"column:id"`
	ChannelID    int64 `gorm:"column:channel_id"`
	MethodID     int64 `gorm:"column:method_id"`
	Flow         string
	Currency     string
	Country      string
	Minimum      int64
	Maximum      *int64
	ChannelCode  string `gorm:"column:code"`
	Provider     string
	AdapterCode  string `gorm:"column:adapter_code"`
	Priority     int
	Weight       int
	State        string
	Allocation   string
	Assigned     bool
	Match        string
}

type payinMethod struct {
	ID             int64
	Code           string
	Active         bool
	Flows          string
	DefaultFlow    string
	Countries      string
	Currencies     string
	Subscribed     bool
}

// RoutePayin 筛选候选并按 priority + weight 选渠道。
func (r *ChannelRouter) RoutePayin(ctx context.Context, in RouteInput) (*SelectedChannel, error) {
	methodIDs, err := r.resolveMethodIDs(ctx, in)
	if err != nil {
		return nil, err
	}
	flowsToTry := []string{}
	if in.Flow != "" {
		flowsToTry = append(flowsToTry, in.Flow)
	} else if strings.EqualFold(in.MethodCode, "mock") {
		flowsToTry = append(flowsToTry, flowDevMock)
	} else {
		flowsToTry = append(flowsToTry, flowHostedCheckout, flowPaymentInfo)
	}

	var all []simulateRow
	for _, flow := range flowsToTry {
		for _, mid := range methodIDs {
			rows, err := r.simulateMethod(ctx, in.ShopID, mid, flow, in.Currency, in.Country, in.Amount)
			if err != nil {
				return nil, err
			}
			for _, row := range rows {
				if row.Match == "候选" {
					all = append(all, row)
				}
			}
		}
		if len(all) > 0 {
			break
		}
	}
	if len(all) == 0 {
		return nil, errNoChannel
	}
	return r.pickSelectedChannel(ctx, all, in.Flow)
}

// RoutePayinSandboxFallback 沙盒模拟收款：无精确 flow/币种路由时，选用商户已订阅的任意 PAYIN 渠道（仍按请求 flow 回显）。
func (r *ChannelRouter) RoutePayinSandboxFallback(ctx context.Context, shopID int64, in RouteInput) (*SelectedChannel, error) {
	flow := strings.TrimSpace(in.Flow)
	if flow == "" {
		flow = flowHostedCheckout
	}
	var row simulateRow
	err := r.db.WithContext(ctx).Raw(`
SELECT c.id, c.channel_id, c.method_id, c.flow, c.currency, c.country, c.minimum, c.maximum,
       a.code, a.provider, a.priority, a.weight, a.state, a.allocation,
       COALESCE(ua.code, '') AS adapter_code,
       EXISTS(SELECT 1 FROM fizzpay_channel_shop s WHERE s.channel_id=a.id AND s.shop_id=?) AS assigned
FROM fizzpay_channel a
LEFT JOIN fizzpay_upstream_adapter ua ON ua.id = a.upstream_adapter_id
JOIN fizzpay_channel_capability c ON c.channel_id = a.id
JOIN fizzpay_payment_method m ON m.id = c.method_id AND UPPER(m.kind)='PAYIN' AND m.active=1
WHERE a.state='ACTIVE'
  AND (a.allocation='OPEN' OR EXISTS(SELECT 1 FROM fizzpay_channel_shop s2 WHERE s2.channel_id=a.id AND s2.shop_id=?))
  AND EXISTS (
    SELECT 1 FROM fizzpay_plan_shop p
    JOIN fizzpay_plan_method pm ON pm.plan_id = p.plan_id
    WHERE p.shop_id = ? AND pm.method_id = m.id
  )
ORDER BY a.priority, a.weight DESC, a.id
LIMIT 1`, shopID, shopID, shopID).Scan(&row).Error
	if err != nil || row.ChannelID == 0 {
		return nil, errNoChannel
	}
	code, _ := r.methodCode(ctx, row.MethodID)
	prov, adCode := normalizeChannelAdapter(row.Provider, row.AdapterCode)
	return &SelectedChannel{
		ChannelID:   row.ChannelID,
		ChannelCode: row.ChannelCode,
		Provider:    prov,
		AdapterCode: adCode,
		MethodID:    row.MethodID,
		MethodCode:  code,
		Flow:        flow,
		Priority:    row.Priority,
		Weight:      row.Weight,
	}, nil
}

func (r *ChannelRouter) pickSelectedChannel(ctx context.Context, candidates []simulateRow, requestedFlow string) (*SelectedChannel, error) {
	picked, err := chooseChannel(candidates)
	if err != nil {
		return nil, err
	}
	flow := picked.Flow
	if strings.TrimSpace(requestedFlow) != "" {
		flow = strings.TrimSpace(requestedFlow)
	}
	code, _ := r.methodCode(ctx, picked.MethodID)
	prov, adCode := normalizeChannelAdapter(picked.Provider, picked.AdapterCode)
	return &SelectedChannel{
		ChannelID:   picked.ChannelID,
		ChannelCode: picked.ChannelCode,
		Provider:    prov,
		AdapterCode: adCode,
		MethodID:    picked.MethodID,
		MethodCode:  code,
		Flow:        flow,
		Priority:    picked.Priority,
		Weight:      picked.Weight,
	}, nil
}

// RoutePayout 筛选出款渠道：优先匹配已开通的 PAYOUT 方式及渠道能力；若尚未单独配置 PAYOUT 方式，则按可用 ACTIVE 渠道回退（gate 优先）。
func (r *ChannelRouter) RoutePayout(ctx context.Context, in RouteInput) (*SelectedChannel, error) {
	const payoutMethodQ = `
SELECT m.id, m.code, m.active, m.flows, m.default_flow, m.countries, m.currencies,
       EXISTS (
         SELECT 1 FROM fizzpay_plan_shop p
         JOIN fizzpay_plan_method pm ON pm.plan_id = p.plan_id
         WHERE p.shop_id = ? AND pm.method_id = m.id
       ) AS subscribed
FROM fizzpay_payment_method m
WHERE UPPER(m.kind) = 'PAYOUT'
ORDER BY m.id`
	var methods []payinMethod
	if err := r.db.WithContext(ctx).Raw(payoutMethodQ, in.ShopID).Scan(&methods).Error; err == nil {
		var all []simulateRow
		for _, m := range methods {
			if !m.Subscribed || !m.Active {
				continue
			}
			if in.MethodCode != "" && !strings.EqualFold(m.Code, in.MethodCode) {
				continue
			}
			rows, err := r.simulateMethod(ctx, in.ShopID, m.ID, in.Flow, in.Currency, in.Country, in.Amount)
			if err != nil {
				continue
			}
			for _, row := range rows {
				if row.Match == "候选" {
					all = append(all, row)
				}
			}
		}
		if len(all) > 0 {
			picked, err := chooseChannel(all)
			if err == nil {
				code, _ := r.methodCode(ctx, picked.MethodID)
				prov, adCode := normalizeChannelAdapter(picked.Provider, picked.AdapterCode)
				return &SelectedChannel{
					ChannelID:   picked.ChannelID,
					ChannelCode: picked.ChannelCode,
					Provider:    prov,
					AdapterCode: adCode,
					MethodID:    picked.MethodID,
					MethodCode:  code,
					Flow:        picked.Flow,
					Priority:    picked.Priority,
					Weight:      picked.Weight,
				}, nil
			}
		}
	}

	// 回退：直接查找商户可用的 ACTIVE 渠道（指定 provider/methodCode 优先，其次 gate，再次 mock）
	const chQ = `
SELECT a.id AS channel_id, a.code, a.provider, a.priority, a.weight,
       COALESCE(ua.code, '') AS adapter_code
FROM fizzpay_channel a
LEFT JOIN fizzpay_upstream_adapter ua ON ua.id = a.upstream_adapter_id
WHERE a.state = 'ACTIVE'
  AND (a.allocation = 'OPEN' OR EXISTS(SELECT 1 FROM fizzpay_channel_shop s WHERE s.channel_id=a.id AND s.shop_id=?))
ORDER BY CASE WHEN COALESCE(ua.provider_family, LOWER(a.provider))='gate' OR LOWER(a.provider)='gate' THEN 0 ELSE 1 END, a.priority, a.id`
	var chs []struct {
		ChannelID   int64  `gorm:"column:channel_id"`
		ChannelCode string `gorm:"column:code"`
		Provider    string `gorm:"column:provider"`
		AdapterCode string `gorm:"column:adapter_code"`
		Priority    int    `gorm:"column:priority"`
		Weight      int    `gorm:"column:weight"`
	}
	if err := r.db.WithContext(ctx).Raw(chQ, in.ShopID).Scan(&chs).Error; err != nil || len(chs) == 0 {
		return nil, errNoChannel
	}
	picked := chs[0]
	if in.MethodCode != "" {
		want := strings.ToLower(strings.TrimSpace(in.MethodCode))
		for _, c := range chs {
			p := strings.ToLower(strings.TrimSpace(c.Provider))
			if p == want || strings.EqualFold(c.ChannelCode, want) || (want == "gatepay" && p == "gate") {
				picked = c
				break
			}
		}
	}
	prov, adCode := normalizeChannelAdapter(picked.Provider, picked.AdapterCode)
	methodCode := prov
	if methodCode == "gate" {
		methodCode = "gatepay"
	}
	return &SelectedChannel{
		ChannelID:   picked.ChannelID,
		ChannelCode: picked.ChannelCode,
		Provider:    prov,
		AdapterCode: adCode,
		MethodID:    0,
		MethodCode:  methodCode,
		Flow:        "payout",
		Priority:    picked.Priority,
		Weight:      picked.Weight,
	}, nil
}

// RoutableFlows 在给定订单上下文中，至少有一条候选渠道的 flow 集合。
func (r *ChannelRouter) RoutableFlows(ctx context.Context, shopID int64, currency, country string, amount int64) (map[string]struct{}, error) {
	methods, err := r.shopPayinMethods(ctx, shopID)
	if err != nil {
		return nil, err
	}
	out := map[string]struct{}{}
	for _, m := range methods {
		if !m.Subscribed || !m.Active {
			continue
		}
		var flows []string
		_ = json.Unmarshal([]byte(m.Flows), &flows)
		for _, flow := range flows {
			if flow == "" || flow == flowDevMock {
				continue
			}
			rows, err := r.simulateMethod(ctx, shopID, m.ID, flow, currency, country, amount)
			if err != nil {
				return nil, err
			}
			for _, row := range rows {
				if row.Match == "候选" {
					out[flow] = struct{}{}
					break
				}
			}
		}
	}
	return out, nil
}

func (r *ChannelRouter) resolveMethodIDs(ctx context.Context, in RouteInput) ([]int64, error) {
	methods, err := r.shopPayinMethods(ctx, in.ShopID)
	if err != nil {
		return nil, err
	}
	if code := strings.TrimSpace(in.MethodCode); code != "" {
		for _, m := range methods {
			if strings.EqualFold(m.Code, code) && m.Subscribed && m.Active {
				return []int64{m.ID}, nil
			}
		}
		return nil, fmt.Errorf("METHOD_NOT_AVAILABLE")
	}
	var ids []int64
	for _, m := range methods {
		if m.Subscribed && m.Active {
			ids = append(ids, m.ID)
		}
	}
	if len(ids) == 0 {
		return nil, errNoChannel
	}
	return ids, nil
}

func (r *ChannelRouter) shopPayinMethods(ctx context.Context, shopID int64) ([]payinMethod, error) {
	const q = `
SELECT m.id, m.code, m.active, m.flows, m.default_flow, m.countries, m.currencies,
       EXISTS (
         SELECT 1 FROM fizzpay_plan_shop p
         JOIN fizzpay_plan_method pm ON pm.plan_id = p.plan_id
         WHERE p.shop_id = ? AND pm.method_id = m.id
       ) AS subscribed
FROM fizzpay_payment_method m
WHERE UPPER(m.kind) = 'PAYIN'
ORDER BY m.id`
	var rows []payinMethod
	if err := r.db.WithContext(ctx).Raw(q, shopID).Scan(&rows).Error; err != nil {
		return nil, err
	}
	return rows, nil
}

func (r *ChannelRouter) methodCode(ctx context.Context, methodID int64) (string, error) {
	var code string
	err := r.db.WithContext(ctx).Raw(`SELECT code FROM fizzpay_payment_method WHERE id=?`, methodID).Scan(&code).Error
	return code, err
}

func (r *ChannelRouter) simulateMethod(ctx context.Context, shopID, methodID int64, flow, currency, country string, amount int64) ([]simulateRow, error) {
	flow = strings.TrimSpace(flow)
	country = strings.ToUpper(strings.TrimSpace(country))
	currency = strings.ToUpper(strings.TrimSpace(currency))
	var method struct {
		Active     bool
		Countries  string
		Currencies string
		Flows      string
	}
	err := r.db.WithContext(ctx).Raw(`
SELECT active, countries, currencies, flows FROM fizzpay_payment_method WHERE id=?`, methodID).Scan(&method).Error
	if err != nil || !method.Active {
		return nil, fmt.Errorf("METHOD_NOT_FOUND")
	}
	allowedCountries := parseStringList(method.Countries)
	allowedCurrencies := parseStringList(method.Currencies)
	allowedFlows := parseStringList(method.Flows)
	subscribed := false
	_ = r.db.WithContext(ctx).Raw(`
SELECT EXISTS (
  SELECT 1 FROM fizzpay_plan_shop p
  JOIN fizzpay_plan_method pm ON pm.plan_id = p.plan_id
  WHERE p.shop_id = ? AND pm.method_id = ?
) AS ok`, shopID, methodID).Scan(&subscribed).Error

	const capQ = `
SELECT c.id, a.id AS channel_id, c.method_id, c.flow, c.currency, c.country, c.minimum, c.maximum,
       a.code, a.provider, a.priority, a.weight, a.state, a.allocation,
       COALESCE(ua.code, '') AS adapter_code,
       EXISTS(SELECT 1 FROM fizzpay_channel_shop s WHERE s.channel_id=a.id AND s.shop_id=?) AS assigned
FROM fizzpay_channel a
LEFT JOIN fizzpay_upstream_adapter ua ON ua.id = a.upstream_adapter_id
LEFT JOIN fizzpay_channel_capability c ON a.id = c.channel_id AND c.method_id = ?
ORDER BY a.priority, a.id, c.id`
	var caps []simulateRow
	if err := r.db.WithContext(ctx).Raw(capQ, shopID, methodID).Scan(&caps).Error; err != nil {
		return nil, err
	}
	for i := range caps {
		caps[i].Match = matchChannelRow(matchChannelArgs{
			allowedCountries:  allowedCountries,
			allowedCurrencies: allowedCurrencies,
			allowedFlows:        allowedFlows,
			subscribed:          subscribed,
			methodActive:        method.Active,
			flow:                flow,
			currency:            currency,
			country:             country,
			amount:              amount,
			row:                 &caps[i],
		})
	}
	return caps, nil
}

type matchChannelArgs struct {
	allowedCountries, allowedCurrencies, allowedFlows []string
	subscribed, methodActive                          bool
	flow, currency, country                           string
	amount                                            int64
	row                                               *simulateRow
}

func matchChannelRow(a matchChannelArgs) string {
	row := a.row
	switch {
	case len(a.allowedCountries) > 0 && a.country != "" && !containsFold(a.allowedCountries, a.country):
		return "交易国家不在该方式适用范围内"
	case len(a.allowedCurrencies) > 0 && a.currency != "" && !containsFold(a.allowedCurrencies, a.currency):
		return "交易币种不在该方式适用范围内"
	case len(a.allowedFlows) > 0 && a.flow != "" && !containsFold(a.allowedFlows, a.flow):
		return "流程不在该方式支持范围内"
	case !a.methodActive || !a.subscribed:
		return "商户未开通或方式已停用"
	case row.State != "ACTIVE":
		return "渠道未启用"
	case row.Allocation == "ASSIGNED" && !row.Assigned:
		return "渠道未分配给商户"
	case row.CapabilityID == 0:
		return "无此支付方式的渠道路由"
	case a.flow != "" && row.Flow != a.flow:
		return "流程或币种不匹配"
	case a.currency != "" && row.Currency != "" && !strings.EqualFold(row.Currency, a.currency):
		return "流程或币种不匹配"
	case row.Country != "" && a.country != "" && !strings.EqualFold(row.Country, a.country):
		return "国家不匹配"
	case a.amount > 0 && (a.amount < row.Minimum || (row.Maximum != nil && a.amount > *row.Maximum)):
		return "超出渠道金额范围"
	default:
		return "候选"
	}
}

func chooseChannel(candidates []simulateRow) (*simulateRow, error) {
	if len(candidates) == 0 {
		return nil, errNoChannel
	}
	minP := math.MaxInt
	for _, c := range candidates {
		if c.Priority < minP {
			minP = c.Priority
		}
	}
	var tier []simulateRow
	for _, c := range candidates {
		if c.Priority == minP {
			tier = append(tier, c)
		}
	}
	total := 0
	for _, c := range tier {
		w := c.Weight
		if w <= 0 {
			w = 1
		}
		total += w
	}
	if total <= 0 {
		return &tier[0], nil
	}
	draw := secureRandInt(total) + 1
	for _, c := range tier {
		w := c.Weight
		if w <= 0 {
			w = 1
		}
		draw -= w
		if draw <= 0 {
			return &c, nil
		}
	}
	return &tier[len(tier)-1], nil
}

func secureRandInt(n int) int {
	if n <= 0 {
		return 0
	}
	var b [8]byte
	_, _ = rand.Read(b[:])
	u := binary.BigEndian.Uint64(b[:])
	return int(u % uint64(n))
}

const flowHostedCheckout = "hosted_checkout"
const flowPaymentInfo = "payment_info"

func resolveRouteInput(body map[string]any, currency string, amount int64) RouteInput {
	country, _ := body["country"].(string)
	in := RouteInput{
		Currency: strings.ToUpper(strings.TrimSpace(currency)),
		Country:  strings.ToUpper(strings.TrimSpace(country)),
		Amount:   amount,
	}
	if wantsMockCheckout(body) {
		in.MethodCode = "mock"
		in.Flow = flowDevMock
		return in
	}
	if raw, ok := body["paymentMethodTypes"]; ok {
		if code := firstPaymentMethodType(raw); code != "" && !strings.EqualFold(code, "mock") {
			in.MethodCode = code
		}
	}
	if f, _ := body["flow"].(string); strings.TrimSpace(f) != "" {
		in.Flow = strings.TrimSpace(f)
	}
	return in
}

func normalizeChannelAdapter(provider, adapterCode string) (family string, code string) {
	family = strings.ToLower(strings.TrimSpace(provider))
	code = strings.TrimSpace(adapterCode)
	if code != "" {
		switch code {
		case AdapterCodeMockPayin:
			return "mock", code
		case AdapterCodeGateOpenPlatform:
			return "gate", code
		case AdapterCodeBkPayOpenAPI:
			return "bkpay", code
		}
		return family, code
	}
	switch family {
	case "mock":
		return "mock", AdapterCodeMockPayin
	case "bkpay":
		return "bkpay", AdapterCodeBkPayOpenAPI
	case "gate", "gatepay":
		return "gate", AdapterCodeGateOpenPlatform
	default:
		if family == "gatepay" {
			return "gate", AdapterCodeGateOpenPlatform
		}
		return family, code
	}
}

func firstPaymentMethodType(raw any) string {
	switch t := raw.(type) {
	case []any:
		if len(t) > 0 {
			return strings.TrimSpace(fmt.Sprint(t[0]))
		}
	case []string:
		if len(t) > 0 {
			return strings.TrimSpace(t[0])
		}
	}
	return ""
}