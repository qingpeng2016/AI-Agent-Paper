import { getAuthToken } from '@/utils/auth-cookie'

type Envelope<T> = {
  code: number
  message?: string
  data?: T
}

function authHeaders(): Record<string, string> {
  const token = getAuthToken()
  return token ? { Authorization: `Bearer ${token}` } : {}
}

async function req<T>(url: string, init?: RequestInit): Promise<T> {
  const res = await fetch(url, {
    ...init,
    credentials: 'include',
    headers: {
      'Content-Type': 'application/json',
      ...authHeaders(),
      ...(init?.headers as Record<string, string> | undefined),
    },
  })
  const json = (await res.json()) as Envelope<T>
  if (!res.ok || json.code !== 200) {
    throw new Error(json.message || `请求失败 (${res.status})`)
  }
  return json.data as T
}

async function downloadFile(url: string, filename: string): Promise<void> {
  const res = await fetch(url, {
    credentials: 'include',
    headers: authHeaders(),
  })
  if (!res.ok) throw new Error(`导出失败 (${res.status})`)
  const blob = await res.blob()
  const objectUrl = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = objectUrl
  a.download = filename
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(objectUrl)
}

// ---------- 精读矩阵 ----------

export type ReadingMatrixItem = {
  id: number
  manuscript_id: number
  literature_id: number
  paper_title: string
  authors_year: string
  bibtex_key: string
  research_question: string
  method_summary: string
  dataset_metrics: string
  key_findings: string
  limitations: string
  quotable_excerpt: string
  tags: string
  pdf_file_path?: string
  source_page?: number
  locked: boolean
  updated_at?: string
}

