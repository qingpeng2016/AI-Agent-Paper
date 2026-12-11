export type PaperModuleId =
  | 'topic-discovery'
  | 'literature-review'
  | 'experiment-planning'
  | 'paper-writing'
  | 'paper-submission'
  | 'rebuttal'
  | 'reading-matrix'
  | 'data-chart-lab'
  | 'figure-generation'
  | 'user-literature'
  | 'my-manuscripts'
  | 'invite-rebate'
  | 'personal-center'
  | 'environment'
  | 'course-report'
  | 'presubmit-pack'
  | 'quick-tools'
  | 'oneclick'

export type PaperModuleMeta = {
  id: PaperModuleId
  label: string
  description: string
}

export const PAPER_MODULES: PaperModuleMeta[] = [
  {
    id: 'topic-discovery',
    label: '选题发现',
    description: '多源检索与校验入库，脑暴 idea（含新颖性分析）与审计；完成后在顶栏继续生成文献综述',
  },
  {
    id: 'literature-review',
    label: '文献综述',
    description: '整理选题产出为综述；完成后可在「实验方案」模块查看或生成实验方案',
  },
  {
    id: 'experiment-planning',
    label: '实验方案',
    description: '设计假设、基线、指标与可执行实验步骤',
  },
  {
    id: 'paper-writing',
    label: '论文写作',
    description: '分章撰写、AI 润色 Diff 审阅、左文右证引用插入、三门禁格式核对与 Markdown/LaTeX/BibTeX 导出',
  },
  {
    id: 'paper-submission',
    label: '论文投稿',
    description: '选择目标会议/期刊、绑定稿本与投稿包、记录各轮投稿与审稿状态',
  },
  {
    id: 'presubmit-pack',
    label: '投前预审包',
    description: '五人模拟审稿、双盲脱敏与 Desk-Reject 预检、Cover Letter 生成、小论文合集拼装毕业大论文',
  },
  {
    id: 'rebuttal',
    label: '审稿修回',
    description: '逐条拆解审稿人意见、AI 草拟学术回复、定位正文修改并导出 Response Letter',
  },
  {
    id: 'reading-matrix',
    label: '精读矩阵',
    description: '多篇文献横向对比，支持 PDF 上传智能解析、BibTeX/RIS 批量导入、DOI 抓取与一键导出 BibTeX',
  },
  {
    id: 'data-chart-lab',
    label: '数据与出图',
    description: '上传 CSV/TSV 实验数据，自动计算 Mean±SD 与显著性检验，一键生成学术三线表与 300-DPI 高清图',
  },
  {
    id: 'user-literature',
    label: '文献管理',
    description: '查看与管理已入库的用户文献（paper_user_literature，含本地上传与各平台同步）',
  },
  {
    id: 'figure-generation',
    label: '图表管理',
    description: '查看与管理已入库的图表资产（含本地上传与分类、论文关联）',
  },
  {
    id: 'my-manuscripts',
    label: '我的论文',
    description: '查看与管理 active 论文列表，切换工作台当前论文（paper_manuscript）',
  },
  {
    id: 'quick-tools',
    label: '科研快修箱',
    description: '免建项目即用：学术去 AI 味、中英学术互译、导师/期刊邮件、单篇难论文拆解、国自然本子审计、专利交底书',
  },
  {
    id: 'invite-rebate',
    label: '邀请返利',
    description: '推广域名、返佣等级、邀请成员与佣金提现（与会员中心一致）',
  },
  {
    id: 'personal-center',
    label: '个人中心',
    description: '我的信息、资金记录与操作日志',
  },
  {
    id: 'environment',
    label: '环境配置',
    description: '默认科研偏好与文献策略；保存后对「选题发现」等工作流预填生效',
  },
  {
    id: 'course-report',
    label: '组会与汇报',
    description: '每周组会、论文精读、开题/中期/毕业答辩与课程汇报 PPT 大纲及讲稿工作台',
  },
  {
    id: 'oneclick',
    label: '一键成文',
    description: '用公开数据做一般会议或普刊：先确认数据可做，再锁定结果表，最后按这张表排列章节。模型未接入。',
  },
]

export type PaperModuleGroupId =
  | 'topic-experiment'
  | 'one-click'
  | 'writing'
  | 'quick-kit'
  | 'course-presentation'
  | 'resources'

