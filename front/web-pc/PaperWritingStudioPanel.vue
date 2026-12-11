<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  advisorReviewApi,
  asyncJobApi,
  dataChartApi,
  lifecycleApi,
  readingMatrixApi,
  writingStudioApi,
  type AdvisorCommentItem,
  type AdvisorReviewItem,
  type AuditIssueItem,
  type AuditReportItem,
  type DataChartItem,
  type CitationPreview,
  type CitationStyleInfo,
  type FormatTemplateItem,
  type ManuscriptModeInfo,
  type ManuscriptParadigmInfo,
  type ReadingMatrixItem,
  type WritingSectionItem,
} from '@/api/graduate'

const props = defineProps<{
  manuscriptId: string
  manuscriptTitle: string
}>()

const sections = ref<WritingSectionItem[]>([])
const activeSectionId = ref<number>(0)
const draftBody = ref('')
const draftStatus = ref<'todo' | 'draft' | 'done'>('draft')
const loading = ref(false)
const saving = ref(false)
const polishing = ref(false)
const auditing = ref(false)
const customInstruction = ref('')

const matrixItems = ref<ReadingMatrixItem[]>([])
const templates = ref<FormatTemplateItem[]>([])
const selectedTemplateCode = ref('cn_master_thesis')
const latestAudit = ref<AuditReportItem | null>(null)
const showIssues = ref(true)
const advisorDrawerOpen = ref(false)
const advisorReviews = ref<AdvisorReviewItem[]>([])
const advisorComments = ref<AdvisorCommentItem[]>([])
const newAdvisorName = ref('导师')
const newAdvisorNote = ref('')
const creatingReviewLink = ref(false)
const aiScoreBefore = ref<number | null>(null)
const aiScoreAfter = ref<number | null>(null)
const includeDisclosureOnExport = ref(true)
const disclosureDialogOpen = ref(false)
const disclosureLoading = ref(false)
const disclosureData = ref<{ disclosure_cn: string; disclosure_en: string; meta?: any } | null>(null)
const savedCharts = ref<DataChartItem[]>([])
const chartPickerOpen = ref(false)
const versionsDrawerOpen = ref(false)
const versionsLoading = ref(false)
const sectionVersions = ref<any[]>([])
const jobsDrawerOpen = ref(false)
const jobsLoading = ref(false)
const startingJob = ref(false)
const asyncJobs = ref<any[]>([])
let jobPollTimer: ReturnType<typeof setInterval> | null = null
const lastLlmBadge = ref('')

const activeSection = computed(() => sections.value.find((s) => s.id === activeSectionId.value) ?? null)
const totalWords = computed(() => sections.value.reduce((acc, s) => acc + (s.word_count || 0), 0))
const doneCount = computed(() => sections.value.filter((s) => s.status === 'done').length)

const auditIssues = computed<AuditIssueItem[]>(() => {
  if (!latestAudit.value?.issues_json) return []
  try {
    const parsed = JSON.parse(latestAudit.value.issues_json)
    return Array.isArray(parsed) ? parsed : []
  } catch {
    return []
  }
})

const selectedTemplateRules = computed<string[]>(() => {
  const t = templates.value.find((x) => x.code === selectedTemplateCode.value)
  if (!t?.rules_json) return []
  try {
    const parsed = JSON.parse(t.rules_json)
    return Array.isArray(parsed) ? parsed : []
  } catch {
    return []
  }
})

function selectSection(sec: WritingSectionItem) {
  activeSectionId.value = sec.id
  draftBody.value = sec.body_md || ''
  draftStatus.value = sec.status || 'draft'
}

async function loadAll() {
  if (!props.manuscriptId) {
    sections.value = []
    return
  }
  loading.value = true
  try {
    const [secRes, matRes, tplRes, audRes] = await Promise.all([
      writingStudioApi.listSections(props.manuscriptId),
      readingMatrixApi.list({ manuscript_id: props.manuscriptId }),
      writingStudioApi.listTemplates(),
      writingStudioApi.latestAudit(props.manuscriptId),
    ])
    sections.value = secRes.sections ?? []
    matrixItems.value = matRes.items ?? []
    templates.value = tplRes.items ?? []
    latestAudit.value = audRes
    if (templates.value.length && !templates.value.some((t) => t.code === selectedTemplateCode.value)) {
      selectedTemplateCode.value = templates.value[0].code
    }
    const cur = sections.value.find((s) => s.id === activeSectionId.value) ?? sections.value[0]
    if (cur) selectSection(cur)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载写作工作台失败')
  } finally {
    loading.value = false
  }
}

async function onSaveSection(markStatus?: 'todo' | 'draft' | 'done') {
  if (!activeSection.value) return
  saving.value = true
  try {
    const updated = await writingStudioApi.saveSection(activeSection.value.id, {
      body_md: draftBody.value,
      status: markStatus ?? draftStatus.value,
    })
    const idx = sections.value.findIndex((s) => s.id === updated.id)
    if (idx >= 0) sections.value[idx] = updated
    draftStatus.value = updated.status
    ElMessage.success(markStatus === 'done' ? '章节已标记定稿并保存' : '章节正文已保存')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  } finally {
    saving.value = false
  }
}

async function onPolish(mode: 'polish' | 'expand' | 'translate_en' | 'condense' | 'draft' | 'humanize') {
  if (!activeSection.value) return
  polishing.value = true
  aiScoreBefore.value = null
  aiScoreAfter.value = null
  const secId = activeSection.value.id
  const idx = sections.value.findIndex((s) => s.id === secId)
  // Prepare live streaming Diff preview
  if (idx >= 0) {
    sections.value[idx] = {
      ...sections.value[idx],
      last_diff_before: draftBody.value,
      last_diff_after: '',
      last_diff_instruction: mode === 'humanize' ? 'SSE 流式去 AI 味 / 降重生成中…' : 'SSE 流式学术改稿生成中…',
    }
  }
  try {
    // Save latest body before streaming so backend reads current text cleanly
    await writingStudioApi.saveSection(secId, {
      section_title: activeSection.value.section_title,
      body_md: draftBody.value,
      status: draftStatus.value,
    })
    let streamed = ''
    let donePayload: any = null
    await writingStudioApi.polishSectionStream(
      secId,
      { mode, instruction: customInstruction.value.trim() || undefined },
      {
        onMeta(meta) {
          if (typeof meta?.ai_score_before === 'number') aiScoreBefore.value = meta.ai_score_before
        },
        onChunk(text) {
          streamed += text
          if (idx >= 0) {
            sections.value[idx] = { ...sections.value[idx], last_diff_after: streamed }
          }
        },
        onDone(done) {
          donePayload = done
        },
      },
    )
    if (donePayload && idx >= 0) {
      sections.value[idx] = {
        ...sections.value[idx],
        last_diff_instruction: donePayload.last_diff_instruction || sections.value[idx].last_diff_instruction,
        last_diff_before: donePayload.last_diff_before ?? draftBody.value,
        last_diff_after: donePayload.last_diff_after || streamed,
      }
      if (typeof donePayload.ai_score_before === 'number') aiScoreBefore.value = donePayload.ai_score_before
      if (typeof donePayload.ai_score_after === 'number') aiScoreAfter.value = donePayload.ai_score_after
      const billTip = donePayload.billing?.is_free_quota
        ? `今日免费配额剩余 ${donePayload.billing.free_remaining} 次`
        : donePayload.billing?.charged_yuan > 0
          ? `扣费 ¥${Number(donePayload.billing.charged_yuan).toFixed(2)}`
          : ''
      if (donePayload.used_live_llm && donePayload.model_name) {
        lastLlmBadge.value = `由 ${donePayload.model_name} (${donePayload.skill_code || mode}) 流式生成`
        ElMessage.success(`流式改稿完成（${donePayload.model_name}${billTip ? ' · ' + billTip : ''}）`)
      } else {
        lastLlmBadge.value = donePayload.fallback_note || '本地学术引擎流式生成'
        ElMessage.success(`已生成修改建议 Diff${billTip ? '（' + billTip + '）' : ''}`)
      }
    }
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : 'AI 流式改稿失败')
  } finally {
    polishing.value = false
  }
}

