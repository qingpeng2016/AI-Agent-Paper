package openapi_test

import (
	"bytes"
	"crypto"
	"crypto/aes"
	"crypto/cipher"
	"crypto/hmac"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	gpsign "github.com/gate/gatepay-sdk-go/core/signature"
	"github.com/qingpeng2016/fizzpay/application/openapi"
	"github.com/qingpeng2016/fizzpay/conf"
	"golang.org/x/crypto/nacl/secretbox"
	gormmysql "gorm.io/driver/mysql"
	"gorm.io/gorm"
	"gorm.io/gorm/logger"
)

func isPlatformPayinID(id string) bool {
	id = strings.ToUpper(strings.TrimSpace(id))
	return strings.HasPrefix(id, "FPIN-PI-") || strings.HasPrefix(id, "PI-")
}

func isPlatformPayoutID(id string) bool {
	id = strings.ToUpper(strings.TrimSpace(id))
	return strings.HasPrefix(id, "FPIN-PO-") || strings.HasPrefix(id, "PO-")
}

func isPlatformRefundID(id string) bool {
	id = strings.ToUpper(strings.TrimSpace(id))
	return strings.HasPrefix(id, "FPIN-RF-") || strings.HasPrefix(id, "RF-")
}

func e2eChannelRequestRef(t *testing.T, db *gorm.DB, platformTrade string) string {
	t.Helper()
	var ch string
	_ = db.Raw(`SELECT d.channel_request_reference FROM fizzpay_order_detail d JOIN fizzpay_order o ON o.id=d.order_id WHERE o.trade_no=? LIMIT 1`, platformTrade).Scan(&ch).Error
	if strings.TrimSpace(ch) == "" {
		t.Fatalf("channel_request_reference missing for %s", platformTrade)
	}
	return ch
}

func sealForTest(t *testing.T, plaintext string) string {
	t.Helper()
	keyBytes, err := base64.StdEncoding.DecodeString(os.Getenv("TEAM_MFA_KEY"))
	if err != nil || len(keyBytes) != 32 {
		t.Fatalf("bad TEAM_MFA_KEY: %v", err)
	}
	var key [32]byte
	copy(key[:], keyBytes)
	var nonce [24]byte
	if _, err := rand.Read(nonce[:]); err != nil {
		t.Fatal(err)
	}
	sealed := secretbox.Seal(nonce[:], []byte(plaintext), &nonce, &key)
	return base64.StdEncoding.EncodeToString(sealed)
}

func genRSAKeyPair(t *testing.T) (*rsa.PrivateKey, string, string) {
	t.Helper()
	priv, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	pkcs8Bytes, err := x509.MarshalPKCS8PrivateKey(priv)
	if err != nil {
		t.Fatal(err)
	}
	privPEM := string(pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: pkcs8Bytes}))
	pubDER, err := x509.MarshalPKIXPublicKey(&priv.PublicKey)
	if err != nil {
		t.Fatal(err)
	}
	pubPEM := string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: pubDER}))
	return priv, privPEM, pubPEM
}

func encryptAESGCM(t *testing.T, aesKey []byte, plain []byte) []byte {
	t.Helper()
	block, err := aes.NewCipher(aesKey)
	if err != nil {
		t.Fatal(err)
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		t.Fatal(err)
	}
	iv := make([]byte, 12)
	_, _ = rand.Read(iv)
	ct := gcm.Seal(nil, iv, plain, nil)
	env := append(iv, ct...)
	return []byte(base64.StdEncoding.EncodeToString(env))
}

type signedClient struct {
	t          *testing.T
	baseURL    string
	merchantNo string
	keyID      string
	priv       *rsa.PrivateKey
	aesKey     []byte
	platformPK *rsa.PublicKey
}

func (c *signedClient) do(method, path string, body map[string]any, idemKey string, encrypt bool, customNonce string, customTS int64) (*http.Response, []byte) {
	c.t.Helper()
	var rawBody []byte
	contentType := ""
	if method != http.MethodGet {
		plain, _ := json.Marshal(body)
		if encrypt {
			rawBody = encryptAESGCM(c.t, c.aesKey, plain)
			contentType = "text/plain; charset=utf-8"
		} else {
			rawBody = plain
			contentType = "application/json"
		}
		if idemKey == "" {
			b := make([]byte, 8)
			_, _ = rand.Read(b)
			idemKey = "idem-" + hex.EncodeToString(b)
		}
	}

	// 去掉 query 部分用于签名路径（同时把 /fizzpay/v1 还原为 /v1）
	signPath := path
	if idx := strings.Index(signPath, "?"); idx >= 0 {
		signPath = signPath[:idx]
	}
	signPath = strings.TrimPrefix(signPath, "/fizzpay")

	ts := time.Now().Unix()
	if customTS != 0 {
		ts = customTS
	}
	tsStr := fmt.Sprintf("%d", ts)
	nonce := customNonce
	if nonce == "" {
		nb := make([]byte, 16)
		_, _ = rand.Read(nb)
		nonce = hex.EncodeToString(nb)
	}
	bodyHash := sha256.Sum256(rawBody)
	canonical := strings.Join([]string{
		method, signPath, c.merchantNo, c.keyID, tsStr, strings.ToLower(nonce), idemKey, hex.EncodeToString(bodyHash[:]),
	}, "\n")
	sum := sha256.Sum256([]byte(canonical))
	sig, err := rsa.SignPKCS1v15(rand.Reader, c.priv, crypto.SHA256, sum[:])
	if err != nil {
		c.t.Fatal(err)
	}

	req, err := http.NewRequest(method, c.baseURL+path, bytes.NewReader(rawBody))
	if err != nil {
		c.t.Fatal(err)
	}
	if contentType != "" {
		req.Header.Set("Content-Type", contentType)
	}
	req.Header.Set("X-Finconnectx-Merchant-No", c.merchantNo)
	req.Header.Set("X-Finconnectx-Key-Id", c.keyID)
	req.Header.Set("X-Finconnectx-Timestamp", tsStr)
	req.Header.Set("X-Finconnectx-Nonce", nonce)
	req.Header.Set("X-Finconnectx-Signature", base64.StdEncoding.EncodeToString(sig))
	if idemKey != "" {
		req.Header.Set("Idempotency-Key", idemKey)
	}

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		c.t.Fatalf("%s %s failed: %v", method, path, err)
	}
	defer resp.Body.Close()
	respBody, _ := io.ReadAll(resp.Body)

	// 如果配置了平台公钥，验证每个响应的 X-Finconnectx-Signature
	if c.platformPK != nil && resp.Header.Get("X-Finconnectx-Signature") != "" {
		sigRaw, err := base64.StdEncoding.DecodeString(resp.Header.Get("X-Finconnectx-Signature"))
		if err != nil {
			c.t.Fatalf("bad platform sig b64 on %s %s: %v", method, path, err)
		}
		h := sha256.Sum256(respBody)
		if err := rsa.VerifyPKCS1v15(c.platformPK, crypto.SHA256, h[:], sigRaw); err != nil {
			c.t.Fatalf("platform response signature verify failed on %s %s: %v", method, path, err)
		}
	}
	return resp, respBody
}

func (c *signedClient) mustJSON(method, path string, body map[string]any, idemKey string, encrypt bool) map[string]any {
	c.t.Helper()
	resp, raw := c.do(method, path, body, idemKey, encrypt, "", 0)
	if resp.StatusCode != http.StatusOK {
		c.t.Fatalf("%s %s expected 200, got %d: %s", method, path, resp.StatusCode, string(raw))
	}
	var out map[string]any
	if err := json.Unmarshal(raw, &out); err != nil {
		c.t.Fatalf("%s %s invalid json: %v (%s)", method, path, err, string(raw))
	}
	return out
}

