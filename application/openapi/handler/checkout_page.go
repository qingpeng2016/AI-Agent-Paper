package handler

import (
	"fmt"
	"html"
	"net/http"
	"regexp"
	"time"

	"github.com/qingpeng2016/fizzpay/application/openapi/service"
)

var checkoutToken = regexp.MustCompile(`^[a-f0-9]{48}$`)

// CheckoutPage 托管收银台 HTML（沙盒 mock）。
type CheckoutPage struct {
	Checkout *service.CheckoutService
}

func (p *CheckoutPage) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	token := r.URL.Query().Get("token")
	if !checkoutToken.MatchString(token) {
		http.NotFound(w, r)
		return
	}
	if r.Method == http.MethodPost {
		_ = r.ParseForm()
		action := r.FormValue("action")
		csrf := r.FormValue("csrf")
		challenge := r.FormValue("challenge") == "1"
		_ = p.Checkout.Advance(r.Context(), token, csrf, action, challenge)
		http.Redirect(w, r, r.URL.String(), http.StatusSeeOther)
		return
	}
	sess, err := p.Checkout.SessionByToken(r.Context(), token)
	if err != nil {
		http.NotFound(w, r)
		return
	}
	state, _ := sess["state"].(string)
	brand, _ := sess["brand"].(map[string]any)
	displayName, _ := brand["display_name"].(string)
	if displayName == "" {
		displayName, _ = sess["shopName"].(string)
	}
	color, _ := brand["color"].(string)
	if color == "" {
		color = "#196e5c"
	}
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	_, _ = w.Write([]byte(renderCheckoutHTML(sess, state, displayName, color)))
}

func renderCheckoutHTML(sess map[string]any, state, displayName, color string) string {
	esc := html.EscapeString
	currency := esc(sess["currency"].(string))
	amount := sess["amount"].(int64)
	ref := esc(sess["merchantReference"].(string))
	csrf := esc(sess["csrf"].(string))
	exp := esc(formatTime(sess["expiresAt"]))
	var body string
	switch state {
	case "OPEN":
		body = `<form method="post"><input type="hidden" name="csrf" value="` + csrf + `">
<label><input type="radio" name="method" value="mock" checked> 模拟支付</label>
<label><input type="checkbox" name="challenge" value="1"> 模拟 3DS</label>
<button name="action" value="confirm">确认支付</button>
<button name="action" value="cancel" class="secondary">取消</button></form>`
	case "CHALLENGE":
		body = `<form method="post"><input type="hidden" name="csrf" value="` + csrf + `">
<button name="action" value="challenge">完成验证</button></form>`
	case "PROCESSING":
		body = `<form method="post" id="settle"><input type="hidden" name="csrf" value="` + csrf + `">
<input type="hidden" name="action" value="settle">
<p>支付处理中…</p></form><script>setTimeout(()=>document.getElementById('settle').submit(),2200)</script>`
	case "SUCCEEDED":
		body = `<p>支付成功，正在返回商户…</p><meta http-equiv="refresh" content="2;url=` + esc(sess["successUrl"].(string)) + `">`
	default:
		body = `<p>会话已结束</p>`
	}
	return `<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>安全支付</title>
<style>body{font-family:system-ui;max-width:720px;margin:40px auto}h2{color:` + color + `}</style></head>
<body><h1>安全支付</h1><h2>` + esc(displayName) + `</h2>
<p><strong>` + currency + ` ` + formatMinor(amount) + `</strong></p>
<p>商户订单号：` + ref + `</p><p>剩余：` + exp + `</p>` + body + `</body></html>`
}

func formatMinor(v int64) string {
	whole := v / 100
	frac := v % 100
	if frac < 0 {
		frac = -frac
	}
	return fmt.Sprintf("%d.%02d", whole, frac)
}

func formatTime(v any) string {
	switch t := v.(type) {
	case time.Time:
		return t.UTC().Format(time.RFC3339)
	case string:
		return t
	default:
		return ""
	}
}