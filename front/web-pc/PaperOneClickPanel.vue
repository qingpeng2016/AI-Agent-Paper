<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { lifecycleApi, writingStudioApi } from '@/api/graduate'
import { createPaperManuscript, setCurrentPaperManuscript } from '@/api/manuscripts'
import PaperSelect from './PaperSelect.vue'
import PaperMultiSelect from './PaperMultiSelect.vue'

type Stage = 'data' | 'experiment' | 'draft'

type DatasetCard = {
  id: string
  name: string
  source: string
  task: string
  metric: string
  split: string
  license: string
  size: string
  baselines: string[]
  why: string
}

type ScoreRow = { name: string; score: number }

type OneClickState = {
  stage: Stage
  title: string
  disciplineCode: string
  keywords: string
  description: string
  venueCodes: string[]
  intensity: string
  auditLevel: string
  searched: boolean
  blocked: boolean
  blockReason: string
  datasets: DatasetCard[]
  selectedDatasetId: string
  table: ScoreRow[]
  experimentConfirmed: boolean
  draftFilled: boolean
}

const STORAGE_KEY = 'atm:paper:oneclick:v1'

const props = defineProps<{
  /** 只用于存完新论文后把工作台切回原来的稿子，页面上不展示 */
  restoreManuscriptId?: string
  disciplineOptions: readonly { value: string; label: string }[]
  venueOptions: readonly { value: string; label: string }[]
  intensityOptions: readonly { value: string; label: string }[]
  auditOptions: readonly { value: string; label: string }[]
  defaultIntensity: string
  defaultAudit: string
}>()

const emit = defineEmits<{
  saved: []
}>()

const searching = ref(false)
const savingPaper = ref(false)
const hydrating = ref(false)

function emptyState(): OneClickState {
  return {
    stage: 'data',
    title: '',
    disciplineCode: '',
    keywords: '',
    description: '',
    venueCodes: [],
    intensity: '',
    auditLevel: '',
    searched: false,
    blocked: false,
    blockReason: '',
    datasets: [],
    selectedDatasetId: '',
    table: [],
    experimentConfirmed: false,
    draftFilled: false,
  }
}

const form = reactive<OneClickState>(emptyState())

function readDraft(): OneClickState | undefined {
  try {
    const raw = localStorage.getItem(STORAGE_KEY)
    if (!raw) return undefined
    const data = JSON.parse(raw) as { draft?: OneClickState }
    return data.draft
  } catch {
    return undefined
  }
}

function persist() {
  if (hydrating.value) return
  localStorage.setItem(
    STORAGE_KEY,
    JSON.stringify({
      draft: { ...form, venueCodes: [...form.venueCodes], datasets: form.datasets, table: form.table },
    }),
  )
}

function applyDefaults() {
  if (!form.disciplineCode && props.disciplineOptions.length) {
    form.disciplineCode = props.disciplineOptions[0]?.value ?? ''
  }
  if (!form.intensity && props.defaultIntensity) form.intensity = props.defaultIntensity
  if (!form.auditLevel && props.defaultAudit) form.auditLevel = props.defaultAudit
}

hydrating.value = true
{
  const saved = readDraft()
  Object.assign(form, emptyState(), saved ?? {})
  form.venueCodes = saved?.venueCodes ? [...saved.venueCodes] : []
  form.datasets = saved?.datasets ? [...saved.datasets] : []
  form.table = saved?.table ? [...saved.table] : []
  applyDefaults()
  hydrating.value = false
}

watch(
  () => [props.defaultIntensity, props.defaultAudit, props.disciplineOptions.length] as const,
  () => applyDefaults(),
)

watch(form, persist, { deep: true })

const steps: { stage: Stage; label: string }[] = [
  { stage: 'data', label: '1. 找公开数据' },
  { stage: 'experiment', label: '2. 锁定实验' },
  { stage: 'draft', label: '3. 生成全文' },
]

const stage = computed(() => (form.stage === 'experiment' || form.stage === 'draft' ? form.stage : 'data'))

function go(next: Stage) {
  form.stage = next
}

const selectedDataset = computed(() => form.datasets.find((d) => d.id === form.selectedDatasetId) ?? null)

const venueLabel = computed(() => {
  const labels = form.venueCodes
    .map((code) => props.venueOptions.find((o) => o.value === code)?.label ?? code)
    .filter(Boolean)
  return labels.join('、') || '未选'
})