func TestFullOpenAPIEndToEnd(t *testing.T) {
	testDBName := os.Getenv("FIZZPAY_E2E_DB")
	if testDBName == "" {
		t.Skip("set FIZZPAY_E2E_DB to run full E2E suite against an isolated MySQL database")
	}

	// 1. 切回项目根目录以便加载 conf/sandbox.conf.yaml
	if dir, err := os.Getwd(); err == nil {
		for i := 0; i < 6; i++ {
			if _, err := os.Stat(filepath.Join(dir, "go.mod")); err == nil {
				_ = os.Chdir(dir)
				break
			}
			dir = filepath.Dir(dir)
		}
	}
	// 设置独立的临时签名密钥（PKCS#8）与 32 字节 Base64 TEAM_MFA_KEY
	mfaRaw := make([]byte, 32)
	_, _ = rand.Read(mfaRaw)
	_ = os.Setenv("TEAM_MFA_KEY", base64.StdEncoding.EncodeToString(mfaRaw))
	_ = os.Setenv("RUN_CONF", "sandbox")
	_ = os.Setenv("FIZZPAY_SANDBOX_INTEGRATION", "1")
	conf.NewCfg()

	_, platPrivPEM, _ := genRSAKeyPair(t)
	tmpKeyPath := filepath.Join(t.TempDir(), "platform_signing_key.pem")
	if err := os.WriteFile(tmpKeyPath, []byte(platPrivPEM), 0600); err != nil {
		t.Fatal(err)
	}
	_ = os.Setenv("FIZZPAY_API_SIGNING_KEY", tmpKeyPath)

	dsn := fmt.Sprintf("root:@tcp(127.0.0.1:3306)/%s?charset=utf8mb4&parseTime=True&loc=UTC", testDBName)
	db, err := gorm.Open(gormmysql.Open(dsn), &gorm.Config{
		Logger: logger.Default.LogMode(logger.Silent),
	})
	if err != nil {
		t.Fatalf("connect test db %s: %v", testDBName, err)
	}

	// 2. 启动本地 Mock Gate Pay 上游服务器（完整校验 Gate HMAC-SHA512 签名 + ClientID）
	gateClientID := "GATE-E2E-CLIENT-01"
	gateSecret := "gate-e2e-secret-hmac-key-999"
	var gateMu sync.Mutex
	failNextWithdraw := false
	addressOrderStatus := "PENDING"
	transferOrderStatus := "PROCESSING"
	refundQueryStatus := "SUCCESS"
	gateCalls := map[string]int{}

	gateSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		if gotCID := r.Header.Get(gpsign.HeaderGatePayClientId); gotCID != gateClientID {
			w.WriteHeader(http.StatusUnauthorized)
			_, _ = w.Write([]byte(`{"status":"FAIL","code":"400005","errorMessage":"INVALID_CLIENT_ID"}`))
			return
		}
		ts := r.Header.Get(gpsign.HeaderGatePayTimestamp)
		nonce := r.Header.Get(gpsign.HeaderGatePayNonce)
		sig := r.Header.Get(gpsign.HeaderGatePaySignature)
		expect := gpsign.VerifySignature(ts, nonce, string(raw), gateSecret)
		if !strings.EqualFold(sig, expect) {
			w.WriteHeader(http.StatusUnauthorized)
			_, _ = w.Write([]byte(`{"status":"FAIL","code":"400006","errorMessage":"INVALID_SIGNATURE"}`))
			return
		}

		gateMu.Lock()
		gateCalls[r.URL.Path]++
		shouldFailWD := failNextWithdraw
		failNextWithdraw = false
		addrSt := addressOrderStatus
		trSt := transferOrderStatus
		rfSt := refundQueryStatus
		gateMu.Unlock()

		w.Header().Set("Content-Type", "application/json")
		expMs := time.Now().Add(30 * time.Minute).UnixMilli()
		switch r.URL.Path {
		case "/v1/pay/checkout/order":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"prepayId":   "GP-CK-" + fmt.Sprint(req["merchantTradeNo"]),
					"expireTime": expMs,
					"location":   "https://pay.gate.mock/checkout/" + fmt.Sprint(req["merchantTradeNo"]),
					"qrContent":  "gatepay://qr/" + fmt.Sprint(req["merchantTradeNo"]),
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/address/create":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"prepayId":   "GP-ADDR-" + fmt.Sprint(req["merchantTradeNo"]),
					"expireTime": expMs,
					"chain": map[string]any{
						"chain_type":   fmt.Sprint(req["chain"]),
						"address":      "TMockChainAddress999888777666555",
						"fullCurrType": "USDT_TRC20",
					},
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/address/query":
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"prepayId":        r.URL.Query().Get("prepayId"),
					"merchantTradeNo": r.URL.Query().Get("merchantTradeNo"),
					"transactionId":   "TX-ADDR-777",
					"status":          addrSt,
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/transactions/native":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"prepayId":   "GP-QR-" + fmt.Sprint(req["merchantTradeNo"]),
					"expireTime": expMs,
					"qrContent":  "gatepay://native/" + fmt.Sprint(req["merchantTradeNo"]),
					"location":   "https://pay.gate.mock/native/" + fmt.Sprint(req["merchantTradeNo"]),
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/order/query":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"prepayId":        req["prepayId"],
					"merchantTradeNo": req["merchantTradeNo"],
					"status":          "PENDING",
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/order/close":
			_, _ = w.Write([]byte(`{"status":"SUCCESS","code":"000000","data":{"result":"SUCCESS"}}`))
		case "/v2/standard/order/refund":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"refundRequestId": req["refundRequestId"],
					"refundGateId":    "GR-" + fmt.Sprint(req["refundRequestId"]),
					"prepayId":        req["prepayId"],
					"refundAmount":    req["refundAmount"],
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v2/pay/refund/details":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"refundRequestId": req["refundRequestId"],
					"gateRefundId":    "GR-" + fmt.Sprint(req["refundRequestId"]),
					"status":          rfSt,
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/withdraw":
			if shouldFailWD {
				_, _ = w.Write([]byte(`{"status":"FAIL","code":"500100","errorMessage":"UPSTREAM_INSUFFICIENT_LIQUIDITY"}`))
				return
			}
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data":   map[string]any{"batch_id": "GWD-" + fmt.Sprint(req["batch_id"])},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/withdraw/query":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"batch_id": req["batch_id"],
					"status":   "PROCESSING",
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/batch/transfer":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"merchant_batch_no": req["merchant_batch_no"],
					"batch_id":          "GTR-" + fmt.Sprint(req["merchant_batch_no"]),
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		case "/v1/pay/batch/transfer/query":
			var req map[string]any
			_ = json.Unmarshal(raw, &req)
			resp := map[string]any{
				"status": "SUCCESS",
				"code":   "000000",
				"data": map[string]any{
					"batch_id":          req["batch_id"],
					"merchant_batch_no": req["merchant_batch_no"],
					"status":            trSt,
					"orders_list": []map[string]any{
						{"receiver_id": 123456, "amount": "5", "status": trSt, "transaction_id": "TX-UID-888"},
					},
				},
			}
			_ = json.NewEncoder(w).Encode(resp)
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer gateSrv.Close()

	// 3. 启动本地商户 Webhook 接收服务器（验证 HMAC-SHA256 签名）
	webhookSecret := "merchant-wh-secret-e2e-2026"
	var whMu sync.Mutex
	receivedWebhooks := map[string]map[string]any{}
	whSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		sig := r.Header.Get("X-Finconnectx-Signature")
		mac := hmac.New(sha256.New, []byte(webhookSecret))
		mac.Write(raw)
		expect := hex.EncodeToString(mac.Sum(nil))
		if !hmac.Equal([]byte(sig), []byte(expect)) {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		var ev map[string]any
		_ = json.Unmarshal(raw, &ev)
		whMu.Lock()
		receivedWebhooks[fmt.Sprint(ev["type"])] = ev
		whMu.Unlock()
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte(`{"ok":true}`))
	}))
	defer whSrv.Close()

	waitWebhook := func(evType string) map[string]any {
		deadline := time.Now().Add(3 * time.Second)
		for time.Now().Before(deadline) {
			whMu.Lock()
			ev, ok := receivedWebhooks[evType]
			whMu.Unlock()
			if ok {
				return ev
			}
			time.Sleep(25 * time.Millisecond)
		}
		t.Fatalf("timeout waiting for webhook event %s", evType)
		return nil
	}

	// 4. 在临时测试库写入测试商户、方案、支付方式、Gate/Mock渠道、费率、三套凭证（双开/仅收款/仅出款）
	mustExec := func(sql string, args ...any) {
		t.Helper()
		if err := db.Exec(sql, args...).Error; err != nil {
			t.Fatalf("exec %q failed: %v", sql, err)
		}
	}
	mustExec(`INSERT INTO team_shop(id, code, name) VALUES(1, 'M-E2E00001', 'E2E Merchant')`)
	mustExec(`INSERT INTO fizzpay_shop_settings(shop_id, credentials_enabled, currencies) VALUES(1, 1, '["USDT","CNY"]')`)
	mustExec(`INSERT INTO fizzpay_checkout_brand(shop_id, display_name, color, locale) VALUES(1, 'E2E Brand', '#196e5c', 'zh-CN')`)
	mustExec(`INSERT INTO fizzpay_upstream_platform(provider, api_base_url, upstream_env, callback_url) VALUES('gate', ?, 'sandbox', 'https://216.236.43.172/api/v1/callbacks/gatepay') ON DUPLICATE KEY UPDATE api_base_url=VALUES(api_base_url)`, gateSrv.URL)

	// 支付方式：gatepay(PAYIN), mock(PAYIN), gatepayout(PAYOUT)
	mustExec(`INSERT INTO fizzpay_payment_method(id, code, kind, category, name, flows, default_flow, countries, currencies, required_fields, documents, active, sort_order)
VALUES
  (1, 'gatepay', 'PAYIN', 'crypto', 'GatePay', '["hosted_checkout","payment_info"]', 'hosted_checkout', '[]', '["USDT","CNY"]', '[]', '[]', 1, 1),
  (2, 'mock', 'PAYIN', 'developer', 'MockPay', '["dev_mock"]', 'dev_mock', '[]', '["USDT","CNY"]', '[]', '[]', 1, 2),
  (3, 'gatepayout', 'PAYOUT', 'crypto', 'GatePayout', '["payout"]', 'payout', '[]', '["USDT"]', '[]', '[]', 1, 3)`)

	mustExec(`INSERT INTO fizzpay_plan(id, code, name, description) VALUES(1, 'plan-e2e', 'E2E Plan', 'E2E')`)
	mustExec(`INSERT INTO fizzpay_plan_shop(plan_id, shop_id) VALUES(1, 1)`)
	mustExec(`INSERT INTO fizzpay_plan_method(plan_id, method_id) VALUES(1, 1), (1, 2), (1, 3)`)

	mustExec(`INSERT INTO fizzpay_upstream_adapter(id, code, display_name, provider_family, kind, runtimes, capabilities, credential_profile, state, sort_order) VALUES
  (1, 'gate.openplatform.v1', 'GatePay', 'gate', 'BOTH', 'go,php', '[]', 'gate_openplatform', 'ACTIVE', 20)
ON DUPLICATE KEY UPDATE code=VALUES(code)`)

	// 渠道：id=1 gate (指向本地 mock gateSrv), id=2 mock（无 adapter 登记，走 legacy provider）
	mustExec(`INSERT INTO fizzpay_channel(id, code, name, provider, upstream_adapter_id, state, allocation, priority, weight, public_client, encrypted_secret, api_base_url, upstream_env, required_fields, documents)
VALUES
  (1, 'ch-gate-e2e', 'Gate E2E', 'gate', 1, 'ACTIVE', 'OPEN', 1, 100, ?, ?, ?, 'sandbox', '[]', '[]'),
  (2, 'ch-mock-e2e', 'Mock E2E', 'mock', NULL, 'ACTIVE', 'OPEN', 2, 100, '', NULL, '', 'sandbox', '[]', '[]')`,
		gateClientID, sealForTest(t, gateSecret), gateSrv.URL)

	mustExec(`INSERT INTO fizzpay_channel_capability(channel_id, method_id, flow, currency, country, minimum, maximum)
VALUES
  (1, 1, 'hosted_checkout', 'USDT', '', 100, 1000000),
  (1, 1, 'payment_info', 'USDT', '', 100, 1000000),
  (2, 2, 'dev_mock', 'USDT', '', 100, 1000000),
  (1, 3, 'payout', 'USDT', '', 100, 1000000)`)

	// 商户费率：gatepay USDT 150 bps + 50 minor 固定费 (10000 -> 150+50=200)；gatepayout USDT 100 bps + 20 minor
	mustExec(`INSERT INTO fizzpay_shop_fee(shop_id, method_id, channel_id, currency, bps, fixed_minor, fixed_currency, starts_at)
VALUES
  (1, 1, 1, 'USDT', 150, 50, 'USDT', UTC_TIMESTAMP() - INTERVAL 1 HOUR),
  (1, 3, 1, 'USDT', 100, 20, 'USDT', UTC_TIMESTAMP() - INTERVAL 1 HOUR)`)

	// 创建 3 套凭证：1=全能(payin+payout), 2=仅收款, 3=仅出款
	allSubs := `["payment_intent.succeeded","payment_intent.canceled","payment_intent.payment_failed","payment_intent.refund_succeeded","payout.processing","payout.succeeded","payout.failed"]`
	sealedWH := sealForTest(t, webhookSecret)
	createCred := func(id int64, pubID, keyID string, payin, payout int) (*rsa.PrivateKey, string, []byte) {
		priv, privPEM, pubPEM := genRSAKeyPair(t)
		aesKey := make([]byte, 32)
		_, _ = rand.Read(aesKey)
		// 模拟 PHP Credentials::newVersion：对 base64_encode(32字节) 做 secretbox 加密！
		aesSealed := sealForTest(t, base64.StdEncoding.EncodeToString(aesKey))
		mustExec(`INSERT INTO fizzpay_credential(id, public_id, shop_id, name, payin, payout, state, webhook_url, subscriptions, webhook_secret, webhook_tail)
VALUES(?, ?, 1, ?, ?, ?, 'ACTIVE', ?, ?, ?, '2026')`, id, pubID, "cred-"+pubID, payin, payout, whSrv.URL, allSubs, sealedWH)
		mustExec(`INSERT INTO fizzpay_key_version(credential_id, key_id, encrypted_aes, rsa_public, fingerprint, state)
VALUES(?, ?, ?, ?, ?, 'ACTIVE')`, id, keyID, aesSealed, pubPEM, strings.Repeat("a", 64))
		return priv, privPEM, aesKey
	}

	keyBoth := "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
	keyPayin := "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
	keyPayout := "cccccccccccccccccccccccccccccccc"
	privBoth, privBothPEM, aesBoth := createCred(1, strings.Repeat("1", 32), keyBoth, 1, 1)
	privPayin, _, aesPayin := createCred(2, strings.Repeat("2", 32), keyPayin, 1, 0)
	privPayout, _, aesPayout := createCred(3, strings.Repeat("3", 32), keyPayout, 0, 1)

	// 5. 启动 OpenAPI HTTP 测试服务器
	mux := http.NewServeMux()
	openapi.Register(mux, db)
	apiSrv := httptest.NewServer(mux)
	defer apiSrv.Close()

	// === CASE 1: GET /v1/platform-keys & 平台响应签名校验 ===
	t.Run("01_PlatformKeysAndResponseSignature", func(t *testing.T) {
		resp, err := http.Get(apiSrv.URL + "/v1/platform-keys")
		if err != nil {
			t.Fatal(err)
		}
		defer resp.Body.Close()
		raw, _ := io.ReadAll(resp.Body)
		if resp.StatusCode != 200 {
			t.Fatalf("expected 200, got %d: %s", resp.StatusCode, string(raw))
		}
		var out struct {
			Keys []struct {
				KeyID     string `json:"keyId"`
				Algorithm string `json:"algorithm"`
				PublicKey string `json:"publicKey"`
			} `json:"keys"`
		}
		if err := json.Unmarshal(raw, &out); err != nil || len(out.Keys) != 1 {
			t.Fatalf("unexpected platform keys: %s", string(raw))
		}
		block, _ := pem.Decode([]byte(out.Keys[0].PublicKey))
		pkAny, err := x509.ParsePKIXPublicKey(block.Bytes)
		if err != nil {
			t.Fatalf("parse platform pubkey: %v", err)
		}
		platPK := pkAny.(*rsa.PublicKey)
		// 验证响应头自带签名
		sigB64 := resp.Header.Get("X-Finconnectx-Signature")
		if sigB64 == "" || resp.Header.Get("X-Finconnectx-Platform-Key-Id") != out.Keys[0].KeyID {
			t.Fatalf("missing or mismatched platform signature headers: %+v", resp.Header)
		}
		sigBytes, _ := base64.StdEncoding.DecodeString(sigB64)
		h := sha256.Sum256(raw)
		if err := rsa.VerifyPKCS1v15(platPK, crypto.SHA256, h[:], sigBytes); err != nil {
			t.Fatalf("platform signature verify failed: %v", err)
		}
	})

	// 获取平台公钥挂载到客户端，后续每个响应都自动验签！
	var platformPK *rsa.PublicKey
	{
		r, _ := http.Get(apiSrv.URL + "/v1/platform-keys")
		b, _ := io.ReadAll(r.Body)
		_ = r.Body.Close()
		var out struct {
			Keys []struct {
				PublicKey string `json:"publicKey"`
			} `json:"keys"`
		}
		_ = json.Unmarshal(b, &out)
		blk, _ := pem.Decode([]byte(out.Keys[0].PublicKey))
		pk, _ := x509.ParsePKIXPublicKey(blk.Bytes)
		platformPK = pk.(*rsa.PublicKey)
	}

	cliBoth := &signedClient{t: t, baseURL: apiSrv.URL, merchantNo: "M-E2E00001", keyID: keyBoth, priv: privBoth, aesKey: aesBoth, platformPK: platformPK}
	cliPayin := &signedClient{t: t, baseURL: apiSrv.URL, merchantNo: "M-E2E00001", keyID: keyPayin, priv: privPayin, aesKey: aesPayin, platformPK: platformPK}
	cliPayout := &signedClient{t: t, baseURL: apiSrv.URL, merchantNo: "M-E2E00001", keyID: keyPayout, priv: privPayout, aesKey: aesPayout, platformPK: platformPK}

	// === CASE 2: 认证边界、Nonce重放、时间戳过期、权限隔离、/fizzpay/v1 前缀 ===
	t.Run("02_AuthSecurityAndScopeGuards", func(t *testing.T) {
		// 正常 /fizzpay/v1 前缀
		cliBoth.mustJSON("GET", "/fizzpay/v1/payment_capabilities?currency=USDT", nil, "", false)

		// Nonce 重放拦截
		fixedNonce := "11223344556677889900aabbccddeeff"
		resp1, _ := cliBoth.do("GET", "/v1/payment_capabilities", nil, "", false, fixedNonce, 0)
		if resp1.StatusCode != 200 {
			t.Fatalf("first nonce request failed: %d", resp1.StatusCode)
		}
		resp2, b2 := cliBoth.do("GET", "/v1/payment_capabilities", nil, "", false, fixedNonce, 0)
		if resp2.StatusCode != 401 || !strings.Contains(string(b2), "NONCE_REPLAY") {
			t.Fatalf("expected 401 NONCE_REPLAY, got %d %s", resp2.StatusCode, string(b2))
		}

		// 过期时间戳
		respOld, _ := cliBoth.do("GET", "/v1/payment_capabilities", nil, "", false, "", time.Now().Unix()-600)
		if respOld.StatusCode != 401 {
			t.Fatalf("expected 401 for expired ts, got %d", respOld.StatusCode)
		}

		// 仅收款凭证访问出款 / 对账单 -> 403
		if r, _ := cliPayin.do("GET", "/v1/payouts", nil, "", false, "", 0); r.StatusCode != 403 {
			t.Fatalf("payin-only accessing payouts expected 403, got %d", r.StatusCode)
		}
		if r, _ := cliPayin.do("GET", "/v1/statements", nil, "", false, "", 0); r.StatusCode != 403 {
			t.Fatalf("payin-only accessing statements expected 403, got %d", r.StatusCode)
		}

		// 仅出款凭证访问收款 -> 403，访问出款列表 -> 200
		if r, _ := cliPayout.do("GET", "/v1/payment_intents", nil, "", false, "", 0); r.StatusCode != 403 {
			t.Fatalf("payout-only accessing payment_intents expected 403, got %d", r.StatusCode)
		}
		if r, _ := cliPayout.do("GET", "/v1/payouts", nil, "", false, "", 0); r.StatusCode != 200 {
			t.Fatalf("payout-only accessing payouts expected 200, got %d", r.StatusCode)
		}
	})

	// === CASE 3: 支付能力过滤 ===
	t.Run("03_PaymentCapabilities", func(t *testing.T) {
		res := cliBoth.mustJSON("GET", "/v1/payment_capabilities?currency=USDT&amount=100", nil, "", false)
		data, _ := res["data"].([]any)
		if len(data) < 2 {
			t.Fatalf("expected hosted_checkout + payment_info capabilities, got %+v", res)
		}
	})

	// === CASE 4: Payers 真实 CRUD + 嵌套 document + 幂等 ===
	var createdPayerID string
	t.Run("04_PayersCRUDAndIdempotency", func(t *testing.T) {
		body := map[string]any{
			"merchantUserId": "player_88421",
			"name":           "Zhang San",
			"email":          "zhang@example.com",
			"document":       map[string]any{"type": "cpf", "value": "12345678901"},
			"metadata":       map[string]any{"vip": 3},
		}
		// 用 AES-256-GCM 密文 + 固定 Idempotency-Key
		p1 := cliBoth.mustJSON("POST", "/v1/payers", body, "idem-payer-01", true)
		createdPayerID = fmt.Sprint(p1["id"])
		if !strings.HasPrefix(createdPayerID, "PY-") || p1["documentType"] != "cpf" || p1["documentNumber"] != "12345678901" {
			t.Fatalf("unexpected payer created: %+v", p1)
		}

		// 幂等重放：相同 Key + 相同体 -> 返回相同 PY-... 且带 X-Idempotency-Replayed
		respReplay, rawReplay := cliBoth.do("POST", "/v1/payers", body, "idem-payer-01", true, "", 0)
		if respReplay.StatusCode != 200 || respReplay.Header.Get("X-Idempotency-Replayed") != "true" {
			t.Fatalf("expected idempotent replay, got %d headers=%+v body=%s", respReplay.StatusCode, respReplay.Header, string(rawReplay))
		}

		// 幂等冲突：相同 Key + 不同体 -> 409 IDEMPOTENCY_CONFLICT
		bodyDiff := map[string]any{"merchantUserId": "player_other", "name": "Other"}
		respConf, rawConf := cliBoth.do("POST", "/v1/payers", bodyDiff, "idem-payer-01", true, "", 0)
		if respConf.StatusCode != 409 || !strings.Contains(string(rawConf), "IDEMPOTENCY_CONFLICT") {
			t.Fatalf("expected 409 IDEMPOTENCY_CONFLICT, got %d %s", respConf.StatusCode, string(rawConf))
		}

		// 重复 merchantUserId（新 Key）-> 409 PAYER_ALREADY_EXISTS
		respDup, _ := cliBoth.do("POST", "/v1/payers", body, "idem-payer-02", true, "", 0)
		if respDup.StatusCode != 409 {
			t.Fatalf("expected 409 PAYER_ALREADY_EXISTS, got %d", respDup.StatusCode)
		}

		// 查询过滤 & 详情 & PATCH 更新
		list := cliBoth.mustJSON("GET", "/v1/payers?merchantUserId=player_88421", nil, "", false)
		items, _ := list["data"].([]any)
		if len(items) != 1 {
			t.Fatalf("expected 1 filtered payer, got %+v", list)
		}
		patched := cliBoth.mustJSON("PATCH", "/v1/payers/"+createdPayerID, map[string]any{
			"name":     "Zhang San Updated",
			"document": map[string]any{"type": "cpf", "value": "99999991234"},
		}, "", true)
		if patched["name"] != "Zhang San Updated" || patched["documentNumber"] != "99999991234" {
			t.Fatalf("patch payer failed: %+v", patched)
		}
		got := cliBoth.mustJSON("GET", "/v1/payers/"+createdPayerID, nil, "", false)
		if got["name"] != "Zhang San Updated" {
			t.Fatalf("get payer mismatch: %+v", got)
		}
	})

	t.Run("04b_MerchantUserBatchAndOrderByMerchantUserId", func(t *testing.T) {
		const muid = "shop_player_kyc_001"
		batch := cliBoth.mustJSON("POST", "/v1/merchant_users/batch", map[string]any{
			"users": []any{
				map[string]any{
					"merchantUserId": muid,
					"name":           "KYC User",
					"email":          "kyc@example.com",
					"document":       map[string]any{"type": "cpf", "value": "12345678901"},
				},
			},
		}, "", true)
		if int(batch["created"].(float64)) != 1 {
			t.Fatalf("batch import: %+v", batch)
		}
		mu := cliBoth.mustJSON("GET", "/v1/merchant_users/"+muid, nil, "", false)
		if mu["merchantUserId"] != muid || mu["documentType"] != "cpf" {
			t.Fatalf("get merchant user: %+v", mu)
		}
		order := cliBoth.mustJSON("POST", "/v1/payment_orders", map[string]any{
			"merchantReference": "ORD-MUID-ONLY-01",
			"merchantUserId":    muid,
			"flow":              "dev_mock",
			"amount":            map[string]any{"value": 100, "currency": "USDT"},
		}, "idem-muid-order-01", true)
		pi := fmt.Sprint(order["id"])
		if !isPlatformPayinID(pi) {
			t.Fatalf("unexpected order: %+v", order)
		}
		intentPayer := cliBoth.mustJSON("GET", "/v1/payment_intents/"+pi+"/payer", nil, "", false)
		if intentPayer["merchantUserId"] != muid {
			t.Fatalf("intent payer merchantUserId: %+v", intentPayer)
		}
		respNF, rawNF := cliBoth.do("POST", "/v1/payment_orders", map[string]any{
			"merchantReference": "ORD-MUID-MISSING",
			"merchantUserId":    "no_such_merchant_user",
			"flow":              "dev_mock",
			"amount":            map[string]any{"value": 100, "currency": "USDT"},
		}, "idem-muid-missing", true, "", 0)
		if respNF.StatusCode != 404 || !strings.Contains(string(rawNF), "MERCHANT_USER_NOT_FOUND") {
			t.Fatalf("expected 404 MERCHANT_USER_NOT_FOUND, got %d %s", respNF.StatusCode, string(rawNF))
		}
	})

	// 发送 Gate 异步回调辅助函数
	sendGateCallback := func(bizType, bizStatus string, data map[string]any, tamperSig bool) *http.Response {
		dataBytes, _ := json.Marshal(data)
		payload, _ := json.Marshal(map[string]any{
			"bizType":   bizType,
			"bizStatus": bizStatus,
			"data":      string(dataBytes),
		})
		ts := fmt.Sprintf("%d", time.Now().UnixMilli())
		nonce := "cbnonce123"
		sig := gpsign.VerifySignature(ts, nonce, string(payload), gateSecret)
		if tamperSig {
			sig = "deadbeef"
		}
		req, _ := http.NewRequest("POST", apiSrv.URL+"/api/v1/callbacks/gatepay", bytes.NewReader(payload))
		req.Header.Set("Content-Type", "application/json")
		req.Header.Set(gpsign.HeaderGatePayTimestamp, ts)
		req.Header.Set(gpsign.HeaderGatePayNonce, nonce)
		req.Header.Set(gpsign.HeaderGatePaySignature, sig)
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		return resp
	}

	// === CASE 5: Gate Pay 托管收银台下单 + 计费 + 付款人绑定 + Gate回调入账 + 商户Webhook ===
	var gateCheckoutPI string
	t.Run("05_GateHostedCheckoutCallbackReserveAndWebhook", func(t *testing.T) {
		order := cliBoth.mustJSON("POST", "/v1/payment_orders", map[string]any{
			"merchantReference": "ORD-GATE-CK-01",
			"merchantUserId":    "player_88421",
			"flow":              "hosted_checkout",
			"amount":            map[string]any{"value": 100, "currency": "USDT"},
			"successUrl":        "https://merchant.example.com/ok",
			"cancelUrl":         "https://merchant.example.com/cancel",
			"goods":             map[string]any{"goodsName": "VIP Pack"},
		}, "idem-order-ck-01", true)

		gateCheckoutPI = fmt.Sprint(order["id"])
		gateChannelReq := e2eChannelRequestRef(t, db, gateCheckoutPI)
		if !isPlatformPayinID(gateCheckoutPI) || order["fee"].(float64) != 2 || !strings.Contains(fmt.Sprint(order["checkoutUrl"]), gateChannelReq) {
			t.Fatalf("unexpected checkout order: %+v", order)
		}

		// 检查订单绑定付款人
		intentPayer := cliBoth.mustJSON("GET", "/v1/payment_intents/"+gateCheckoutPI+"/payer", nil, "", false)
		if intentPayer["payerId"] != createdPayerID || intentPayer["documentLast4"] != "1234" {
			t.Fatalf("unexpected intent payer: %+v", intentPayer)
		}

		// 篡改 Gate 回调签名 -> 401
		badResp := sendGateCallback("PAY", "PAY_SUCCESS", map[string]any{"merchantTradeNo": "ORD-GATE-CK-01"}, true)
		_ = badResp.Body.Close()
		if badResp.StatusCode != 401 {
			t.Fatalf("tampered gate callback expected 401, got %d", badResp.StatusCode)
		}

		// 正常 Gate 支付成功回调
		okResp := sendGateCallback("PAY", "PAY_SUCCESS", map[string]any{
			"merchantTradeNo": gateChannelReq,
			"prepayId":        "GP-CK-" + gateChannelReq,
			"txHash":          "0xhash10000",
		}, false)
		okRaw, _ := io.ReadAll(okResp.Body)
		_ = okResp.Body.Close()
		if okResp.StatusCode != 200 || !strings.Contains(string(okRaw), `"respCode":"SUCCESS"`) {
			t.Fatalf("gate callback failed: %d %s", okResp.StatusCode, string(okRaw))
		}

		// 重复发送同一回调 -> 幂等不重复入账
		dupResp := sendGateCallback("PAY", "PAY_SUCCESS", map[string]any{"merchantTradeNo": gateChannelReq}, false)
		_ = dupResp.Body.Close()

		// 验证订单状态 & 余额：amount=100, fee=2 -> available=9800
		got := cliBoth.mustJSON("GET", "/v1/payment_intents/"+gateCheckoutPI, nil, "", false)
		if got["status"] != "succeeded" || got["captured"].(float64) != 100 {
			t.Fatalf("order not settled: %+v", got)
		}
		var available int64
		db.Raw(`SELECT available FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&available)
		if available != 9800 {
			t.Fatalf("balance mismatch: expected avail=9800, got %d", available)
		}

		// 验证商户 Webhook 已真实送达并验签通过
		ev := waitWebhook("payment_intent.succeeded")
		if ev["type"] != "payment_intent.succeeded" {
			t.Fatalf("unexpected webhook: %+v", ev)
		}
		time.Sleep(100 * time.Millisecond)
		var whState string
		db.Raw(`SELECT state FROM fizzpay_webhook_event WHERE event_type='payment_intent.succeeded' ORDER BY id DESC LIMIT 1`).Scan(&whState)
		if whState != "DELIVERED" {
			t.Fatalf("expected webhook DELIVERED, got %s", whState)
		}
	})

	// === CASE 6: Gate Pay payment_info (Web3 地址支付 + 主动查单入账) & Native 扫码支付 & 主动取消 ===
	t.Run("06_GatePaymentInfoAddressAndNativeAndCancel", func(t *testing.T) {
		// 6A: Web3 地址收款 (payment_info + chain)
		addrOrder := cliBoth.mustJSON("POST", "/v1/payment_orders", map[string]any{
			"merchantReference": "ORD-GATE-ADDR-01",
			"flow":              "payment_info",
			"chain":             "TRX",
			"amount":            map[string]any{"value": 50, "currency": "USDT"},
		}, "", true)
		addrPI := fmt.Sprint(addrOrder["id"])
		piObj, _ := addrOrder["paymentInfo"].(map[string]any)
		if piObj["type"] != "address" || piObj["address"] != "TMockChainAddress999888777666555" {
			t.Fatalf("unexpected address paymentInfo: %+v", addrOrder)
		}

		// 模拟上游地址单已付款，然后调 GET 查单自动触发同步入账
		gateMu.Lock()
		addressOrderStatus = "PAID"
		gateMu.Unlock()
		synced := cliBoth.mustJSON("GET", "/v1/payment_intents/"+addrPI, nil, "", false)
		if synced["status"] != "succeeded" || synced["captured"].(float64) != 50 {
			t.Fatalf("address query sync failed: %+v", synced)
		}

		// 对已成功订单尝试取消 -> 409 ORDER_ALREADY_SUCCEEDED
		respCancelPaid, _ := cliBoth.do("POST", "/v1/payment_intents/"+addrPI+"/cancel", map[string]any{}, "", true, "", 0)
		if respCancelPaid.StatusCode != 409 {
			t.Fatalf("cancel paid order expected 409, got %d", respCancelPaid.StatusCode)
		}

		// 6B: Native 扫码收款 (payment_info 无 chain) + 主动取消调 Gate CloseOrder
		qrOrder := cliBoth.mustJSON("POST", "/v1/payment_orders", map[string]any{
			"merchantReference": "ORD-GATE-QR-01",
			"flow":              "payment_info",
			"amount":            map[string]any{"value": 2000, "currency": "USDT"},
		}, "", true)
		qrPI := fmt.Sprint(qrOrder["id"])
		qrInfo, _ := qrOrder["paymentInfo"].(map[string]any)
		qrChannelReq := e2eChannelRequestRef(t, db, qrPI)
		if qrInfo["type"] != "qr" || !strings.Contains(fmt.Sprint(qrInfo["qrContent"]), qrChannelReq) {
			t.Fatalf("unexpected native qr paymentInfo: %+v", qrOrder)
		}

		canceled := cliBoth.mustJSON("POST", "/v1/payment_intents/"+qrPI+"/cancel", map[string]any{"reason": "buyer_timeout"}, "", true)
		if canceled["status"] != "canceled" {
			t.Fatalf("cancel order failed: %+v", canceled)
		}
		waitWebhook("payment_intent.canceled")

		// 验证列表状态过滤
		listSucc := cliBoth.mustJSON("GET", "/v1/payment_intents?status=succeeded&limit=1", nil, "", false)
		if listSucc["hasMore"] != true || fmt.Sprint(listSucc["nextCursor"]) == "" {
			t.Fatalf("expected pagination hasMore=true, got %+v", listSucc)
		}
	})

	// === CASE 7: 退款全链路（成功同步 + 回调失败自动冲正 + 超额拦截） ===
	t.Run("07_RefundsSyncAndFailureRevert", func(t *testing.T) {
		var availBefore int64
		db.Raw(`SELECT available FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&availBefore)

		// 7A: 发起 3000 部分退款 -> 调 Gate /v2/standard/order/refund
		rf1 := cliBoth.mustJSON("POST", "/v1/payment_intents/"+gateCheckoutPI+"/refunds", map[string]any{
			"amount": 30,
			"reason":      "partial_refund_1",
		}, "", true)
		rf1ID := fmt.Sprint(rf1["id"])
		if !isPlatformRefundID(rf1ID) || rf1["status"] != "processing" {
			t.Fatalf("unexpected refund 1: %+v", rf1)
		}
		if _, hasUpstream := rf1["upstreamReference"]; hasUpstream {
			t.Fatalf("merchant refund must not expose upstreamReference: %+v", rf1)
		}
		waitWebhook("payment_intent.refund_succeeded")

		// 查询单笔退款 -> 自动调 Gate QueryRefundV2 同步为 succeeded
		rf1Detail := cliBoth.mustJSON("GET", "/v1/refunds/"+rf1ID, nil, "", false)
		if rf1Detail["status"] != "succeeded" || rf1Detail["paymentIntentId"] != gateCheckoutPI {
			t.Fatalf("refund query sync failed: %+v", rf1Detail)
		}

		// 7B: 发起第二笔 2000 部分退款，随后收到 Gate 退款失败回调 -> 验证自动冲正余额与 refunded！
		rf2 := cliBoth.mustJSON("POST", "/v1/payment_intents/"+gateCheckoutPI+"/refunds", map[string]any{
			"amount": 20,
			"reason":      "partial_refund_2_fail",
		}, "", true)
		rf2ID := fmt.Sprint(rf2["id"])
		failCb := sendGateCallback("REFUND", "REFUND_FAIL", map[string]any{
			"refundRequestId": rf2ID,
			"refundGateId":    "GR-" + rf2ID,
			"status":          "FAILED",
		}, false)
		_ = failCb.Body.Close()

		rf2After := cliBoth.mustJSON("GET", "/v1/refunds/"+rf2ID, nil, "", false)
		if rf2After["status"] != "failed" {
			t.Fatalf("expected refund 2 failed after callback, got %+v", rf2After)
		}
		var availAfter int64
		db.Raw(`SELECT available FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&availAfter)
		if availAfter != availBefore-3000 {
			t.Fatalf("expected available=%d after rf1(-3000) & rf2 reverted, got %d", availBefore-3000, availAfter)
		}

		// 7C: 超额退款拦截 (100 - 30 = 70 剩余，退 70.01 应报 400)
		respOver, rawOver := cliBoth.do("POST", "/v1/payment_intents/"+gateCheckoutPI+"/refunds", map[string]any{
			"amount": 70.01,
			"reason":      "too_much",
		}, "", true, "", 0)
		if respOver.StatusCode != 400 || !strings.Contains(string(rawOver), "REFUND_EXCEEDS_CAPTURED") {
			t.Fatalf("expected 400 REFUND_EXCEEDS_CAPTURED, got %d %s", respOver.StatusCode, string(rawOver))
		}

		// 列表校验
		rfList := cliBoth.mustJSON("GET", "/v1/payment_intents/"+gateCheckoutPI+"/refunds", nil, "", false)
		if len(rfList["data"].([]any)) != 2 {
			t.Fatalf("expected 2 refunds in list, got %+v", rfList)
		}
	})

	// === CASE 8: 出款全链路（链上提现 + 回调成功 / Gate UID 转账 + 查单成功 / 上游失败自动解冻 / 余额不足拦截） ===
	var payoutOnchainID string
	t.Run("08_PayoutsOnchainGateUIDFailureRollbackAndInsufficientBalance", func(t *testing.T) {
		var availStart int64
		db.Raw(`SELECT available FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&availStart)

		// 8A: 链上提现 1000 (fee = 100bps*1000 + 20 = 30 -> 冻结 1030)
		po := cliBoth.mustJSON("POST", "/v1/payouts", map[string]any{
			"merchantOrderNo": "WD-ONCHAIN-01",
			"amount":          map[string]any{"value": 1000, "currency": "USDT"},
			"beneficiary": map[string]any{
				"type":    "onchain",
				"chain":   "TRX",
				"address": "TReceiverWallet1234567890",
				"name":    "Alice",
			},
			"description": "E2E onchain withdraw",
		}, "", true)
		payoutOnchainID = fmt.Sprint(po["id"])
		if !isPlatformPayoutID(payoutOnchainID) || po["status"] != "processing" || po["fee"].(float64) != 0.3 {
			t.Fatalf("unexpected payout: %+v", po)
		}
		waitWebhook("payout.processing")

		// 验证资金已冻结
		var balMid struct{ Available, Frozen int64 }
		db.Raw(`SELECT available, frozen FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&balMid)
		if balMid.Available != availStart-1030 || balMid.Frozen != 1030 {
			t.Fatalf("expected freeze 1030, got %+v (start=%d)", balMid, availStart)
		}

		// 查询收款方真实信息
		ben := cliBoth.mustJSON("GET", "/v1/payouts/"+payoutOnchainID+"/beneficiary", nil, "", false)
		if ben["address"] != "TReceiverWallet1234567890" || ben["chain"] != "TRX" {
			t.Fatalf("unexpected beneficiary: %+v", ben)
		}

		// Gate 提现成功回调 -> 解冻扣账 + txHash + payout.succeeded
		cbResp := sendGateCallback("WITHDRAW", "WITHDRAW_SUCCESS", map[string]any{
			"batch_id":             "GWD-" + payoutOnchainID,
			"merchant_withdraw_id": payoutOnchainID,
			"tx_id":                "0xwdtx999",
		}, false)
		_ = cbResp.Body.Close()

		poSettled := cliBoth.mustJSON("GET", "/v1/payouts/"+payoutOnchainID, nil, "", false)
		if poSettled["status"] != "succeeded" || poSettled["txHash"] != "0xwdtx999" {
			t.Fatalf("payout not settled: %+v", poSettled)
		}
		waitWebhook("payout.succeeded")
		db.Raw(`SELECT available, frozen FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&balMid)
		if balMid.Frozen != 0 || balMid.Available != availStart-1030 {
			t.Fatalf("after payout settle expected frozen=0 avail=%d, got %+v", availStart-1030, balMid)
		}

		// 8B: Gate UID 站内转账 500 (fee = 5 + 20 = 25) + 查单自动同步成功
		poUID := cliBoth.mustJSON("POST", "/v1/payouts", map[string]any{
			"merchantOrderNo": "WD-UID-01",
			"amount":          map[string]any{"value": 500, "currency": "USDT"},
			"beneficiary": map[string]any{
				"type":    "gate_uid",
				"gateUid": 123456,
				"name":    "Gate User",
			},
		}, "", true)
		uidPOID := fmt.Sprint(poUID["id"])
		gateMu.Lock()
		transferOrderStatus = "SUCCESS"
		gateMu.Unlock()
		poUIDSynced := cliBoth.mustJSON("GET", "/v1/payouts/"+uidPOID, nil, "", false)
		if poUIDSynced["status"] != "succeeded" || poUIDSynced["txHash"] != "TX-UID-888" {
			t.Fatalf("gate_uid payout sync failed: %+v", poUIDSynced)
		}

		// 8C: 上游提现失败 -> 验证自动解冻退回 available！
		var availBeforeFail int64
		db.Raw(`SELECT available FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&availBeforeFail)
		gateMu.Lock()
		failNextWithdraw = true
		gateMu.Unlock()
		respFailWD, _ := cliBoth.do("POST", "/v1/payouts", map[string]any{
			"merchantOrderNo": "WD-FAIL-01",
			"amount":          map[string]any{"value": 500, "currency": "USDT"},
			"beneficiary":     map[string]any{"type": "onchain", "chain": "TRX", "address": "TFailWallet"},
		}, "", true, "", 0)
		if respFailWD.StatusCode != 502 {
			t.Fatalf("expected 502 on upstream withdraw failure, got %d", respFailWD.StatusCode)
		}
		var balAfterFail struct{ Available, Frozen int64 }
		db.Raw(`SELECT available, frozen FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&balAfterFail)
		if balAfterFail.Available != availBeforeFail || balAfterFail.Frozen != 0 {
			t.Fatalf("failed payout did not rollback freeze! before=%d after=%+v", availBeforeFail, balAfterFail)
		}

		// 8D: 余额不足拦截 -> 422 INSUFFICIENT_BALANCE
		respInsuff, rawInsuff := cliBoth.do("POST", "/v1/payouts", map[string]any{
			"merchantOrderNo": "WD-TOO-BIG",
			"amount":          map[string]any{"value": 99999999, "currency": "USDT"},
			"beneficiary":     map[string]any{"type": "onchain", "chain": "TRX", "address": "TBigWallet"},
		}, "", true, "", 0)
		if respInsuff.StatusCode != 422 || !strings.Contains(string(rawInsuff), "INSUFFICIENT_BALANCE") {
			t.Fatalf("expected 422 INSUFFICIENT_BALANCE, got %d %s", respInsuff.StatusCode, string(rawInsuff))
		}

		// 8E: 出款列表分页
		poList := cliBoth.mustJSON("GET", "/v1/payouts?limit=2", nil, "", false)
		if len(poList["data"].([]any)) != 2 || poList["hasMore"] != true {
			t.Fatalf("unexpected payout list: %+v", poList)
		}
	})

	// === CASE 9: Mock 收银台 HTML 完整流程 ===
	t.Run("09_MockCheckoutPageEndToEnd", func(t *testing.T) {
		mockOrd := cliBoth.mustJSON("POST", "/v1/payment_orders", map[string]any{
			"merchantReference":  "ORD-MOCK-01",
			"paymentMethodTypes": []string{"mock"},
			"amount":             map[string]any{"value": 1000, "currency": "USDT"},
			"successUrl":         "https://merchant.example.com/ok",
			"cancelUrl":          "https://merchant.example.com/cancel",
		}, "", true)
		token := fmt.Sprint(mockOrd["sessionId"])
		mockPI := fmt.Sprint(mockOrd["id"])
		if len(token) != 48 {
			t.Fatalf("invalid mock token: %+v", mockOrd)
		}
		var csrf string
		db.Raw(`SELECT submitted_csrf FROM fizzpay_checkout_session WHERE token=?`, token).Scan(&csrf)

		noRedirect := &http.Client{CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
		// 打开页面
		pg, err := noRedirect.Get(apiSrv.URL + "/fizzpay/checkout/index.html?token=" + token)
		if err != nil || pg.StatusCode != 200 {
			t.Fatalf("open checkout page failed: %v %v", err, pg)
		}
		_ = pg.Body.Close()

		// confirm -> settle
		for _, act := range []string{"confirm", "settle"} {
			r, err := noRedirect.PostForm(apiSrv.URL+"/fizzpay/checkout/index.html?token="+token, map[string][]string{
				"csrf":   {csrf},
				"action": {act},
			})
			if err != nil || r.StatusCode != http.StatusSeeOther {
				t.Fatalf("checkout action %s failed: %v %v", act, err, r)
			}
			_ = r.Body.Close()
		}
		settled := cliBoth.mustJSON("GET", "/v1/payment_intents/"+mockPI, nil, "", false)
		if settled["status"] != "succeeded" {
			t.Fatalf("mock order not settled: %+v", settled)
		}
	})

	// === CASE 10: 争议列表 / 详情 / 接受 ===
	t.Run("10_DisputesFlow", func(t *testing.T) {
		var orderID int64
		db.Raw(`SELECT id FROM fizzpay_order WHERE trade_no=?`, gateCheckoutPI).Scan(&orderID)
		mustExec(`INSERT INTO fizzpay_dispute(order_id, provider, provider_ref, amount, fee, reason_code, evidence_due, note, state) VALUES(?, 'gate', 'DP-E2E-001', 500, 0, 'fraud', UTC_TIMESTAMP()+INTERVAL 7 DAY, 'e2e', 'OPEN')`, orderID)

		list := cliBoth.mustJSON("GET", "/v1/disputes", nil, "", false)
		if len(list["data"].([]any)) != 1 {
			t.Fatalf("expected 1 dispute: %+v", list)
		}
		detail := cliBoth.mustJSON("GET", "/v1/disputes/DP-E2E-001", nil, "", false)
		if detail["status"] != "open" {
			t.Fatalf("unexpected dispute detail: %+v", detail)
		}
		acc := cliBoth.mustJSON("POST", "/v1/disputes/DP-E2E-001/accept", map[string]any{}, "", true)
		if acc["status"] != "accepted" && acc["status"] != "lost" {
			t.Fatalf("accept dispute failed: %+v", acc)
		}
		// 重复接受 -> 404
		if r, _ := cliBoth.do("POST", "/v1/disputes/DP-E2E-001/accept", map[string]any{}, "", true, "", 0); r.StatusCode != 404 {
			t.Fatalf("duplicate accept expected 404, got %d", r.StatusCode)
		}
	})

	// === CASE 11: 对账单生成、按 USDT 查询、版本详情、UTF-8 BOM CSV 导出 ===
	t.Run("11_StatementsAndCSV", func(t *testing.T) {
		today := time.Now().UTC().Format("2006-01-02")
		stmt := cliBoth.mustJSON("POST", "/v1/statements", map[string]any{
			"currency": "USDT",
			"cycle":    "DAILY",
			"start":    today,
			"end":      today,
		}, "", true)
		stmtID := int64(stmt["id"].(float64))
		dataObj := stmt["data"].(map[string]any)
		totals := dataObj["totals"].(map[string]any)
		availTot := totals["available"].(map[string]any)

		var dbAvail int64
		db.Raw(`SELECT available FROM fizzpay_balance WHERE shop_id=1 AND currency='USDT'`).Scan(&dbAvail)
		expectedClosing := float64(dbAvail) / 100
		if availTot["closing"].(float64) != expectedClosing || availTot["consistent"] != true {
			t.Fatalf("statement closing (%v) != db available major (%v) or inconsistent: %+v", availTot["closing"], expectedClosing, availTot)
		}

		// 按 4 字符币种 USDT 查询
		byCur := cliBoth.mustJSON("GET", "/v1/statements/USDT", nil, "", false)
		if len(byCur["data"].([]any)) != 1 {
			t.Fatalf("expected 1 USDT statement, got %+v", byCur)
		}

		// 查询版本详情
		ver := cliBoth.mustJSON("GET", fmt.Sprintf("/v1/statements/version/%d", stmtID), nil, "", false)
		if ver["currency"] != "USDT" {
			t.Fatalf("unexpected statement version: %+v", ver)
		}

		// 导出 CSV（验证 BOM + 内容 + 响应签名）
		csvResp, csvBytes := cliBoth.do("GET", fmt.Sprintf("/v1/statements/version/%d/csv", stmtID), nil, "", false, "", 0)
		if csvResp.StatusCode != 200 || !strings.HasPrefix(string(csvBytes), "\xEF\xBB\xBF") || !strings.Contains(string(csvBytes), gateCheckoutPI) {
			t.Fatalf("csv export invalid: status=%d len=%d preview=%q", csvResp.StatusCode, len(csvBytes), string(csvBytes[:min(120, len(csvBytes))]))
		}
	})

	// === CASE 12: PHP SandboxApiDebugger::execute 跨语言实测全部 catalog 接口 ===
	t.Run("12_PHPSandboxDebuggerCrossLanguageCatalog", func(t *testing.T) {
		if _, err := exec.LookPath("php"); err != nil {
			t.Skip("php binary not available")
		}
		// 准备一条新的 OPEN 争议供 PHP 测试 accept
		var ordID int64
		db.Raw(`SELECT id FROM fizzpay_order WHERE trade_no=?`, gateCheckoutPI).Scan(&ordID)
		mustExec(`INSERT INTO fizzpay_dispute(order_id, provider, provider_ref, amount, fee, reason_code, evidence_due, note, state) VALUES(?, 'gate', 'DP-PHP-001', 100, 0, 'fraud', UTC_TIMESTAMP()+INTERVAL 7 DAY, 'php-e2e', 'OPEN')`, ordID)

		var stmtID int64
		db.Raw(`SELECT id FROM fizzpay_statement WHERE shop_id=1 ORDER BY id DESC LIMIT 1`).Scan(&stmtID)
		var refundID string
		db.Raw(`SELECT reference FROM fizzpay_refund ORDER BY id ASC LIMIT 1`).Scan(&refundID)

		phpArgs := map[string]any{
			"base_url":    apiSrv.URL,
			"merchant_no": "M-E2E00001",
			"key_id":      keyBoth,
			"aes_key":     base64.StdEncoding.EncodeToString(aesBoth),
			"rsa_private": privBothPEM,
			"paid_pi":     gateCheckoutPI,
			"refund_id":   refundID,
			"payout_id":   payoutOnchainID,
			"stmt_id":     fmt.Sprintf("%d", stmtID),
			"today":       time.Now().UTC().Format("2006-01-02"),
		}
		phpArgsJSON, _ := json.Marshal(phpArgs)

		phpScript := `
require 'front/web-pc/app/fizzpay/service/Money.php';
require 'front/web-pc/app/fizzpay/service/SandboxApiDebugger.php';
use app\fizzpay\service\SandboxApiDebugger;

$cfg = json_decode(file_get_contents('php://stdin'), true);
$run = function(string $epId, array $pathParams = [], array $queryParams = [], ?array $body = null, string $bodyMode = 'aes') use ($cfg): array {
    $in = [
        'endpoint_id' => $epId,
        'base_url' => $cfg['base_url'],
        'path_params' => $pathParams,
        'query_params' => $queryParams,
        'body_mode' => $bodyMode,
        'aes_key' => $cfg['aes_key'],
        'rsa_private' => $cfg['rsa_private'],
    ];
    if ($body !== null) {
        $in['body'] = json_encode($body === [] ? new stdClass() : $body, JSON_UNESCAPED_SLASHES);
    }
    $res = SandboxApiDebugger::execute($in, $cfg['merchant_no'], $cfg['key_id'], true, true);
    if (!$res['ok']) {
        fwrite(STDERR, "FAILED {$epId}: status={$res['httpStatus']} err={$res['error']} body=" . ($res['response']['rawBody'] ?? '') . "\n");
        exit(1);
    }
    return $res;
};

// 1. platform_keys
$run('platform_keys');
// 2. payment_capabilities
$run('payment_capabilities', [], ['currency' => 'USDT', 'amount' => '1000']);
// 3-6. payers CRUD (AES-256-GCM + RSA-SHA256)
$p = $run('payers_create', [], [], ['merchantUserId' => 'php_player_01', 'name' => 'PHP User', 'email' => 'php@example.com', 'document' => ['type' => 'id', 'value' => '88889999']]);
$payerId = $p['response']['json']['id'];
$run('payers_list', [], ['merchantUserId' => 'php_player_01']);
$run('payers_get', ['id' => $payerId]);
$run('payers_patch', ['id' => $payerId], [], ['name' => 'PHP User V2']);
// 7-11. payment_orders & payment_intents (hosted_checkout + cancel)
$ord = $run('payment_orders_create', [], [], [
    'merchantReference' => 'PHP-ORD-001',
    'merchantUserId' => 'php_player_01',
    'flow' => 'hosted_checkout',
    'amount' => ['value' => 1000, 'currency' => 'USDT'],
    'successUrl' => 'https://merchant.example.com/ok',
    'cancelUrl' => 'https://merchant.example.com/cancel',
]);
$newPi = $ord['response']['json']['id'];
$run('payment_intents_list', [], ['limit' => '10']);
$run('payment_intents_get', ['id' => $newPi]);
$run('payment_intents_payer', ['id' => $newPi]);
$run('payment_intents_cancel', ['id' => $newPi], [], []);
// 12-14. refunds (on settled gateCheckoutPI)
$rf = $run('payment_intents_refunds_create', ['id' => $cfg['paid_pi']], [], ['amount' => 1, 'reason' => 'php_debug_refund']);
$run('payment_intents_refunds_list', ['id' => $cfg['paid_pi']]);
$run('refunds_get', ['id' => $rf['response']['json']['id']]);
// 15-17. disputes
$run('disputes_list');
$run('disputes_get', ['id' => 'DP-PHP-001']);
$run('disputes_accept', ['id' => 'DP-PHP-001'], [], []);
// 18-21. payouts
$po = $run('payouts_create', [], [], [
    'merchantOrderNo' => 'PHP-PO-001',
    'amount' => ['value' => 200, 'currency' => 'USDT'],
    'beneficiary' => ['type' => 'onchain', 'chain' => 'TRX', 'address' => 'TPhpReceiver123', 'name' => 'PHP Receiver'],
]);
$newPo = $po['response']['json']['id'];
$run('payouts_list', [], ['limit' => '10']);
$run('payouts_get', ['id' => $newPo]);
$run('payouts_beneficiary', ['id' => $newPo]);
// 22-26. statements + CSV
$st = $run('statements_create', [], [], ['currency' => 'USDT', 'cycle' => 'DAILY', 'start' => $cfg['today'], 'end' => $cfg['today'], 'newVersion' => true]);
$newStmtId = (string) $st['response']['json']['id'];
$run('statements_list');
$run('statements_by_currency', ['currency' => 'USDT']);
$run('statements_version', ['id' => $newStmtId]);
$csvRes = $run('statements_version_csv', ['id' => $newStmtId]);
if (!str_starts_with($csvRes['response']['rawBody'], "\xEF\xBB\xBF")) {
    fwrite(STDERR, "CSV missing UTF-8 BOM\n");
    exit(1);
}
$catalogCount = count(SandboxApiDebugger::catalog('USDT'));
echo "PHP_ALL_OK:{$catalogCount}\n";
`
		cmd := exec.Command("php", "-r", phpScript)
		cmd.Stdin = bytes.NewReader(phpArgsJSON)
		out, err := cmd.CombinedOutput()
		if err != nil {
			t.Fatalf("PHP SandboxApiDebugger E2E failed: %v\nOutput:\n%s", err, string(out))
		}
		if !strings.Contains(string(out), "PHP_ALL_OK:") {
			t.Fatalf("unexpected PHP output: %s", string(out))
		}
		t.Logf("PHP SandboxApiDebugger verified catalog endpoints via real AES-256-GCM + RSA-SHA256: %s", strings.TrimSpace(string(out)))
	})

	// 核实上游 Mock Gate 所有接口都被真实触发
	t.Logf("Gate mock endpoint hit counts: %+v", gateCalls)
	for _, ep := range []string{
		"/v1/pay/checkout/order",
		"/v1/pay/address/create",
		"/v1/pay/address/query",
		"/v1/pay/transactions/native",
		"/v1/pay/order/close",
		"/v2/standard/order/refund",
		"/v2/pay/refund/details",
		"/v1/pay/withdraw",
		"/v1/pay/batch/transfer",
		"/v1/pay/batch/transfer/query",
	} {
		if gateCalls[ep] == 0 {
			t.Fatalf("expected Gate endpoint %s to be called at least once", ep)
		}
	}
}
