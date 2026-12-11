package handler

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"github.com/gin-gonic/gin"
	"github.com/qingpeng2016/ai-agent-paper/common/agentruntime"
	"github.com/qingpeng2016/ai-agent-paper/common/billing"
	"github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
)

// ==================== Student Commercial & Billing APIs ====================

func (h *PaperGraduateHandler) GetCommercialOverview(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}

	var userWallet struct {
		WalletBalance float64 `gorm:"column:wallet_balance"`
		TokenBalance  int64   `gorm:"column:token_balance"`
	}
	_ = h.db.Table("users").Select("wallet_balance, token_balance").Where("id = ?", uid).First(&userWallet).Error
	walletBalance := userWallet.WalletBalance
	tokenBalance := userWallet.TokenBalance

	var membership struct {
		PlanCode       string     `gorm:"column:plan_code" json:"plan_code"`
		PlanName       string     `gorm:"column:plan_name" json:"plan_name"`
		DailyFreeBonus int        `gorm:"column:daily_free_bonus" json:"daily_free_bonus"`
		SeatLimit      int        `gorm:"column:seat_limit" json:"seat_limit"`
		ExpiresAt      *time.Time `gorm:"column:expires_at" json:"expires_at"`
	}
	if err := h.db.Table("commercial_user_memberships").Where("user_id = ?", uid).First(&membership).Error; err != nil {
		membership.PlanCode = "free"
		membership.PlanName = "免费体验版"
		membership.SeatLimit = 1
	}
	isActiveMember := membership.ExpiresAt != nil && membership.ExpiresAt.After(time.Now())
	activeBonus := 0
	if isActiveMember {
		activeBonus = membership.DailyFreeBonus
	}

	var plans []map[string]any
	h.db.Table("commercial_plans").Where("is_enabled = 1").Order("sort_order ASC, id ASC").Find(&plans)
	for i := range plans {
		if raw, ok := plans[i]["features_json"].(string); ok && raw != "" {
			var feats []string
			if json.Unmarshal([]byte(raw), &feats) == nil {
				plans[i]["features"] = feats
			}
		}
	}

	var channels []map[string]any
	h.db.Table("commercial_payment_channels").
		Select("code, name, mode, is_enabled").
		Where("is_enabled = 1").
		Order("id ASC").
		Find(&channels)

	// Today's free quota status per action
	todayStart := time.Now().Format("2006-01-02") + " 00:00:00"
	var rules []struct {
		ActionCode     string  `gorm:"column:action_code" json:"action_code"`
		ActionName     string  `gorm:"column:action_name" json:"action_name"`
		PriceYuan      float64 `gorm:"column:price_yuan" json:"price_yuan"`
		FreeDailyQuota int     `gorm:"column:free_daily_quota" json:"free_daily_quota"`
		IsEnabled      bool    `gorm:"column:is_enabled" json:"is_enabled"`
	}
	h.db.Table("commercial_pricing_rules").Where("is_enabled = 1").Order("id ASC").Find(&rules)
	quotas := make([]gin.H, 0, len(rules))
	for _, r := range rules {
		var used int64
		h.db.Table("commercial_usage_ledger").
			Where("user_id = ? AND action_code = ? AND created_at >= ?", uid, r.ActionCode, todayStart).
			Count(&used)
		totalFree := r.FreeDailyQuota + activeBonus
		rem := totalFree - int(used)
		if rem < 0 {
			rem = 0
		}
		quotas = append(quotas, gin.H{
			"action_code": r.ActionCode,
			"action_name": r.ActionName,
			"price_yuan":  r.PriceYuan,
			"used_today":  used,
			"total_free":  totalFree,
			"remaining":   rem,
		})
	}

	var orders []map[string]any
	h.db.Table("commercial_orders").Where("user_id = ?", uid).Order("id DESC").Limit(20).Find(&orders)

	var usage []map[string]any
	h.db.Table("commercial_usage_ledger").Where("user_id = ?", uid).Order("id DESC").Limit(40).Find(&usage)

	var tokenRatios []billing.ModelTokenRatio
	h.db.Table("commercial_model_token_ratios").Where("is_enabled = 1").Order("sort_order ASC, id ASC").Find(&tokenRatios)

	okJSON(c, gin.H{
		"wallet_balance": walletBalance,
		"token_balance":  tokenBalance,
		"membership": gin.H{
			"plan_code":        membership.PlanCode,
			"plan_name":        membership.PlanName,
			"daily_free_bonus": activeBonus,
			"seat_limit":       membership.SeatLimit,
			"expires_at":       membership.ExpiresAt,
			"is_active":        isActiveMember,
		},
		"plans":        plans,
		"channels":     channels,
		"quotas":       quotas,
		"token_ratios": tokenRatios,
		"orders":       orders,
		"usage":        usage,
	})
}

