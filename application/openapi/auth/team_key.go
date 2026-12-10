package auth

import (
	"encoding/base64"
	"errors"
	"os"
	"path/filepath"
	"strings"
)

func teamMFAKey() ([]byte, error) {
	if v := strings.TrimSpace(os.Getenv("TEAM_MFA_KEY")); v != "" {
		k, err := decodeTeamMFAKey(v)
		if err != nil {
			return nil, errors.New("TEAM_MFA_KEY invalid")
		}
		return k, nil
	}
	// 与 PHP 联调一致：原始 32 字节，或部署写在 conf/team-mfa-key.b64 的同一份 Base64。
	rawCandidates := []string{
		"front/web-pc/runtime/team/mfa.key",
		filepath.Join("..", "front", "web-pc", "runtime", "team", "mfa.key"),
	}
	for _, p := range rawCandidates {
		b, err := os.ReadFile(p)
		if err == nil && len(b) == 32 {
			return b, nil
		}
	}
	b64Candidates := []string{
		"conf/team-mfa-key.b64",
		filepath.Join("..", "conf", "team-mfa-key.b64"),
	}
	for _, p := range b64Candidates {
		b, err := os.ReadFile(p)
		if err != nil {
			continue
		}
		if k, err := decodeTeamMFAKey(string(b)); err == nil {
			return k, nil
		}
	}
	return nil, errors.New("team mfa key missing")
}

func decodeTeamMFAKey(v string) ([]byte, error) {
	k, err := base64.StdEncoding.DecodeString(strings.TrimSpace(v))
	if err != nil || len(k) != 32 {
		return nil, errors.New("invalid team mfa key")
	}
	return k, nil
}