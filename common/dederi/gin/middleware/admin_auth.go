package middleware

import (
	"net/http"
	"strings"

	"github.com/gin-gonic/gin"
	"github.com/qingpeng2016/ai-agent-paper/common/auth"
)

const ContextAdminKey = "adminClaims"

func adminTokenFromRequest(c *gin.Context) string {
	if raw := strings.TrimSpace(c.GetHeader("Authorization")); raw != "" {
		return strings.TrimSpace(strings.TrimPrefix(raw, "Bearer "))
	}
	if cookie, err := c.Cookie(auth.AdminTokenCookie); err == nil {
		return strings.TrimSpace(cookie)
	}
	return ""
}

func RequireAdminAuth(c *gin.Context) {
	token := adminTokenFromRequest(c)
	if token == "" {
		c.AbortWithStatusJSON(http.StatusUnauthorized, gin.H{"code": 401, "message": "请先登录超管后台", "data": nil})
		return
	}
	claims, err := auth.ParseAdminToken(token)
	if err != nil {
		c.AbortWithStatusJSON(http.StatusUnauthorized, gin.H{"code": 401, "message": "管理员登录态已失效", "data": nil})
		return
	}
	c.Set(ContextAdminKey, claims)
	c.Next()
}

func AdminClaimsFromContext(c *gin.Context) (*auth.AdminClaims, bool) {
	v, ok := c.Get(ContextAdminKey)
	if !ok {
		return nil, false
	}
	claims, ok := v.(*auth.AdminClaims)
	return claims, ok
}
