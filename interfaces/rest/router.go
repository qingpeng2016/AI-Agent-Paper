package rest

import (
	"context"
	"errors"
	"net/http"
	"strings"

	ginMiddleware "github.com/qingpeng2016/ai-agent-paper/common/dederi/gin/middleware"
	"github.com/qingpeng2016/ai-agent-paper/common/notification"
	conf2 "github.com/qingpeng2016/ai-agent-paper/conf"
	"github.com/qingpeng2016/ai-agent-paper/interfaces/handler"

	"github.com/gin-gonic/gin"
	"go.uber.org/zap"
)

type Router struct {
	httpServer             *http.Server
	setting                *conf2.Config
	userHandler            *handler.UserHandler
	inviteRebateHandler    *handler.InviteRebateHandler
	couponHandler          *handler.CouponHandler
	trackingHandler        *handler.TrackingHandler
	paperLiteratureHandler    *handler.PaperLiteratureHandler
	paperTopicDiscoveryHandler *handler.PaperTopicDiscoveryHandler
	paperManuscriptHandler       *handler.PaperManuscriptHandler
	paperLiteratureReviewHandler *handler.PaperLiteratureReviewHandler
	paperExperimentPlanHandler   *handler.PaperExperimentPlanHandler
	paperUserLiteratureHandler   *handler.PaperUserLiteratureHandler
	paperFigureHandler                 *handler.PaperFigureHandler
	paperManuscriptSubmissionHandler   *handler.PaperManuscriptSubmissionHandler
	paperGraduateHandler               *handler.PaperGraduateHandler
	paperProHandler                    *handler.PaperProHandler
	adminHandler                       *handler.AdminHandler
}

func NewRouter(
	setting *conf2.Config,
	userHandler *handler.UserHandler,
	inviteRebateHandler *handler.InviteRebateHandler,
	couponHandler *handler.CouponHandler,
	trackingHandler *handler.TrackingHandler,
	paperLiteratureHandler *handler.PaperLiteratureHandler,
	paperTopicDiscoveryHandler *handler.PaperTopicDiscoveryHandler,
	paperManuscriptHandler *handler.PaperManuscriptHandler,
	paperLiteratureReviewHandler *handler.PaperLiteratureReviewHandler,
	paperExperimentPlanHandler *handler.PaperExperimentPlanHandler,
	paperUserLiteratureHandler *handler.PaperUserLiteratureHandler,
	paperFigureHandler *handler.PaperFigureHandler,
	paperManuscriptSubmissionHandler *handler.PaperManuscriptSubmissionHandler,
	paperGraduateHandler *handler.PaperGraduateHandler,
	paperProHandler *handler.PaperProHandler,
	adminHandler *handler.AdminHandler,
) *Router {
	return &Router{
		setting:                      setting,
		userHandler:                  userHandler,
		inviteRebateHandler:          inviteRebateHandler,
		couponHandler:                couponHandler,
		trackingHandler:              trackingHandler,
		paperLiteratureHandler:       paperLiteratureHandler,
		paperTopicDiscoveryHandler:   paperTopicDiscoveryHandler,
		paperManuscriptHandler:       paperManuscriptHandler,
		paperLiteratureReviewHandler: paperLiteratureReviewHandler,
		paperExperimentPlanHandler:   paperExperimentPlanHandler,
		paperUserLiteratureHandler:   paperUserLiteratureHandler,
		paperFigureHandler:                 paperFigureHandler,
		paperManuscriptSubmissionHandler:   paperManuscriptSubmissionHandler,
		paperGraduateHandler:               paperGraduateHandler,
		paperProHandler:                    paperProHandler,
		adminHandler:                       adminHandler,
	}
}