export type PaperModuleGroup = {
  id: PaperModuleGroupId
  label: string
  moduleIds: PaperModuleId[]
}

/** 侧栏二级菜单：一级 = 阶段，二级 = 具体模块 */
export const PAPER_MODULE_GROUPS: PaperModuleGroup[] = [
  {
    id: 'one-click',
    label: '一键成文',
    moduleIds: ['oneclick'],
  },
  {
    id: 'topic-experiment',
    label: 'AI科研全链路',
    moduleIds: [
      'topic-discovery',
      'literature-review',
      'experiment-planning',
      'paper-writing',
      'presubmit-pack',
      'paper-submission',
      'rebuttal',
    ],
  },
  {
    id: 'writing',
    label: '论文与数据',
    moduleIds: ['my-manuscripts', 'user-literature', 'reading-matrix', 'data-chart-lab', 'figure-generation'],
  },
  {
    id: 'quick-kit',
    label: '科研快修箱',
    moduleIds: ['quick-tools'],
  },
  {
    id: 'course-presentation',
    label: '组会与汇报',
    moduleIds: ['course-report'],
  },
  {
    id: 'resources',
    label: '账户与配置',
    moduleIds: ['environment', 'personal-center', 'invite-rebate'],
  },
]

const PAPER_MODULE_MAP = new Map(PAPER_MODULES.map((m) => [m.id, m]))

export function getPaperModuleMeta(id: PaperModuleId): PaperModuleMeta {
  const meta = PAPER_MODULE_MAP.get(id)
  if (!meta) throw new Error(`unknown paper module: ${id}`)
  return meta
}

export function findPaperModuleGroupId(moduleId: PaperModuleId): PaperModuleGroupId | undefined {
  return PAPER_MODULE_GROUPS.find((g) => g.moduleIds.includes(moduleId))?.id
}

export type UploadedReferenceKind = 'pdf' | 'bib' | 'other'

/** 对齐 paper_user_literature（本地 id 暂为字符串，接 API 后为 BIGINT） */
/** 与 paper_user_literature.from 一致 */
export type UserLiteratureFrom =
  | 'user_upload'
  | 'arxiv'
  | 'openalex'
  | 'semantic_scholar'
  | 'crossref'
  | 'pubmed'

export type UploadedReferenceItem = {
  id: string
  from: UserLiteratureFrom
  fileName: string
  title: string
  uploadedAt: string
  sizeBytes: number
  kind: UploadedReferenceKind
  note?: string
}

export const REFERENCE_UPLOAD_STORAGE_KEY = 'atm:paper:reference-uploads:v1'

export const REFERENCE_UPLOAD_ACCEPT = '.pdf,.bib,.txt,.md,.json'

/** 选题发现可选语料源（后端 / DDL 保留；桌面端暂不提供上传文献入口） */
export const USER_LIBRARY_SOURCE_CODE = 'user_library' as const

export const TOPIC_USER_LIBRARY_SOURCE = {
  code: USER_LIBRARY_SOURCE_CODE,
  label: '自备文献',
} as const

export function getUserReferenceUploads(manuscriptId: string): UploadedReferenceItem[] {
  if (!manuscriptId) return []
  try {
    const raw = localStorage.getItem(REFERENCE_UPLOAD_STORAGE_KEY)
    if (!raw) return []
    const data = JSON.parse(raw) as { byManuscript?: Record<string, UploadedReferenceItem[]> }
    const list = data.byManuscript?.[manuscriptId] ?? []
    return list.map((item) => ({
      ...item,
      from: item.from ?? 'user_upload',
    }))
  } catch {
    return []
  }
}

export function getLiteratureSourceLabel(code: string): string {
  if (code === USER_LIBRARY_SOURCE_CODE) return TOPIC_USER_LIBRARY_SOURCE.label
  return LITERATURE_SOURCE_OPTIONS.find((o) => o.code === code)?.label ?? code
}

export function inferReferenceKind(fileName: string): UploadedReferenceKind {
  const lower = fileName.toLowerCase()
  if (lower.endsWith('.pdf')) return 'pdf'
  if (lower.endsWith('.bib')) return 'bib'
  return 'other'
}