async function openDisclosureDialog() {
  if (!props.manuscriptId) return
  disclosureDialogOpen.value = true
  disclosureLoading.value = true
  try {
    disclosureData.value = await writingStudioApi.getAIDisclosure(props.manuscriptId)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '生成 AI 披露声明失败')
  } finally {
    disclosureLoading.value = false
  }
}

function copyDisclosure(text: string) {
  navigator.clipboard?.writeText(text)
  ElMessage.success('已复制 AI 辅助科研透明披露声明')
}

async function openChartPicker() {
  chartPickerOpen.value = true
  if (!props.manuscriptId) return
  try {
    const res = await dataChartApi.list(props.manuscriptId)
    savedCharts.value = res.items || []
  } catch {
    savedCharts.value = []
  }
}

function insertChartIntoDraft(chart: DataChartItem) {
  const snippet = `\n\n[[chart:${chart.id}]]\n\n`
  draftBody.value = draftBody.value ? `${draftBody.value.trimEnd()}${snippet}` : `[[chart:${chart.id}]]`
  chartPickerOpen.value = false
  ElMessage.success(`已插入图表占位符 [[chart:${chart.id}]]（导出 Word 自动内嵌高清图与三线表）`)
}

function insertEquationTemplate() {
  const eq = `\n\n$$\\mathcal{L}_{\\text{total}} = \\mathcal{L}_{\\text{task}} + \\lambda \\cdot \\mathcal{L}_{\\text{evidence}}$$\n\n`
  draftBody.value = draftBody.value ? `${draftBody.value.trimEnd()}${eq}` : eq.trim()
  chartPickerOpen.value = false
  ElMessage.success('已插入标准编号数学公式块（导出 Word 自动居中编号）')
}

async function openVersionsDrawer() {
  if (!activeSection.value) return
  versionsDrawerOpen.value = true
  versionsLoading.value = true
  try {
    const res = await writingStudioApi.listVersions(activeSection.value.id)
    sectionVersions.value = res.items || []
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载版本历史失败')
  } finally {
    versionsLoading.value = false
  }
}

async function restoreSectionVersion(ver: any) {
  if (!activeSection.value) return
  try {
    const updated = await writingStudioApi.restoreVersion(activeSection.value.id, ver.id)
    const idx = sections.value.findIndex((s) => s.id === updated.id)
    if (idx >= 0) sections.value[idx] = updated
    draftBody.value = updated.body_md || ''
    ElMessage.success(`已安全回滚至版本 v${ver.version_no}（回滚前正文已自动备份）`)
    versionsDrawerOpen.value = false
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '回滚失败')
  }
}

async function loadAsyncJobs() {
  if (!props.manuscriptId) return
  jobsLoading.value = true
  try {
    const res = await asyncJobApi.listJobs(props.manuscriptId)
    asyncJobs.value = res.items || []
    const hasRunning = asyncJobs.value.some((j) => j.status === 'running' || j.status === 'queued')
    if (!hasRunning && jobPollTimer) {
      clearInterval(jobPollTimer)
      jobPollTimer = null
      await loadAll()
    }
  } finally {
    jobsLoading.value = false
  }
}

async function openJobsDrawer() {
  jobsDrawerOpen.value = true
  await loadAsyncJobs()
}

async function startDeepPipeline() {
  if (!props.manuscriptId) return
  startingJob.value = true
  try {
    await asyncJobApi.startPipeline({ manuscript_id: Number(props.manuscriptId), job_type: 'deep_review_pipeline' })
    ElMessage.success('已启动长链路自主科研流水线（后台依次执行：精读综合 → 写综述 → 去AI味 → 独立核对）')
    jobsDrawerOpen.value = true
    await loadAsyncJobs()
    if (!jobPollTimer) {
      jobPollTimer = setInterval(() => void loadAsyncJobs(), 1800)
    }
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '启动流水线失败')
  } finally {
    startingJob.value = false
  }
}

async function onResolveDiff(action: 'accept' | 'reject') {
  if (!activeSection.value) return
  try {
    const updated = await writingStudioApi.resolveDiff(activeSection.value.id, action)
    const idx = sections.value.findIndex((s) => s.id === updated.id)
    if (idx >= 0) sections.value[idx] = updated
    if (action === 'accept') {
      draftBody.value = updated.body_md || ''
      draftStatus.value = updated.status
      ElMessage.success('已采纳修改并写回正文')
    } else {
      ElMessage.info('已放弃本次修改建议')
    }
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '处理失败')
  }
}

function insertCitation(item: ReadingMatrixItem) {
  if (!item.bibtex_key) return
  const token = ` [@${item.bibtex_key}]`
  draftBody.value = draftBody.value ? `${draftBody.value}${token}` : token.trim()
  ElMessage.success(`已插入可追溯引用 [@${item.bibtex_key}]`)
}

async function onRunAudit() {
  if (!props.manuscriptId) return
  auditing.value = true
  try {
    // 先保存当前正在编辑的章节
    if (activeSection.value) {
      await onSaveSection()
    }
    latestAudit.value = await writingStudioApi.runAudit(props.manuscriptId, selectedTemplateCode.value)
    showIssues.value = true
    ElMessage.success(`三门禁核对完成，综合评分 ${latestAudit.value.score} 分`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '核对失败')
  } finally {
    auditing.value = false
  }
}

async function onExport(format: 'md' | 'tex' | 'bibtex' | 'docx') {
  if (!props.manuscriptId) return
  try {
    await writingStudioApi.exportManuscript(props.manuscriptId, format, {
      templateCode: selectedTemplateCode.value,
      includeDisclosure: includeDisclosureOnExport.value,
    })
    ElMessage.success(`导出 ${format.toUpperCase()} 成功${format === 'docx' ? '（已按所选高校模板导出）' : ''}`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '导出失败')
  }
}