func (h *PaperGraduateHandler) CreateCommercialOrder(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	var req struct {
		PlanID      uint64 `json:"plan_id"`
		ChannelCode string `json:"channel_code"`
		CouponCode  string `json:"coupon_code"`
	}
	if err := c.ShouldBindJSON(&req); err != nil || req.PlanID == 0 {
		errJSON(c, http.StatusBadRequest, "请选择要购买的套餐")
		return
	}

	var plan struct {
		ID           uint64  `gorm:"column:id"`
		Name         string  `gorm:"column:name"`
		PriceYuan    float64 `gorm:"column:price_yuan"`
		GrantBalance float64 `gorm:"column:grant_balance"`
		GrantTokens  int64   `gorm:"column:grant_tokens"`
		IsEnabled    bool    `gorm:"column:is_enabled"`
	}
	if err := h.db.Table("commercial_plans").Where("id = ? AND is_enabled = 1", req.PlanID).First(&plan).Error; err != nil {
		errJSON(c, http.StatusNotFound, "套餐不存在或已下架")
		return
	}

	channel := strings.TrimSpace(req.ChannelCode)
	if channel == "" {
		channel = "sandbox_instant"
	}

	// Optional promo / coupon discount
	discount := 0.0
	coupon := strings.ToUpper(strings.TrimSpace(req.CouponCode))
	if coupon == "AIRS2026" || coupon == "GRAD20" {
		discount = plan.PriceYuan * 0.20
	} else if coupon == "LAB50" && plan.PriceYuan >= 99 {
		discount = 50.0
	}
	payable := plan.PriceYuan - discount
	if payable < 0.01 {
		payable = 0.01
	}

	orderNo := fmt.Sprintf("AIRS%s%04d", time.Now().Format("20060102150405"), uid%10000)
	rec := map[string]any{
		"order_no":      orderNo,
		"user_id":       uid,
		"plan_id":       plan.ID,
		"plan_name":     plan.Name,
		"channel_code":  channel,
		"coupon_code":   coupon,
		"original_yuan": plan.PriceYuan,
		"discount_yuan": discount,
		"payable_yuan":  payable,
		"grant_balance": plan.GrantBalance,
		"grant_tokens":  plan.GrantTokens,
		"status":        "pending",
	}
	if err := h.db.Table("commercial_orders").Create(rec).Error; err != nil {
		errJSON(c, http.StatusInternalServerError, "创建订单失败："+err.Error())
		return
	}
	var created struct {
		ID           uint64    `gorm:"column:id" json:"id"`
		OrderNo      string    `gorm:"column:order_no" json:"order_no"`
		UserID       uint64    `gorm:"column:user_id" json:"user_id"`
		PlanID       uint64    `gorm:"column:plan_id" json:"plan_id"`
		PlanName     string    `gorm:"column:plan_name" json:"plan_name"`
		ChannelCode  string    `gorm:"column:channel_code" json:"channel_code"`
		CouponCode   string    `gorm:"column:coupon_code" json:"coupon_code"`
		OriginalYuan float64   `gorm:"column:original_yuan" json:"original_yuan"`
		DiscountYuan float64   `gorm:"column:discount_yuan" json:"discount_yuan"`
		PayableYuan  float64   `gorm:"column:payable_yuan" json:"payable_yuan"`
		GrantBalance float64   `gorm:"column:grant_balance" json:"grant_balance"`
		Status       string    `gorm:"column:status" json:"status"`
		CreatedAt    time.Time `gorm:"column:created_at" json:"created_at"`
	}
	h.db.Table("commercial_orders").Where("order_no = ?", orderNo).First(&created)
	okJSON(c, created)
}

