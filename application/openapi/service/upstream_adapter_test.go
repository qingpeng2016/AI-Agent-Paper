package service

import "testing"

func TestNormalizeChannelAdapter_legacyProvider(t *testing.T) {
	family, code := normalizeChannelAdapter("gate", "")
	if family != "gate" || code != AdapterCodeGateOpenPlatform {
		t.Fatalf("got %q %q", family, code)
	}
	family, code = normalizeChannelAdapter("mock", "")
	if family != "mock" || code != AdapterCodeMockPayin {
		t.Fatalf("got %q %q", family, code)
	}
	family, code = normalizeChannelAdapter("bkpay", "")
	if family != "bkpay" || code != AdapterCodeBkPayOpenAPI {
		t.Fatalf("got %q %q", family, code)
	}
}