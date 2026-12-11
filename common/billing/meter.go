package billing

import (
	"errors"
	"fmt"
	"strings"
	"time"

	"gorm.io/gorm"
)

var ErrInsufficientBalance = errors.New("算力余额不足，请先点击右上角「会员与充值」购买算力包或学期卡")

type ChargeResult struct {
	Allowed       bool    `json:"allowed"`
	IsFreeQuota   bool    `json:"is_free_quota"`
	ChargedYuan   float64 `json:"charged_yuan"`
	BalanceAfter  float64 `json:"balance_after"`
	FreeRemaining int     `json:"free_remaining"`
	ActionName    string  `json:"action_name"`
}

func isBillingEnforced(db *gorm.DB) bool {
	if db == nil {
		return false
	}
	var val string
	err := db.Table("admin_system_settings").
		Select("setting_value").
		Where("setting_key = ?", "billing_enforce_enabled").
		Scan(&val).Error
	if err != nil {
		return false
	}
	v := strings.ToLower(strings.TrimSpace(val))
	return v == "" || v == "true" || v == "1" || v == "yes"
}

// Charge checks daily free quota + active membership bonus and deducts wallet balance if needed.
func Charge(db *gorm.DB, userID uint, actionCode string, manuscriptID uint64, remark string) (ChargeResult, error) {
	if db == nil || userID == 0 {
		return ChargeResult{Allowed: true, IsFreeQuota: true}, nil
	}

	var rule struct {
		ActionName     string  `gorm:"column:action_name"`
		PriceYuan      float64 `gorm:"column:price_yuan"`
		FreeDailyQuota int     `gorm:"column:free_daily_quota"`
		IsEnabled      bool    `gorm:"column:is_enabled"`
	}
	if err := db.Table("commercial_pricing_rules").Where("action_code = ?", actionCode).First(&rule).Error; err != nil {
		// Unpriced action is free
		return ChargeResult{Allowed: true, IsFreeQuota: true}, nil
	}
	if !rule.IsEnabled || !isBillingEnforced(db) {
		return ChargeResult{Allowed: true, IsFreeQuota: true, ActionName: rule.ActionName}, nil
	}

	// Check active membership daily bonus
	var mem struct {
		DailyFreeBonus int        `gorm:"column:daily_free_bonus"`
		ExpiresAt      *time.Time `gorm:"column:expires_at"`
	}
	bonus := 0
	if err := db.Table("commercial_user_memberships").Where("user_id = ?", userID).First(&mem).Error; err == nil {
		if mem.ExpiresAt == nil || mem.ExpiresAt.After(time.Now()) {
			bonus = mem.DailyFreeBonus
		}
	}

	// Count today's usage for this action
	todayStart := time.Now().Format("2006-01-02") + " 00:00:00"
	var usedToday int64
	db.Table("commercial_usage_ledger").
		Where("user_id = ? AND action_code = ? AND created_at >= ?", userID, actionCode, todayStart).
		Count(&usedToday)

	totalFree := rule.FreeDailyQuota + bonus
	var currentBalance float64
	_ = db.Table("users").Select("wallet_balance").Where("id = ?", userID).Scan(&currentBalance).Error

	if int(usedToday) < totalFree || rule.PriceYuan <= 0 {
		rem := totalFree - int(usedToday) - 1
		if rem < 0 {
			rem = 0
		}
		_ = db.Table("commercial_usage_ledger").Create(map[string]any{
			"user_id":       userID,
			"action_code":   actionCode,
			"action_name":   rule.ActionName,
			"manuscript_id": manuscriptID,
			"charged_yuan":  0,
			"is_free_quota": 1,
			"balance_after": currentBalance,
			"remark":        remark,
		}).Error
		return ChargeResult{
			Allowed:       true,
			IsFreeQuota:   true,
			ChargedYuan:   0,
			BalanceAfter:  currentBalance,
			FreeRemaining: rem,
			ActionName:    rule.ActionName,
		}, nil
	}

	// Charge from wallet_balance atomically
	tx := db.Begin()
	var bal float64
	if err := tx.Table("users").Select("wallet_balance").Where("id = ?", userID).Scan(&bal).Error; err != nil {
		tx.Rollback()
		return ChargeResult{}, err
	}
	if bal < rule.PriceYuan {
		tx.Rollback()
		return ChargeResult{Allowed: false, BalanceAfter: bal, ActionName: rule.ActionName}, ErrInsufficientBalance
	}
	newBal := bal - rule.PriceYuan
	if err := tx.Table("users").Where("id = ?", userID).Update("wallet_balance", newBal).Error; err != nil {
		tx.Rollback()
		return ChargeResult{}, err
	}
	_ = tx.Table("user_wallet_flows").Create(map[string]any{
		"user_id":       userID,
		"type":          "consume",
		"amount":        -rule.PriceYuan,
		"currency":      "CNY",
		"balance_after": newBal,
		"ref_type":      actionCode,
		"ref_id":        manuscriptID,
		"remark":        fmt.Sprintf("%s（%s）", rule.ActionName, remark),
	}).Error
	_ = tx.Table("commercial_usage_ledger").Create(map[string]any{
		"user_id":       userID,
		"action_code":   actionCode,
		"action_name":   rule.ActionName,
		"manuscript_id": manuscriptID,
		"charged_yuan":  rule.PriceYuan,
		"is_free_quota": 0,
		"balance_after": newBal,
		"remark":        remark,
	}).Error
	tx.Commit()

	return ChargeResult{
		Allowed:       true,
		IsFreeQuota:   false,
		ChargedYuan:   rule.PriceYuan,
		BalanceAfter:  newBal,
		FreeRemaining: 0,
		ActionName:    rule.ActionName,
	}, nil
}

