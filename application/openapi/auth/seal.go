package auth

import (
	"encoding/base64"
	"errors"

	"golang.org/x/crypto/nacl/secretbox"
)

const secretboxNonceBytes = 24

// DecryptTeamSealed 与 PHP Identity::encrypt 对齐（base64(nonce+ciphertext)）。
func DecryptTeamSealed(sealed string) (string, error) {
	raw, err := base64.StdEncoding.DecodeString(sealed)
	if err != nil {
		return "", errors.New("invalid sealed payload")
	}
	if len(raw) < secretboxNonceBytes+secretbox.Overhead {
		return "", errors.New("sealed payload too short")
	}
	key, err := teamMFAKey()
	if err != nil {
		return "", err
	}
	var nonce [secretboxNonceBytes]byte
	copy(nonce[:], raw[:secretboxNonceBytes])
	var fixed [32]byte
	copy(fixed[:], key)
	plain, ok := secretbox.Open(nil, raw[secretboxNonceBytes:], &nonce, &fixed)
	if !ok {
		return "", errors.New("decrypt failed")
	}
	return string(plain), nil
}