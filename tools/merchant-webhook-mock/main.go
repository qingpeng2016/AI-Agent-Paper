// 商家 Webhook 联调：接收 FizzPay 投递的 POST，打印完整请求信息并返回 200。
//
//	go run ./tools/merchant-webhook-mock
//	go run ./tools/merchant-webhook-mock -addr 127.0.0.1:8899
//
// 商户后台「Webhook 配置」接收 URL 填：http://127.0.0.1:8899/webhook
// 本机投递需 APP_ENV=test：cd front/web-pc && APP_ENV=test php think fizzpay:webhooks
package main

import (
	"bytes"
	"flag"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"strings"
	"time"
)

func main() {
	addr := flag.String("addr", "127.0.0.1:8899", "listen address")
	flag.Parse()

	log.SetOutput(os.Stdout)
	log.SetFlags(0)

	mux := http.NewServeMux()
	mux.HandleFunc("GET /health", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true}`))
	})
	mux.HandleFunc("POST /webhook", handleWebhook)
	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/" {
			http.NotFound(w, r)
			return
		}
		handleWebhook(w, r)
	})

	srv := &http.Server{
		Addr:              *addr,
		Handler:           mux,
		ReadHeaderTimeout: 10 * time.Second,
	}
	log.Printf("merchant webhook mock listening on http://%s/webhook (health: /health)", *addr)
	if err := srv.ListenAndServe(); err != nil && err != http.ErrServerClosed {
		log.Fatal(err)
	}
}

func handleWebhook(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "use POST", http.StatusMethodNotAllowed)
		return
	}

	body, err := io.ReadAll(io.LimitReader(r.Body, 1<<20))
	if err != nil {
		http.Error(w, "read body: "+err.Error(), http.StatusBadRequest)
		return
	}

	var buf bytes.Buffer
	now := time.Now().Format(time.RFC3339Nano)
	fmt.Fprintf(&buf, "\n========== FizzPay merchant webhook @ %s ==========\n", now)
	fmt.Fprintf(&buf, "%s %s\n", r.Method, r.URL.RequestURI())
	fmt.Fprintf(&buf, "RemoteAddr: %s\n", r.RemoteAddr)
	fmt.Fprintf(&buf, "Proto: %s\n", r.Proto)
	fmt.Fprintf(&buf, "Host: %s\n", r.Host)
	fmt.Fprintf(&buf, "--- Headers ---\n")
	for name, values := range r.Header {
		for _, v := range values {
			fmt.Fprintf(&buf, "%s: %s\n", name, v)
		}
	}
	fmt.Fprintf(&buf, "--- Body (%d bytes) ---\n", len(body))
	if len(body) > 0 {
		buf.Write(body)
		if !strings.HasSuffix(string(body), "\n") {
			buf.WriteByte('\n')
		}
	} else {
		buf.WriteString("(empty)\n")
	}
	fmt.Fprintf(&buf, "========== end ==========\n")
	log.Print(buf.String())

	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write([]byte(`{"received":true}`))
}