const dataReady = computed(() => form.searched && !form.blocked && !!form.selectedDatasetId)
const experimentReady = computed(() => dataReady.value && form.experimentConfirmed && form.table.length > 0)

const BLOCK_RE = /患者|临床随访|湿实验|动物实验|田野|访谈/

function buildDatasets(keyword: string): DatasetCard[] {
  const k = keyword.split(/[,，]/)[0]?.trim() || '该方向'
  return [
    {
      id: 'hf-bench',
      name: `${k} Benchmark`,
      source: 'Hugging Face Datasets',
      task: '与关键词对应的分类或排序任务',
      metric: 'Accuracy',
      split: '官方 test split',
      license: '以数据集主页为准',
      size: '公开可下载',
      baselines: ['官方 baseline', '近三年引用最高的开源复现'],
      why: `任务定义和「${k}」一致，有标准划分，基线可以直接对比。`,
    },
    {
      id: 'openml',
      name: `${k} 表格基准`,
      source: 'OpenML',
      task: '表格分类',
      metric: 'Macro-F1',
      split: '10-fold 交叉验证',
      license: 'OpenML 公开许可',
      size: '中小规模，普通会议可复现',
      baselines: ['Logistic Regression', 'XGBoost'],
      why: '不依赖私有采集，指标和划分都是公开约定。',
    },
    {
      id: 'pwc',
      name: `${k} 排行榜任务`,
      source: 'Papers with Code',
      task: '该方向最常用的公开任务',
      metric: '该任务主指标',
      split: '论文中报告的标准测试集',
      license: '各数据集原许可',
      size: '以榜单数据集为准',
      baselines: ['榜单第 1 名开源实现', '近两年中位方法'],
      why: '基线和指标已经由社区固定，适合一般会议的对比实验。',
    },
  ]
}

function demoTable(baselines: string[]): ScoreRow[] {
  const rows = baselines.map((name, i) => ({ name, score: Math.round((76.8 + i * 2.4) * 10) / 10 }))
  const best = Math.max(...rows.map((r) => r.score))
  rows.push({ name: '本文方法（演示）', score: Math.round((best + 1.7) * 10) / 10 })
  return rows
}

async function onSearch() {
  const keywords = form.keywords.trim()
  if (!form.disciplineCode) {
    ElMessage.warning('请选择学科')
    return
  }
  if (!keywords) {
    ElMessage.warning('请填写检索关键词（可多个，逗号分隔）')
    return
  }
  if (!form.description.trim()) {
    ElMessage.warning('请填写详细描述')
    return
  }
  if (form.venueCodes.length === 0) {
    ElMessage.warning('请至少选择一个目标会议/期刊')
    return
  }
  searching.value = true
  await new Promise((r) => setTimeout(r, 500))
  const text = `${keywords} ${form.description}`
  form.selectedDatasetId = ''
  form.table = []
  form.experimentConfirmed = false
  form.draftFilled = false
  if (BLOCK_RE.test(text)) {
    form.searched = true
    form.blocked = true
    form.blockReason =
      '这个描述需要患者、临床随访、湿实验、动物实验或田野访谈数据。公开基准回答不了，一条龙停在这里。'
    form.datasets = []
  } else {
    form.searched = true
    form.blocked = false
    form.blockReason = ''
    form.datasets = buildDatasets(keywords)
    form.selectedDatasetId = form.datasets[0]?.id ?? ''
  }
  searching.value = false
}

function onMakeTable() {
  const ds = selectedDataset.value
  if (!ds) return
  form.table = demoTable(ds.baselines)
  form.experimentConfirmed = false
  form.draftFilled = false
}

function onConfirmExperiment() {
  if (!form.table.length || !selectedDataset.value) return
  form.experimentConfirmed = true
  ElMessage.success('已锁定这组结果。正文只能引用这张表里的数字。')
}

function onFillDraft() {
  if (!experimentReady.value) return
  form.draftFilled = true
}

const maxScore = computed(() => Math.max(1, ...form.table.map((r) => r.score)))