func (h *PaperGraduateHandler) PayCommercialOrder(c *gin.Context) {
	uid, ok := middleware.UserIDFromContext(c)
	if !ok {
		errJSON(c, http.StatusUnauthorized, "unauthorized")
		return
	}
	orderID, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || orderID == 0 {
		errJSON(c, http.StatusBadRequest, "无效订单ID")
		return
	}
	var ord struct {
		ID          uint64  `gorm:"column:id"`
		OrderNo     string  `gorm:"column:order_no"`
		UserID      uint64  `gorm:"column:user_id"`
		ChannelCode string  `gorm:"column:channel_code"`
		PayableYuan float64 `gorm:"column:payable_yuan"`
		Status      string  `gorm:"column:status"`
	}
	if err := h.db.Table("commercial_orders").Where("id = ? AND user_id = ?", orderID, uid).First(&ord).Error; err != nil {
		errJSON(c, http.StatusNotFound, "订单不存在")
		return
	}
	if ord.Status == "paid" {
		okJSON(c, gin.H{"paid": true, "order_no": ord.OrderNo, "message": "订单已支付完成"})
		return
	}

	var ch struct {
		Mode      string `gorm:"column:mode"`
		AppID     string `gorm:"column:app_id"`
		IsEnabled bool   `gorm:"column:is_enabled"`
	}
	_ = h.db.Table("commercial_payment_channels").Where("code = ?", ord.ChannelCode).First(&ch).Error

	// Sandbox mode settles immediately so users/evaluators can test end-to-end payment + balance + membership!
	if ord.ChannelCode == "sandbox_instant" || ch.Mode == "sandbox" || ch.AppID == "" {
		if err := billing.SettleOrder(h.db, ord.ID, "SANDBOX_"+ord.OrderNo); err != nil {
			errJSON(c, http.StatusBadRequest, err.Error())
			return
		}
		var newWallet struct {
			WalletBalance float64 `gorm:"column:wallet_balance"`
			TokenBalance  int64   `gorm:"column:token_balance"`
		}
		_ = h.db.Table("users").Select("wallet_balance, token_balance").Where("id = ?", uid).First(&newWallet).Error
		okJSON(c, gin.H{
			"paid":           true,
			"mode":           "sandbox",
			"order_no":       ord.OrderNo,
			"wallet_balance": newWallet.WalletBalance,
			"token_balance":  newWallet.TokenBalance,
			"message":        "沙箱支付成功，统一 Token、算力余额与会员权益已实时到账！",
		})
		return
	}

	// Live gateway mode returns checkout parameters for WeChat / Alipay / Stripe
	okJSON(c, gin.H{
		"paid":        false,
		"mode":        "live",
		"channel":     ord.ChannelCode,
		"order_no":    ord.OrderNo,
		"payable":     ord.PayableYuan,
		"qr_code_url": fmt.Sprintf("airs://pay/%s/%s?amount=%.2f", ord.ChannelCode, ord.OrderNo, ord.PayableYuan),
		"message":     "已生成正式收银台支付单，完成扫码后等待支付回调或由超管在订单列表核销确认。",
	})
}

// ==================== Super Admin Commercial Control Plane ====================

