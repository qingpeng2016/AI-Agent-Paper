package signing

import (
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync"

	"github.com/qingpeng2016/fizzpay/conf"
)

const defaultSandboxSigningKeyPath = "front/web-pc/runtime/fizzpay/platform-signing.pem"

var (
	platformMu     sync.Mutex
	cachedPath     string
	platformKey    *rsa.PrivateKey
	platformID     string
	platformPubPEM string
)

func resolveSigningKeyPath() (path string, allowAutoGen bool) {
	if envPath := strings.TrimSpace(os.Getenv("FIZZPAY_API_SIGNING_KEY")); envPath != "" {
		return envPath, false
	}
	env := strings.ToLower(strings.TrimSpace(conf.GetEnv()))
	nonProd := env != "prod" && env != "production"
	if cfgPath := conf.GetSigningKeyPath(); cfgPath != "" {
		return cfgPath, nonProd
	}
	if nonProd && env != "" {
		return defaultSandboxSigningKeyPath, true
	}
	return "", false
}

func loadOrCreateKey(path string, allowAutoGen bool) (*rsa.PrivateKey, string, string) {
	raw, err := os.ReadFile(path)
	if err != nil {
		if !os.IsNotExist(err) || !allowAutoGen {
			return nil, "", ""
		}
		priv, genErr := rsa.GenerateKey(rand.Reader, 2048)
		if genErr != nil {
			log.Printf("openapi signing: failed to generate sandbox RSA key: %v", genErr)
			return nil, "", ""
		}
		pemBytes := pem.EncodeToMemory(&pem.Block{
			Type:  "RSA PRIVATE KEY",
			Bytes: x509.MarshalPKCS1PrivateKey(priv),
		})
		if mkErr := os.MkdirAll(filepath.Dir(path), 0700); mkErr == nil {
			if wErr := os.WriteFile(path, pemBytes, 0600); wErr == nil {
				log.Printf("openapi signing: generated sandbox platform RSA key at %s", path)
			} else {
				log.Printf("openapi signing: generated in-memory sandbox RSA key (write %s failed: %v)", path, wErr)
			}
		}
		raw = pemBytes
	}

	block, _ := pem.Decode(raw)
	if block == nil {
		return nil, "", ""
	}
	priv, err := x509.ParsePKCS1PrivateKey(block.Bytes)
	if err != nil {
		pk, err2 := x509.ParsePKCS8PrivateKey(block.Bytes)
		if err2 != nil {
			return nil, "", ""
		}
		var ok bool
		priv, ok = pk.(*rsa.PrivateKey)
		if !ok {
			return nil, "", ""
		}
	}
	if priv.N.BitLen() < 2048 {
		return nil, "", ""
	}
	pubDER, err := x509.MarshalPKIXPublicKey(&priv.PublicKey)
	if err != nil {
		return nil, "", ""
	}
	pubPEM := string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: pubDER}))
	sum := sha256.Sum256([]byte(pubPEM))
	return priv, fmtHex(sum[:]), pubPEM
}

func getPlatform() (*rsa.PrivateKey, string, string) {
	path, allowAutoGen := resolveSigningKeyPath()
	if path == "" {
		return nil, "", ""
	}
	platformMu.Lock()
	defer platformMu.Unlock()
	if platformKey != nil && cachedPath == path {
		return platformKey, platformID, platformPubPEM
	}
	priv, id, pubPEM := loadOrCreateKey(path, allowAutoGen)
	if priv == nil {
		return nil, "", ""
	}
	cachedPath = path
	platformKey = priv
	platformID = id
	platformPubPEM = pubPEM
	return platformKey, platformID, platformPubPEM
}

// PlatformPublicKey returns the active platform signing key ID and PKIX PEM public key.
func PlatformPublicKey() (keyID string, publicKeyPEM string, ok bool) {
	priv, id, pubPEM := getPlatform()
	if priv == nil {
		return "", "", false
	}
	return id, pubPEM, true
}

func fmtHex(b []byte) string {
	const hexdigits = "0123456789abcdef"
	out := make([]byte, len(b)*2)
	for i, v := range b {
		out[i*2] = hexdigits[v>>4]
		out[i*2+1] = hexdigits[v&0x0f]
	}
	return string(out)
}

// SignResponse adds platform signature headers when a platform signing key is available.
func SignResponse(headers http.Header, body []byte) {
	priv, id, _ := getPlatform()
	if priv == nil {
		return
	}
	sum := sha256.Sum256(body)
	sig, err := rsa.SignPKCS1v15(rand.Reader, priv, crypto.SHA256, sum[:])
	if err != nil {
		return
	}
	headers.Set("X-Finconnectx-Platform-Key-Id", id)
	headers.Set("X-Finconnectx-Signature", base64.StdEncoding.EncodeToString(sig))
}
