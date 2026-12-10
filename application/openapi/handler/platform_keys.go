package handler

import (
	"net/http"

	"github.com/qingpeng2016/fizzpay/application/openapi/signing"
)

func servePlatformKeys(w http.ResponseWriter, _ *http.Request) {
	keyID, pubPEM, ok := signing.PlatformPublicKey()
	if !ok {
		writeError(w, http.StatusServiceUnavailable, "SIGNING_KEY_UNAVAILABLE")
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{
		"keys": []map[string]string{
			{"keyId": keyID, "algorithm": "RS256", "publicKey": pubPEM},
		},
	})
}