func (h *AdminHandler) GetCommercialOverview(c *gin.Context) {
	var totalRevenue float64
	var paidOrders int64
	var todayRevenue float64
	var activeMembers int64
	var totalUsage int64
	var totalChargedTokens int64

	h.db.Table("commercial_orders").Select("COALESCE(SUM(payable_yuan), 0)").Where("status = 'paid'").Scan(&totalRevenue)
	h.db.Table("commercial_orders").Where("status = 'paid'").Count(&paidOrders)
	todayStart := time.Now().Format("2006-01-02") + " 00:00:00"
	h.db.Table("commercial_orders").Select("COALESCE(SUM(payable_yuan), 0)").Where("status = 'paid' AND paid_at >= ?", todayStart).Scan(&todayRevenue)
	h.db.Table("commercial_user_memberships").Where("expires_at > NOW()").Count(&activeMembers)
	h.db.Table("commercial_usage_ledger").Count(&totalUsage)
	h.db.Table("commercial_usage_ledger").Select("COALESCE(SUM(charged_tokens), 0)").Scan(&totalChargedTokens)

	var plans []map[string]any
	h.db.Table("commercial_plans").Order("sort_order ASC, id ASC").Find(&plans)

	var channels []map[string]any
	h.db.Table("commercial_payment_channels").Order("id ASC").Find(&channels)
	for i := range channels {
		if sec, ok := channels[i]["api_secret"].(string); ok && len(sec) > 8 {
			channels[i]["api_secret_masked"] = sec[:4] + "****" + sec[len(sec)-4:]
		} else if sec != "" {
			channels[i]["api_secret_masked"] = "****"
		} else {
			channels[i]["api_secret_masked"] = ""
		}
		channels[i]["api_secret"] = ""
	}

	var pricing []map[string]any
	h.db.Table("commercial_pricing_rules").Order("id ASC").Find(&pricing)

	var orders []map[string]any
	h.db.Table("commercial_orders").Order("id DESC").Limit(50).Find(&orders)

	var usage []map[string]any
	h.db.Table("commercial_usage_ledger").Order("id DESC").Limit(50).Find(&usage)

	var tokenRatios []billing.ModelTokenRatio
	h.db.Table("commercial_model_token_ratios").Order("sort_order ASC, id ASC").Find(&tokenRatios)

	okJSON(c, gin.H{
		"kpi": gin.H{
			"total_revenue":        totalRevenue,
			"today_revenue":        todayRevenue,
			"paid_orders":          paidOrders,
			"active_members":       activeMembers,
			"total_usage":          totalUsage,
			"total_charged_tokens": totalChargedTokens,
		},
		"plans":        plans,
		"channels":     channels,
		"pricing":      pricing,
		"token_ratios": tokenRatios,
		"orders":       orders,
		"usage":        usage,
	})
}