// SettleOrder marks a pending commercial_orders record paid, credits wallet_balance, and activates membership.
func SettleOrder(db *gorm.DB, orderID uint64, tradeNo string) error {
	if db == nil || orderID == 0 {
		return errors.New("invalid order")
	}
	tx := db.Begin()
	var ord struct {
		ID           uint64  `gorm:"column:id"`
		OrderNo      string  `gorm:"column:order_no"`
		UserID       uint64  `gorm:"column:user_id"`
		PlanID       uint64  `gorm:"column:plan_id"`
		PlanName     string  `gorm:"column:plan_name"`
		GrantBalance float64 `gorm:"column:grant_balance"`
		GrantTokens  int64   `gorm:"column:grant_tokens"`
		Status       string  `gorm:"column:status"`
	}
	if err := tx.Table("commercial_orders").Where("id = ?", orderID).First(&ord).Error; err != nil {
		tx.Rollback()
		return errors.New("订单不存在")
	}
	if ord.Status == "paid" {
		tx.Rollback()
		return nil
	}
	if ord.Status != "pending" {
		tx.Rollback()
		return errors.New("订单状态不可支付")
	}
	now := time.Now()
	if tradeNo == "" {
		tradeNo = "AIRS_TX_" + now.Format("20060102150405")
	}
	if err := tx.Table("commercial_orders").Where("id = ?", orderID).Updates(map[string]any{
		"status":   "paid",
		"trade_no": tradeNo,
		"paid_at":  now,
	}).Error; err != nil {
		tx.Rollback()
		return err
	}

	// Credit wallet balance & unified platform tokens
	var bal float64
	_ = tx.Table("users").Select("wallet_balance").Where("id = ?", ord.UserID).Scan(&bal).Error
	newBal := bal + ord.GrantBalance
	if ord.GrantBalance > 0 {
		if err := tx.Table("users").Where("id = ?", ord.UserID).Update("wallet_balance", newBal).Error; err != nil {
			tx.Rollback()
			return err
		}
		_ = tx.Table("user_wallet_flows").Create(map[string]any{
			"user_id":       ord.UserID,
			"type":          "recharge",
			"amount":        ord.GrantBalance,
			"currency":      "CNY",
			"balance_after": newBal,
			"ref_type":      "commercial_order",
			"ref_id":        ord.ID,
			"remark":        fmt.Sprintf("购买「%s」到账（单号 %s，含 %d 统一Token）", ord.PlanName, ord.OrderNo, ord.GrantTokens),
		}).Error
	}
	if ord.GrantTokens > 0 {
		if err := tx.Table("users").Where("id = ?", ord.UserID).
			Update("token_balance", gorm.Expr("token_balance + ?", ord.GrantTokens)).Error; err != nil {
			tx.Rollback()
			return err
		}
	}

	// Activate / extend membership if plan has duration_days > 0
	if ord.PlanID > 0 {
		var plan struct {
			Code           string `gorm:"column:code"`
			Name           string `gorm:"column:name"`
			DurationDays   int    `gorm:"column:duration_days"`
			SeatLimit      int    `gorm:"column:seat_limit"`
			DailyFreeBonus int    `gorm:"column:daily_free_bonus"`
		}
		if err := tx.Table("commercial_plans").Where("id = ?", ord.PlanID).First(&plan).Error; err == nil && plan.DurationDays > 0 {
			var existing struct {
				ID        uint64     `gorm:"column:id"`
				ExpiresAt *time.Time `gorm:"column:expires_at"`
			}
			baseTime := now
			hasExisting := tx.Table("commercial_user_memberships").Where("user_id = ?", ord.UserID).First(&existing).Error == nil
			if hasExisting && existing.ExpiresAt != nil && existing.ExpiresAt.After(now) {
				baseTime = *existing.ExpiresAt
			}
			newExp := baseTime.AddDate(0, 0, plan.DurationDays)
			if hasExisting {
				_ = tx.Table("commercial_user_memberships").Where("id = ?", existing.ID).Updates(map[string]any{
					"plan_code":        plan.Code,
					"plan_name":        plan.Name,
					"daily_free_bonus": plan.DailyFreeBonus,
					"seat_limit":       plan.SeatLimit,
					"expires_at":       newExp,
				}).Error
			} else {
				_ = tx.Table("commercial_user_memberships").Create(map[string]any{
					"user_id":          ord.UserID,
					"plan_code":        plan.Code,
					"plan_name":        plan.Name,
					"daily_free_bonus": plan.DailyFreeBonus,
					"seat_limit":       plan.SeatLimit,
					"expires_at":       newExp,
				}).Error
			}
		}
	}

	return tx.Commit().Error
}