func (r *Router) setupRouters() *gin.Engine {
	engine := gin.Default()
	engine.Use(ginMiddleware.TraceRequestLog, ginMiddleware.CORSMiddleware)

	v1 := engine.Group("/api/v1")
	{
		v1.POST("/users/register", r.userHandler.Register)
		v1.POST("/users/login", r.userHandler.Login)
		v1.POST("/users/logout", r.userHandler.Logout)
		v1.GET("/coupon-campaigns/register-promo", r.couponHandler.RegisterPromo)
		v1.POST("/tracking/events", r.trackingHandler.ReportEvents)

		paper := v1.Group("/paper")
		{
			paper.GET("/topic-discovery/form-options", r.paperTopicDiscoveryHandler.GetFormOptions)
		}
	}

	paperAuth := engine.Group("/api/v1/paper", ginMiddleware.RequireAuth)
	{
		paperAuth.POST("/topic-discovery/run", r.paperTopicDiscoveryHandler.PostRun)
		paperAuth.POST("/topic-discovery/run/resume", r.paperTopicDiscoveryHandler.PostResumeRun)
		paperAuth.GET("/topic-discovery/run/current", r.paperTopicDiscoveryHandler.GetCurrentRun)
		paperAuth.POST("/topic-discovery/run/cancel", r.paperTopicDiscoveryHandler.PostCancelRun)
		paperAuth.POST("/topic-discovery/confirm-round", r.paperTopicDiscoveryHandler.PostConfirmRound)
		paperAuth.POST("/topic-discovery/commit-manuscript", r.paperTopicDiscoveryHandler.PostCommitManuscript)
		paperAuth.GET("/user-literature/categories", r.paperUserLiteratureHandler.GetUserLiteratureCategories)
		paperAuth.GET("/user-literature/categories/literature-ids", r.paperUserLiteratureHandler.GetUserLiteratureCategoryLiteratureIDs)
		paperAuth.PUT("/user-literature/categories/literature-membership", r.paperUserLiteratureHandler.PutUserLiteratureCategoryLiterature)
		paperAuth.POST("/user-literature/categories", r.paperUserLiteratureHandler.PostCreateUserLiteratureCategory)
		paperAuth.PUT("/user-literature/categories", r.paperUserLiteratureHandler.PutUpdateUserLiteratureCategory)
		paperAuth.GET("/user-literature/manuscripts-with-literature", r.paperUserLiteratureHandler.GetManuscriptsWithLiterature)
		paperAuth.GET("/user-literature/manuscripts/literature-ids", r.paperUserLiteratureHandler.GetManuscriptLiteratureIDs)
		paperAuth.PUT("/user-literature/manuscripts/literature-membership", r.paperUserLiteratureHandler.PutManuscriptLiteratureMembership)
		paperAuth.GET("/user-literature", r.paperUserLiteratureHandler.GetUserLiterature)
		paperAuth.GET("/figures/categories", r.paperFigureHandler.GetFigureCategories)
		paperAuth.GET("/figures/categories/figure-ids", r.paperFigureHandler.GetFigureCategoryFigureIDs)
		paperAuth.PUT("/figures/categories/figure-membership", r.paperFigureHandler.PutFigureCategoryFigure)
		paperAuth.POST("/figures/categories", r.paperFigureHandler.PostCreateFigureCategory)
		paperAuth.PUT("/figures/categories", r.paperFigureHandler.PutUpdateFigureCategory)
		paperAuth.GET("/figures/manuscripts-with-figures", r.paperFigureHandler.GetManuscriptsWithFigures)
		paperAuth.GET("/figures/manuscripts/figure-ids", r.paperFigureHandler.GetManuscriptFigureIDs)
		paperAuth.PUT("/figures/manuscripts/figure-membership", r.paperFigureHandler.PutManuscriptFigureMembership)
		paperAuth.GET("/figures", r.paperFigureHandler.GetFigures)
		paperAuth.GET("/manuscripts", r.paperManuscriptHandler.GetManuscripts)
		paperAuth.POST("/manuscripts", r.paperManuscriptHandler.PostCreateManuscript)
		paperAuth.POST("/manuscripts/set-current", r.paperManuscriptHandler.PostSetCurrentManuscript)
		paperAuth.GET("/literature-reviews", r.paperLiteratureReviewHandler.GetLiteratureReviews)
		paperAuth.GET("/literature-reviews/detail", r.paperLiteratureReviewHandler.GetLiteratureReviewDetail)
		paperAuth.POST("/literature-reviews/soft-delete", r.paperLiteratureReviewHandler.PostSoftDeleteLiteratureReview)
		paperAuth.POST("/literature-reviews/generate-experiment-plan", r.paperLiteratureReviewHandler.PostGenerateExperimentPlan)
		paperAuth.GET("/experiment-plans", r.paperExperimentPlanHandler.GetExperimentPlans)
		paperAuth.GET("/experiment-plans/detail", r.paperExperimentPlanHandler.GetExperimentPlanDetail)
		paperAuth.POST("/experiment-plans/upload-experiment-data", r.paperExperimentPlanHandler.PostUploadExperimentData)
		paperAuth.POST("/experiment-plans/delete-experiment-data", r.paperExperimentPlanHandler.PostDeleteExperimentData)
		paperAuth.GET("/manuscript-submissions", r.paperManuscriptSubmissionHandler.GetManuscriptSubmissions)
		paperAuth.GET("/manuscript-submissions/detail", r.paperManuscriptSubmissionHandler.GetManuscriptSubmissionDetail)
		paperAuth.POST("/manuscript-submissions", r.paperManuscriptSubmissionHandler.PostCreateManuscriptSubmission)
		paperAuth.PUT("/manuscript-submissions/revision", r.paperManuscriptSubmissionHandler.PutManuscriptSubmissionRevision)
		paperAuth.POST("/manuscript-submissions/mark-resubmitted", r.paperManuscriptSubmissionHandler.PostMarkManuscriptSubmissionResubmitted)
		paperAuth.POST("/manuscript-submissions/upload-main-pdf", r.paperManuscriptSubmissionHandler.PostUploadManuscriptSubmissionPDF)

		// 研究生核心能力：精读矩阵 / 论文分章写作与核对导出 / 审稿修回 Rebuttal / 组会与课程汇报
		paperAuth.GET("/reading-matrix", r.paperGraduateHandler.ListReadingMatrix)
		paperAuth.POST("/reading-matrix", r.paperGraduateHandler.CreateReadingMatrix)
		paperAuth.PUT("/reading-matrix/:id", r.paperGraduateHandler.UpdateReadingMatrix)
		paperAuth.DELETE("/reading-matrix/:id", r.paperGraduateHandler.DeleteReadingMatrix)
		paperAuth.POST("/reading-matrix/auto-extract", r.paperGraduateHandler.AutoExtractReadingMatrix)
		paperAuth.GET("/reading-matrix/bibtex", r.paperGraduateHandler.ExportReadingMatrixBibtex)

		paperAuth.GET("/writing/sections", r.paperGraduateHandler.ListWritingSections)
		paperAuth.PUT("/writing/sections/:id", r.paperGraduateHandler.SaveWritingSection)
		paperAuth.POST("/writing/sections/:id/polish", r.paperGraduateHandler.PolishWritingSection)
		paperAuth.POST("/writing/sections/:id/polish-stream", r.paperGraduateHandler.PolishWritingSectionStream)
		paperAuth.POST("/writing/sections/:id/diff", r.paperGraduateHandler.ResolveSectionDiff)
		paperAuth.GET("/writing/sections/:id/versions", r.paperGraduateHandler.ListSectionVersions)
		paperAuth.POST("/writing/sections/:id/versions/:vid/restore", r.paperGraduateHandler.RestoreSectionVersion)
		paperAuth.GET("/writing/disclosure", r.paperGraduateHandler.GetAIDisclosure)
		paperAuth.GET("/writing/templates", r.paperGraduateHandler.ListFormatTemplates)
		paperAuth.POST("/writing/audit", r.paperGraduateHandler.RunManuscriptAudit)
		paperAuth.GET("/writing/audit/latest", r.paperGraduateHandler.LatestManuscriptAudit)
		paperAuth.GET("/writing/export", r.paperGraduateHandler.ExportManuscript)

		paperAuth.GET("/rebuttals", r.paperGraduateHandler.ListRebuttals)
		paperAuth.POST("/rebuttals", r.paperGraduateHandler.CreateRebuttal)
		paperAuth.PUT("/rebuttals/:id", r.paperGraduateHandler.UpdateRebuttal)
		paperAuth.DELETE("/rebuttals/:id", r.paperGraduateHandler.DeleteRebuttal)
		paperAuth.POST("/rebuttals/:id/draft", r.paperGraduateHandler.DraftRebuttalResponse)
		paperAuth.GET("/rebuttals/export", r.paperGraduateHandler.ExportRebuttalLetter)

		paperAuth.GET("/course-reports", r.paperGraduateHandler.ListCourseReports)
		paperAuth.POST("/course-reports", r.paperGraduateHandler.CreateCourseReport)
		paperAuth.PUT("/course-reports/:id", r.paperGraduateHandler.UpdateCourseReport)
		paperAuth.DELETE("/course-reports/:id", r.paperGraduateHandler.DeleteCourseReport)
		paperAuth.GET("/course-reports/:id/export", r.paperGraduateHandler.ExportCourseReport)

		// 研究生进阶刚需：PDF/BibTeX/DOI 导入、实验数据三线表与学术出图、导师批注分享
		paperAuth.POST("/reading-matrix/import-bibtex", r.paperProHandler.ImportBibTeXOrRIS)
		paperAuth.POST("/reading-matrix/import-doi", r.paperProHandler.ImportByDOI)
		paperAuth.POST("/reading-matrix/import-pdf", r.paperProHandler.ImportPDF)
		paperAuth.POST("/reading-matrix/import-zotero", r.paperProHandler.ImportFromZotero)
		paperAuth.GET("/reading-matrix/:id/pdf", r.paperProHandler.ServeReadingMatrixPDF)

		// 长链路异步自主科研流水线（Async Job Runner）
		paperAuth.POST("/jobs/start", r.paperGraduateHandler.StartAsyncPipeline)
		paperAuth.GET("/jobs", r.paperGraduateHandler.ListAsyncJobs)
		paperAuth.GET("/manuscripts/:id/mode", r.paperGraduateHandler.GetManuscriptMode)
		paperAuth.PUT("/manuscripts/:id/mode", r.paperGraduateHandler.UpdateManuscriptMode)
		paperAuth.PUT("/manuscripts/:id/citation-style", r.paperGraduateHandler.UpdateManuscriptCitationStyle)
		paperAuth.GET("/citation/styles", r.paperGraduateHandler.ListCitationStyles)
		paperAuth.GET("/paradigms", r.paperGraduateHandler.ListParadigms)
		paperAuth.GET("/manuscripts/:id/paradigm", r.paperGraduateHandler.GetManuscriptParadigm)
		paperAuth.PUT("/manuscripts/:id/paradigm", r.paperGraduateHandler.UpdateManuscriptParadigm)
		paperAuth.GET("/writing/citations/preview", r.paperGraduateHandler.PreviewCitations)
		paperAuth.POST("/manuscripts/:id/assemble-thesis", r.paperGraduateHandler.AssembleThesisFromSmallPapers)
		paperAuth.GET("/presubmit/reports", r.paperGraduateHandler.ListPreSubmitReports)
		paperAuth.POST("/presubmit/panel-review", r.paperGraduateHandler.RunFiveReviewerPanel)
		paperAuth.POST("/presubmit/double-blind", r.paperGraduateHandler.RunDoubleBlindScan)
		paperAuth.POST("/presubmit/cover-letter", r.paperGraduateHandler.GenerateCoverLetter)
		paperAuth.GET("/rebuttals/blind-table-docx", r.paperGraduateHandler.ExportBlindRevisionTableDocx)
		paperAuth.GET("/quick-tools/history", r.paperGraduateHandler.ListQuickToolRuns)
		paperAuth.POST("/quick-tools/run", r.paperGraduateHandler.RunQuickTool)
		paperAuth.POST("/data-charts/preview", r.paperProHandler.PreviewDataChart)
		paperAuth.GET("/data-charts", r.paperProHandler.ListDataCharts)
		paperAuth.POST("/data-charts", r.paperProHandler.CreateDataChart)
		paperAuth.DELETE("/data-charts/:id", r.paperProHandler.DeleteDataChart)
		paperAuth.GET("/advisor-reviews", r.paperProHandler.ListAdvisorReviews)
		paperAuth.POST("/advisor-reviews", r.paperProHandler.CreateAdvisorReview)
		paperAuth.PUT("/advisor-comments/:id/resolve", r.paperProHandler.ResolveAdvisorComment)

		// 热插拔 Agent + Skills 运行时接口（支持调用独立只读核对 Agent）
		paperAuth.GET("/agent/catalog", r.paperGraduateHandler.ListAgentCatalog)
		paperAuth.POST("/agent/run", r.paperGraduateHandler.RunAgentSkill)

		// 商业化收银台：套餐、配额、下单支付、消费账单
		paperAuth.GET("/commercial/overview", r.paperGraduateHandler.GetCommercialOverview)
		paperAuth.POST("/commercial/orders", r.paperGraduateHandler.CreateCommercialOrder)
		paperAuth.POST("/commercial/orders/:id/pay", r.paperGraduateHandler.PayCommercialOrder)
	}

	// 导师/同门免登录批注链接（token 校验）
	v1.GET("/public/review/:token", r.paperProHandler.GetPublicAdvisorReview)
	v1.POST("/public/review/:token/comments", r.paperProHandler.PostPublicAdvisorComment)
	// 正式支付渠道异步回调（微信 / 支付宝 / Stripe）
	v1.POST("/commercial/notify/:channel", r.paperGraduateHandler.PaymentWebhookNotify)

	// 超管后台认证与运营接口
	v1.POST("/admin/login", r.adminHandler.Login)
	adminAuth := engine.Group("/api/v1/admin", ginMiddleware.RequireAdminAuth)
	{
		adminAuth.GET("/me", r.adminHandler.Me)
		adminAuth.GET("/dashboard", r.adminHandler.Dashboard)
		adminAuth.GET("/users", r.adminHandler.ListUsers)
		adminAuth.PUT("/users/:id/status", r.adminHandler.UpdateUserStatus)
		adminAuth.POST("/users/:id/wallet", r.adminHandler.AdjustUserWallet)
		adminAuth.GET("/manuscripts", r.adminHandler.ListAllManuscripts)
		adminAuth.GET("/audit-reports", r.adminHandler.ListAllAuditReports)
		adminAuth.GET("/disciplines", r.adminHandler.ListDisciplines)
		adminAuth.POST("/disciplines", r.adminHandler.SaveDiscipline)
		adminAuth.DELETE("/disciplines/:id", r.adminHandler.DeleteDiscipline)
		adminAuth.GET("/venues", r.adminHandler.ListVenues)
		adminAuth.POST("/venues", r.adminHandler.SaveVenue)
		adminAuth.DELETE("/venues/:id", r.adminHandler.DeleteVenue)
		adminAuth.GET("/format-templates", r.adminHandler.ListFormatTemplates)
		adminAuth.POST("/format-templates", r.adminHandler.SaveFormatTemplate)
		adminAuth.DELETE("/format-templates/:id", r.adminHandler.DeleteFormatTemplate)
		adminAuth.POST("/format-templates/:id/upload-docx", r.adminHandler.UploadFormatTemplateDocx)
		// 商业化收银、套餐、支付通道、按次定价与订单管理
		adminAuth.GET("/commercial/overview", r.adminHandler.GetCommercialOverview)
		adminAuth.POST("/commercial/plans", r.adminHandler.SaveCommercialPlan)
		adminAuth.DELETE("/commercial/plans/:id", r.adminHandler.DeleteCommercialPlan)
		adminAuth.PUT("/commercial/payment-channels/:code", r.adminHandler.UpdatePaymentChannel)
		adminAuth.PUT("/commercial/pricing-rules/:action_code", r.adminHandler.UpdatePricingRule)
		adminAuth.POST("/commercial/token-ratios", r.adminHandler.SaveModelTokenRatio)
		adminAuth.DELETE("/commercial/token-ratios/:id", r.adminHandler.DeleteModelTokenRatio)
		adminAuth.POST("/commercial/token-ratios/simulate", r.adminHandler.SimulateModelTokenCharge)
		adminAuth.POST("/commercial/orders/:id/confirm", r.adminHandler.ConfirmOrderAdmin)
		adminAuth.POST("/commercial/orders/:id/refund", r.adminHandler.RefundOrderAdmin)
		adminAuth.GET("/llm-models", r.adminHandler.ListLLMModels)
		adminAuth.POST("/llm-models", r.adminHandler.SaveLLMModel)
		adminAuth.DELETE("/llm-models/:id", r.adminHandler.DeleteLLMModel)
		adminAuth.POST("/llm-models/:id/test", r.adminHandler.TestLLMModel)
		adminAuth.GET("/llm-routing", r.adminHandler.ListLLMRouting)
		adminAuth.PUT("/llm-routing/:scene_code", r.adminHandler.UpdateLLMRouting)
		adminAuth.GET("/strategy-routes", r.adminHandler.ListStrategyRoutes)
		adminAuth.PUT("/strategy-routes", r.adminHandler.SaveStrategyRoute)
		adminAuth.GET("/llm-logs", r.adminHandler.ListLLMLogs)
		// 热插拔 Agent + Skills 控制平面
		adminAuth.GET("/agents", r.adminHandler.ListAgents)
		adminAuth.POST("/agents", r.adminHandler.SaveAgent)
		adminAuth.DELETE("/agents/:id", r.adminHandler.DeleteAgent)
		adminAuth.PUT("/agents/:id/skills", r.adminHandler.UpdateAgentSkills)
		adminAuth.POST("/agents/:id/test", r.adminHandler.TestAgentSkill)
		adminAuth.GET("/skills", r.adminHandler.ListSkills)
		adminAuth.POST("/skills", r.adminHandler.SaveSkill)
		adminAuth.DELETE("/skills/:id", r.adminHandler.DeleteSkill)
		adminAuth.POST("/skills/sync-disk", r.adminHandler.SyncDiskSkills)
		adminAuth.POST("/skills/import-url", r.adminHandler.ImportSkillFromURLOrText)
		adminAuth.GET("/agent-runs", r.adminHandler.ListAgentRuns)
		adminAuth.GET("/literature-platforms", r.adminHandler.ListLiteraturePlatforms)
		adminAuth.PUT("/literature-platforms/:id", r.adminHandler.UpdateLiteraturePlatform)
		adminAuth.GET("/bot-schedules", r.adminHandler.ListBotSchedules)
		adminAuth.PUT("/bot-schedules/:id", r.adminHandler.UpdateBotSchedule)
		adminAuth.GET("/settings", r.adminHandler.ListSettings)
		adminAuth.PUT("/settings", r.adminHandler.UpdateSettings)
		adminAuth.GET("/admins", r.adminHandler.ListAdminUsers)
		adminAuth.POST("/admins", r.adminHandler.CreateAdminUser)
		adminAuth.PUT("/admins/:id/status", r.adminHandler.UpdateAdminUserStatus)
	}

	userAuth := engine.Group("/api/v1", ginMiddleware.RequireAuth)
	{
		userAuth.GET("/users/me", r.userHandler.Me)
		userAuth.POST("/users/me/password", r.userHandler.ChangePassword)
		userAuth.GET("/users/coupons", r.couponHandler.ListMine)
		userAuth.GET("/users/wallet-flows", r.userHandler.ListWalletFlows)
		userAuth.GET("/users/invite-rebate/overview", r.inviteRebateHandler.Overview)
		userAuth.GET("/users/invite-rebate/members", r.inviteRebateHandler.ListMembers)
		userAuth.GET("/users/invite-rebate/commission-records", r.inviteRebateHandler.ListCommissionRecords)
		userAuth.GET("/users/invite-rebate/withdrawals", r.inviteRebateHandler.ListWithdrawals)
		userAuth.POST("/users/invite-rebate/withdrawals", r.inviteRebateHandler.CreateWithdrawal)
		userAuth.GET("/users/invite-rebate/payout-config", r.inviteRebateHandler.GetPayoutConfig)
		userAuth.POST("/users/invite-rebate/payout-config/upload", r.inviteRebateHandler.UploadPayoutQR)
		userAuth.POST("/users/invite-rebate/commission/transfer-to-balance", r.inviteRebateHandler.TransferCommissionToBalance)
	}

	thirdParty := engine.Group("/api/v1/third-party")
	{
		literature := thirdParty.Group("/literature")
		{
			literature.GET("/arxiv", r.paperLiteratureHandler.SearchArxiv)
			literature.GET("/openalex", r.paperLiteratureHandler.SearchOpenAlex)
			literature.GET("/semantic-scholar", r.paperLiteratureHandler.SearchSemanticScholar)
		}
	}

	return engine
}

func (r *Router) Run(setting *conf2.Server) {
	gin.SetMode(strings.ToLower(setting.RunMode))
	go func() {
		r.httpServer = &http.Server{Addr: setting.Port, Handler: r.setupRouters()}
		if err := r.httpServer.ListenAndServe(); err != nil && !errors.Is(err, http.ErrServerClosed) {
			notification.SendErrorLog(context.Background(), "run http server failed", zap.String("error", err.Error()))
			panic(err)
		}
	}()
}

func (r *Router) Close() {
	if r.httpServer == nil {
		return
	}
	if err := r.httpServer.Shutdown(context.Background()); err != nil {
		notification.SendErrorLog(context.Background(), "stop http server failed", zap.String("error", err.Error()))
	}
}
