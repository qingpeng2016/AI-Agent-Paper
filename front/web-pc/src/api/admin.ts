const ADMIN_TOKEN_KEY = 'airs:admin:token:v1'

export function getAdminToken(): string {
  try {
    return localStorage.getItem(ADMIN_TOKEN_KEY) || ''
  } catch {
    return ''
  }
}

export function setAdminToken(token: string): void {
  try {
    if (token) {
      localStorage.setItem(ADMIN_TOKEN_KEY, token)
    } else {
      localStorage.removeItem(ADMIN_TOKEN_KEY)
    }
  } catch {
    /* ignore */
  }
}

export function isAdminLoggedIn(): boolean {
  return getAdminToken().trim().length > 0
}

type Envelope<T> = {
  code: number
  message?: string
  data?: T
}

async function adminReq<T>(url: string, init?: RequestInit): Promise<T> {
  const token = getAdminToken()
  const res = await fetch(url, {
    ...init,
    credentials: 'include',
    headers: {
      'Content-Type': 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(init?.headers as Record<string, string> | undefined),
    },
  })
  const json = (await res.json()) as Envelope<T>
  if (res.status === 401) {
    setAdminToken('')
  }
  if (!res.ok || json.code !== 200) {
    throw new Error(json.message || `请求失败 (${res.status})`)
  }
  return json.data as T
}

export type AdminProfile = {
  id: number
  username: string
  nickname: string
  role: string
  status: string
  last_login_at?: string
}

export type AdminDashboardData = {
  kpi: {
    users_total: number
    manuscripts_total: number
    literature_total: number
    figures_total: number
    audit_reports_total: number
    rebuttals_total: number
    course_reports: number
    llm_calls_total: number
    llm_tokens_total: number
  }
  recent_users: Array<{
    id: number
    email: string
    phone: string
    nickname: string
    status: string
    wallet_balance: number
    created_at: string
  }>
  recent_manuscripts: Array<{
    id: number
    user_id: number
    title: string
    language: string
    draft_word_count: number
    draft_status: string
    submission_status: string
    updated_at: string
  }>
}

