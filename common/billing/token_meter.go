package billing

import (
	"errors"
	"fmt"
	"math"
	"strings"
	"unicode"

	"gorm.io/gorm"
)

var ErrInsufficientTokens = errors.New("统一 Token 余额不足，请点击「会员与算力」充值 Token 算力包")

type ModelTokenRatio struct {
	ID              uint64  `gorm:"column:id" json:"id"`
	ModelPattern    string  `gorm:"column:model_pattern" json:"model_pattern"`
	DisplayName     string  `gorm:"column:display_name" json:"display_name"`
	ProviderHint    string  `gorm:"column:provider_hint" json:"provider_hint"`
	InputRatio      float64 `gorm:"column:input_ratio" json:"input_ratio"`
	OutputRatio     float64 `gorm:"column:output_ratio" json:"output_ratio"`
	MinChargeTokens int     `gorm:"column:min_charge_tokens" json:"min_charge_tokens"`
	IsEnabled       bool    `gorm:"column:is_enabled" json:"is_enabled"`
	SortOrder       int     `gorm:"column:sort_order" json:"sort_order"`
	Remark          string  `gorm:"column:remark" json:"remark"`
}

type TokenSettleInput struct {
	UserID       uint64
	ManuscriptID uint64
	SceneCode    string
	ActionName   string
	ModelName    string
	ProviderCode string
	RawInTokens  int
	RawOutTokens int
	Remark       string
}

type TokenSettleResult struct {
	ModelPattern      string  `json:"model_pattern"`
	ModelName         string  `json:"model_name"`
	RawInTokens       int     `json:"raw_in_tokens"`
	RawOutTokens      int     `json:"raw_out_tokens"`
	InputRatio        float64 `json:"input_ratio"`
	OutputRatio       float64 `json:"output_ratio"`
	ChargedTokens     int64   `json:"charged_tokens"`
	TokenBalanceAfter int64   `json:"token_balance_after"`
}

// ResolveModelRatio resolves the best matching ratio rule from commercial_model_token_ratios.
// Priority: exact model_name match > longest prefix/wildcard match > provider wildcard (e.g. ollama/*) > global "*".
func ResolveModelRatio(db *gorm.DB, modelName, providerCode string) ModelTokenRatio {
	fallback := ModelTokenRatio{
		ModelPattern:    "*",
		DisplayName:     "默认倍率",
		InputRatio:      1.0,
		OutputRatio:     2.0,
		MinChargeTokens: 100,
		IsEnabled:       true,
	}
	if db == nil {
		return fallback
	}
	var rows []ModelTokenRatio
	if err := db.Table("commercial_model_token_ratios").
		Where("is_enabled = 1").
		Order("sort_order ASC, id ASC").
		Find(&rows).Error; err != nil || len(rows) == 0 {
		return fallback
	}

	mLower := strings.ToLower(strings.TrimSpace(modelName))
	pLower := strings.ToLower(strings.TrimSpace(providerCode))

	// 1. Exact model match
	for _, r := range rows {
		if strings.ToLower(strings.TrimSpace(r.ModelPattern)) == mLower && mLower != "" {
			return r
		}
	}

	// 2. Longest prefix / wildcard match against modelName or "provider/modelName"
	var best *ModelTokenRatio
	bestScore := -1
	var wildcardDefault *ModelTokenRatio
	for i := range rows {
		pat := strings.ToLower(strings.TrimSpace(rows[i].ModelPattern))
		if pat == "*" || pat == "default" {
			wildcardDefault = &rows[i]
			continue
		}
		if strings.HasSuffix(pat, "/*") && pLower != "" {
			provPrefix := strings.TrimSuffix(pat, "/*")
			if provPrefix == pLower && len(provPrefix) > bestScore {
				bestScore = len(provPrefix)
				best = &rows[i]
			}
			continue
		}
		if strings.HasSuffix(pat, "*") {
			prefix := strings.TrimSuffix(pat, "*")
			if prefix != "" && strings.HasPrefix(mLower, prefix) && len(prefix) > bestScore {
				bestScore = len(prefix)
				best = &rows[i]
			}
			continue
		}
		if mLower != "" && strings.HasPrefix(mLower, pat) && len(pat) > bestScore {
			bestScore = len(pat)
			best = &rows[i]
		}
	}
	if best != nil {
		return *best
	}
	// 3. Provider hint match
	if pLower != "" {
		for _, r := range rows {
			if strings.ToLower(strings.TrimSpace(r.ProviderHint)) == pLower {
				return r
			}
		}
	}
	if wildcardDefault != nil {
		return *wildcardDefault
	}
	return fallback
}