export function createUploadedReferenceFromFile(file: File): UploadedReferenceItem {
  const base = file.name.replace(/\.[^.]+$/, '')
  return {
    id: `ref-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
    from: 'user_upload',
    fileName: file.name,
    title: base || file.name,
    uploadedAt: new Date().toISOString(),
    sizeBytes: file.size,
    kind: inferReferenceKind(file.name),
  }
}

export type UploadedFigureKind = 'image' | 'pdf' | 'vector' | 'other'

/** 对齐 paper_user_figure（origin=upload） */
export type UploadedFigureItem = {
  id: string
  fileName: string
  title: string
  uploadedAt: string
  sizeBytes: number
  kind: UploadedFigureKind
  note?: string
}

export const FIGURE_UPLOAD_STORAGE_KEY = 'atm:paper:figure-uploads:v1'

export const FIGURE_UPLOAD_ACCEPT = '.png,.jpg,.jpeg,.webp,.svg,.pdf,.eps,.tif,.tiff'

export function getUserFigureUploads(manuscriptId: string): UploadedFigureItem[] {
  if (!manuscriptId) return []
  try {
    const raw = localStorage.getItem(FIGURE_UPLOAD_STORAGE_KEY)
    if (!raw) return []
    const data = JSON.parse(raw) as { byManuscript?: Record<string, UploadedFigureItem[]> }
    return data.byManuscript?.[manuscriptId] ?? []
  } catch {
    return []
  }
}

export function inferFigureKind(fileName: string): UploadedFigureKind {
  const lower = fileName.toLowerCase()
  if (/\.(png|jpe?g|webp|gif|bmp|tiff?)$/.test(lower)) return 'image'
  if (lower.endsWith('.pdf')) return 'pdf'
  if (lower.endsWith('.svg') || lower.endsWith('.eps')) return 'vector'
  return 'other'
}

export function createUploadedFigureFromFile(file: File): UploadedFigureItem {
  const base = file.name.replace(/\.[^.]+$/, '')
  return {
    id: `fig-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
    fileName: file.name,
    title: base || file.name,
    uploadedAt: new Date().toISOString(),
    sizeBytes: file.size,
    kind: inferFigureKind(file.name),
  }
}

export type PaperOperationLogStatus = 'success' | 'failed' | 'cancelled'

export type PaperOperationLogEntry = {
  id: string
  occurredAt: string
  moduleId: PaperModuleId | 'system'
  moduleLabel: string
  action: string
  tokensPrompt: number
  tokensCompletion: number
  tokensTotal: number
  manuscriptId?: string
  manuscriptTitle?: string
  status: PaperOperationLogStatus
  note?: string
}

export const OPERATION_LOG_STORAGE_KEY = 'atm:paper:operation-logs:v1'

export function getOperationLogs(): PaperOperationLogEntry[] {
  try {
    const raw = localStorage.getItem(OPERATION_LOG_STORAGE_KEY)
    if (!raw) return []
    const data = JSON.parse(raw) as { entries?: PaperOperationLogEntry[] }
    const entries = data.entries ?? []
    return [...entries].sort(
      (a, b) => new Date(b.occurredAt).getTime() - new Date(a.occurredAt).getTime(),
    )
  } catch {
    return []
  }
}

export function setOperationLogs(entries: PaperOperationLogEntry[]) {
  localStorage.setItem(OPERATION_LOG_STORAGE_KEY, JSON.stringify({ entries }))
}

