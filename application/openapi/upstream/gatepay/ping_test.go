package gatepay

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	mysqlclient "github.com/qingpeng2016/fizzpay/common/dederi/mysql"
	"github.com/qingpeng2016/fizzpay/conf"
)

func chdirModuleRoot(t *testing.T) {
	t.Helper()
	dir, err := os.Getwd()
	if err != nil {
		t.Fatal(err)
	}
	for i := 0; i < 8; i++ {
		if _, err := os.Stat(filepath.Join(dir, "go.mod")); err == nil {
			if err := os.Chdir(dir); err != nil {
				t.Fatal(err)
			}
			return
		}
		parent := filepath.Dir(dir)
		if parent == dir {
			break
		}
		dir = parent
	}
	t.Fatal("go.mod not found")
}

// 联调：RUN_CONF=sandbox go test ./application/openapi/upstream/gatepay/ -run TestGateCreateCheckout -v
// 须在运营后台配置 provider=gate 的渠道；可选 GATE_CHANNEL_ID 指定渠道 id。
func TestGateCreateCheckout(t *testing.T) {
	chdirModuleRoot(t)
	if os.Getenv("RUN_CONF") != "sandbox" && os.Getenv("RUN_CONF") == "" {
		_ = os.Setenv("RUN_CONF", "sandbox")
	}
	conf.NewCfg()
	mc := conf.GetMysqlMasterConf()
	if mc == nil {
		t.Fatal("mysql config missing")
	}
	db := mysqlclient.NewDB(mc)
	var channelID int64
	if v := strings.TrimSpace(os.Getenv("GATE_CHANNEL_ID")); v != "" {
		channelID, _ = strconv.ParseInt(v, 10, 64)
	} else {
		_ = db.Raw(`SELECT id FROM fizzpay_channel WHERE provider='gate' AND state='ACTIVE' ORDER BY priority, id LIMIT 1`).Scan(&channelID).Error
	}
	if channelID <= 0 {
		t.Skip("no active gate channel in DB (configure in ops admin first)")
	}
	c, err := NewFromChannelID(context.Background(), db, channelID)
	if err != nil {
		t.Fatal(err)
	}
	ref := fmt.Sprintf("FIZZ-TRY-%d", time.Now().Unix())
	ctx := context.Background()
	resp, err := c.CreateCheckoutOrder(ctx, CheckoutOrderInput{
		MerchantTradeNo: ref,
		Currency:        "USDT",
		OrderAmount:     MinorToDecimal(100, "USDT"),
		SuccessURL:      "https://example.com/ok",
		CancelURL:       "https://example.com/cancel",
		GoodsName:       "FizzPay ping",
		GoodsDetail:     "connectivity",
	})
	if err != nil {
		t.Fatalf("gate create checkout: %v", err)
	}
	if resp.Location == "" {
		t.Fatalf("empty location, resp=%+v", resp)
	}
	t.Logf("ok prepayId=%s location=%s", resp.PrepayID, resp.Location)
}