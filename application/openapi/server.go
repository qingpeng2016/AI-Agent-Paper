package openapi

import (
	"net/http"

	"github.com/qingpeng2016/fizzpay/application/openapi/handler"
	"github.com/qingpeng2016/fizzpay/application/openapi/service"
	"github.com/qingpeng2016/fizzpay/application/openapi/signing"
	"gorm.io/gorm"
)

// Register mounts merchant OpenAPI + Gate Pay callback + sandbox checkout on mux.
func Register(mux *http.ServeMux, db *gorm.DB) {
	_, _, _ = signing.PlatformPublicKey()
	checkoutSvc := service.NewCheckoutService(db)
	payoutSvc := service.NewPayoutService(db)
	gw := &handler.Gateway{
		DB:       db,
		Payin:    service.NewPayinService(db),
		Checkout: checkoutSvc,
		Payout:   payoutSvc,
		API:      service.NewMerchantOpenAPI(db),
	}
	checkout := &handler.CheckoutPage{Checkout: checkoutSvc}
	gateCb := &handler.GatePayCallback{
		Checkout: checkoutSvc,
		Payout:   payoutSvc,
	}
	bkpayPayinCb := &handler.BKPayPayinCallback{Checkout: checkoutSvc}
	bkpayPayoutCb := &handler.BKPayPayoutCallback{Checkout: checkoutSvc, Payout: payoutSvc}

	mux.Handle("/v1/", gw)
	mux.Handle("/fizzpay/v1/", gw)
	mux.Handle("POST /api/v1/callbacks/gatepay", gateCb)
	mux.Handle("POST /api/v1/callbacks/bkpay/payin", bkpayPayinCb)
	mux.Handle("POST /api/v1/callbacks/bkpay/payout", bkpayPayoutCb)
	mux.Handle("GET /fizzpay/checkout/index.html", checkout)
	mux.Handle("POST /fizzpay/checkout/index.html", checkout)
}
