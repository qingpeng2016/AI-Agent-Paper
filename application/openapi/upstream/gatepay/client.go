package gatepay

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"time"

	gpcore "github.com/gate/gatepay-sdk-go/core"
	gpsign "github.com/gate/gatepay-sdk-go/core/signature"
	gpaddr "github.com/gate/gatepay-sdk-go/services/address"
	gpcheckout "github.com/gate/gatepay-sdk-go/services/checkout"
	gppay "github.com/gate/gatepay-sdk-go/services/payment"
	gprefund "github.com/gate/gatepay-sdk-go/services/refund"
	gpwithdraw "github.com/gate/gatepay-sdk-go/services/withdraw"
	"github.com/qingpeng2016/fizzpay/conf"
	"github.com/shopspring/decimal"
)

// Client Gate Pay 全链路 API 客户端（基于官方 SDK Core 签名与模型，支持自定义 BaseURL）。
type Client struct {
	http         *gpcore.Client
	baseURL      string
	gateClientID string
	callbackURL  string
}

func newHTTPClient(baseURL, clientID, secret, callbackURL string) (*Client, error) {
	secret = strings.TrimSpace(secret)
	clientID = strings.TrimSpace(clientID)
	if secret == "" || clientID == "" {
		return nil, fmt.Errorf("gatepay credentials incomplete")
	}
	base := strings.TrimRight(strings.TrimSpace(baseURL), "/")
	if base == "" {
		base = gateDefaultBaseURL("sandbox")
	}
	cfg := gpcore.NewConfig()
	cfg.WithEndpoint(base)
	cfg.WithTimeout(conf.GetHTTPTimeout())
	httpClient, err := gpcore.NewClient(cfg, gpcore.NewCredentials(secret))
	if err != nil {
		return nil, err
	}
	return &Client{
		http:         httpClient,
		baseURL:      base,
		gateClientID: clientID,
		callbackURL:  strings.TrimSpace(callbackURL),
	}, nil
}

func (c *Client) clientID() string {
	return c.gateClientID
}

func (c *Client) baseHeaders(includeCallback bool) http.Header {
	h := http.Header{}
	h.Set(gpsign.HeaderGatePayClientId, c.clientID())
	if includeCallback && c.callbackURL != "" {
		h.Set("X-GatePay-Callback-Url", c.callbackURL)
	}
	return h
}

func (c *Client) doRequest(ctx context.Context, method, path string, includeCallback bool, query url.Values, body any, out any) error {
	endpoint := c.baseURL + path
	result, err := c.http.Request(ctx, method, endpoint, c.baseHeaders(includeCallback), query, body, gpcore.ApplicationJSON)
	if err != nil {
		return err
	}
	if out == nil {
		return nil
	}
	return gpcore.UnMarshalResponse(result.Response, out)
}

// ---------- Payin: 托管收银台 / Native 二维码 / Web3 链上地址 ----------

type CheckoutOrderInput struct {
	MerchantTradeNo string
	Currency        string
	OrderAmount     decimal.Decimal
	SuccessURL      string
	CancelURL       string
	GoodsName       string
	GoodsDetail     string
	Chain           string
	FullCurrType    string
	MerchantUserID  int64
	OrderExpireTime int64
}