const draftSections = computed(() => {
  const ds = selectedDataset.value
  if (!ds || !form.table.length) return []
  const ours = form.table[form.table.length - 1]
  const bases = form.table.slice(0, -1).map((r) => `${r.name} ${r.score}`).join('，')
  return [
    {
      title: '摘要',
      body: `在 ${ds.name}（${ds.split}）上，以 ${ds.metric} 衡量，本文方法为 ${ours?.score}，对比基线：${bases}。`,
    },
    {
      title: '引言',
      body: '从已锁定的任务和差距写起：要解决的问题、公开数据为什么够用、本文相对基线的差别。不先写背景空话。',
    },
    {
      title: '相关工作',
      body: `只列使用 ${ds.name}、报告 ${ds.metric} 的工作，用来对齐基线 ${ds.baselines.join('、')}。这里不另开文献库，也不随机抽参考文献。`,
    },
    {
      title: '方法',
      body: '写实际会跑的设定：数据划分、指标、对比的基线。没有对应代码或配置的句子不放进这一章。',
    },
    {
      title: '实验',
      body: '本章只转写下一张已经锁定的表，不新增任何未出现的数字。',
    },
    {
      title: '结论',
      body: `结论复述 ${ds.metric} = ${ours?.score} 这一条结果，并写明它只在 ${ds.name} 的 ${ds.split} 上成立。`,
    },
  ]
})

function draftMarkdown(): string {
  const ds = selectedDataset.value
  const lines = [
    `# ${form.title.trim() || form.keywords.trim() || '一条龙'}（演示骨架）`,
    '',
    '> 模型未接入。下面只排列已锁定的实验，不生成正文。',
    '',
    `- 关键词：${form.keywords.trim()}`,
    `- 目标：${venueLabel.value}`,
    `- 数据集：${ds?.name ?? ''}（${ds?.source ?? ''}）`,
    `- 任务 / 指标：${ds?.task ?? ''} / ${ds?.metric ?? ''}`,
    '',
    '## 锁定结果',
    '',
    ...form.table.map((r) => `- ${r.name}: ${r.score}`),
    '',
  ]
  if (form.draftFilled) {
    for (const sec of draftSections.value) {
      lines.push(`## ${sec.title}`, '', sec.body, '')
    }
  }
  return lines.join('\n')
}

const SECTION_KEY: Record<string, string> = {
  摘要: 'abstract',
  引言: 'intro',
  相关工作: 'related',
  方法: 'method',
  实验: 'experiments',
  结论: 'conclusion',
}

function sectionBodies(): { key: string; body: string }[] {
  const metric = selectedDataset.value?.metric ?? '指标'
  const table = [
    `| 方法 | ${metric} |`,
    '| --- | --- |',
    ...form.table.map((r) => `| ${r.name} | ${r.score} |`),
  ].join('\n')
  return draftSections.value.map((sec) => ({
    key: SECTION_KEY[sec.title] ?? sec.title,
    body: sec.title === '实验' ? `${sec.body}\n\n${table}` : sec.body,
  }))
}

async function onSavePaper() {
  const title = form.title.trim()
  if (!title) {
    ElMessage.warning('请先填写题目')
    go('data')
    return
  }
  if (!form.disciplineCode) {
    ElMessage.warning('请选择学科')
    go('data')
    return
  }
  if (!form.draftFilled) {
    ElMessage.warning('请先排列章节骨架')
    return
  }
  const language = /[\u4e00-\u9fff]/.test(title) ? 'zh' : 'en'
  const mode = language === 'zh' ? 'zh_journal' : 'en_journal'
  const prevId = props.restoreManuscriptId?.trim() ?? ''
  savingPaper.value = true
  let createdId = ''
  try {
    const data = await createPaperManuscript(title, form.disciplineCode, language)
    createdId = data.current_manuscript_id ? String(data.current_manuscript_id) : ''
    if (!createdId) throw new Error('没有拿到新建论文的编号')
    await lifecycleApi.setMode(createdId, mode, true)
    const listed = await writingStudioApi.listSections(createdId)
    const byKey = new Map((listed.sections ?? []).map((s) => [s.section_key, s]))
    for (const sec of sectionBodies()) {
      const row = byKey.get(sec.key)
      if (!row) continue
      await writingStudioApi.saveSection(row.id, { body_md: sec.body, status: 'draft' })
    }
    ElMessage.success(`已新建论文「${title}」，可在「我的论文」中打开`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '存成新论文失败')
  } finally {
    if (prevId && createdId && prevId !== createdId) {
      try {
        await setCurrentPaperManuscript(prevId)
      } catch {
        /* 新建已经完成，切回失败不影响这篇新论文 */
      }
    }
    if (createdId) emit('saved')
    savingPaper.value = false
  }
}

