package service

import (
	"errors"
	"testing"
)

func TestValidatePayerRequirements_missingName(t *testing.T) {
	err := ValidatePayerRequirements([]string{"name", "email"}, nil, OrderPayerData{
		Email: "a@b.com",
	})
	var apiErr *APIError
	if !errors.As(err, &apiErr) {
		t.Fatalf("expected *APIError, got %T %v", err, err)
	}
	if apiErr.Code != "PAYER_FIELDS_REQUIRED" {
		t.Fatalf("code=%q", apiErr.Code)
	}
	missing, _ := apiErr.Details["missingFields"].([]string)
	if len(missing) != 1 || missing[0] != "name" {
		t.Fatalf("missingFields=%v", apiErr.Details["missingFields"])
	}
	if apiErr.Message == "" || apiErr.Message == apiErr.Code {
		t.Fatalf("expected human message, got %q", apiErr.Message)
	}
}

func TestValidatePayerRequirements_invalidDocumentType(t *testing.T) {
	err := ValidatePayerRequirements(nil, []string{"PASSPORT"}, OrderPayerData{
		DocumentType:   "ID_CARD",
		DocumentNumber: "123",
	})
	var apiErr *APIError
	if !errors.As(err, &apiErr) {
		t.Fatalf("expected *APIError, got %v", err)
	}
	if apiErr.Code != "INVALID_PAYER_DOCUMENT_TYPE" {
		t.Fatalf("code=%q", apiErr.Code)
	}
}