export const adminApi = {
  login(username: string, password: string) {
    return adminReq<{ token: string; admin: AdminProfile }>('/api/v1/admin/login', {
      method: 'POST',
      body: JSON.stringify({ username, password }),
    })
  },
  me() {
    return adminReq<AdminProfile>('/api/v1/admin/me')
  },
  dashboard() {
    return adminReq<AdminDashboardData>('/api/v1/admin/dashboard')
  },
  listUsers(keyword = '') {
    const qs = keyword ? `?keyword=${encodeURIComponent(keyword)}` : ''
    return adminReq<{ items: any[]; total: number }>(`/api/v1/admin/users${qs}`)
  },
  updateUserStatus(id: number, status: string) {
    return adminReq(`/api/v1/admin/users/${id}/status`, {
      method: 'PUT',
      body: JSON.stringify({ status }),
    })
  },
  adjustUserWallet(id: number, delta: number, remark: string) {
    return adminReq(`/api/v1/admin/users/${id}/wallet`, {
      method: 'POST',
      body: JSON.stringify({ delta, remark }),
    })
  },
  listManuscripts(keyword = '') {
    const qs = keyword ? `?keyword=${encodeURIComponent(keyword)}` : ''
    return adminReq<{ items: any[] }>(`/api/v1/admin/manuscripts${qs}`)
  },
  listAuditReports() {
    return adminReq<{ items: any[] }>('/api/v1/admin/audit-reports')
  },
  listDisciplines() {
    return adminReq<{ items: any[] }>('/api/v1/admin/disciplines')
  },
  saveDiscipline(payload: any) {
    return adminReq('/api/v1/admin/disciplines', { method: 'POST', body: JSON.stringify(payload) })
  },
  deleteDiscipline(id: number) {
    return adminReq(`/api/v1/admin/disciplines/${id}`, { method: 'DELETE' })
  },
  listVenues() {
    return adminReq<{ items: any[] }>('/api/v1/admin/venues')
  },
  saveVenue(payload: any) {
    return adminReq('/api/v1/admin/venues', { method: 'POST', body: JSON.stringify(payload) })
  },
  deleteVenue(id: number) {
    return adminReq(`/api/v1/admin/venues/${id}`, { method: 'DELETE' })
  },
  listFormatTemplates() {
    return adminReq<{ items: any[] }>('/api/v1/admin/format-templates')
  },
  saveFormatTemplate(payload: any) {
    return adminReq('/api/v1/admin/format-templates', { method: 'POST', body: JSON.stringify(payload) })
  },
  deleteFormatTemplate(id: number) {
    return adminReq(`/api/v1/admin/format-templates/${id}`, { method: 'DELETE' })
  },
  listLLMModels() {
    return adminReq<{ items: any[] }>('/api/v1/admin/llm-models')
  },
  saveLLMModel(payload: any) {
    return adminReq('/api/v1/admin/llm-models', { method: 'POST', body: JSON.stringify(payload) })
  },
  deleteLLMModel(id: number) {
    return adminReq(`/api/v1/admin/llm-models/${id}`, { method: 'DELETE' })
  },
  testLLMModel(id: number) {
    return adminReq<{ ok: boolean; model_name: string; latency_ms: number; reply: string; in_tokens: number; out_tokens: number }>(
      `/api/v1/admin/llm-models/${id}/test`,
      { method: 'POST' },
    )
  },
  listLLMRouting() {
    return adminReq<{ items: any[] }>('/api/v1/admin/llm-routing')
  },
  updateLLMRouting(sceneCode: string, payload: any) {
    return adminReq(`/api/v1/admin/llm-routing/${encodeURIComponent(sceneCode)}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    })
  },
  listLLMLogs() {
    return adminReq<{ items: any[] }>('/api/v1/admin/llm-logs')
  },
  listStrategyRoutes() {
    return adminReq<{ items: any[] }>('/api/v1/admin/strategy-routes')
  },
  saveStrategyRoute(payload: any) {
    return adminReq('/api/v1/admin/strategy-routes', { method: 'PUT', body: JSON.stringify(payload) })
  },
  listAgents() {
    return adminReq<{ items: any[]; heterogeneity: any }>('/api/v1/admin/agents')
  },
  saveAgent(payload: any) {
    return adminReq<{ id: number; heterogeneity: any }>('/api/v1/admin/agents', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  deleteAgent(id: number) {
    return adminReq(`/api/v1/admin/agents/${id}`, { method: 'DELETE' })
  },
  updateAgentSkills(id: number, skill_ids: number[]) {
    return adminReq(`/api/v1/admin/agents/${id}/skills`, {
      method: 'PUT',
      body: JSON.stringify({ skill_ids }),
    })
  },
  testAgentSkill(id: number, payload: { skill_code: string; input: string; extra_context?: string }) {
    return adminReq<any>(`/api/v1/admin/agents/${id}/test`, {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  listSkills(params?: { category?: string; keyword?: string }) {
    const qs = new URLSearchParams()
    if (params?.category) qs.set('category', params.category)
    if (params?.keyword) qs.set('keyword', params.keyword)
    const s = qs.toString()
    return adminReq<{ items: any[] }>(`/api/v1/admin/skills${s ? `?${s}` : ''}`)
  },
  saveSkill(payload: any) {
    return adminReq<{ id: number; hot_reloaded: boolean }>('/api/v1/admin/skills', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  deleteSkill(id: number) {
    return adminReq(`/api/v1/admin/skills/${id}`, { method: 'DELETE' })
  },
  syncDiskSkills(auto_mount_research = true) {
    return adminReq<{ scanned_dirs: string[]; synced_count: number; synced_codes: string[] }>(
      '/api/v1/admin/skills/sync-disk',
      { method: 'POST', body: JSON.stringify({ auto_mount_research }) },
    )
  },
  importSkillURL(payload: { url?: string; raw_markdown?: string; file_name?: string; auto_mount_research?: boolean }) {
    return adminReq<{ saved_path: string; synced_count: number; synced_codes: string[] }>(
      '/api/v1/admin/skills/import-url',
      { method: 'POST', body: JSON.stringify(payload) },
    )
  },
  listAgentRuns() {
    return adminReq<{ items: any[] }>('/api/v1/admin/agent-runs')
  },
  async uploadFormatTemplateDocx(id: number, file: File) {
    const fd = new FormData()
    fd.append('file', file)
    const token = getAdminToken()
    const res = await fetch(`/api/v1/admin/format-templates/${id}/upload-docx`, {
      method: 'POST',
      credentials: 'include',
      headers: token ? { Authorization: `Bearer ${token}` } : {},
      body: fd,
    })
    const json = (await res.json()) as Envelope<any>
    if (!res.ok || json.code !== 200) {
      throw new Error(json.message || '上传母版失败')
    }
    return json.data
  },
  getCommercialOverview() {
    return adminReq<{
      kpi: {
        total_revenue: number
        today_revenue: number
        paid_orders: number
        active_members: number
        total_usage: number
        total_charged_tokens?: number
      }
      plans: any[]
      channels: any[]
      pricing: any[]
      token_ratios: any[]
      orders: any[]
      usage: any[]
    }>('/api/v1/admin/commercial/overview')
  },
  saveModelTokenRatio(payload: any) {
    return adminReq('/api/v1/admin/commercial/token-ratios', { method: 'POST', body: JSON.stringify(payload) })
  },
  deleteModelTokenRatio(id: number) {
    return adminReq(`/api/v1/admin/commercial/token-ratios/${id}`, { method: 'DELETE' })
  },
  simulateModelTokenCharge(payload: {
    model_name: string
    provider_code?: string
    raw_in_tokens: number
    raw_out_tokens: number
    apply_user_id?: number
  }) {
    return adminReq<any>('/api/v1/admin/commercial/token-ratios/simulate', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  saveCommercialPlan(payload: any) {
    return adminReq('/api/v1/admin/commercial/plans', { method: 'POST', body: JSON.stringify(payload) })
  },
  deleteCommercialPlan(id: number) {
    return adminReq(`/api/v1/admin/commercial/plans/${id}`, { method: 'DELETE' })
  },
  updatePaymentChannel(code: string, payload: any) {
    return adminReq(`/api/v1/admin/commercial/payment-channels/${encodeURIComponent(code)}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    })
  },
  updatePricingRule(actionCode: string, payload: any) {
    return adminReq(`/api/v1/admin/commercial/pricing-rules/${encodeURIComponent(actionCode)}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    })
  },
  confirmOrder(id: number) {
    return adminReq(`/api/v1/admin/commercial/orders/${id}/confirm`, { method: 'POST' })
  },
  refundOrder(id: number) {
    return adminReq(`/api/v1/admin/commercial/orders/${id}/refund`, { method: 'POST' })
  },
  listAdmins() {
    return adminReq<{ items: any[] }>('/api/v1/admin/admins')
  },
  createAdmin(payload: { username: string; password: string; nickname: string; role: string }) {
    return adminReq('/api/v1/admin/admins', { method: 'POST', body: JSON.stringify(payload) })
  },
  updateAdminStatus(id: number, status: string) {
    return adminReq(`/api/v1/admin/admins/${id}/status`, { method: 'PUT', body: JSON.stringify({ status }) })
  },
  listLiteraturePlatforms() {
    return adminReq<{ items: any[] }>('/api/v1/admin/literature-platforms')
  },
  updateLiteraturePlatform(id: number, payload: any) {
    return adminReq(`/api/v1/admin/literature-platforms/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
  },
  listBotSchedules() {
    return adminReq<{ items: any[] }>('/api/v1/admin/bot-schedules')
  },
  updateBotSchedule(id: number, payload: any) {
    return adminReq(`/api/v1/admin/bot-schedules/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
  },
  listSettings() {
    return adminReq<{ items: any[] }>('/api/v1/admin/settings')
  },
  updateSettings(settings: Record<string, string>) {
    return adminReq('/api/v1/admin/settings', { method: 'PUT', body: JSON.stringify({ settings }) })
  },
}