func (h *AdminHandler) SaveCommercialPlan(c *gin.Context) {
	var req struct {
		ID             uint64   `json:"id"`
		Code           string   `json:"code"`
		Name           string   `json:"name"`
		PlanType       string   `json:"plan_type"`
		Badge          string   `json:"badge"`
		PriceYuan      float64  `json:"price_yuan"`
		OriginalYuan   float64  `json:"original_yuan"`
		GrantBalance   float64  `json:"grant_balance"`
		GrantTokens    int64    `json:"grant_tokens"`
		DurationDays   int      `json:"duration_days"`
		SeatLimit      int      `json:"seat_limit"`
		DailyFreeBonus int      `json:"daily_free_bonus"`
		Features       []string `json:"features"`
		FeaturesJSON   string   `json:"features_json"`
		SortOrder      int      `json:"sort_order"`
		IsEnabled      *bool    `json:"is_enabled"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	req.Code = strings.TrimSpace(req.Code)
	req.Name = strings.TrimSpace(req.Name)
	if req.Code == "" || req.Name == "" {
		errJSON(c, http.StatusBadRequest, "请填写套餐编码与名称")
		return
	}
	if req.PlanType == "" {
		req.PlanType = "subscription"
	}
	if req.SeatLimit <= 0 {
		req.SeatLimit = 1
	}
	featJSON := strings.TrimSpace(req.FeaturesJSON)
	if len(req.Features) > 0 {
		b, _ := json.Marshal(req.Features)
		featJSON = string(b)
	}
	if featJSON == "" {
		featJSON = "[]"
	}
	enabled := 1
	if req.IsEnabled != nil && !*req.IsEnabled {
		enabled = 0
	}
	payload := map[string]any{
		"code":             req.Code,
		"name":             req.Name,
		"plan_type":        req.PlanType,
		"badge":            strings.TrimSpace(req.Badge),
		"price_yuan":       req.PriceYuan,
		"original_yuan":    req.OriginalYuan,
		"grant_balance":    req.GrantBalance,
		"grant_tokens":     req.GrantTokens,
		"duration_days":    req.DurationDays,
		"seat_limit":       req.SeatLimit,
		"daily_free_bonus": req.DailyFreeBonus,
		"features_json":    featJSON,
		"sort_order":       req.SortOrder,
		"is_enabled":       enabled,
	}
	if req.ID > 0 {
		if err := h.db.Table("commercial_plans").Where("id = ?", req.ID).Updates(payload).Error; err != nil {
			errJSON(c, http.StatusBadRequest, "更新套餐失败："+err.Error())
			return
		}
		okJSON(c, gin.H{"id": req.ID})
		return
	}
	if err := h.db.Table("commercial_plans").Create(payload).Error; err != nil {
		errJSON(c, http.StatusBadRequest, "新增套餐失败："+err.Error())
		return
	}
	okJSON(c, gin.H{"saved": true})
}

func (h *AdminHandler) DeleteCommercialPlan(c *gin.Context) {
	id, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || id == 0 {
		errJSON(c, http.StatusBadRequest, "无效 ID")
		return
	}
	h.db.Table("commercial_plans").Where("id = ?", id).Delete(nil)
	okJSON(c, gin.H{"deleted": true})
}

func (h *AdminHandler) UpdatePaymentChannel(c *gin.Context) {
	code := strings.TrimSpace(c.Param("code"))
	var req struct {
		Name      string `json:"name"`
		Mode      string `json:"mode"`
		AppID     string `json:"app_id"`
		MchID     string `json:"mch_id"`
		APISecret string `json:"api_secret"`
		NotifyURL string `json:"notify_url"`
		IsEnabled *bool  `json:"is_enabled"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	updates := map[string]any{
		"mode":       req.Mode,
		"app_id":     strings.TrimSpace(req.AppID),
		"mch_id":     strings.TrimSpace(req.MchID),
		"notify_url": strings.TrimSpace(req.NotifyURL),
	}
	if strings.TrimSpace(req.Name) != "" {
		updates["name"] = strings.TrimSpace(req.Name)
	}
	if strings.TrimSpace(req.APISecret) != "" {
		updates["api_secret"] = strings.TrimSpace(req.APISecret)
	}
	if req.IsEnabled != nil {
		if *req.IsEnabled {
			updates["is_enabled"] = 1
		} else {
			updates["is_enabled"] = 0
		}
	}
	h.db.Table("commercial_payment_channels").Where("code = ?", code).Updates(updates)
	okJSON(c, gin.H{"code": code, "updated": true})
}

func (h *AdminHandler) UpdatePricingRule(c *gin.Context) {
	actionCode := strings.TrimSpace(c.Param("action_code"))
	var req struct {
		ActionName     string  `json:"action_name"`
		PriceYuan      float64 `json:"price_yuan"`
		FreeDailyQuota int     `json:"free_daily_quota"`
		IsEnabled      *bool   `json:"is_enabled"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	updates := map[string]any{
		"price_yuan":       req.PriceYuan,
		"free_daily_quota": req.FreeDailyQuota,
	}
	if strings.TrimSpace(req.ActionName) != "" {
		updates["action_name"] = strings.TrimSpace(req.ActionName)
	}
	if req.IsEnabled != nil {
		if *req.IsEnabled {
			updates["is_enabled"] = 1
		} else {
			updates["is_enabled"] = 0
		}
	}
	h.db.Table("commercial_pricing_rules").Where("action_code = ?", actionCode).Updates(updates)
	okJSON(c, gin.H{"action_code": actionCode, "updated": true})
}

func (h *AdminHandler) ConfirmOrderAdmin(c *gin.Context) {
	id, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || id == 0 {
		errJSON(c, http.StatusBadRequest, "无效订单ID")
		return
	}
	if err := billing.SettleOrder(h.db, id, "ADMIN_MANUAL_"+time.Now().Format("20060102150405")); err != nil {
		errJSON(c, http.StatusBadRequest, err.Error())
		return
	}
	okJSON(c, gin.H{"confirmed": true})
}

func (h *AdminHandler) RefundOrderAdmin(c *gin.Context) {
	id, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || id == 0 {
		errJSON(c, http.StatusBadRequest, "无效订单ID")
		return
	}
	tx := h.db.Begin()
	var ord struct {
		ID           uint64  `gorm:"column:id"`
		OrderNo      string  `gorm:"column:order_no"`
		UserID       uint64  `gorm:"column:user_id"`
		GrantBalance float64 `gorm:"column:grant_balance"`
		GrantTokens  int64   `gorm:"column:grant_tokens"`
		Status       string  `gorm:"column:status"`
	}
	if err := tx.Table("commercial_orders").Where("id = ?", id).First(&ord).Error; err != nil {
		tx.Rollback()
		errJSON(c, http.StatusNotFound, "订单不存在")
		return
	}
	if ord.Status != "paid" {
		tx.Rollback()
		errJSON(c, http.StatusBadRequest, "仅已支付订单支持退款")
		return
	}
	tx.Table("commercial_orders").Where("id = ?", id).Update("status", "refunded")
	if ord.GrantBalance > 0 {
		var bal float64
		tx.Table("users").Select("wallet_balance").Where("id = ?", ord.UserID).Scan(&bal)
		newBal := bal - ord.GrantBalance
		if newBal < 0 {
			newBal = 0
		}
		tx.Table("users").Where("id = ?", ord.UserID).Update("wallet_balance", newBal)
		tx.Table("user_wallet_flows").Create(map[string]any{
			"user_id":       ord.UserID,
			"type":          "refund",
			"amount":        -ord.GrantBalance,
			"currency":      "CNY",
			"balance_after": newBal,
			"ref_type":      "commercial_order_refund",
			"ref_id":        ord.ID,
			"remark":        fmt.Sprintf("超管退款冲正（单号 %s）", ord.OrderNo),
		})
	}
	if ord.GrantTokens > 0 {
		var tokBal int64
		tx.Table("users").Select("token_balance").Where("id = ?", ord.UserID).Scan(&tokBal)
		newTok := tokBal - ord.GrantTokens
		if newTok < 0 {
			newTok = 0
		}
		tx.Table("users").Where("id = ?", ord.UserID).Update("token_balance", newTok)
	}
	tx.Commit()
	okJSON(c, gin.H{"refunded": true})
}

// ==================== Super Admin Model Token Ratio Mapping CRUD ====================

func (h *AdminHandler) SaveModelTokenRatio(c *gin.Context) {
	var req struct {
		ID              uint64  `json:"id"`
		ModelPattern    string  `json:"model_pattern"`
		DisplayName     string  `json:"display_name"`
		ProviderHint    string  `json:"provider_hint"`
		InputRatio      float64 `json:"input_ratio"`
		OutputRatio     float64 `json:"output_ratio"`
		MinChargeTokens int     `json:"min_charge_tokens"`
		SortOrder       int     `json:"sort_order"`
		IsEnabled       *bool   `json:"is_enabled"`
		Remark          string  `json:"remark"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数格式错误")
		return
	}
	req.ModelPattern = strings.TrimSpace(req.ModelPattern)
	if req.ModelPattern == "" {
		errJSON(c, http.StatusBadRequest, "请填写模型名称或前缀通配符（如 deepseek-chat / claude-sonnet*）")
		return
	}
	if req.InputRatio < 0 || req.OutputRatio < 0 {
		errJSON(c, http.StatusBadRequest, "折算倍率不能为负数")
		return
	}
	if req.DisplayName == "" {
		req.DisplayName = req.ModelPattern
	}
	enabled := 1
	if req.IsEnabled != nil && !*req.IsEnabled {
		enabled = 0
	}
	payload := map[string]any{
		"model_pattern":     req.ModelPattern,
		"display_name":      strings.TrimSpace(req.DisplayName),
		"provider_hint":     strings.TrimSpace(req.ProviderHint),
		"input_ratio":       req.InputRatio,
		"output_ratio":      req.OutputRatio,
		"min_charge_tokens": req.MinChargeTokens,
		"sort_order":        req.SortOrder,
		"is_enabled":        enabled,
		"remark":            strings.TrimSpace(req.Remark),
	}
	if req.ID > 0 {
		if err := h.db.Table("commercial_model_token_ratios").Where("id = ?", req.ID).Updates(payload).Error; err != nil {
			errJSON(c, http.StatusBadRequest, "更新模型倍率失败："+err.Error())
			return
		}
		okJSON(c, gin.H{"id": req.ID, "updated": true})
		return
	}
	if err := h.db.Table("commercial_model_token_ratios").Create(payload).Error; err != nil {
		errJSON(c, http.StatusBadRequest, "新增模型倍率失败："+err.Error())
		return
	}
	okJSON(c, gin.H{"saved": true})
}

func (h *AdminHandler) DeleteModelTokenRatio(c *gin.Context) {
	id, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || id == 0 {
		errJSON(c, http.StatusBadRequest, "无效 ID")
		return
	}
	h.db.Table("commercial_model_token_ratios").Where("id = ?", id).Delete(nil)
	okJSON(c, gin.H{"deleted": true})
}

func (h *AdminHandler) SimulateModelTokenCharge(c *gin.Context) {
	var req struct {
		ModelName    string `json:"model_name"`
		ProviderCode string `json:"provider_code"`
		RawInTokens  int    `json:"raw_in_tokens"`
		RawOutTokens int    `json:"raw_out_tokens"`
		ApplyUserID  uint64 `json:"apply_user_id"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}
	if req.ApplyUserID > 0 {
		settled, err := billing.SettleTokenUsage(h.db, billing.TokenSettleInput{
			UserID:       req.ApplyUserID,
			SceneCode:    "token_ratio_test",
			ActionName:   fmt.Sprintf("模型倍率实测 · %s", req.ModelName),
			ModelName:    req.ModelName,
			ProviderCode: req.ProviderCode,
			RawInTokens:  req.RawInTokens,
			RawOutTokens: req.RawOutTokens,
		})
		if err != nil {
			errJSON(c, http.StatusInternalServerError, err.Error())
			return
		}
		okJSON(c, settled)
		return
	}
	ratio := billing.ResolveModelRatio(h.db, req.ModelName, req.ProviderCode)
	charged := billing.ComputeChargedTokens(req.RawInTokens, req.RawOutTokens, ratio)
	okJSON(c, gin.H{
		"matched_pattern":   ratio.ModelPattern,
		"display_name":      ratio.DisplayName,
		"input_ratio":       ratio.InputRatio,
		"output_ratio":      ratio.OutputRatio,
		"min_charge_tokens": ratio.MinChargeTokens,
		"raw_in_tokens":     req.RawInTokens,
		"raw_out_tokens":    req.RawOutTokens,
		"charged_tokens":    charged,
	})
}

// ==================== Skill URL / Markdown Upload Hot-Import ====================

func (h *AdminHandler) ImportSkillFromURLOrText(c *gin.Context) {
	var req struct {
		URL               string `json:"url"`
		RawMarkdown       string `json:"raw_markdown"`
		FileName          string `json:"file_name"`
		AutoMountResearch *bool  `json:"auto_mount_research"`
	}
	if err := c.ShouldBindJSON(&req); err != nil {
		errJSON(c, http.StatusBadRequest, "参数错误")
		return
	}

	content := strings.TrimSpace(req.RawMarkdown)
	sourceLabel := strings.TrimSpace(req.FileName)
	if content == "" && strings.TrimSpace(req.URL) != "" {
		u := strings.TrimSpace(req.URL)
		// Convert GitHub blob URL to raw URL automatically!
		if strings.Contains(u, "github.com/") && strings.Contains(u, "/blob/") {
			u = strings.Replace(u, "https://github.com/", "https://raw.githubusercontent.com/", 1)
			u = strings.Replace(u, "/blob/", "/", 1)
		}
		client := &http.Client{Timeout: 15 * time.Second}
		resp, err := client.Get(u)
		if err != nil {
			errJSON(c, http.StatusBadRequest, "拉取远程 SKILL.md 失败："+err.Error())
			return
		}
		defer resp.Body.Close()
		if resp.StatusCode < 200 || resp.StatusCode >= 300 {
			errJSON(c, http.StatusBadRequest, fmt.Sprintf("远程返回 HTTP %d", resp.StatusCode))
			return
		}
		rawBytes, _ := io.ReadAll(io.LimitReader(resp.Body, 512*1024))
		content = strings.TrimSpace(string(rawBytes))
		sourceLabel = u
	}

	if content == "" {
		errJSON(c, http.StatusBadRequest, "请提供 GitHub Raw URL 或上传 SKILL.md 文件内容")
		return
	}

	// Write into local skills/<slug>/SKILL.md so it's persisted on disk too, then hot-sync!
	slug := extractSlugFromSkill(content, sourceLabel)
	wd, _ := os.Getwd()
	targetDir := filepath.Join(wd, "skills", slug)
	if err := os.MkdirAll(targetDir, 0o755); err != nil {
		errJSON(c, http.StatusInternalServerError, "创建技能目录失败："+err.Error())
		return
	}
	targetFile := filepath.Join(targetDir, "SKILL.md")
	if err := os.WriteFile(targetFile, []byte(content+"\n"), 0o644); err != nil {
		errJSON(c, http.StatusInternalServerError, "写入 SKILL.md 失败："+err.Error())
		return
	}

	autoMount := true
	if req.AutoMountResearch != nil {
		autoMount = *req.AutoMountResearch
	}
	syncRes, err := agentruntime.SyncDiskSkills(h.db, wd, autoMount)
	if err != nil {
		errJSON(c, http.StatusInternalServerError, "热入库失败："+err.Error())
		return
	}
	okJSON(c, gin.H{
		"saved_path":   "skills/" + slug + "/SKILL.md",
		"synced_count": syncRes.SyncedCount,
		"synced_codes": syncRes.SyncedCodes,
	})
}

func extractSlugFromSkill(raw, hint string) string {
	lines := strings.Split(raw, "\n")
	for _, ln := range lines {
		t := strings.TrimSpace(ln)
		lower := strings.ToLower(t)
		if strings.HasPrefix(lower, "code:") || strings.HasPrefix(lower, "name:") {
			parts := strings.SplitN(t, ":", 2)
			if len(parts) == 2 {
				val := strings.Trim(strings.TrimSpace(parts[1]), `"'`)
				clean := sanitizeSlug(val)
				if clean != "" {
					return clean
				}
			}
		}
	}
	if hint != "" {
		base := strings.TrimSuffix(filepath.Base(hint), filepath.Ext(hint))
		if !strings.EqualFold(base, "SKILL") {
			if clean := sanitizeSlug(base); clean != "" {
				return clean
			}
		}
	}
	return fmt.Sprintf("imported_%d", time.Now().Unix())
}