// CreateCheckoutOrder 托管收银台开单（POST /v1/pay/checkout/order），返回 prepayId 与跳转 location。
func (c *Client) CreateCheckoutOrder(ctx context.Context, in CheckoutOrderInput) (*gpcheckout.CreateOrderResponseV2, error) {
	req := gpcheckout.CreateOrderRequest{
		MerchantTradeNo: in.MerchantTradeNo,
		Currency:        in.Currency,
		OrderAmount:     in.OrderAmount,
		ReturnURL:       in.SuccessURL,
		CancelURL:       in.CancelURL,
		Goods: gpcheckout.GoodsRequest{
			GoodsName:   in.GoodsName,
			GoodsDetail: in.GoodsDetail,
		},
		Env: gpcheckout.EnvRequest{TerminalType: "WEB"},
	}
	resp := &gpcheckout.CreateOrderResponseV2{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/checkout/order", true, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// CreateNativeOrder 扫码 / Native 收款信息开单（POST /v1/pay/transactions/native），返回 qrContent / location。
func (c *Client) CreateNativeOrder(ctx context.Context, in CheckoutOrderInput) (*gppay.QrOrderResponse, error) {
	req := gppay.CreateOrderRequest{
		MerchantTradeNo: in.MerchantTradeNo,
		Currency:        in.Currency,
		OrderAmount:     in.OrderAmount,
		ReturnURL:       in.SuccessURL,
		CancelURL:       in.CancelURL,
		Goods: gppay.GoodsRequest{
			GoodsName:   in.GoodsName,
			GoodsDetail: in.GoodsDetail,
		},
		Env: gppay.EnvRequest{TerminalType: "APP"},
	}
	resp := &gppay.QrOrderResponse{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/transactions/native", true, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// CreateAddressOrder Web3 链上地址收款开单（POST /v1/pay/address/create），返回 chain/address。
// 直付单只传文档必填项：不带 payCurrency / actualCurrency。
func (c *Client) CreateAddressOrder(ctx context.Context, in CheckoutOrderInput) (*gpaddr.AddrOrderResponse, error) {
	req := AddressCreateBody(in)
	resp := &gpaddr.AddrOrderResponse{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/address/create", true, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// AddressCreateBody 直付地址下单 body，与 Gate 文档 6.4.1 对齐。
func AddressCreateBody(in CheckoutOrderInput) map[string]any {
	currency := strings.ToUpper(strings.TrimSpace(in.Currency))
	chain := strings.ToUpper(strings.TrimSpace(in.Chain))
	if chain == "" {
		chain = currency
	}
	full := addressFullCurrType(currency, chain, in.FullCurrType)
	expire := in.OrderExpireTime
	if expire <= 0 {
		expire = time.Now().Add(time.Hour).UnixMilli()
	}
	userID := in.MerchantUserID
	if userID <= 0 {
		userID = 10001
	}
	body := map[string]any{
		"merchantTradeNo": strings.TrimSpace(in.MerchantTradeNo),
		"currency":        currency,
		"orderAmount":     in.OrderAmount.String(),
		"env":             map[string]string{"terminalType": "WEB"},
		"goods": map[string]string{
			"goodsName":   in.GoodsName,
			"goodsDetail": in.GoodsDetail,
		},
		"orderExpireTime": expire,
		"merchantUserId":  userID,
		"chain":           chain,
		"fullCurrType":    full,
	}
	if url := strings.TrimSpace(in.SuccessURL); url != "" {
		body["returnUrl"] = url
	}
	if url := strings.TrimSpace(in.CancelURL); url != "" {
		body["cancelUrl"] = url
	}
	return body
}

func addressFullCurrType(currency, chain, given string) string {
	if given = strings.TrimSpace(given); given != "" {
		return given
	}
	if chain == "" || chain == currency {
		return currency
	}
	return currency + "_" + chain
}

// QueryOrder 查单兜底（POST /v1/pay/order/query）。
func (c *Client) QueryOrder(ctx context.Context, merchantTradeNo, prepayID string) (*gppay.QueryOrderResponse, error) {
	req := gppay.OperateOrderRequest{
		MerchantTradeNo: merchantTradeNo,
		PrepayID:        prepayID,
	}
	resp := &gppay.QueryOrderResponse{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/order/query", false, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// QueryAddressOrder 查询 Web3 地址支付单（GET /v1/pay/address/query）。
func (c *Client) QueryAddressOrder(ctx context.Context, merchantTradeNo, prepayID string) (*gpaddr.QueryAddressOrderResp, error) {
	q := url.Values{}
	if merchantTradeNo != "" {
		q.Set("merchantTradeNo", merchantTradeNo)
	}
	if prepayID != "" {
		q.Set("prepayId", prepayID)
	}
	resp := &gpaddr.QueryAddressOrderResp{}
	if err := c.doRequest(ctx, http.MethodGet, "/v1/pay/address/query", false, q, nil, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// CloseOrder 主动关闭未支付订单（POST /v1/pay/order/close）。
func (c *Client) CloseOrder(ctx context.Context, merchantTradeNo, prepayID string) (*gppay.OperateOrderResponse, error) {
	req := gppay.OperateOrderRequest{
		MerchantTradeNo: merchantTradeNo,
		PrepayID:        prepayID,
	}
	resp := &gppay.OperateOrderResponse{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/order/close", false, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// ---------- Refund V2 ----------

type RefundV2Input struct {
	RefundRequestID  string
	PrepayID         string
	RefundAmount     string
	RefundReason     string
	RefundStyle      int // 1=原路退 2=指定退
	RefundPayChannel int // 1=Gate 2=Web3
	RefundToGateUID  int64
	RefundAddress    string
	RefundChain      string
	RefundBearType   int // 1=商家承担 2=用户承担
	Memo             string
}

// CreateRefundV2 发起退款 V2（POST /v2/standard/order/refund）。
func (c *Client) CreateRefundV2(ctx context.Context, in RefundV2Input) (*gprefund.CreateRefundRespV2, error) {
	style := in.RefundStyle
	if style == 0 {
		style = gprefund.RefundStyleOriginal
	}
	payChannel := in.RefundPayChannel
	if payChannel == 0 {
		if in.RefundAddress != "" {
			payChannel = gprefund.RefundPayChannelWeb3
		} else {
			payChannel = gprefund.RefundPayChannelGate
		}
	}
	bearType := in.RefundBearType
	if bearType == 0 {
		bearType = gprefund.RefundBearerTypeMerchant
	}
	req := gprefund.CreateRefundReqV2{
		RefundRequestID:  in.RefundRequestID,
		PrepayID:         in.PrepayID,
		RefundAmount:     in.RefundAmount,
		RefundReason:     in.RefundReason,
		RefundStyle:      style,
		RefundPayChannel: payChannel,
		RefundToGateUID:  in.RefundToGateUID,
		RefundAddress:    in.RefundAddress,
		RefundChain:      in.RefundChain,
		RefundBearType:   bearType,
		Memo:             in.Memo,
	}
	resp := &gprefund.CreateRefundRespV2{}
	if err := c.doRequest(ctx, http.MethodPost, "/v2/standard/order/refund", true, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// QueryRefundV2 查询退款单（POST /v2/pay/refund/details）。
func (c *Client) QueryRefundV2(ctx context.Context, refundRequestID string) (*gprefund.QueryRefundRespV2, error) {
	req := gprefund.QueryRefundReqV2{RefundRequestID: refundRequestID}
	resp := &gprefund.QueryRefundRespV2{}
	if err := c.doRequest(ctx, http.MethodPost, "/v2/pay/refund/details", false, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// ---------- Payout: 链上提现 & Gate UID 站内转账 ----------

type WithdrawInput struct {
	BatchID            string
	MerchantWithdrawID string
	Currency           string
	Amount             string
	Chain              string
	Address            string
	Memo               string
	FeeType            int8 // 0=外部承担 1=内部扣除
	ChannelID          string
}

// CreateBatchWithdraw 发起链上提现出款（POST /v1/pay/withdraw）。
func (c *Client) CreateBatchWithdraw(ctx context.Context, in WithdrawInput) (*gpwithdraw.BatchWithdrawResponse, error) {
	req := gpwithdraw.BatchWithdrawRequest{
		BatchID:   in.BatchID,
		ChannelId: in.ChannelID,
		WithdrawList: []*gpwithdraw.WithdrawItem{
			{
				MerchantWithdrawId: in.MerchantWithdrawID,
				Currency:           in.Currency,
				Amount:             in.Amount,
				Chain:              in.Chain,
				Address:            in.Address,
				Memo:               in.Memo,
				FeeType:            in.FeeType,
			},
		},
	}
	resp := &gpwithdraw.BatchWithdrawResponse{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/withdraw", true, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// QueryBatchWithdraw 查询链上提现出款（POST /v1/pay/withdraw/query）。
func (c *Client) QueryBatchWithdraw(ctx context.Context, batchID string) (*gpwithdraw.BatchWithdrawQueryResponse, error) {
	req := &gpwithdraw.BatchWithdrawQueryReq{BatchId: batchID}
	resp := &gpwithdraw.BatchWithdrawQueryResponse{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/withdraw/query", false, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

type TransferInput struct {
	MerchantBatchNo string
	Currency        string
	UserID          int64
	Amount          string
	Name            string
	Description     string
	ChannelID       string
}

// CreateBatchTransfer 发起 Gate 站内 UID 出款（POST /v1/pay/batch/transfer）。
func (c *Client) CreateBatchTransfer(ctx context.Context, in TransferInput) (*gppay.BatchTransferResponse, error) {
	req := gppay.BatchTransfer{
		MerchantBatchNo: in.MerchantBatchNo,
		BizScene:        gppay.BizDirectTransfer,
		ClientId:        c.clientID(),
		Currency:        in.Currency,
		Name:            in.Name,
		Description:     in.Description,
		ChannelId:       in.ChannelID,
		OrderList: []*gppay.BatchOrderList{
			{
				UserId: in.UserID,
				Amount: in.Amount,
			},
		},
	}
	resp := &gppay.BatchTransferResponse{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/batch/transfer", true, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// QueryBatchTransfer 查询 Gate 站内 UID 出款（POST /v1/pay/batch/transfer/query）。
func (c *Client) QueryBatchTransfer(ctx context.Context, batchID, merchantBatchNo string) (*gppay.BatchTransferQueryResponse, error) {
	req := gppay.BatchTransferQueryReq{
		BatchId:         batchID,
		MerchantBatchNo: merchantBatchNo,
	}
	resp := &gppay.BatchTransferQueryResponse{}
	if err := c.doRequest(ctx, http.MethodPost, "/v1/pay/batch/transfer/query", false, nil, req, resp); err != nil {
		return nil, err
	}
	return resp, nil
}

// ---------- 异步回调验签与解析 ----------

// VerifyCallbackHTTP 验签 Gate 异步通知（timestamp\nnonce\nbody\n + HMAC-SHA512）。
func (c *Client) VerifyCallbackHTTP(r *http.Request, body []byte) error {
	ts := r.Header.Get(gpsign.HeaderGatePayTimestamp)
	nonce := r.Header.Get(gpsign.HeaderGatePayNonce)
	sig := r.Header.Get(gpsign.HeaderGatePaySignature)
	if ts == "" || nonce == "" || sig == "" {
		return fmt.Errorf("missing gatepay signature headers")
	}
	expect := gpsign.VerifySignature(ts, nonce, string(body), c.http.Credential.SecretKey)
	if !strings.EqualFold(sig, expect) {
		return gpsign.ErrInvalidSignature
	}
	return nil
}

// CallbackData 通用 Gate 异步通知解析结构，兼容收单、退款、提现、站内转账。
type CallbackData struct {
	BizType            string
	BizStatus          string
	MerchantTradeNo    string
	PrepayID           string
	RefundRequestID    string
	RefundGateID       string
	BatchID            string
	MerchantBatchNo    string
	MerchantWithdrawID string
	TxHash             string
	Status             string
	RawData            string
}

// ParseCallback 解析 Gate 异步通知 JSON。
func ParseCallback(body []byte) (CallbackData, error) {
	var raw struct {
		BizType   string          `json:"bizType"`
		BizStatus string          `json:"bizStatus"`
		Data      json.RawMessage `json:"data"`
	}
	if err := json.Unmarshal(body, &raw); err != nil {
		return CallbackData{}, err
	}
	out := CallbackData{
		BizType:   strings.TrimSpace(raw.BizType),
		BizStatus: strings.TrimSpace(raw.BizStatus),
	}
	var dataStr string
	if len(raw.Data) > 0 {
		// Gate 通知里 data 通常是 JSON 字符串，也兼容直接对象。
		if err := json.Unmarshal(raw.Data, &dataStr); err != nil {
			dataStr = string(raw.Data)
		}
		out.RawData = dataStr
		var inner struct {
			MerchantTradeNo    string `json:"merchantTradeNo"`
			MerchantTradeNoSnk string `json:"merchant_trade_no"`
			PrepayID           string `json:"prepayId"`
			OrderID            string `json:"orderId"`
			RefundRequestID    string `json:"refundRequestId"`
			RefundGateID       string `json:"refundGateId"`
			GateRefundID       string `json:"gateRefundId"`
			BatchID            string `json:"batchId"`
			BatchIDSnk         string `json:"batch_id"`
			MerchantBatchNo    string `json:"merchantBatchNo"`
			MerchantBatchNoSnk string `json:"merchant_batch_no"`
			MerchantWithdrawID string `json:"merchant_withdraw_id"`
			TxHash             string `json:"txHash"`
			TxID               string `json:"tx_id"`
			Status             string `json:"status"`
		}
		if err := json.Unmarshal([]byte(dataStr), &inner); err == nil {
			out.MerchantTradeNo = firstNonEmpty(inner.MerchantTradeNo, inner.MerchantTradeNoSnk)
			out.PrepayID = firstNonEmpty(inner.PrepayID, inner.OrderID)
			out.RefundRequestID = inner.RefundRequestID
			out.RefundGateID = firstNonEmpty(inner.RefundGateID, inner.GateRefundID)
			out.BatchID = firstNonEmpty(inner.BatchID, inner.BatchIDSnk)
			out.MerchantBatchNo = firstNonEmpty(inner.MerchantBatchNo, inner.MerchantBatchNoSnk)
			out.MerchantWithdrawID = inner.MerchantWithdrawID
			out.TxHash = firstNonEmpty(inner.TxHash, inner.TxID)
			out.Status = inner.Status
		}
	}
	return out, nil
}

// ParseCallbackPayload 保留兼容签名。
func ParseCallbackPayload(body []byte) (bizType, bizStatus, merchantTradeNo string, err error) {
	cb, err := ParseCallback(body)
	return cb.BizType, cb.BizStatus, cb.MerchantTradeNo, err
}

func firstNonEmpty(vals ...string) string {
	for _, v := range vals {
		if s := strings.TrimSpace(v); s != "" {
			return s
		}
	}
	return ""
}

// MinorToDecimal 将最小货币单位转为 Gate 金额字符串（JPY 为 0 位小数，其余默认 2 位）。
func MinorToDecimal(minor int64, currency string) decimal.Decimal {
	if strings.EqualFold(strings.TrimSpace(currency), "JPY") {
		return decimal.New(minor, 0)
	}
	return decimal.New(minor, -2)
}

// GateSuccessStatuses 支付成功类状态。
func GateSuccessStatuses(status string) bool {
	s := strings.ToUpper(strings.TrimSpace(status))
	return s == "PAID" || s == "SUCCESS" || s == "PAY_SUCCESS" || s == "DONE" || s == "COMPLETED" || strings.Contains(s, "SUCCESS")
}

// GateClosedOrFailedStatuses 关闭 / 过期 / 失败类状态。
func GateClosedOrFailedStatuses(status string) bool {
	s := strings.ToUpper(strings.TrimSpace(status))
	return s == "EXPIRED" || s == "CANCELED" || s == "CANCELLED" || s == "CLOSED" || s == "PAY_CLOSE" ||
		s == "ERROR" || s == "FAIL" || s == "FAILED" || s == "PAY_ERROR" || s == "REJECTED" ||
		strings.Contains(s, "CLOSE") || strings.Contains(s, "FAIL") || strings.Contains(s, "EXPIRE")
}

// ExpireAtFromMillis Gate 返回的毫秒时间戳。
func ExpireAtFromMillis(ms int64) time.Time {
	if ms <= 0 {
		return time.Now().UTC().Add(30 * time.Minute)
	}
	return time.UnixMilli(ms).UTC()
}
