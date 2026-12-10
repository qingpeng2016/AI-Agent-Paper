package handler

import (
	"encoding/json"
	"net/http"

	"github.com/qingpeng2016/fizzpay/application/openapi/service"
	"github.com/qingpeng2016/fizzpay/application/openapi/signing"
)

func writeJSON(w http.ResponseWriter, status int, v any) {
	body, err := json.Marshal(v)
	if err != nil {
		writeError(w, http.StatusInternalServerError, "INTERNAL_ERROR")
		return
	}
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	signing.SignResponse(w.Header(), body)
	w.WriteHeader(status)
	_, _ = w.Write(body)
}

func writeError(w http.ResponseWriter, status int, code string) {
	writeAPIError(w, status, service.Err(code, nil))
}

func writeAPIError(w http.ResponseWriter, status int, apiErr *service.APIError) {
	if apiErr == nil {
		writeError(w, http.StatusInternalServerError, "INTERNAL_ERROR")
		return
	}
	payload := map[string]any{
		"error":   apiErr.Code,
		"message": apiErr.Message,
	}
	if len(apiErr.Details) > 0 {
		payload["details"] = apiErr.Details
	}
	body, err := json.Marshal(payload)
	if err != nil {
		writeError(w, http.StatusInternalServerError, "INTERNAL_ERROR")
		return
	}
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	signing.SignResponse(w.Header(), body)
	w.WriteHeader(status)
	_, _ = w.Write(body)
}