func sanitizeSlug(s string) string {
	var b strings.Builder
	for _, r := range strings.ToLower(s) {
		if (r >= 'a' && r <= 'z') || (r >= '0' && r <= '9') || r == '.' || r == '_' || r == '-' {
			b.WriteRune(r)
		}
	}
	return strings.Trim(b.String(), ".-_")
}

// ==================== Master University .docx Template Upload ====================

func (h *AdminHandler) UploadFormatTemplateDocx(c *gin.Context) {
	id, err := strconv.ParseUint(c.Param("id"), 10, 64)
	if err != nil || id == 0 {
		errJSON(c, http.StatusBadRequest, "无效模板ID")
		return
	}
	file, err := c.FormFile("file")
	if err != nil {
		errJSON(c, http.StatusBadRequest, "请上传 .docx 格式的高校/期刊母版文件")
		return
	}
	if !strings.HasSuffix(strings.ToLower(file.Filename), ".docx") {
		errJSON(c, http.StatusBadRequest, "仅支持标准 .docx Word 母版文件")
		return
	}
	wd, _ := os.Getwd()
	dir := filepath.Join(wd, "storage", "templates")
	if err := os.MkdirAll(dir, 0o755); err != nil {
		errJSON(c, http.StatusInternalServerError, "创建模板目录失败")
		return
	}
	relPath := filepath.Join("storage", "templates", fmt.Sprintf("tpl_%d.docx", id))
	absPath := filepath.Join(wd, relPath)
	if err := c.SaveUploadedFile(file, absPath); err != nil {
		errJSON(c, http.StatusInternalServerError, "保存母版文件失败："+err.Error())
		return
	}
	h.db.Table("paper_format_templates").Where("id = ?", id).Update("template_docx_path", relPath)
	okJSON(c, gin.H{"id": id, "template_docx_path": relPath, "filename": file.Filename})
}