function onDownload() {
  const blob = new Blob([draftMarkdown()], { type: 'text/markdown;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = 'oneclick-draft-demo.md'
  a.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <div class="oc">
    <div class="oc-banner">
      一条龙只服务「用公开数据就能做完的实证论文」。顺序是先找到数据，再锁定一张结果表，最后才排列章节。它不读取已有论文。排好后可以另存成一篇新论文，到「我的论文」里打开。文献来源、随机参考文献、我的文献和人工检查都不在这里。模型尚未接入。
    </div>

    <nav class="oc-steps" aria-label="一条龙步骤">
      <button
        v-for="step in steps"
        :key="step.stage"
        type="button"
        class="oc-step"
        :class="{ 'oc-step--on': stage === step.stage }"
        @click="go(step.stage)"
      >
        {{ step.label }}
      </button>
    </nav>

    <template v-if="stage === 'data'">
      <section class="oc-card">
        <label class="oc-field">
          <span class="oc-label">题目 <em>*</em></span>
          <input v-model="form.title" class="oc-input" type="text" placeholder="这篇成文的题目，存成新论文时用这个名字" />
        </label>
        <label class="oc-field">
          <span class="oc-label">检索关键词 <em>*</em></span>
          <input v-model="form.keywords" class="oc-input" type="text" placeholder="多个关键词用逗号分隔" />
        </label>
        <label class="oc-field">
          <span class="oc-label">详细描述 <em>*</em></span>
          <textarea v-model="form.description" class="oc-input oc-textarea" rows="5" placeholder="研究的背景，研究的内容" />
        </label>
        <div class="oc-grid">
          <label class="oc-field">
            <span class="oc-label">学科 <em>*</em></span>
            <PaperSelect v-model="form.disciplineCode" :options="disciplineOptions" placeholder="请选择学科" />
            <span class="oc-hint">只影响这条成文任务要找哪一类公开数据。</span>
          </label>
          <label class="oc-field">
            <span class="oc-label">目标会议/期刊 <em>*</em></span>
            <PaperMultiSelect v-model="form.venueCodes" :options="venueOptions" placeholder="请选择（可多选）" filterable />
            <span class="oc-hint">用来判断这个会或期刊是否接受公开数据上的对比实验。</span>
          </label>
          <label class="oc-field">
            <span class="oc-label">执行强度</span>
            <PaperSelect v-model="form.intensity" :options="intensityOptions" />
            <span class="oc-hint">以后用来控制数据检索和实验方案的深度。当前不调用模型。</span>
          </label>
          <label class="oc-field">
            <span class="oc-label">审计等级</span>
            <PaperSelect v-model="form.auditLevel" :options="auditOptions" />
            <span class="oc-hint">以后用来卡结果表里的数字是否都被正文引用。当前不调用模型。</span>
          </label>
        </div>
        <div class="oc-actions">
          <button type="button" class="oc-btn" :disabled="searching" @click="onSearch">
            {{ searching ? '查找中…' : '查找可做的公开数据' }}
          </button>
          <span class="oc-hint">
            演示规则：描述里出现「患者 / 临床随访 / 湿实验 / 动物实验 / 田野 / 访谈」时，判定为没有可用公开数据，流程停住。
          </span>
        </div>
      </section>

      <section v-if="form.blocked" class="oc-card oc-card--stop">
        <h2 class="oc-title">这条题目现在写不成实证论文</h2>
        <p>{{ form.blockReason }}</p>
        <p class="oc-hint">可以改题目后再查，或回到「AI科研全链路」，用你自己的数据继续。</p>
      </section>

      <section v-else-if="form.searched" class="oc-card">
        <h2 class="oc-title">可做性结果</h2>
        <p class="oc-hint">选定一套之后才能进「锁定实验」。相关工作和正文会跟着这套数据走，而不是先写文献综述。</p>
        <label v-for="ds in form.datasets" :key="ds.id" class="oc-dataset" :class="{ 'oc-dataset--on': form.selectedDatasetId === ds.id }">
          <input v-model="form.selectedDatasetId" type="radio" name="oc-dataset" :value="ds.id" />
          <div>
            <div class="oc-dataset-name">{{ ds.name }}</div>
            <div class="oc-dataset-meta">{{ ds.source }} · {{ ds.task }} · {{ ds.metric }} · {{ ds.split }}</div>
            <div class="oc-hint">基线：{{ ds.baselines.join('、') }}。{{ ds.why }}</div>
          </div>
        </label>
        <div class="oc-actions">
          <button
            type="button"
            class="oc-btn"
            :disabled="!form.selectedDatasetId"
            @click="go('experiment')"
          >
            用这份数据做实验
          </button>
        </div>
      </section>
    </template>

    <template v-else-if="stage === 'experiment'">
      <section v-if="!dataReady" class="oc-card oc-card--stop">
        <h2 class="oc-title">还没有可锁定的数据</h2>
        <p>先在「找公开数据」里确认有一套公开数据集，并选定它。没有这一步，实验和正文都不打开。</p>
        <button type="button" class="oc-btn oc-btn--ghost" @click="go('data')">返回找公开数据</button>
      </section>
      <section v-else class="oc-card">
        <h2 class="oc-title">{{ selectedDataset?.name }}</h2>
        <p class="oc-dataset-meta">
          {{ selectedDataset?.source }} · {{ selectedDataset?.task }} · 指标 {{ selectedDataset?.metric }} · {{ selectedDataset?.split }}
        </p>
        <p class="oc-hint">目标 {{ venueLabel }}。下面的表是界面演示，用来把「先有结果、再写正文」这条闸门画出来，不是模型跑出来的。</p>
        <div class="oc-actions">
          <button type="button" class="oc-btn" @click="onMakeTable">生成演示结果表</button>
          <button type="button" class="oc-btn oc-btn--ghost" :disabled="!form.table.length" @click="onConfirmExperiment">
            {{ form.experimentConfirmed ? '已锁定' : '锁定这张表' }}
          </button>
        </div>
        <div v-if="form.table.length" class="oc-result">
          <table class="oc-table">
            <thead>
              <tr><th>方法</th><th>{{ selectedDataset?.metric }}</th></tr>
            </thead>
            <tbody>
              <tr v-for="row in form.table" :key="row.name">
                <td>{{ row.name }}</td>
                <td>{{ row.score }}</td>
              </tr>
            </tbody>
          </table>
          <div class="oc-bars" aria-hidden="true">
            <div v-for="row in form.table" :key="row.name" class="oc-bar-row">
              <span>{{ row.name }}</span>
              <span class="oc-bar"><i :style="{ width: `${(row.score / maxScore) * 100}%` }" /></span>
            </div>
          </div>
        </div>
        <div v-if="form.experimentConfirmed" class="oc-actions">
          <button type="button" class="oc-btn" @click="go('draft')">用这张表排列全文</button>
        </div>
      </section>
    </template>

    <template v-else>
      <section v-if="!experimentReady" class="oc-card oc-card--stop">
        <h2 class="oc-title">正文还不能写</h2>
        <p>生成全文只接受已经锁定的结果表。请先完成「找公开数据」和「锁定实验」。</p>
        <button type="button" class="oc-btn oc-btn--ghost" @click="go(dataReady ? 'experiment' : 'data')">
          {{ dataReady ? '返回锁定实验' : '返回找公开数据' }}
        </button>
      </section>
      <section v-else class="oc-card">
        <h2 class="oc-title">按结果排列的章节</h2>
        <p class="oc-hint">
          {{ selectedDataset?.name }} · {{ selectedDataset?.metric }} · 目标 {{ venueLabel }}。相关工作只围绕这套数据和它的基线，不另选文献。
        </p>
        <div class="oc-actions">
          <button type="button" class="oc-btn" @click="onFillDraft">排列章节骨架</button>
          <button type="button" class="oc-btn oc-btn--ghost" :disabled="!form.draftFilled" @click="onDownload">下载演示稿 (.md)</button>
          <button type="button" class="oc-btn" :disabled="!form.draftFilled || savingPaper" @click="onSavePaper">
            {{ savingPaper ? '保存中…' : '存成一篇新论文' }}
          </button>
        </div>
        <p v-if="!form.draftFilled" class="oc-hint">点「排列章节骨架」后，每一章只引用上一步锁定的数据集和数字。</p>
        <article v-for="sec in form.draftFilled ? draftSections : []" :key="sec.title" class="oc-section">
          <h3>{{ sec.title }}</h3>
          <p>{{ sec.body }}</p>
        </article>
        <table v-if="form.draftFilled" class="oc-table">
          <thead>
            <tr><th>方法</th><th>{{ selectedDataset?.metric }}</th></tr>
          </thead>
          <tbody>
            <tr v-for="row in form.table" :key="row.name">
              <td>{{ row.name }}</td>
              <td>{{ row.score }}</td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>

<style scoped>
.oc { display: flex; flex-direction: column; gap: 16px; }
.oc-banner {
  padding: 12px 14px;
  font-size: 13px;
  line-height: 1.6;
  color: #4338ca;
  background: #f5f3ff;
  border: 1px solid #e0e7ff;
  border-radius: 12px;
}
.oc-steps { display: flex; flex-wrap: wrap; gap: 8px; }
.oc-step {
  padding: 8px 14px;
  font-size: 13px;
  font-weight: 650;
  color: #475569;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  cursor: pointer;
}
.oc-step--on { color: #fff; background: linear-gradient(135deg, #7c3aed, #6366f1); border-color: transparent; }
.oc-card {
  padding: 22px 24px 24px;
  background: #fff;
  border: 1px solid #e8eaf0;
  border-radius: 16px;
  box-shadow: 0 4px 24px rgba(30, 27, 75, 0.06);
}
.oc-card--stop { background: #fffbeb; border-color: #fde68a; }
.oc-title { margin: 0 0 8px; font-size: 16px; color: #1e1b4b; }
.oc-card p { margin: 0 0 8px; font-size: 14px; line-height: 1.6; color: #334155; }
.oc-field { display: flex; flex-direction: column; gap: 6px; margin-top: 16px; }
.oc-field:first-child { margin-top: 0; }
.oc-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px 20px; }
.oc-label { font-size: 13px; font-weight: 650; color: #1e1b4b; }
.oc-label em { color: #e53935; font-style: normal; }
.oc-input {
  width: 100%;
  padding: 10px 12px;
  font-size: 14px;
  color: #1e1b4b;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  box-sizing: border-box;
}
.oc-textarea { resize: vertical; font-family: inherit; }
.oc-readonly { background: #eef2f6; cursor: default; }
.oc-readonly--empty { color: #94a3b8; }
.oc-hint { font-size: 12px; line-height: 1.5; color: #64748b; }
.oc-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; margin-top: 18px; }
.oc-btn {
  padding: 10px 18px;
  font-size: 14px;
  font-weight: 650;
  color: #fff;
  background: linear-gradient(135deg, #7c3aed, #6366f1);
  border: none;
  border-radius: 10px;
  cursor: pointer;
}
.oc-btn:disabled { opacity: 0.5; cursor: not-allowed; }
.oc-btn--ghost { color: #4338ca; background: #ede9fe; border: 1px solid #c4b5fd; }
.oc-dataset {
  display: flex;
  gap: 12px;
  align-items: flex-start;
  margin-top: 12px;
  padding: 12px 14px;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  cursor: pointer;
}
.oc-dataset--on { border-color: #a5b4fc; background: #f5f3ff; }
.oc-dataset-name { font-size: 14px; font-weight: 700; color: #1e1b4b; }
.oc-dataset-meta { margin: 4px 0; font-size: 12px; color: #475569; }
.oc-result { display: grid; grid-template-columns: minmax(0, 280px) minmax(0, 1fr); gap: 18px; margin-top: 16px; }
.oc-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.oc-table th, .oc-table td { padding: 8px 10px; text-align: left; border-bottom: 1px solid #e2e8f0; }
.oc-table th { color: #64748b; font-weight: 650; }
.oc-bars { display: flex; flex-direction: column; gap: 8px; }
.oc-bar-row { display: grid; grid-template-columns: 140px 1fr; gap: 8px; align-items: center; font-size: 12px; color: #334155; }
.oc-bar { display: block; height: 8px; background: #eef2ff; border-radius: 999px; overflow: hidden; }
.oc-bar i { display: block; height: 100%; background: #6366f1; }
.oc-section { margin-top: 14px; padding-top: 12px; border-top: 1px solid #f1f5f9; }
.oc-section h3 { margin: 0 0 6px; font-size: 14px; color: #1e1b4b; }
.oc-lock { margin: 0; padding: 18px; background: #fff; border-radius: 12px; color: #64748b; }
@media (max-width: 800px) {
  .oc-grid, .oc-result, .oc-bar-row { grid-template-columns: 1fr; }
}
</style>