async function openAdvisorDrawer() {
  advisorDrawerOpen.value = true
  if (!props.manuscriptId) return
  try {
    const res = await advisorReviewApi.list(props.manuscriptId)
    advisorReviews.value = res.reviews || []
    advisorComments.value = res.comments || []
  } catch {
    /* ignore */
  }
}

async function onCreateAdvisorLink() {
  if (!props.manuscriptId) return
  creatingReviewLink.value = true
  try {
    const created = await advisorReviewApi.create({
      manuscript_id: Number(props.manuscriptId),
      advisor_name: newAdvisorName.value.trim() || '导师',
      note: newAdvisorNote.value.trim(),
    })
    advisorReviews.value.unshift(created)
    newAdvisorNote.value = ''
    const link = `${window.location.origin}/review/${created.share_token}`
    navigator.clipboard?.writeText(link)
    ElMessage.success('已生成导师免登录批注链接并复制到剪贴板')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '创建链接失败')
  } finally {
    creatingReviewLink.value = false
  }
}

function copyAdvisorLink(token: string) {
  const link = `${window.location.origin}/review/${token}`
  navigator.clipboard?.writeText(link)
  ElMessage.success('已复制免登录批注链接：' + link)
}

function openAdvisorLink(token: string) {
  window.open(`${window.location.origin}/review/${token}`, '_blank')
}

async function onResolveComment(c: AdvisorCommentItem) {
  const next = c.status === 'resolved' ? 'open' : 'resolved'
  try {
    await advisorReviewApi.resolveComment(c.id, next)
    c.status = next
    ElMessage.success(next === 'resolved' ? '已标记该批注修改完成' : '已重新打开批注')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '操作失败')
  }
}

// ---------- 论文模式（开题/大论文/英文SCI/中文核心）----------
const modeInfo = ref<ManuscriptModeInfo | null>(null)
const modeSelected = ref('')
const modeApplying = ref(false)

const selectedModeSpec = computed(() => modeInfo.value?.modes.find((m) => m.code === modeSelected.value))
const CITATION_LABEL: Record<string, string> = {
  gbt7714: 'GB/T 7714', ieee: 'IEEE', apa: 'APA', vancouver: 'Vancouver', mla: 'MLA', chicago: 'Chicago',
}
const MATURITY_LABEL: Record<string, string> = { mature: '成熟', beta: '可用（Beta）', experimental: '实验性' }
const MATURITY_TYPE: Record<string, 'success' | 'warning' | 'info'> = { mature: 'success', beta: 'warning', experimental: 'info' }

const emit = defineEmits<{ (e: 'paradigm-changed', hiddenModules: string[]): void }>()

// ---------- 研究范式 + 引用格式 ----------
const paradigmInfo = ref<ManuscriptParadigmInfo | null>(null)
const paradigmSelected = ref('')
const paradigmApplying = ref(false)
const citationStyles = ref<CitationStyleInfo[]>([])
const citationSelected = ref('')
const citationSaving = ref(false)
const previewOpen = ref(false)
const previewLoading = ref(false)
const preview = ref<CitationPreview | null>(null)
const previewStyle = ref('')

const selectedParadigmCard = computed(() => {
  const list = paradigmInfo.value?.paradigms ?? []
  return list.find((p) => p.code === paradigmSelected.value) ?? null
})

async function loadParadigm() {
  if (!props.manuscriptId) {
    paradigmInfo.value = null
    emit('paradigm-changed', [])
    return
  }
  try {
    paradigmInfo.value = await lifecycleApi.getParadigm(props.manuscriptId)
    paradigmSelected.value = paradigmInfo.value.paradigm || ''
    emit('paradigm-changed', paradigmInfo.value.card?.hidden_modules ?? [])
  } catch {
    paradigmInfo.value = null
  }
}

async function loadCitationStyles() {
  try {
    citationStyles.value = (await lifecycleApi.citationStyles()).items ?? []
  } catch {
    citationStyles.value = []
  }
}

async function onApplyParadigm() {
  if (!props.manuscriptId) return
  const card = selectedParadigmCard.value
  const label = card ? `「${card.name}」` : '「通用（不套用范式）」'
  const maturityNote = card && card.maturity !== 'mature'
    ? `该范式成熟度为「${MATURITY_LABEL[card.maturity] ?? card.maturity}」，尚未用真实模型与样稿充分验证，建议作为起点而非最终依据。`
    : ''
  try {
    await ElMessageBox.confirm(
      `将套用${label}：调整章节骨架、默认引用格式与审计规则；已有正文的章节会保留，仅移除空白的多余章节。${maturityNote}`,
      '切换研究范式',
      { type: 'info', confirmButtonText: '确认套用', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  paradigmApplying.value = true
  try {
    await lifecycleApi.setParadigm(props.manuscriptId, paradigmSelected.value, true)
    ElMessage.success('已套用研究范式')
    await Promise.all([loadParadigm(), loadMode(), loadAll()])
    citationSelected.value = modeInfo.value?.citation_style ?? citationSelected.value
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '套用失败')
  } finally {
    paradigmApplying.value = false
  }
}

async function onChangeCitation(style: string) {
  if (!props.manuscriptId) return
  citationSaving.value = true
  try {
    await lifecycleApi.setCitationStyle(props.manuscriptId, style)
    ElMessage.success(`引用格式已切换为 ${CITATION_LABEL[style] ?? style}，导出时生效`)
    await loadMode()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '切换失败')
    citationSelected.value = modeInfo.value?.citation_style ?? ''
  } finally {
    citationSaving.value = false
  }
}

async function openCitationPreview(style?: string) {
  if (!props.manuscriptId) return
  previewOpen.value = true
  previewLoading.value = true
  try {
    const data = await lifecycleApi.previewCitations(props.manuscriptId, style || undefined)
    // Go 的空切片会序列化为 null，这里统一兜底成数组
    preview.value = {
      ...data,
      references: data.references ?? [],
      cited_keys: data.cited_keys ?? [],
      unresolved_keys: data.unresolved_keys ?? [],
    }
    previewStyle.value = data.style
  } catch (e) {
    preview.value = null
    ElMessage.error(e instanceof Error ? e.message : '预览失败')
  } finally {
    previewLoading.value = false
  }
}

async function loadMode() {
  if (!props.manuscriptId) {
    modeInfo.value = null
    return
  }
  try {
    modeInfo.value = await lifecycleApi.getMode(props.manuscriptId)
    modeSelected.value = modeInfo.value.mode
    citationSelected.value = modeInfo.value.citation_style
  } catch {
    modeInfo.value = null
  }
}

async function onApplyMode() {
  const spec = selectedModeSpec.value
  if (!spec || !props.manuscriptId) return
  try {
    await ElMessageBox.confirm(
      `将切换为「${spec.name}」：套用章节骨架（${spec.chapters.length} 章）、引用格式 ${CITATION_LABEL[spec.citation_style] ?? spec.citation_style}、目标篇幅约 ${spec.target_words} 字、论文语言 ${spec.language === 'zh' ? '中文' : '英文'}。已有正文的章节会保留，仅移除空白的多余章节。`,
      '切换论文模式',
      { type: 'info', confirmButtonText: '切换并套用', cancelButtonText: '取消' },
    )
  } catch {
    return
  }
  modeApplying.value = true
  try {
    await lifecycleApi.setMode(props.manuscriptId, spec.code, true)
    ElMessage.success(`已切换为「${spec.name}」并套用章节骨架`)
    await loadMode()
    await loadAll()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '切换失败')
  } finally {
    modeApplying.value = false
  }
}

