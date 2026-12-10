package signing

import (
	"crypto"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"net/http"
	"os"
	"path/filepath"
	"testing"

	"github.com/qingpeng2016/fizzpay/conf"
)

func TestAutoGenerateAndSignSandboxKey(t *testing.T) {
	t.Setenv("FIZZPAY_API_SIGNING_KEY", "")
	tmpKey := filepath.Join(t.TempDir(), "platform-signing.pem")
	prev := conf.GlobalConf
	t.Cleanup(func() { conf.SetGlobalConf(prev) })
	conf.SetGlobalConf(&conf.Config{
		ServerConf: &conf.Server{
			Env:            "sandbox",
			SigningKeyPath: tmpKey,
		},
	})

	keyID, pubPEM, ok := PlatformPublicKey()
	if !ok || keyID == "" || pubPEM == "" {
		t.Fatalf("expected auto-generated platform key, got ok=%v keyID=%q", ok, keyID)
	}
	if _, err := os.Stat(tmpKey); err != nil {
		t.Fatalf("expected key file persisted at %s: %v", tmpKey, err)
	}

	// Second call must return identical keyID & publicKey.
	keyID2, pubPEM2, ok2 := PlatformPublicKey()
	if !ok2 || keyID2 != keyID || pubPEM2 != pubPEM {
		t.Fatalf("expected stable key across calls")
	}

	// Verify SignResponse matches public key.
	body := []byte(`{"ok":true}`)
	h := make(http.Header)
	SignResponse(h, body)
	if h.Get("X-Finconnectx-Platform-Key-Id") != keyID {
		t.Fatalf("unexpected key id header: %q", h.Get("X-Finconnectx-Platform-Key-Id"))
	}
	sig, err := base64.StdEncoding.DecodeString(h.Get("X-Finconnectx-Signature"))
	if err != nil {
		t.Fatalf("decode sig: %v", err)
	}
	blk, _ := pem.Decode([]byte(pubPEM))
	pubAny, err := x509.ParsePKIXPublicKey(blk.Bytes)
	if err != nil {
		t.Fatalf("parse pub: %v", err)
	}
	sum := sha256.Sum256(body)
	if err := rsa.VerifyPKCS1v15(pubAny.(*rsa.PublicKey), crypto.SHA256, sum[:], sig); err != nil {
		t.Fatalf("signature verification failed: %v", err)
	}
}