export const readingMatrixApi = {
  list(params?: { manuscript_id?: string | number; keyword?: string }) {
    const qs = new URLSearchParams()
    if (params?.manuscript_id) qs.set('manuscript_id', String(params.manuscript_id))
    if (params?.keyword) qs.set('keyword', params.keyword)
    const suffix = qs.toString() ? `?${qs.toString()}` : ''
    return req<{ items: ReadingMatrixItem[]; total: number }>(`/api/v1/paper/reading-matrix${suffix}`)
  },
  create(payload: Partial<ReadingMatrixItem>) {
    return req<ReadingMatrixItem>('/api/v1/paper/reading-matrix', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  update(id: number, payload: Partial<ReadingMatrixItem>) {
    return req<ReadingMatrixItem>(`/api/v1/paper/reading-matrix/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    })
  },
  remove(id: number) {
    return req<{ deleted: boolean }>(`/api/v1/paper/reading-matrix/${id}`, { method: 'DELETE' })
  },
  autoExtract(manuscriptId?: string | number) {
    return req<{ created: number }>('/api/v1/paper/reading-matrix/auto-extract', {
      method: 'POST',
      body: JSON.stringify({ manuscript_id: Number(manuscriptId || 0) }),
    })
  },
  exportBibtex(manuscriptId?: string | number) {
    const qs = manuscriptId ? `?manuscript_id=${encodeURIComponent(String(manuscriptId))}` : ''
    return downloadFile(`/api/v1/paper/reading-matrix/bibtex${qs}`, 'references.bib')
  },
  importZotero(payload: {
    manuscript_id?: number
    zotero_user_id: string
    api_key?: string
    collection_key?: string
    limit?: number
  }) {
    return req<{ imported_count: number; items: ReadingMatrixItem[] }>('/api/v1/paper/reading-matrix/import-zotero', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  async fetchPDFBlobUrl(id: number): Promise<string> {
    const res = await fetch(`/api/v1/paper/reading-matrix/${id}/pdf`, {
      credentials: 'include',
      headers: authHeaders(),
    })
    if (!res.ok) {
      const errJson = await res.json().catch(() => ({}))
      throw new Error((errJson as any)?.message || '读取 PDF 原文失败')
    }
    const blob = await res.blob()
    return URL.createObjectURL(blob)
  },
}

// ---------- 论文写作 & 门禁核对 ----------

export type WritingSectionItem = {
  id: number
  manuscript_id: number
  section_key: string
  section_title: string
  sort_order: number
  body_md: string
  word_count: number
  status: 'todo' | 'draft' | 'done'
  last_diff_instruction: string
  last_diff_before: string
  last_diff_after: string
  updated_at?: string
}

export type FormatTemplateItem = {
  id: number
  code: string
  name: string
  category: string
  citation_style: string
  word_limit: number
  rules_json: string
  status: string
}

export type AuditIssueItem = {
  gate: 'citation' | 'claim' | 'format'
  severity: 'blocker' | 'warn'
  section_key: string
  message: string
  suggestion: string
}

export type AuditReportItem = {
  id: number
  manuscript_id: number
  template_code: string
  citation_passed: boolean
  claim_passed: boolean
  format_passed: boolean
  score: number
  issues_json: string
  summary: string
  created_at: string
}

export const writingStudioApi = {
  listSections(manuscriptId: string | number) {
    return req<{ sections: WritingSectionItem[]; total_words: number }>(
      `/api/v1/paper/writing/sections?manuscript_id=${encodeURIComponent(String(manuscriptId))}`,
    )
  },
  saveSection(id: number, payload: { section_title?: string; body_md: string; status?: string }) {
    return req<WritingSectionItem>(`/api/v1/paper/writing/sections/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    })
  },
  polishSection(
    id: number,
    payload: { mode: 'polish' | 'expand' | 'translate_en' | 'condense' | 'draft' | 'humanize'; instruction?: string; current_text?: string },
  ) {
    return req<
      WritingSectionItem & {
        used_live_llm?: boolean
        model_name?: string
        fallback_note?: string
        ai_score_before?: number
        ai_score_after?: number
        billing?: { is_free_quota: boolean; charged_yuan: number; free_remaining: number; balance_after: number }
      }
    >(`/api/v1/paper/writing/sections/${id}/polish`, {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  async polishSectionStream(
    id: number,
    payload: { mode: 'polish' | 'expand' | 'translate_en' | 'condense' | 'draft' | 'humanize'; instruction?: string },
    handlers: {
      onMeta?: (meta: any) => void
      onChunk?: (text: string) => void
      onDone?: (done: any) => void
    },
  ) {
    const res = await fetch(`/api/v1/paper/writing/sections/${id}/polish-stream`, {
      method: 'POST',
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'text/event-stream',
        ...authHeaders(),
      },
      body: JSON.stringify(payload),
    })
    if (!res.ok) {
      const errJson = await res.json().catch(() => ({}))
      throw new Error((errJson as any)?.message || `流式请求失败 (${res.status})`)
    }
    if (!res.body) throw new Error('浏览器不支持流式响应')
    const reader = res.body.getReader()
    const decoder = new TextDecoder('utf-8')
    let buf = ''
    let eventName = 'message'
    while (true) {
      const { value, done } = await reader.read()
      if (done) break
      buf += decoder.decode(value, { stream: true })
      const lines = buf.split('\n')
      buf = lines.pop() || ''
      for (const rawLine of lines) {
        const line = rawLine.trim()
        if (!line) {
          eventName = 'message'
          continue
        }
        if (line.startsWith('event:')) {
          eventName = line.slice(6).trim()
        } else if (line.startsWith('data:')) {
          const dataStr = line.slice(5).trim()
          try {
            const parsed = JSON.parse(dataStr)
            if (eventName === 'meta') handlers.onMeta?.(parsed)
            else if (eventName === 'chunk') handlers.onChunk?.(parsed.text || '')
            else if (eventName === 'done') handlers.onDone?.(parsed)
          } catch {
            /* ignore malformed line */
          }
        }
      }
    }
  },
  getAIDisclosure(manuscriptId: string | number) {
    return req<{ disclosure_cn: string; disclosure_en: string; meta: any }>(
      `/api/v1/paper/writing/disclosure?manuscript_id=${encodeURIComponent(String(manuscriptId))}`,
    )
  },
  listVersions(sectionId: number) {
    return req<{
      items: Array<{
        id: number
        section_id: number
        version_no: number
        body_md: string
        word_count: number
        note: string
        created_at: string
      }>
    }>(`/api/v1/paper/writing/sections/${sectionId}/versions`)
  },
  restoreVersion(sectionId: number, versionId: number) {
    return req<WritingSectionItem>(`/api/v1/paper/writing/sections/${sectionId}/versions/${versionId}/restore`, {
      method: 'POST',
    })
  },
  resolveDiff(id: number, action: 'accept' | 'reject') {
    return req<WritingSectionItem>(`/api/v1/paper/writing/sections/${id}/diff`, {
      method: 'POST',
      body: JSON.stringify({ action }),
    })
  },
  listTemplates() {
    return req<{ items: FormatTemplateItem[] }>('/api/v1/paper/writing/templates')
  },
  runAudit(manuscriptId: string | number, templateCode: string) {
    return req<AuditReportItem>('/api/v1/paper/writing/audit', {
      method: 'POST',
      body: JSON.stringify({ manuscript_id: Number(manuscriptId), template_code: templateCode }),
    })
  },
  latestAudit(manuscriptId: string | number) {
    return req<AuditReportItem | null>(
      `/api/v1/paper/writing/audit/latest?manuscript_id=${encodeURIComponent(String(manuscriptId))}`,
    )
  },
  exportManuscript(
    manuscriptId: string | number,
    format: 'md' | 'tex' | 'bibtex' | 'docx',
    opts?: { templateCode?: string; includeDisclosure?: boolean },
  ) {
    const ext = format === 'tex' ? 'tex' : format === 'bibtex' ? 'bib' : format === 'docx' ? 'docx' : 'md'
    const name = format === 'bibtex' ? 'references.bib' : `manuscript.${ext}`
    const qs = new URLSearchParams({
      manuscript_id: String(manuscriptId),
      format,
    })
    if (opts?.templateCode) qs.set('template_code', opts.templateCode)
    if (opts?.includeDisclosure !== undefined) qs.set('include_disclosure', String(opts.includeDisclosure))
    return downloadFile(`/api/v1/paper/writing/export?${qs.toString()}`, name)
  },
}

// ---------- 长链路异步自主科研流水线 ----------

export const asyncJobApi = {
  startPipeline(payload: { manuscript_id: number; job_type?: string; title?: string }) {
    return req<{ job_id: number; status: string; progress: number }>('/api/v1/paper/jobs/start', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  listJobs(manuscriptId?: string | number) {
    const qs = manuscriptId ? `?manuscript_id=${encodeURIComponent(String(manuscriptId))}` : ''
    return req<{
      items: Array<{
        id: number
        manuscript_id: number
        job_type: string
        title: string
        status: string
        progress: number
        current_step: string
        result_json: string
        error_msg: string
        created_at: string
      }>
    }>(`/api/v1/paper/jobs${qs}`)
  },
}

// ---------- 商业化收银台：套餐、配额、订单与消费明细 ----------

export const commercialApi = {
  getOverview() {
    return req<{
      wallet_balance: number
      membership: {
        plan_code: string
        plan_name: string
        daily_free_bonus: number
        seat_limit: number
        expires_at?: string | null
        is_active: boolean
      }
      plans: any[]
      channels: Array<{ code: string; name: string; mode: string; is_enabled: boolean }>
      quotas: Array<{
        action_code: string
        action_name: string
        price_yuan: number
        used_today: number
        total_free: number
        remaining: number
      }>
      orders: any[]
      usage: any[]
    }>('/api/v1/paper/commercial/overview')
  },
  createOrder(payload: { plan_id: number; channel_code: string; coupon_code?: string }) {
    return req<any>('/api/v1/paper/commercial/orders', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  payOrder(orderId: number) {
    return req<{ paid: boolean; mode: string; order_no: string; wallet_balance?: number; message: string }>(
      `/api/v1/paper/commercial/orders/${orderId}/pay`,
      { method: 'POST' },
    )
  },
}

// ---------- 审稿修回 / Rebuttal ----------

export type RebuttalItem = {
  id: number
  manuscript_id: number
  submission_id: number
  reviewer_label: string
  comment_no: string
  severity: 'major' | 'minor' | 'question'
  reviewer_comment: string
  author_response: string
  manuscript_change: string
  status: 'todo' | 'drafted' | 'done'
  updated_at?: string
}

export const rebuttalApi = {
  list(manuscriptId?: string | number) {
    const qs = manuscriptId ? `?manuscript_id=${encodeURIComponent(String(manuscriptId))}` : ''
    return req<{ items: RebuttalItem[] }>(`/api/v1/paper/rebuttals${qs}`)
  },
  create(payload: Partial<RebuttalItem>) {
    return req<RebuttalItem>('/api/v1/paper/rebuttals', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  update(id: number, payload: Partial<RebuttalItem>) {
    return req<RebuttalItem>(`/api/v1/paper/rebuttals/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    })
  },
  remove(id: number) {
    return req<{ deleted: boolean }>(`/api/v1/paper/rebuttals/${id}`, { method: 'DELETE' })
  },
  draftResponse(id: number) {
    return req<RebuttalItem>(`/api/v1/paper/rebuttals/${id}/draft`, { method: 'POST' })
  },
  exportLetter(manuscriptId?: string | number) {
    const qs = manuscriptId ? `?manuscript_id=${encodeURIComponent(String(manuscriptId))}` : ''
    return downloadFile(`/api/v1/paper/rebuttals/export${qs}`, 'Response_to_Reviewers.md')
  },
}

// ---------- 组会 / 开题 / 课程汇报 ----------

export type CourseReportItem = {
  id: number
  manuscript_id: number
  title: string
  report_type: 'group_meeting' | 'paper_reading' | 'proposal' | 'midterm' | 'course' | 'defense'
  course_name: string
  outline_md: string
  speaker_notes: string
  note: string
  status: 'draft' | 'ready'
  updated_at?: string
}

export const courseReportApi = {
  list() {
    return req<{ items: CourseReportItem[] }>('/api/v1/paper/course-reports')
  },
  create(payload: Partial<CourseReportItem>) {
    return req<CourseReportItem>('/api/v1/paper/course-reports', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  update(id: number, payload: Partial<CourseReportItem>) {
    return req<CourseReportItem>(`/api/v1/paper/course-reports/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    })
  },
  remove(id: number) {
    return req<{ deleted: boolean }>(`/api/v1/paper/course-reports/${id}`, { method: 'DELETE' })
  },
  exportReport(id: number, title: string, format: 'md' | 'pptx' = 'md') {
    const ext = format === 'pptx' ? 'pptx' : 'md'
    return downloadFile(
      `/api/v1/paper/course-reports/${id}/export?format=${format}`,
      `${title || 'report'}.${ext}`,
    )
  },
}

// ---------- PDF / BibTeX / RIS / DOI 智能导入 ----------

export const readingImportApi = {
  importBibTeX(manuscriptId: string | number, rawText: string) {
    return req<{ imported: number; items: ReadingMatrixItem[] }>('/api/v1/paper/reading-matrix/import-bibtex', {
      method: 'POST',
      body: JSON.stringify({ manuscript_id: Number(manuscriptId) || 0, raw_text: rawText }),
    })
  },
  importDOI(manuscriptId: string | number, doi: string) {
    return req<ReadingMatrixItem>('/api/v1/paper/reading-matrix/import-doi', {
      method: 'POST',
      body: JSON.stringify({ manuscript_id: Number(manuscriptId) || 0, doi }),
    })
  },
  async importPDF(manuscriptId: string | number, file: File) {
    const fd = new FormData()
    fd.append('manuscript_id', String(Number(manuscriptId) || 0))
    fd.append('file', file)
    const res = await fetch('/api/v1/paper/reading-matrix/import-pdf', {
      method: 'POST',
      credentials: 'include',
      headers: authHeaders(),
      body: fd,
    })
    const json = (await res.json()) as Envelope<{
      item: ReadingMatrixItem
      extracted_len: number
      used_live_llm: boolean
      model_name: string
    }>
    if (!res.ok || json.code !== 200) {
      throw new Error(json.message || `PDF 解析失败 (${res.status})`)
    }
    return json.data!
  },
}

// ---------- 实验数据统计、三线表与学术出图 ----------

export type GroupStatItem = {
  group: string
  n: number
  mean: number
  sd: number
  min: number
  max: number
  median: number
  p_value: number
  sig_mark: string
}

export type ChartPreviewResult = {
  stats: GroupStatItem[]
  three_line_md: string
  three_line_tex: string
  svg: string
  summary: string
}

export type DataChartItem = {
  id: number
  manuscript_id: number
  title: string
  chart_type: 'bar' | 'line' | 'grouped_bar'
  x_label: string
  y_label: string
  raw_csv: string
  stats_json: string
  three_line_md: string
  three_line_tex: string
  svg_content: string
  created_at: string
}

export const dataChartApi = {
  preview(payload: { title: string; chart_type: string; x_label: string; y_label: string; raw_csv: string }) {
    return req<ChartPreviewResult>('/api/v1/paper/data-charts/preview', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  list(manuscriptId?: string | number) {
    const qs = manuscriptId ? `?manuscript_id=${encodeURIComponent(String(manuscriptId))}` : ''
    return req<{ items: DataChartItem[] }>(`/api/v1/paper/data-charts${qs}`)
  },
  create(payload: {
    manuscript_id: number
    title: string
    chart_type: string
    x_label: string
    y_label: string
    raw_csv: string
  }) {
    return req<{ item: DataChartItem; summary: string }>('/api/v1/paper/data-charts', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  remove(id: number) {
    return req<{ deleted: boolean }>(`/api/v1/paper/data-charts/${id}`, { method: 'DELETE' })
  },
}

// ---------- 导师免登录批注与协作 ----------

export type AdvisorReviewItem = {
  id: number
  manuscript_id: number
  share_token: string
  advisor_name: string
  note: string
  status: string
  created_at: string
}

export type AdvisorCommentItem = {
  id: number
  review_id: number
  manuscript_id: number
  section_id: number
  author_name: string
  quote_text: string
  comment_body: string
  severity: 'must_fix' | 'suggestion' | 'praise'
  status: 'open' | 'resolved'
  created_at: string
}

export const advisorReviewApi = {
  list(manuscriptId: string | number) {
    return req<{ reviews: AdvisorReviewItem[]; comments: AdvisorCommentItem[] }>(
      `/api/v1/paper/advisor-reviews?manuscript_id=${encodeURIComponent(String(manuscriptId))}`,
    )
  },
  create(payload: { manuscript_id: number; advisor_name: string; note?: string }) {
    return req<AdvisorReviewItem>('/api/v1/paper/advisor-reviews', {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
  resolveComment(id: number, status: 'resolved' | 'open' = 'resolved') {
    return req<{ id: number; status: string }>(`/api/v1/paper/advisor-comments/${id}/resolve`, {
      method: 'PUT',
      body: JSON.stringify({ status }),
    })
  },
}

export const publicAdvisorApi = {
  get(token: string) {
    return req<{
      review: AdvisorReviewItem
      manuscript_title: string
      sections: WritingSectionItem[]
      comments: AdvisorCommentItem[]
    }>(`/api/v1/public/review/${encodeURIComponent(token)}`)
  },
  postComment(
    token: string,
    payload: { section_id: number; author_name: string; quote_text?: string; comment_body: string; severity: string },
  ) {
    return req<AdvisorCommentItem>(`/api/v1/public/review/${encodeURIComponent(token)}/comments`, {
      method: 'POST',
      body: JSON.stringify(payload),
    })
  },
}