// EstimateTokens provides a deterministic CJK-aware fallback token estimate when an upstream LLM relay omits usage.
func EstimateTokens(text string) int {
	text = strings.TrimSpace(text)
	if text == "" {
		return 0
	}
	cjk := 0
	asciiChars := 0
	for _, r := range text {
		if unicode.Is(unicode.Han, r) || r > 0x2E80 {
			cjk++
		} else {
			asciiChars++
		}
	}
	est := int(math.Ceil(float64(cjk)*1.15 + float64(asciiChars)/3.8))
	if est < 1 {
		est = 1
	}
	return est
}

// CheckTokenPrecondition ensures a user has at least minTokens unified tokens before launching a live LLM call.
func CheckTokenPrecondition(db *gorm.DB, userID uint64, minTokens int64) error {
	if db == nil || userID == 0 || !isBillingEnforced(db) {
		return nil
	}
	if minTokens <= 0 {
		minTokens = 100
	}
	var bal int64
	if err := db.Table("users").Select("token_balance").Where("id = ?", userID).Scan(&bal).Error; err != nil {
		return nil
	}
	if bal < minTokens {
		return ErrInsufficientTokens
	}
	return nil
}

// ComputeChargedTokens computes unified platform tokens from raw model tokens using the matched ratio rule.
func ComputeChargedTokens(rawIn, rawOut int, ratio ModelTokenRatio) int64 {
	if rawIn <= 0 && rawOut <= 0 {
		return 0
	}
	raw := float64(rawIn)*ratio.InputRatio + float64(rawOut)*ratio.OutputRatio
	charged := int64(math.Ceil(raw))
	if charged < int64(ratio.MinChargeTokens) && ratio.MinChargeTokens > 0 {
		charged = int64(ratio.MinChargeTokens)
	}
	if charged < 0 {
		charged = 0
	}
	return charged
}

// SettleTokenUsage deducts unified platform tokens from users.token_balance based on the matched model ratio
// and writes a transparent audit entry into commercial_usage_ledger.
func SettleTokenUsage(db *gorm.DB, in TokenSettleInput) (TokenSettleResult, error) {
	ratio := ResolveModelRatio(db, in.ModelName, in.ProviderCode)
	charged := ComputeChargedTokens(in.RawInTokens, in.RawOutTokens, ratio)
	res := TokenSettleResult{
		ModelPattern:  ratio.ModelPattern,
		ModelName:     in.ModelName,
		RawInTokens:   in.RawInTokens,
		RawOutTokens:  in.RawOutTokens,
		InputRatio:    ratio.InputRatio,
		OutputRatio:   ratio.OutputRatio,
		ChargedTokens: charged,
	}
	if db == nil || in.UserID == 0 || charged <= 0 {
		return res, nil
	}

	tx := db.Begin()
	var currentBal int64
	if err := tx.Table("users").Select("token_balance").Where("id = ?", in.UserID).Scan(&currentBal).Error; err != nil {
		tx.Rollback()
		return res, err
	}
	newBal := currentBal - charged
	if newBal < 0 {
		newBal = 0
	}
	if err := tx.Table("users").Where("id = ?", in.UserID).Update("token_balance", newBal).Error; err != nil {
		tx.Rollback()
		return res, err
	}

	actionCode := strings.TrimSpace(in.SceneCode)
	if actionCode == "" {
		actionCode = "llm_token_usage"
	}
	actionName := strings.TrimSpace(in.ActionName)
	if actionName == "" {
		actionName = fmt.Sprintf("模型 Token 结算 (%s)", in.ModelName)
	}
	remark := strings.TrimSpace(in.Remark)
	if remark == "" {
		remark = fmt.Sprintf("%s｜输入 %d×%.2f + 输出 %d×%.2f = %d 统一Token",
			in.ModelName, in.RawInTokens, ratio.InputRatio, in.RawOutTokens, ratio.OutputRatio, charged)
	}

	_ = tx.Table("commercial_usage_ledger").Create(map[string]any{
		"user_id":             in.UserID,
		"action_code":         actionCode,
		"action_name":         actionName,
		"billing_type":        "token",
		"model_name":          in.ModelName,
		"raw_in_tokens":       in.RawInTokens,
		"raw_out_tokens":      in.RawOutTokens,
		"input_ratio":         ratio.InputRatio,
		"output_ratio":        ratio.OutputRatio,
		"charged_tokens":      charged,
		"token_balance_after": newBal,
		"manuscript_id":       in.ManuscriptID,
		"charged_yuan":        0,
		"is_free_quota":       0,
		"balance_after":       0,
		"remark":              remark,
	}).Error

	if err := tx.Commit().Error; err != nil {
		return res, err
	}
	res.TokenBalanceAfter = newBal
	return res, nil
}
