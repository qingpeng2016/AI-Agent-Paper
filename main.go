package main

import (
	"context"
	"flag"
	"log"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/qingpeng2016/fizzpay/application/openapi"
	"github.com/qingpeng2016/fizzpay/conf"
	mysqlclient "github.com/qingpeng2016/fizzpay/common/dederi/mysql"
)

// statusRecorder captures the HTTP status for access logging.
type statusRecorder struct {
	http.ResponseWriter
	status int
}

func (r *statusRecorder) WriteHeader(code int) {
	r.status = code
	r.ResponseWriter.WriteHeader(code)
}

func accessLog(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, req *http.Request) {
		start := time.Now()
		rec := &statusRecorder{ResponseWriter: w, status: http.StatusOK}
		next.ServeHTTP(rec, req)
		if req.URL.RawQuery != "" {
			log.Printf("openapi access %s %s?%s -> %d (%s)",
				req.Method, req.URL.Path, req.URL.RawQuery, rec.status, time.Since(start).Round(time.Millisecond))
			return
		}
		log.Printf("openapi access %s %s -> %d (%s)",
			req.Method, req.URL.Path, rec.status, time.Since(start).Round(time.Millisecond))
	})
}

func main() {
	flag.Parse()
	if conf.IsRunBot() {
		log.Print("no background jobs configured")
		return
	}
	cfg := conf.NewCfg()
	mux := http.NewServeMux()
	mux.HandleFunc("GET /api/v1/test", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"status":"ok","env":"` + conf.GetEnv() + `"}`))
	})
	if mysqlCfg := conf.GetMysqlMasterConf(); mysqlCfg != nil {
		db := mysqlclient.NewDB(mysqlCfg)
		openapi.Register(mux, db)
		log.Printf("merchant OpenAPI mounted (env=%s)", conf.GetEnv())
	} else {
		log.Print("merchant OpenAPI skipped: mysql not configured")
	}
	server := &http.Server{Addr: cfg.ServerConf.Port, Handler: accessLog(mux), ReadHeaderTimeout: 5 * time.Second}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	go func() {
		<-ctx.Done()
		shutdown, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		_ = server.Shutdown(shutdown)
	}()
	log.Printf("listening on http://%s (merchant portal 联调经 PHP curl 转发到此地址)", cfg.ServerConf.Port)
	if err := server.ListenAndServe(); err != nil && err != http.ErrServerClosed {
		log.Fatal(err)
	}
}