export function appendOperationLog(
  entry: Omit<PaperOperationLogEntry, 'id' | 'occurredAt' | 'tokensTotal'> & {
    id?: string
    occurredAt?: string
    tokensTotal?: number
  },
) {
  const tokensTotal =
    entry.tokensTotal ?? Math.max(0, entry.tokensPrompt + entry.tokensCompletion)
  const row: PaperOperationLogEntry = {
    id: entry.id ?? `op-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
    occurredAt: entry.occurredAt ?? new Date().toISOString(),
    moduleId: entry.moduleId,
    moduleLabel: entry.moduleLabel,
    action: entry.action,
    tokensPrompt: entry.tokensPrompt,
    tokensCompletion: entry.tokensCompletion,
    tokensTotal,
    manuscriptId: entry.manuscriptId,
    manuscriptTitle: entry.manuscriptTitle,
    status: entry.status,
    note: entry.note,
  }
  const prev = getOperationLogs()
  setOperationLogs([row, ...prev])
  return row
}

/** 工作台「当前论文」（对应 paper_manuscript） */
export type PaperManuscriptItem = {
  id: string
  title: string
  venueHint: string
  status: 'active' | 'archived'
  /** 与服务端 paper_manuscript.is_current 同步 */
  isCurrent?: boolean
  /** 创建论文时绑定的学科（选题发现只读展示） */
  disciplineCode?: string
  disciplineLabel?: string
  /** 论文写作稿版本（paper_manuscript.draft_version） */
  draftVersion?: number
}

export const DEMO_PAPER_MANUSCRIPTS: PaperManuscriptItem[] = [
  {
    id: 'ms-demo-1',
    title: '稀疏注意力机制',
    venueHint: 'NeurIPS 2026',
    status: 'active',
  },
  {
    id: 'ms-demo-2',
    title: '多模态 RAG 审计',
    venueHint: 'ACL 2026',
    status: 'active',
  },
]

export type ExecutionIntensity = 'fast' | 'balanced' | 'deep'
export type AuditLevel = 'standard' | 'polished' | 'strict'

export type TopicDiscoveryForm = {
  /** 对齐 paper_discipline，影响检索策略与 Prompt 模板 */
  disciplineCode: string
  /** 检索用词，逗号/换行分隔多个 */
  keywords: string
  /** 研究背景、问题与手段等详细说明 */
  description: string
  /** paper_ref_venue.code，多选 */
  venueCodes: string[]
  /** 多源检索（写入 paper_output_topic_step retrieve 步 result.literature_hits） */
  sourceCodes: string[]
  intensity: ExecutionIntensity
  auditLevel: AuditLevel
  humanCheckpoint: boolean
  /** 勾选后每次 run 对第三方检索使用随机分页/偏移 */
  randomReferences: boolean
  /** 选题发现纳入的 paper_user_literature.id */
  userLiteratureIds: string[]
}

/** 选题发现每步完成后的人工确认点（与 stage 一一对应） */
export type TopicCheckpointKey =
  | 'retrieve_ready'
  | 'idea_discovery_ready'
  | 'topic_confirm_ready'
  | 'topic_discovery_ready'

export type TopicFlowStepDef = {
  stageCode: string
  label: string
  checkpointKey: TopicCheckpointKey
}

/** ARIS /idea-discovery run_state 五 phase（与 SKILL.md / conf 写死列表一致） */
export const ARIS_IDEA_DISCOVERY_PHASES = [
  'research-lit',
  'idea-creator',
  'novelty-check',
  'research-review',
  'research-refine-pipeline',
] as const

export type ArisIdeaDiscoveryPhaseId = (typeof ARIS_IDEA_DISCOVERY_PHASES)[number]

/** 与后端 runtime_state 各 phase 值一致（idea_discovery 步） */
export const IDEA_DISCOVERY_PHASE_STATUS = {
  not_started: 'not_started',
  awaiting_confirm: 'awaiting_confirm',
  executing: 'executing',
  completed: 'completed',
} as const

export type IdeaDiscoveryPhaseStatus =
  (typeof IDEA_DISCOVERY_PHASE_STATUS)[keyof typeof IDEA_DISCOVERY_PHASE_STATUS]

/** idea_discovery runtime_state.stage 单条（序号 "1".."5"） */
export type IdeaDiscoveryRuntimeStageEntry = {
  name: string
  status: IdeaDiscoveryPhaseStatus | string
}

/** 工作台展示的 4 步（前两段 ARIS phase 合并为一行） */
export const ARIS_IDEA_DISCOVERY_UI_PHASES = [
  'lit-idea-creator',
  'novelty-check',
  'research-review',
  'research-refine-pipeline',
] as const

export type ArisIdeaDiscoveryUiPhaseId =
  (typeof ARIS_IDEA_DISCOVERY_UI_PHASES)[number]

export const ARIS_IDEA_DISCOVERY_PHASES_LABEL = ARIS_IDEA_DISCOVERY_PHASES.join(' → ')

/** UI：平台 retrieve 关闭时，文献由 ARIS /research-lit 拉取；前端只展示核心阶段 + 确认 */
export const TOPIC_DISCOVERY_FLOW_STEPS: TopicFlowStepDef[] = [
  {
    stageCode: 'idea_discovery',
    label: '选题发现-全流程',
    checkpointKey: 'idea_discovery_ready',
  },
  { stageCode: 'topic_confirm', label: '确认并完成', checkpointKey: 'topic_confirm_ready' },
]

/** 五段 ARIS 各一条 paper_output_topic_step（sort 1..5）+ topic_confirm */
export const TOPIC_DISCOVERY_PHASED_FLOW_STEPS: TopicFlowStepDef[] = [
  { stageCode: 'research_lit', label: '文献调研', checkpointKey: 'idea_discovery_ready' },
  { stageCode: 'idea_creator', label: '选题大纲', checkpointKey: 'idea_discovery_ready' },
  { stageCode: 'novelty_check', label: '新颖性检验', checkpointKey: 'idea_discovery_ready' },
  { stageCode: 'research_review', label: '外部审查', checkpointKey: 'idea_discovery_ready' },
  { stageCode: 'research_refine', label: '文献综述与实验规划', checkpointKey: 'idea_discovery_ready' },
  { stageCode: 'topic_confirm', label: '确认并完成', checkpointKey: 'topic_confirm_ready' },
]

export function isPhasedPerStepTopicRun(
  steps: Array<{ stage_code?: string }> | undefined,
): boolean {
  return Boolean(steps?.some((s) => s.stage_code === 'research_lit'))
}

export function resolveTopicDiscoveryFlowSteps(
  steps: Array<{ stage_code?: string }> | undefined,
): TopicFlowStepDef[] {
  return isPhasedPerStepTopicRun(steps)
    ? TOPIC_DISCOVERY_PHASED_FLOW_STEPS
    : TOPIC_DISCOVERY_FLOW_STEPS
}

export type TopicFlowStepStatus =
  | 'pending'
  | 'running'
  | 'completed'
  | 'waiting_human'
  | 'skipped'
  | 'failed'

export type LiteratureReviewStructure = 'thematic' | 'chronological' | 'method'

/** 文献综述模块消费的选题发现 run 快照（只读输入） */
export type TopicDiscoveryArtifactSnapshot = {
  runStatus: 'idle' | 'running' | 'checkpoint' | 'completed' | 'failed'
  /** retrieve 已完成，语料已入库 */
  corpusReady: boolean
  /** 选题发现已完成（脑暴 + audit），可生成文献综述 */
  runCompleted: boolean
  disciplineLabel: string
  direction: string
  venue: string
  sourceLabels: string[]
  literatureHitCount: number
  verifiedHitCount: number
  candidateIdeas: string[]
  noveltyLines: string[]
  experimentPlanLines: string[]
}

export const EMPTY_TOPIC_DISCOVERY_ARTIFACT: TopicDiscoveryArtifactSnapshot = {
  runStatus: 'idle',
  corpusReady: false,
  runCompleted: false,
  disciplineLabel: '—',
  direction: '（尚未运行选题发现）',
  venue: '—',
  sourceLabels: [],
  literatureHitCount: 0,
  verifiedHitCount: 0,
  candidateIdeas: [],
  noveltyLines: [],
  experimentPlanLines: [],
}

export type LiteratureReviewForm = {
  /** 如何把选题产出 + 入库文献排成一篇综述 */
  structure: LiteratureReviewStructure
  includeFieldSurvey: boolean
  includeIdeaAndNovelty: boolean
  includeExperimentContext: boolean
  includeGap: boolean
  intensity: ExecutionIntensity
  auditLevel: AuditLevel
}

export type ExperimentPlanningForm = {
  ideaSummary: string
  venue: string
  baselinesText: string
  resources: string
  intensity: ExecutionIntensity
}

export type PaperWritingForm = {
  venue: string
  sections: string[]
  useReviewArtifact: boolean
  useLitReview: boolean
  tone: 'concise' | 'standard'
}

export type FigureGenerationForm = {
  datasetLabel: string
  chartTypes: string[]
  includeErrorBars: boolean
  captionLang: 'zh' | 'en'
}

export type ManuscriptAnalysisForm = {
  depth: AuditLevel
  includeFigures: boolean
  includeBib: boolean
}

export const DEFAULT_LITERATURE_REVIEW: LiteratureReviewForm = {
  structure: 'thematic',
  includeFieldSurvey: true,
  includeIdeaAndNovelty: true,
  includeExperimentContext: true,
  includeGap: true,
  intensity: 'balanced',
  auditLevel: 'standard',
}

export const DEFAULT_EXPERIMENT_PLANNING: ExperimentPlanningForm = {
  ideaSummary: '训练-free 动态稀疏路由，固定 KV 预算 B',
  venue: 'NeurIPS/ICLR/ICML',
  baselinesText: 'Full Attention, StreamingLLM, H2O, SparseAttn',
  resources: '8×A100 80GB · 约 4 周',
  intensity: 'balanced',
}

export const DEFAULT_PAPER_WRITING: PaperWritingForm = {
  venue: 'NeurIPS/ICLR/ICML',
  sections: ['abstract', 'intro', 'related', 'method', 'experiments'],
  useReviewArtifact: true,
  useLitReview: true,
  tone: 'standard',
}

export const DEFAULT_FIGURE_GENERATION: FigureGenerationForm = {
  datasetLabel: 'results_main.csv',
  chartTypes: ['bar', 'line'],
  includeErrorBars: true,
  captionLang: 'en',
}

export const DEFAULT_MANUSCRIPT_ANALYSIS: ManuscriptAnalysisForm = {
  depth: 'strict',
  includeFigures: true,
  includeBib: true,
}

export const PAPER_WRITING_SECTION_OPTIONS = [
  { value: 'abstract', label: 'Abstract' },
  { value: 'intro', label: 'Introduction' },
  { value: 'related', label: 'Related Work' },
  { value: 'method', label: 'Method' },
  { value: 'experiments', label: 'Experiments' },
  { value: 'conclusion', label: 'Conclusion' },
] as const

export const FIGURE_CHART_OPTIONS = [
  { value: 'bar', label: '柱状图（主结果）' },
  { value: 'line', label: '折线（训练/缩放）' },
  { value: 'scatter', label: '散点（吞吐-准确率）' },
  { value: 'ablation', label: '消融分组图' },
] as const

export function parseTopicKeywords(raw: string): string[] {
  return raw
    .split(/[,，;\n、]+/)
    .map((s) => s.trim())
    .filter(Boolean)
}

export function formatTopicDirectionText(form: Pick<TopicDiscoveryForm, 'keywords' | 'description'>): string {
  const desc = form.description.trim()
  const kw = parseTopicKeywords(form.keywords)
  if (desc && kw.length) {
    return `研究内容：${desc}\n关键词：${kw.join(', ')}`
  }
  if (desc) return desc
  if (kw.length) return `关键词：${kw.join(', ')}`
  return ''
}

export const DEFAULT_TOPIC_DISCOVERY: TopicDiscoveryForm = {
  disciplineCode: 'cs_ai',
  keywords: '',
  description: '',
  venueCodes: [],
  /** 由 form-options 的 default_selected 填充，勿写死平台列表 */
  sourceCodes: [],
  intensity: 'balanced',
  auditLevel: 'standard',
  humanCheckpoint: true,
  randomReferences: true,
  userLiteratureIds: [],
}

export type EnvironmentPreferenceForm = {
  disciplineCode: string
  defaultVenueText: string
  literatureSourceCodes: string[]
  intensity: ExecutionIntensity
  auditLevel: AuditLevel
  humanCheckpoint: boolean
  referenceGateEnabled: boolean
}

export const LITERATURE_SOURCE_OPTIONS = [
  { code: 'arxiv', label: 'arXiv' },
  { code: 'openalex', label: 'OpenAlex' },
  { code: 'semantic_scholar', label: 'Semantic Scholar' },
  { code: 'crossref', label: 'Crossref' },
  { code: 'pubmed', label: 'PubMed' },
] as const

export const DISCIPLINE_OPTIONS = [
  { code: 'cs_ai', label: '人工智能' },
  { code: 'general', label: '跨学科通用' },
] as const

export const ENV_PREFERENCE_STORAGE_KEY = 'atm:paper:environment:v3'

export const DEFAULT_ENV_PREFERENCE: EnvironmentPreferenceForm = {
  disciplineCode: 'cs_ai',
  defaultVenueText: '',
  /** 由 form-options 的 default_selected 填充 */
  literatureSourceCodes: [],
  intensity: 'balanced',
  auditLevel: 'standard',
  humanCheckpoint: true,
  referenceGateEnabled: true,
}