watch(() => props.manuscriptId, () => {
  void loadAll()
  void loadMode()
  void loadParadigm()
})
onMounted(() => {
  void loadAll()
  void loadMode()
  void loadParadigm()
  void loadCitationStyles()
})
</script>

<template>
  <section class="ws-stack">
    <!-- 顶部总控条：格式模板 + 三门禁核对 + 导出 -->
    <div class="ws-card ws-head-card">
      <div class="ws-head-row">
        <div>
          <h2 class="ws-title">{{ manuscriptTitle || '未选择论文' }}</h2>
          <p class="ws-meta">
            已完成 <strong>{{ doneCount }} / {{ sections.length }}</strong> 章 · 全文约
            <strong>{{ totalWords }}</strong> 字 · 可引用精读文献 <strong>{{ matrixItems.length }}</strong> 篇
          </p>
        </div>
        <div class="ws-head-ops">
          <el-select v-model="selectedTemplateCode" style="width: 220px" placeholder="选择格式规范模板">
            <el-option v-for="t in templates" :key="t.code" :label="t.name" :value="t.code" />
          </el-select>
          <button type="button" class="paper-btn-primary" :disabled="auditing || !manuscriptId" @click="onRunAudit">
            {{ auditing ? '核对中…' : '运行三门禁核对' }}
          </button>
          <button type="button" class="paper-btn-secondary" :disabled="startingJob || !manuscriptId" @click="openJobsDrawer">
            🚀 自主流水线
          </button>
          <button type="button" class="paper-btn-secondary" :disabled="!manuscriptId" @click="onExport('docx')">导出 Word (.docx)</button>
          <button type="button" class="paper-btn-secondary" :disabled="!manuscriptId" @click="onExport('md')">导出 Markdown</button>
          <button type="button" class="paper-btn-secondary" :disabled="!manuscriptId" @click="onExport('tex')">导出 LaTeX</button>
          <button type="button" class="paper-btn-secondary" :disabled="!manuscriptId" @click="onExport('bibtex')">导出 BibTeX</button>
          <button type="button" class="paper-btn-secondary" :disabled="!manuscriptId" @click="openDisclosureDialog">📜 AI 合规披露</button>
          <button type="button" class="paper-btn-secondary" :disabled="!manuscriptId" @click="openAdvisorDrawer">导师批注分享</button>
        </div>
      </div>

      <!-- 论文模式：决定章节骨架 / 引用格式 / 审计篇幅标准 -->
      <div v-if="modeInfo" class="ws-mode-row">
        <span class="ws-mode-label">论文模式</span>
        <el-select v-model="modeSelected" style="width: 240px">
          <el-option v-for="m in modeInfo.modes" :key="m.code" :label="m.name" :value="m.code" />
        </el-select>
        <button
          type="button"
          class="paper-btn-secondary"
          :disabled="modeApplying || modeSelected === modeInfo.mode"
          @click="onApplyMode"
        >
          {{ modeApplying ? '套用中…' : '切换并套用骨架' }}
        </button>
        <span v-if="selectedModeSpec" class="ws-mode-hint">
          {{ selectedModeSpec.description }} ｜ 引用 {{ CITATION_LABEL[selectedModeSpec.citation_style] ?? selectedModeSpec.citation_style }}
          ｜ 目标约 {{ selectedModeSpec.target_words }} 字
        </span>
      </div>

      <!-- 研究范式 + 引用格式：学科写作习惯与参考文献样式 -->
      <div v-if="paradigmInfo" class="ws-mode-row ws-paradigm-row">
        <span class="ws-mode-label">研究范式</span>
        <el-select v-model="paradigmSelected" style="width: 240px" placeholder="通用（不套用范式）" clearable>
          <el-option v-for="p in paradigmInfo.paradigms" :key="p.code" :label="p.name" :value="p.code">
            <span>{{ p.name }}</span>
            <el-tag size="small" :type="MATURITY_TYPE[p.maturity] ?? 'info'" style="margin-left: 8px">{{ MATURITY_LABEL[p.maturity] ?? p.maturity }}</el-tag>
          </el-option>
        </el-select>
        <button
          type="button"
          class="paper-btn-secondary"
          :disabled="paradigmApplying || paradigmSelected === (paradigmInfo.paradigm || '')"
          @click="onApplyParadigm"
        >
          {{ paradigmApplying ? '套用中…' : '套用范式' }}
        </button>
        <span class="ws-mode-label" style="margin-left: 12px">引用格式</span>
        <el-select
          v-model="citationSelected"
          style="width: 190px"
          :loading="citationSaving"
          @change="onChangeCitation"
        >
          <el-option v-for="c in citationStyles" :key="c.code" :label="c.name" :value="c.code">
            <span>{{ c.name }}</span>
            <span class="ws-cite-opt-hint">{{ c.example }} · {{ c.suitable }}</span>
          </el-option>
        </el-select>
        <button type="button" class="paper-btn-secondary" :disabled="!manuscriptId" @click="openCitationPreview()">参考文献预览</button>
        <div v-if="selectedParadigmCard" class="ws-paradigm-detail">
          <el-tag size="small" :type="MATURITY_TYPE[selectedParadigmCard.maturity] ?? 'info'">
            {{ MATURITY_LABEL[selectedParadigmCard.maturity] ?? selectedParadigmCard.maturity }}
          </el-tag>
          <span>{{ selectedParadigmCard.description }}</span>
          <span class="ws-paradigm-sub">适用：{{ selectedParadigmCard.disciplines_hint }} ｜ 审计规则 {{ selectedParadigmCard.audit_rule_count }} 条</span>
          <span class="ws-paradigm-sub">
            统计工具：
            <template v-for="t in selectedParadigmCard.stat_tools ?? []" :key="t.name">
              <el-tag size="small" :type="t.built_in ? 'success' : 'info'" effect="plain" style="margin-right: 4px">
                {{ t.name }}{{ t.built_in ? '' : '（待支持）' }}
              </el-tag>
            </template>
          </span>
        </div>
      </div>

      <!-- 三门禁结果卡片 -->
      <div v-if="latestAudit" class="ws-gates">
        <div class="ws-gate" :class="latestAudit.citation_passed ? 'ws-gate--ok' : 'ws-gate--warn'">
          <div class="ws-gate-title">引用门禁 · {{ latestAudit.citation_passed ? '通过' : '存在未核实引用' }}</div>
          <p class="ws-gate-body">校验正文所有 [@key] / \cite{} 是否在精读矩阵中真实入库。</p>
        </div>
        <div class="ws-gate" :class="latestAudit.claim_passed ? 'ws-gate--ok' : 'ws-gate--warn'">
          <div class="ws-gate-title">论断门禁 · {{ latestAudit.claim_passed ? '通过' : '建议收窄绝对化表述' }}</div>
          <p class="ws-gate-body">检测过度绝对化、缺基线支撑或可能越界表述。</p>
        </div>
        <div class="ws-gate" :class="latestAudit.format_passed ? 'ws-gate--ok' : 'ws-gate--warn'">
          <div class="ws-gate-title">格式规范 · {{ latestAudit.score }} 分</div>
          <p class="ws-gate-body">{{ latestAudit.summary }}</p>
        </div>
      </div>

      <div v-if="latestAudit && auditIssues.length" class="ws-issues">
        <div class="ws-issues-head">
          <span>核对问题清单（{{ auditIssues.length }} 项）</span>
          <button type="button" class="ws-link" @click="showIssues = !showIssues">{{ showIssues ? '收起' : '展开' }}</button>
        </div>
        <ul v-if="showIssues" class="ws-issue-list">
          <li v-for="(iss, idx) in auditIssues" :key="idx" class="ws-issue-item" :class="`ws-issue--${iss.severity}`">
            <span class="ws-issue-badge">{{ iss.severity === 'blocker' ? '拦截' : '建议' }}</span>
            <div>
              <div class="ws-issue-msg">{{ iss.message }}</div>
              <div class="ws-issue-sug">{{ iss.suggestion }}</div>
            </div>
          </li>
        </ul>
      </div>
    </div>

    <!-- 主写作区：章节导航 + 编辑器/Diff + 左文右证 -->
    <div v-if="!manuscriptId" class="ws-card ws-empty">请先在顶栏或「我的论文」中选择一篇论文，再开始分章写作。</div>
    <div v-else-if="loading" class="ws-card ws-empty">正在加载章节与证据库…</div>
    <div v-else class="ws-workspace">
      <!-- 左：章节列表 -->
      <aside class="ws-card ws-chapters">
        <h3 class="ws-side-title">论文章节</h3>
        <button
          v-for="sec in sections"
          :key="sec.id"
          type="button"
          class="ws-chap-btn"
          :class="{ 'ws-chap-btn--active': sec.id === activeSectionId }"
          @click="selectSection(sec)"
        >
          <span class="ws-chap-name">{{ sec.section_title }}</span>
          <span class="ws-chap-meta">
            <span class="ws-status-dot" :class="`ws-status-dot--${sec.status}`" />
            {{ sec.word_count }} 字
          </span>
        </button>

        <div v-if="selectedTemplateRules.length" class="ws-tpl-rules">
          <h4 class="ws-side-sub">当前模板核对要点</h4>
          <ul>
            <li v-for="(r, i) in selectedTemplateRules" :key="i">{{ r }}</li>
          </ul>
        </div>
      </aside>

      <!-- 中：编辑器 + AI 润色 Diff -->
      <div class="ws-card ws-editor-card">
        <div v-if="activeSection" class="ws-editor-head">
          <div>
            <h3 class="ws-editor-title">{{ activeSection.section_title }}</h3>
            <span class="ws-editor-count">当前约 {{ draftBody.replace(/\s+/g, '').length }} 字</span>
          </div>
          <div class="ws-editor-actions">
            <button type="button" class="paper-btn-secondary" @click="openChartPicker">📊 插入图表/公式</button>
            <button type="button" class="paper-btn-secondary" @click="openVersionsDrawer">🕒 版本历史</button>
            <button type="button" class="paper-btn-secondary" :disabled="saving" @click="onSaveSection('draft')">保存草稿</button>
            <button type="button" class="paper-btn-primary" :disabled="saving" @click="onSaveSection('done')">标记本章定稿</button>
          </div>
        </div>

        <div class="ws-ai-bar">
          <button type="button" class="ws-chip-btn" :disabled="polishing" @click="onPolish('draft')">AI 起草本章</button>
          <button type="button" class="ws-chip-btn" :disabled="polishing" @click="onPolish('polish')">学术润色</button>
          <button
            type="button"
            class="ws-chip-btn"
            style="background: linear-gradient(135deg, #4f46e5, #7c3aed); color: #fff; border-color: transparent"
            :disabled="polishing"
            @click="onPolish('humanize')"
          >
            ✨ 去 AI 味 / 降重
          </button>
          <button type="button" class="ws-chip-btn" :disabled="polishing" @click="onPolish('expand')">逻辑扩写</button>
          <button type="button" class="ws-chip-btn" :disabled="polishing" @click="onPolish('condense')">精简压缩</button>
          <button type="button" class="ws-chip-btn" :disabled="polishing" @click="onPolish('translate_en')">学术英译</button>
          <el-input
            v-model="customInstruction"
            size="small"
            placeholder="可选自定义改稿指令，如：突出消融对比"
            style="flex: 1; min-width: 180px"
          />
        </div>

        <textarea
          v-model="draftBody"
          class="ws-textarea"
          rows="14"
          placeholder="在此撰写 Markdown 或 LaTeX 正文；点击右侧精读卡片可直接插入 [@bibtex_key] 可追溯引用…"
        />

        <!-- Before / After Diff 审阅面板 -->
        <div v-if="activeSection?.last_diff_after" class="ws-diff-box">
          <div class="ws-diff-head">
            <div>
              <strong>AI 改稿建议 Diff</strong>
              <span class="ws-diff-inst"> · {{ activeSection.last_diff_instruction }}</span>
              <el-tag
                v-if="aiScoreBefore !== null && aiScoreAfter !== null"
                size="small"
                :type="aiScoreAfter <= aiScoreBefore ? 'success' : 'warning'"
                style="margin-left: 8px"
              >
                AI 味指数 {{ aiScoreBefore }} → {{ aiScoreAfter }}
              </el-tag>
            </div>
            <div class="ws-diff-ops">
              <button type="button" class="paper-btn-secondary" @click="onResolveDiff('reject')">放弃</button>
              <button type="button" class="paper-btn-primary" @click="onResolveDiff('accept')">采纳并替换正文</button>
            </div>
          </div>
          <div class="ws-diff-grid">
            <div class="ws-diff-col ws-diff-col--before">
              <div class="ws-diff-label">修改前</div>
              <pre>{{ activeSection.last_diff_before || '（空）' }}</pre>
            </div>
            <div class="ws-diff-col ws-diff-col--after">
              <div class="ws-diff-label">修改后建议</div>
              <pre>{{ activeSection.last_diff_after }}</pre>
            </div>
          </div>
        </div>
      </div>

      <!-- 右：左文右证（精读矩阵实时引用卡片） -->
      <aside class="ws-card ws-evidence">
        <h3 class="ws-side-title">左文右证 · 可引用文献</h3>
        <p class="ws-side-hint">点击「插入引用」会将可追溯键写入正文，避免虚构文献。</p>
        <div v-if="!matrixItems.length" class="ws-side-empty">
          精读矩阵暂无条目。先去「精读矩阵」抽取或添加文献。
        </div>
        <div v-else class="ws-ev-list">
          <div v-for="m in matrixItems" :key="m.id" class="ws-ev-card">
            <div class="ws-ev-top">
              <code class="ws-ev-key">[@{{ m.bibtex_key }}]</code>
              <button type="button" class="ws-insert-btn" @click="insertCitation(m)">+ 插入引用</button>
            </div>
            <div class="ws-ev-title">{{ m.paper_title }}</div>
            <div class="ws-ev-meta">{{ m.authors_year }}</div>
            <p v-if="m.quotable_excerpt || m.key_findings" class="ws-ev-excerpt">
              {{ m.quotable_excerpt || m.key_findings }}
            </p>
          </div>
        </div>
      </aside>
    </div>
    <!-- 抽屉：导师/同门免登录批注与分享 -->
    <el-drawer v-model="advisorDrawerOpen" title="导师 / 同门在线批注与免登录分享" size="460px">
      <div style="display: flex; flex-direction: column; gap: 14px">
        <div style="background: #f5f3ff; padding: 12px 14px; border-radius: 12px; font-size: 13px; color: #3730a3">
          生成免登录专属批注链接发给导师或师兄，对方在浏览器打开即可逐章批注，所有意见实时同步到下方。
        </div>
        <div style="display: flex; flex-direction: column; gap: 8px">
          <el-input v-model="newAdvisorName" placeholder="审阅人称呼（如：张教授 / 李师兄）" />
          <el-input v-model="newAdvisorNote" placeholder="给审阅人的留言（如：请重点看第 3 章方法）" />
          <el-button type="primary" :loading="creatingReviewLink" @click="onCreateAdvisorLink">
            + 生成导师批注分享链接
          </el-button>
        </div>

        <div v-if="advisorReviews.length">
          <h4 style="margin: 8px 0; font-size: 13.5px">已生成的分享链接（{{ advisorReviews.length }}）</h4>
          <div
            v-for="r in advisorReviews"
            :key="r.id"
            style="border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px; margin-bottom: 8px"
          >
            <div style="font-weight: 600; font-size: 13px">{{ r.advisor_name }}</div>
            <div style="font-size: 12px; color: #64748b; margin: 3px 0 8px">{{ r.note || '无留言' }}</div>
            <div style="display: flex; gap: 8px">
              <el-button size="small" type="primary" plain @click="copyAdvisorLink(r.share_token)">复制链接</el-button>
              <el-button size="small" plain @click="openAdvisorLink(r.share_token)">打开批注页</el-button>
            </div>
          </div>
        </div>

        <div>
          <h4 style="margin: 8px 0; font-size: 13.5px">收到的批注意见（{{ advisorComments.length }}）</h4>
          <div v-if="!advisorComments.length" style="font-size: 12.5px; color: #94a3b8">暂无批注</div>
          <div
            v-for="c in advisorComments"
            :key="c.id"
            style="border-left: 3px solid #6366f1; background: #f8fafc; border-radius: 8px; padding: 10px 12px; margin-bottom: 10px"
          >
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px">
              <strong style="font-size: 13px">{{ c.author_name }}</strong>
              <el-tag size="small" :type="c.severity === 'must_fix' ? 'danger' : c.severity === 'praise' ? 'success' : 'primary'">
                {{ c.severity === 'must_fix' ? '必改' : c.severity === 'praise' ? '亮点' : '建议' }}
              </el-tag>
            </div>
            <div v-if="c.quote_text" style="font-size: 12px; color: #64748b; margin-bottom: 4px">“{{ c.quote_text }}”</div>
            <div style="font-size: 13px; color: #1e293b; margin-bottom: 8px">{{ c.comment_body }}</div>
            <el-button size="small" :type="c.status === 'resolved' ? 'info' : 'success'" plain @click="onResolveComment(c)">
              {{ c.status === 'resolved' ? '✓ 已修改（点击重开）' : '标记已修改' }}
            </el-button>
          </div>
        </div>
      </div>
    </el-drawer>

    <!-- 弹窗：AI 辅助科研透明披露声明（中英双语） -->
    <el-dialog v-model="disclosureDialogOpen" title="📜 AI 辅助科研透明披露声明（自动溯源）" width="720px">
      <div v-loading="disclosureLoading" style="display: flex; flex-direction: column; gap: 12px">
        <div style="display: flex; justify-content: space-between; align-items: center; background: #f5f3ff; padding: 10px 14px; border-radius: 10px">
          <span style="font-size: 13px; color: #312e81">导出 Word (.docx) / Markdown / LaTeX 时自动附带本合规声明附录</span>
          <el-switch v-model="includeDisclosureOnExport" />
        </div>
        <template v-if="disclosureData">
          <div>
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px">
              <strong style="font-size: 13.5px; color: #1e1b4b">中文版声明（适用高校学位论文 / 中文核心期刊）</strong>
              <el-button size="small" type="primary" link @click="copyDisclosure(disclosureData.disclosure_cn)">复制中文版</el-button>
            </div>
            <pre style="white-space: pre-wrap; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px; font-size: 12.5px; line-height: 1.65; margin: 0">{{ disclosureData.disclosure_cn }}</pre>
          </div>
          <div>
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px">
              <strong style="font-size: 13.5px; color: #1e1b4b">English Declaration (Elsevier / Springer / IEEE / Nature Compliant)</strong>
              <el-button size="small" type="primary" link @click="copyDisclosure(disclosureData.disclosure_en)">Copy English</el-button>
            </div>
            <pre style="white-space: pre-wrap; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px; font-size: 12.5px; line-height: 1.65; margin: 0">{{ disclosureData.disclosure_en }}</pre>
          </div>
        </template>
      </div>
      <template #footer>
        <el-button @click="disclosureDialogOpen = false">关闭</el-button>
        <el-button type="primary" @click="onExport('docx')">立即导出含披露声明的 Word (.docx)</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：插入实验图表（Word 内嵌真图+三线表）与编号公式 -->
    <el-dialog v-model="chartPickerOpen" title="📊 插入实验图表（内嵌进 Word）与标准数学公式" width="580px">
      <div style="display: flex; flex-direction: column; gap: 12px">
        <div style="display: flex; justify-content: space-between; align-items: center; background: #f5f3ff; padding: 10px 14px; border-radius: 10px">
          <span style="font-size: 13px; color: #312e81">插入居中自动编号公式块（导出 Word 自动格式化为 Cambria Math）</span>
          <el-button size="small" type="primary" @click="insertEquationTemplate">+ 插入公式 $$...$$</el-button>
        </div>
        <h4 style="margin: 4px 0 0; font-size: 13.5px; color: #1e1b4b">已保存的实验数据图表（点击插入 [[chart:ID]]）</h4>
        <div v-if="!savedCharts.length" style="font-size: 12.5px; color: #94a3b8; padding: 12px 0">
          暂无已保存图表，请先到左侧「实验数据与图表」上传 CSV 并保存统计图表。
        </div>
        <div
          v-for="ch in savedCharts"
          :key="ch.id"
          style="display: flex; justify-content: space-between; align-items: center; border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px"
        >
          <div>
            <strong style="font-size: 13.5px; color: #1e1b4b">{{ ch.title }}</strong>
            <div style="font-size: 12px; color: #64748b">图表 ID: {{ ch.id }} · 导出 Word 自动内嵌高清 PNG 图 + 三线表</div>
          </div>
          <el-button size="small" type="primary" plain @click="insertChartIntoDraft(ch)">插入正文</el-button>
        </div>
      </div>
    </el-dialog>

    <!-- 抽屉：章节历史版本快照与一键回滚 -->
    <el-drawer v-model="versionsDrawerOpen" title="🕒 章节历史版本快照与安全回滚" size="460px">
      <div v-loading="versionsLoading" style="display: flex; flex-direction: column; gap: 10px">
        <div v-if="!sectionVersions.length" style="font-size: 13px; color: #94a3b8">
          暂无历史版本，每次点击「保存草稿」或「采纳 Diff」都会自动生成安全快照。
        </div>
        <div
          v-for="v in sectionVersions"
          :key="v.id"
          style="border: 1px solid #e0e7ff; border-radius: 12px; padding: 12px; background: #faf8ff"
        >
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px">
            <strong style="color: #312e81">版本 v{{ v.version_no }} · {{ v.word_count }} 字</strong>
            <el-button size="small" type="primary" plain @click="restoreSectionVersion(v)">回滚到此版本</el-button>
          </div>
          <div style="font-size: 12px; color: #64748b; margin-bottom: 6px">{{ v.note }} · {{ String(v.created_at || '').replace('T', ' ').slice(0, 19) }}</div>
          <pre style="white-space: pre-wrap; max-height: 110px; overflow: hidden; margin: 0; font-size: 12px; color: #334155; background: #fff; padding: 8px; border-radius: 8px">{{ v.body_md }}</pre>
        </div>
      </div>
    </el-drawer>

    <!-- 抽屉：长链路异步自主科研流水线 -->
    <el-drawer v-model="jobsDrawerOpen" title="🚀 长链路异步自主科研流水线（Multi-Skill Pipeline）" size="520px">
      <div style="display: flex; flex-direction: column; gap: 14px">
        <div style="background: linear-gradient(135deg, #eef2ff, #f5f3ff); border: 1px solid #c7d2fe; border-radius: 12px; padding: 14px">
          <div style="font-size: 13.5px; font-weight: 700; color: #1e1b4b; margin-bottom: 6px">一键后台自主编排 4 个热插拔 Skill</div>
          <p style="margin: 0 0 10px; font-size: 12.5px; color: #475569; line-height: 1.5">
            后台异步依次执行：<code>literature.matrix</code> → <code>review.write</code> → <code>write.humanize</code> → <code>verifier_agent:gate.evidence</code>，完成后自动写入「相关工作」Diff 审阅区。
          </p>
          <el-button type="primary" :loading="startingJob" @click="startDeepPipeline">
            ▶ 立即启动长链路自主流水线
          </el-button>
        </div>

        <div v-loading="jobsLoading" style="display: flex; flex-direction: column; gap: 10px">
          <div v-if="!asyncJobs.length" style="font-size: 12.5px; color: #94a3b8">暂无异步任务记录</div>
          <div
            v-for="job in asyncJobs"
            :key="job.id"
            style="border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px; background: #fff"
          >
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px">
              <strong style="font-size: 13px; color: #1e1b4b">#{{ job.id }} {{ job.title }}</strong>
              <el-tag size="small" :type="job.status === 'completed' ? 'success' : job.status === 'failed' ? 'danger' : 'warning'">
                {{ job.status }}
              </el-tag>
            </div>
            <el-progress :percentage="job.progress" :status="job.status === 'completed' ? 'success' : undefined" style="margin-bottom: 6px" />
            <div style="font-size: 12px; color: #475569">{{ job.current_step }}</div>
          </div>
        </div>
      </div>
    </el-drawer>
  
    <el-dialog v-model="previewOpen" title="参考文献与文内引用预览" width="760px" append-to-body>
      <div v-loading="previewLoading">
        <div class="ws-preview-bar">
          <span>预览格式</span>
          <el-select v-model="previewStyle" style="width: 220px" @change="openCitationPreview">
            <el-option v-for="c in citationStyles" :key="c.code" :label="c.name" :value="c.code" />
          </el-select>
          <span v-if="preview" class="ws-mode-hint">
            {{ preview.author_year ? '作者-年份制：文内为括号内「作者 年份」，参考文献按字母序、无序号' : '顺序编码制：文内「[n]」，按首次出现顺序编号' }}
          </span>
        </div>
        <template v-if="preview">
          <p v-if="preview.in_text_sample" class="ws-preview-sample">文内示例：{{ preview.in_text_sample }}</p>
          <el-alert
            v-if="preview.unresolved_keys.length"
            type="warning"
            show-icon
            :closable="false"
            :title="`有 ${preview.unresolved_keys.length} 个引用 key 未在精读矩阵中找到：${preview.unresolved_keys.join('、')}（导出时原样保留，请先补充文献）`"
            style="margin-bottom: 10px"
          />
          <ol v-if="!preview.author_year && preview.references.length" class="ws-preview-refs">
            <li v-for="(r, i) in preview.references" :key="i">{{ r }}</li>
          </ol>
          <ul v-else-if="preview.references.length" class="ws-preview-refs ws-preview-refs--plain">
            <li v-for="(r, i) in preview.references" :key="i">{{ r }}</li>
          </ul>
          <el-empty v-else description="暂无参考文献：请先在精读矩阵中入库文献，并在正文用 [@key] 引用" :image-size="60" />
        </template>
      </div>
    </el-dialog>
