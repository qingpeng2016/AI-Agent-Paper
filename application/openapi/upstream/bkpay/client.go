package bkpay

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"

	"github.com/qingpeng2016/fizzpay/conf"
)

// Client BKPay OpenAPI 客户端（表单 + MD5）。
type Client struct {
	baseURL         string
	merchantID      string
	secretKey       string
	payinNotifyURL  string
	payoutNotifyURL string
	httpClient      *http.Client
}

func (c *Client) ensureHTTP() *http.Client {
	if c.httpClient != nil {
		return c.httpClient
	}
	c.httpClient = &http.Client{Timeout: conf.GetHTTPTimeout()}
	return c.httpClient
}

type apiEnvelope struct {
	Code int             `json:"code"`
	Msg  string          `json:"msg"`
	Data json.RawMessage `json:"data"`
}

func (c *Client) postForm(ctx context.Context, path string, params map[string]string) (*apiEnvelope, map[string]string, error) {
	params = cloneParams(params)
	params["merchantId"] = c.merchantID
	params["sign"] = Sign(params, c.secretKey)
	form := url.Values{}
	for k, v := range params {
		form.Set(k, v)
	}
	endpoint := strings.TrimRight(c.baseURL, "/") + path
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, endpoint, strings.NewReader(form.Encode()))
	if err != nil {
		return nil, nil, err
	}
	req.Header.Set("Content-Type", "application/x-www-form-urlencoded")
	resp, err := c.ensureHTTP().Do(req)
	if err != nil {
		return nil, nil, err
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	var env apiEnvelope
	if err := json.Unmarshal(raw, &env); err != nil {
		return nil, nil, fmt.Errorf("bkpay decode: %w body=%s", err, truncateBytes(raw, 512))
	}
	data, err := decodeDataMap(env.Data)
	if err != nil {
		return &env, nil, err
	}
	if env.Code != 200 {
		return &env, data, fmt.Errorf("bkpay api %d: %s", env.Code, strings.TrimSpace(env.Msg))
	}
	if data != nil && !Verify(data, c.secretKey) {
		return &env, data, fmt.Errorf("bkpay response sign invalid")
	}
	return &env, data, nil
}

func (c *Client) getForm(ctx context.Context, path string, params map[string]string) (*apiEnvelope, map[string]string, error) {
	params = cloneParams(params)
	params["merchantId"] = c.merchantID
	params["sign"] = Sign(params, c.secretKey)
	q := url.Values{}
	for k, v := range params {
		q.Set(k, v)
	}
	endpoint := strings.TrimRight(c.baseURL, "/") + path + "?" + q.Encode()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, endpoint, nil)
	if err != nil {
		return nil, nil, err
	}
	resp, err := c.ensureHTTP().Do(req)
	if err != nil {
		return nil, nil, err
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	var env apiEnvelope
	if err := json.Unmarshal(raw, &env); err != nil {
		return nil, nil, fmt.Errorf("bkpay decode: %w", err)
	}
	data, err := decodeDataMap(env.Data)
	if err != nil {
		return &env, nil, err
	}
	if env.Code != 200 {
		return &env, data, fmt.Errorf("bkpay api %d: %s", env.Code, strings.TrimSpace(env.Msg))
	}
	if data != nil && !Verify(data, c.secretKey) {
		return &env, data, fmt.Errorf("bkpay response sign invalid")
	}
	return &env, data, nil
}

func decodeDataMap(raw json.RawMessage) (map[string]string, error) {
	if len(raw) == 0 || string(raw) == "null" {
		return nil, nil
	}
	var generic any
	if err := json.Unmarshal(raw, &generic); err != nil {
		return nil, err
	}
	switch v := generic.(type) {
	case map[string]any:
		return FlattenParams(v), nil
	case []any:
		return nil, nil
	default:
		return nil, nil
	}
}

// PayinCreateInput 代收下单。
type PayinCreateInput struct {
	MerchantPayNo string
	TradeType     string
	AmountMinor   int64
	Currency      string
	GoodsName     string
	PayUserName   string
	PayUserPhone  string
	PayUserEmail  string
	Cashier       bool
	FrontBackURL  string
	BankCode      string
}

// PayinCreateResult 代收下单成功数据。
type PayinCreateResult struct {
	PayNo         string
	MerchantPayNo string
	TradeType     string
	TradeAmt      string
	URL           string
	Currency      string
}

func (c *Client) PayinNotifyURL() string  { return c.payinNotifyURL }
func (c *Client) PayoutNotifyURL() string { return c.payoutNotifyURL }

// CreatePayin POST /order/create
func (c *Client) CreatePayin(ctx context.Context, in PayinCreateInput) (*PayinCreateResult, error) {
	if strings.TrimSpace(c.payinNotifyURL) == "" {
		return nil, fmt.Errorf("bkpay payin notify url not configured")
	}
	tradeType := strings.TrimSpace(in.TradeType)
	if tradeType == "" {
		tradeType = "QRIS"
	}
	params := map[string]string{
		"merchantPayNo": in.MerchantPayNo,
		"tradeType":     tradeType,
		"amt":           MinorToAmountString(in.AmountMinor, in.Currency),
		"currency":      strings.ToUpper(strings.TrimSpace(in.Currency)),
		"notifyUrl":     c.payinNotifyURL,
		"goodsName":     truncate(in.GoodsName, 50),
		"payUserName":   strings.TrimSpace(in.PayUserName),
		"payUserPhone":  strings.TrimSpace(in.PayUserPhone),
		"payUserEmail":  strings.TrimSpace(in.PayUserEmail),
		"cashier":       boolString(in.Cashier),
	}
	if bank := strings.TrimSpace(in.BankCode); bank != "" {
		params["bankCode"] = bank
	}
	if u := strings.TrimSpace(in.FrontBackURL); u != "" {
		params["frontBackUrl"] = u
	}
	_, data, err := c.postForm(ctx, "/order/create", params)
	if err != nil {
		return nil, err
	}
	if data == nil {
		return nil, fmt.Errorf("bkpay empty payin data")
	}
	return &PayinCreateResult{
		PayNo:         data["payNo"],
		MerchantPayNo: data["merchantPayNo"],
		TradeType:     data["tradeType"],
		TradeAmt:      data["tradeAmt"],
		URL:           data["url"],
		Currency:      data["currency"],
	}, nil
}