</section>
</template>

<style scoped>
.ws-stack { display: flex; flex-direction: column; gap: 18px; }
.ws-card {
  padding: 20px 22px;
  background: #fff;
  border: 1px solid #e8eaf0;
  border-radius: 16px;
  box-shadow: 0 4px 24px rgba(30, 27, 75, 0.06);
}
.ws-head-row { display: flex; flex-wrap: wrap; gap: 14px; justify-content: space-between; align-items: center; }
.ws-title { margin: 0 0 4px; font-size: 18px; font-weight: 700; color: #1e1b4b; }
.ws-meta { margin: 0; font-size: 13px; color: #64748b; }
.ws-mode-row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 12px; margin-top: 14px; padding: 10px 14px; background: #f5f3ff; border: 1px solid #e0e7ff; border-radius: 10px; }
.ws-mode-label { font-size: 13px; font-weight: 700; color: #4338ca; }
.ws-mode-hint { font-size: 12px; color: #64748b; line-height: 1.5; flex: 1; min-width: 260px; }
.ws-paradigm-row { background: #f0fdf4; border-color: #bbf7d0; }
.ws-paradigm-detail { flex-basis: 100%; display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; font-size: 12px; color: #475569; line-height: 1.5; }
.ws-paradigm-sub { color: #64748b; }
.ws-cite-opt-hint { margin-left: 10px; font-size: 11px; color: #94a3b8; }
.ws-preview-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 12px; font-size: 13px; }
.ws-preview-sample { margin: 0 0 10px; padding: 8px 12px; background: #f8fafc; border-radius: 8px; font-size: 13px; color: #334155; }
.ws-preview-refs { margin: 0; padding-left: 22px; font-size: 13px; line-height: 1.7; color: #1e293b; max-height: 340px; overflow: auto; }
.ws-preview-refs--plain { list-style: none; padding-left: 0; }
.ws-head-ops { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.ws-gates { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-top: 16px; }
@media (max-width: 960px) { .ws-gates { grid-template-columns: 1fr; } }
.ws-gate { padding: 12px 14px; border-radius: 12px; border: 1px solid #e2e8f0; }
.ws-gate--ok { background: #ecfdf5; border-color: #a7f3d0; }
.ws-gate--warn { background: #fffbeb; border-color: #fde68a; }
.ws-gate-title { font-size: 13px; font-weight: 700; color: #1e1b4b; margin-bottom: 4px; }
.ws-gate-body { margin: 0; font-size: 12px; color: #475569; line-height: 1.45; }
.ws-issues { margin-top: 14px; padding-top: 12px; border-top: 1px solid #f1f5f9; }
.ws-issues-head { display: flex; justify-content: space-between; align-items: center; font-size: 13px; font-weight: 700; color: #1e1b4b; }
.ws-link { background: none; border: none; color: #6366f1; cursor: pointer; font-size: 12px; font-weight: 600; }
.ws-issue-list { list-style: none; margin: 10px 0 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.ws-issue-item { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: 10px; font-size: 13px; }
.ws-issue--blocker { background: #fef2f2; border: 1px solid #fecaca; }
.ws-issue--warn { background: #fffbeb; border: 1px solid #fde68a; }
.ws-issue-badge { padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; background: #fff; color: #b91c1c; flex-shrink: 0; }
.ws-issue--warn .ws-issue-badge { color: #b45309; }
.ws-issue-msg { font-weight: 600; color: #1e1b4b; }
.ws-issue-sug { font-size: 12px; color: #64748b; margin-top: 2px; }
.ws-empty { text-align: center; color: #64748b; padding: 40px 20px; }
.ws-workspace { display: grid; grid-template-columns: 230px minmax(0, 1fr) 290px; gap: 16px; align-items: start; }
@media (max-width: 1180px) { .ws-workspace { grid-template-columns: 1fr; } }
.ws-side-title { margin: 0 0 10px; font-size: 14px; font-weight: 700; color: #1e1b4b; }
.ws-side-hint { margin: 0 0 12px; font-size: 12px; color: #64748b; line-height: 1.45; }
.ws-side-sub { margin: 16px 0 8px; font-size: 12px; font-weight: 700; color: #475569; }
.ws-chap-btn {
  width: 100%; display: flex; flex-direction: column; gap: 3px; text-align: left;
  padding: 10px 12px; margin-bottom: 6px; border: 1px solid transparent; border-radius: 10px;
  background: #f8fafc; cursor: pointer; transition: all 0.15s;
}
.ws-chap-btn:hover { background: #f5f3ff; }
.ws-chap-btn--active { background: #ede9fe; border-color: #c4b5fd; }
.ws-chap-name { font-size: 13px; font-weight: 600; color: #1e1b4b; }
.ws-chap-meta { display: flex; align-items: center; gap: 6px; font-size: 11px; color: #64748b; }
.ws-status-dot { width: 7px; height: 7px; border-radius: 50%; display: inline-block; background: #cbd5e1; }
.ws-status-dot--draft { background: #f59e0b; }
.ws-status-dot--done { background: #10b981; }
.ws-tpl-rules ul { margin: 0; padding-left: 16px; font-size: 12px; color: #64748b; line-height: 1.55; }
.ws-editor-head { display: flex; flex-wrap: wrap; gap: 10px; justify-content: space-between; align-items: center; margin-bottom: 12px; }
.ws-editor-title { margin: 0; font-size: 16px; font-weight: 700; color: #1e1b4b; }
.ws-editor-count { font-size: 12px; color: #64748b; }
.ws-editor-actions { display: flex; gap: 8px; }
.ws-ai-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 12px; margin-bottom: 12px; background: #f8f7ff; border: 1px solid #ede9fe; border-radius: 12px; }
.ws-chip-btn {
  padding: 6px 12px; border-radius: 999px; border: 1px solid #ddd6fe; background: #fff; color: #6d28d9;
  font-size: 12px; font-weight: 600; cursor: pointer;
}
.ws-chip-btn:hover { background: #ede9fe; }
.ws-textarea {
  width: 100%; box-sizing: border-box; padding: 14px 16px; border: 1px solid #e2e8f0; border-radius: 12px;
  font-size: 14px; line-height: 1.7; color: #1e1b4b; resize: vertical; font-family: inherit;
}
.ws-textarea:focus { outline: none; border-color: #7c3aed; box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.12); }
.ws-diff-box { margin-top: 16px; padding: 16px; background: #fafafa; border: 1px solid #ddd6fe; border-radius: 12px; }
.ws-diff-head { display: flex; flex-wrap: wrap; gap: 10px; justify-content: space-between; align-items: center; margin-bottom: 12px; font-size: 13px; color: #1e1b4b; }
.ws-diff-inst { color: #64748b; font-weight: 400; }
.ws-diff-ops { display: flex; gap: 8px; }
.ws-diff-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
@media (max-width: 800px) { .ws-diff-grid { grid-template-columns: 1fr; } }
.ws-diff-col { padding: 10px 12px; border-radius: 10px; font-size: 12px; }
.ws-diff-col--before { background: #fef2f2; border: 1px solid #fecaca; }
.ws-diff-col--after { background: #ecfdf5; border: 1px solid #a7f3d0; }
.ws-diff-label { font-weight: 700; margin-bottom: 6px; color: #334155; }
.ws-diff-col pre { margin: 0; white-space: pre-wrap; word-break: break-word; font-family: inherit; line-height: 1.55; }
.ws-ev-list { display: flex; flex-direction: column; gap: 10px; max-height: 540px; overflow-y: auto; }
.ws-ev-card { padding: 12px; border: 1px solid #e8eaf0; border-radius: 12px; background: #fafaff; }
.ws-ev-top { display: flex; justify-content: space-between; align-items: center; gap: 6px; margin-bottom: 6px; }
.ws-ev-key { font-size: 11px; color: #6d28d9; background: #ede9fe; padding: 2px 6px; border-radius: 6px; }
.ws-insert-btn { background: none; border: none; color: #6366f1; font-size: 12px; font-weight: 700; cursor: pointer; padding: 0; }
.ws-insert-btn:hover { text-decoration: underline; }
.ws-ev-title { font-size: 13px; font-weight: 600; color: #1e1b4b; line-height: 1.4; }
.ws-ev-meta { font-size: 11px; color: #64748b; margin-top: 2px; }
.ws-ev-excerpt { margin: 6px 0 0; font-size: 12px; color: #475569; line-height: 1.45; }
.ws-side-empty { font-size: 12px; color: #64748b; padding: 16px 0; }
</style>