// QueryPayin GET /order/query
func (c *Client) QueryPayin(ctx context.Context, merchantPayNo string) (map[string]string, error) {
	_, data, err := c.getForm(ctx, "/order/query", map[string]string{"merchantPayNo": merchantPayNo})
	return data, err
}

// PayoutCreateInput 代付下单。
type PayoutCreateInput struct {
	MerchantOrderNo string
	AmountMinor     int64
	Currency        string
	Type            string // bank | wallet
	AcctName        string
	AcctEmail       string
	AcctPhone       string
	BankCode        string
	AcctBankNo      string
	AcctWalletCode  string
	AcctWalletNo    string
}

// CreatePayout POST /order/withdraw/create
func (c *Client) CreatePayout(ctx context.Context, in PayoutCreateInput) (map[string]string, error) {
	if strings.TrimSpace(c.payoutNotifyURL) == "" {
		return nil, fmt.Errorf("bkpay payout notify url not configured")
	}
	typ := strings.ToLower(strings.TrimSpace(in.Type))
	if typ != "bank" && typ != "wallet" {
		return nil, fmt.Errorf("bkpay payout type must be bank or wallet")
	}
	params := map[string]string{
		"merchantOrderNo": in.MerchantOrderNo,
		"amt":             MinorToAmountString(in.AmountMinor, in.Currency),
		"currency":        strings.ToUpper(strings.TrimSpace(in.Currency)),
		"type":            typ,
		"notifyUrl":       c.payoutNotifyURL,
		"acctName":        strings.TrimSpace(in.AcctName),
		"acctEmail":       strings.TrimSpace(in.AcctEmail),
		"acctPhone":       strings.TrimSpace(in.AcctPhone),
	}
	if typ == "bank" {
		params["bankCode"] = strings.TrimSpace(in.BankCode)
		params["acctBankNo"] = strings.TrimSpace(in.AcctBankNo)
	} else {
		params["acctWalletCode"] = strings.TrimSpace(in.AcctWalletCode)
		params["acctWalletNo"] = strings.TrimSpace(in.AcctWalletNo)
	}
	_, data, err := c.postForm(ctx, "/order/withdraw/create", params)
	return data, err
}

// QueryPayout GET /order/withdraw/query
func (c *Client) QueryPayout(ctx context.Context, merchantOrderNo string) (map[string]string, error) {
	_, data, err := c.getForm(ctx, "/order/withdraw/query", map[string]string{"merchantOrderNo": merchantOrderNo})
	return data, err
}

// QueryBalance GET /order/withdraw/queryBalance
func (c *Client) QueryBalance(ctx context.Context, currency string) (json.RawMessage, error) {
	params := map[string]string{}
	if cur := strings.TrimSpace(currency); cur != "" {
		params["currency"] = strings.ToUpper(cur)
	}
	params["merchantId"] = c.merchantID
	params["sign"] = Sign(params, c.secretKey)
	q := url.Values{}
	for k, v := range params {
		q.Set(k, v)
	}
	endpoint := strings.TrimRight(c.baseURL, "/") + "/order/withdraw/queryBalance?" + q.Encode()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, endpoint, nil)
	if err != nil {
		return nil, err
	}
	resp, err := c.ensureHTTP().Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	var env apiEnvelope
	if err := json.Unmarshal(raw, &env); err != nil {
		return nil, err
	}
	if env.Code != 200 {
		return nil, fmt.Errorf("bkpay api %d: %s", env.Code, env.Msg)
	}
	return env.Data, nil
}

// VerifyCallbackForm 验签异步回调表单参数。
func (c *Client) VerifyCallbackForm(form map[string]string) bool {
	return Verify(form, c.secretKey)
}

func cloneParams(in map[string]string) map[string]string {
	out := make(map[string]string, len(in))
	for k, v := range in {
		out[k] = v
	}
	return out
}

func boolString(v bool) string {
	if v {
		return "true"
	}
	return "false"
}

func truncate(s string, max int) string {
	s = strings.TrimSpace(s)
	if max <= 0 || len(s) <= max {
		return s
	}
	return s[:max]
}

func truncateBytes(b []byte, max int) string {
	if len(b) <= max {
		return string(b)
	}
	return string(b[:max])
}

// PayinSuccessStatus 代收查单/回调成功。
func PayinSuccessStatus(status string) bool {
	return strings.TrimSpace(status) == "1"
}

// PayinFailedStatus 代收失败。
func PayinFailedStatus(status string) bool {
	return strings.TrimSpace(status) == "2"
}

// PayoutSuccessStatus 代付终态成功。
func PayoutSuccessStatus(status string) bool {
	return strings.EqualFold(strings.TrimSpace(status), "SUCCESS")
}

// PayoutFailedStatus 代付终态失败。
func PayoutFailedStatus(status string) bool {
	return strings.EqualFold(strings.TrimSpace(status), "FAIL")
}