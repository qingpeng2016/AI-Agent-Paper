<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import {
  lifecycleApi,
  type DoubleBlindLeak,
  type ManuscriptModeInfo,
  type PreSubmitReport,
} from '@/api/graduate'
import { fetchPaperManuscripts, type PaperManuscriptApiItem } from '@/api/manuscripts'

const props = defineProps<{
  manuscriptId: string
  manuscriptTitle: string
}>()

const tab = ref<'panel' | 'blind' | 'cover' | 'thesis' | 'history'>('panel')
const msIdNum = computed(() => Number(props.manuscriptId || 0))

// ---- 论文模式（只读展示 + 快捷提示）----
const modeInfo = ref<ManuscriptModeInfo | null>(null)
const currentModeName = computed(
  () => modeInfo.value?.modes.find((m) => m.code === modeInfo.value?.mode)?.name ?? '',
)

async function loadMode() {
  if (!msIdNum.value) return
  try {
    modeInfo.value = await lifecycleApi.getMode(msIdNum.value)
  } catch {
    modeInfo.value = null
  }
}

// ---- 五人模拟审稿 ----
const panel = reactive({ venue: '', running: false, score: 0, verdict: '', content: '' })
async function runPanel() {
  if (!msIdNum.value) return ElMessage.warning('请先选择当前论文')
  panel.running = true
  try {
    const r = await lifecycleApi.panelReview({ manuscript_id: msIdNum.value, target_venue: panel.venue || undefined })
    panel.score = r.score
    panel.verdict = r.verdict
    panel.content = r.content_md
    void loadHistory()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '评审失败')
  } finally {
    panel.running = false
  }
}

// ---- 双盲预检 ----
const blind = reactive({
  author: '',
  affil: '',
  running: false,
  done: false,
  score: 0,
  verdict: '',
  high: 0,
  leaks: [] as DoubleBlindLeak[],
})
async function runBlind() {
  if (!msIdNum.value) return ElMessage.warning('请先选择当前论文')
  blind.running = true
  try {
    const r = await lifecycleApi.doubleBlind({
      manuscript_id: msIdNum.value,
      author_name: blind.author || undefined,
      affiliation: blind.affil || undefined,
    })
    blind.score = r.score
    blind.verdict = r.verdict
    blind.high = r.high_count
    blind.leaks = r.leaks ?? []
    blind.done = true
    void loadHistory()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '扫描失败')
  } finally {
    blind.running = false
  }
}

// ---- Cover Letter ----
const cover = reactive({
  journal: '',
  lang: 'en' as 'en' | 'zh',
  author: '',
  affil: '',
  running: false,
  content: '',
})
async function runCover() {
  if (!msIdNum.value) return ElMessage.warning('请先选择当前论文')
  cover.running = true
  try {
    const r = await lifecycleApi.coverLetter({
      manuscript_id: msIdNum.value,
      journal_name: cover.journal || undefined,
      language: cover.lang,
      author_name: cover.author || undefined,
      affiliation: cover.affil || undefined,
    })
    cover.content = r.content_md
    void loadHistory()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '生成失败')
  } finally {
    cover.running = false
  }
}

// ---- 小论文 → 大论文 ----
const thesis = reactive({
  title: '',
  sources: [] as number[],
  extra: '',
  writeIntro: false,
  running: false,
  content: '',
})
const allManuscripts = ref<PaperManuscriptApiItem[]>([])
const sourceOptions = computed(() => allManuscripts.value.filter((m) => Number(m.id) !== msIdNum.value))

async function loadManuscripts() {
  try {
    const data = await fetchPaperManuscripts({ page: 1, page_size: 100 })
    allManuscripts.value = data.items ?? []
  } catch {
    allManuscripts.value = []
  }
}

async function runThesis() {
  if (!msIdNum.value) return ElMessage.warning('请先选择当前论文（作为毕业大论文项目）')
  if (!thesis.sources.length && !thesis.extra.trim()) {
    return ElMessage.warning('请选择已有小论文项目，或粘贴小论文摘要/正文')
  }
  thesis.running = true
  try {
    const r = await lifecycleApi.assembleThesis(msIdNum.value, {
      thesis_title: thesis.title || undefined,
      source_manuscript_ids: thesis.sources,
      extra_papers_text: thesis.extra || undefined,
      write_to_intro: thesis.writeIntro,
    })
    thesis.content = r.content_md
    if (r.written) ElMessage.success('已写入当前论文「引言/绪论」的 Diff 待审阅区')
    void loadHistory()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '拼装失败')
  } finally {
    thesis.running = false
  }
}

// ---- 历史 ----
const history = ref<PreSubmitReport[]>([])
const openReportId = ref<number | null>(null)
const REPORT_LABEL: Record<string, string> = {
  panel_5_review: '五人模拟审稿',
  double_blind_scan: '双盲脱敏预检',
  cover_letter: 'Cover Letter',
  thesis_merge: '大论文拼装方案',
}
async function loadHistory() {
  if (!msIdNum.value) {
    history.value = []
    return
  }
  try {
    const data = await lifecycleApi.listReports(msIdNum.value)
    history.value = data.items ?? []
  } catch {
    history.value = []
  }
}

async function copyText(s: string) {
  try {
    await navigator.clipboard.writeText(s)
    ElMessage.success('已复制')
  } catch {
    ElMessage.warning('复制失败，请手动选择文本')
  }
}

function scoreTone(score: number, full: number) {
  const r = score / full
  return r >= 0.8 ? 'good' : r >= 0.6 ? 'mid' : 'bad'
}

watch(
  () => props.manuscriptId,
  () => {
    panel.content = ''
    blind.done = false
    blind.leaks = []
    cover.content = ''
    thesis.content = ''
    void loadMode()
    void loadHistory()
  },
)
onMounted(() => {
  void loadMode()
  void loadHistory()
  void loadManuscripts()
})
</script>

<template>
  <section class="ps-stack">
    <div class="ps-card">
      <div class="ps-head">
        <div>
          <h2 class="ps-title">投前预审包 · 送审/投稿前的最后一道关</h2>
          <p class="ps-sub">
            当前论文：<b>{{ manuscriptTitle }}</b>
            <template v-if="currentModeName">
              ｜ 论文模式：<b>{{ currentModeName }}</b>
              <span class="ps-sub-hint">（可在「论文写作」顶部切换模式与章节骨架）</span>
            </template>
          </p>
        </div>
      </div>

      <el-tabs v-model="tab">
        <!-- 五人审稿 -->
        <el-tab-pane label="五人模拟审稿" name="panel">
          <div class="ps-scene">
            <b>什么时候用：</b>论文写到可送审状态，投稿或送盲审前想提前知道会被拒在哪里。<br />
            <b>你会得到：</b>方法严师 / 领域大牛 / 实验统计 / 写作编辑 / 领域主席 5 个视角的评分、拒稿死穴与 7 天修改路线图。
          </div>
          <div class="ps-form">
            <label class="ps-field ps-field--wide">
              <span>目标评审标准（可选）</span>
              <el-input v-model="panel.venue" placeholder="例如：校内盲审 / CCF-A 会议 / SCI 二区 / 《计算机学报》" />
            </label>
            <button type="button" class="paper-btn-primary" :disabled="panel.running" @click="runPanel">
              {{ panel.running ? '五位专家评审中…' : '开始模拟审稿' }}
            </button>
          </div>
          <div v-if="panel.content" class="ps-result">
            <div class="ps-result-head">
              <span class="ps-score" :class="`ps-score--${scoreTone(panel.score, 10)}`">{{ panel.score.toFixed(1) }} / 10</span>
              <span class="ps-verdict">{{ panel.verdict }}</span>
              <button type="button" class="ps-link" @click="copyText(panel.content)">复制报告</button>
            </div>
            <pre class="ps-pre">{{ panel.content }}</pre>
          </div>
        </el-tab-pane>

        <!-- 双盲 -->
        <el-tab-pane label="双盲脱敏预检" name="blind">
          <div class="ps-scene">
            <b>什么时候用：</b>投双盲会议/期刊或学位论文盲审前，防止姓名、单位、基金号、GitHub、自引暴露而被直接拒稿。<br />
            <b>你会得到：</b>逐处命中清单（高危/提醒）、安全评分与一键可执行的脱敏建议。检测为规则引擎，不消耗模型 Token。
          </div>
          <div class="ps-form">
            <label class="ps-field">
              <span>作者姓名（用于精确匹配）</span>
              <el-input v-model="blind.author" placeholder="例如：张三" />
            </label>
            <label class="ps-field">
              <span>所属单位</span>
              <el-input v-model="blind.affil" placeholder="例如：某某大学计算机学院" />
            </label>
            <button type="button" class="paper-btn-primary" :disabled="blind.running" @click="runBlind">
              {{ blind.running ? '扫描中…' : '开始扫描' }}
            </button>
          </div>
          <div v-if="blind.done" class="ps-result">
            <div class="ps-result-head">
              <span class="ps-score" :class="`ps-score--${scoreTone(blind.score, 100)}`">{{ blind.score }} / 100</span>
              <span class="ps-verdict">{{ blind.verdict }}</span>
            </div>
            <div v-if="!blind.leaks.length" class="ps-clean">✅ 未检测到任何匿名性泄露。</div>
            <ul v-else class="ps-leaks">
              <li v-for="(l, i) in blind.leaks" :key="i" :class="`ps-leak--${l.severity}`">
                <div class="ps-leak-top">
                  <span class="ps-leak-sev">{{ l.severity === 'high' ? '高危' : '提醒' }}</span>
                  <b>{{ l.category }}</b>
                  <span class="ps-leak-sec">{{ l.section }}</span>
                </div>
                <div class="ps-leak-snippet">命中：<code>{{ l.snippet }}</code></div>
                <div class="ps-leak-fix">建议：{{ l.suggestion }}</div>
              </li>
            </ul>
          </div>
        </el-tab-pane>

        <!-- Cover letter -->
        <el-tab-pane label="Cover Letter" name="cover">
          <div class="ps-scene">
            <b>什么时候用：</b>准备提交期刊/会议系统，需要一封得体的投稿信。<br />
            <b>你会得到：</b>包含核心贡献、期刊契合度、原创性与无利益冲突声明的中/英文投稿信。
          </div>
          <div class="ps-form">
            <label class="ps-field">
              <span>目标期刊/会议</span>
              <el-input v-model="cover.journal" placeholder="例如：IEEE TPAMI / 《软件学报》" />
            </label>
            <label class="ps-field ps-field--sm">
              <span>语言</span>
              <el-select v-model="cover.lang">
                <el-option label="English" value="en" />
                <el-option label="中文" value="zh" />
              </el-select>
            </label>
            <label class="ps-field">
              <span>通讯作者姓名</span>
              <el-input v-model="cover.author" />
            </label>
            <label class="ps-field">
              <span>单位</span>
              <el-input v-model="cover.affil" />
            </label>
            <button type="button" class="paper-btn-primary" :disabled="cover.running" @click="runCover">
              {{ cover.running ? '生成中…' : '生成投稿信' }}
            </button>
          </div>
          <div v-if="cover.content" class="ps-result">
            <div class="ps-result-head">
              <span class="ps-verdict">投稿信草稿</span>
              <button type="button" class="ps-link" @click="copyText(cover.content)">复制</button>
            </div>
            <pre class="ps-pre">{{ cover.content }}</pre>
          </div>
        </el-tab-pane>

        <!-- 拼装大论文 -->
        <el-tab-pane label="小论文 → 毕业大论文" name="thesis">
          <div class="ps-scene">
            <b>什么时候用：</b>手上已有 2~4 篇小论文（中/英文），要整合成硕博毕业大论文。<br />
            <b>你会得到：</b>贯穿全文的主线、全局符号/术语对照表、各章衔接与降自我查重策略，以及可直接放进「第一章 研究内容」的衔接段落。
            当前论文作为「毕业大论文」项目，下方选择作为素材的小论文。
          </div>
          <div class="ps-form ps-form--col">
            <label class="ps-field ps-field--wide">
              <span>毕业大论文题目（可选，默认用当前项目名）</span>
              <el-input v-model="thesis.title" />
            </label>
            <label class="ps-field ps-field--wide">
              <span>选择已有小论文项目（可多选）</span>
              <el-select v-model="thesis.sources" multiple collapse-tags collapse-tags-tooltip placeholder="选择小论文项目">
                <el-option v-for="m in sourceOptions" :key="m.id" :label="m.title" :value="Number(m.id)" />
              </el-select>
            </label>
            <label class="ps-field ps-field--wide">
              <span>或粘贴小论文摘要 / 正文（发表在外部的论文）</span>
              <el-input v-model="thesis.extra" type="textarea" :rows="5" />
            </label>
            <el-checkbox v-model="thesis.writeIntro">同时写入当前论文「引言/绪论」的 Diff 待审阅区</el-checkbox>
            <div>
              <button type="button" class="paper-btn-primary" :disabled="thesis.running" @click="runThesis">
                {{ thesis.running ? '规划中…' : '生成大论文整合方案' }}
              </button>
            </div>
          </div>
          <div v-if="thesis.content" class="ps-result">
            <div class="ps-result-head">
              <span class="ps-verdict">整合方案</span>
              <button type="button" class="ps-link" @click="copyText(thesis.content)">复制</button>
            </div>
            <pre class="ps-pre">{{ thesis.content }}</pre>
          </div>
        </el-tab-pane>

        <!-- 历史 -->
        <el-tab-pane label="历史报告" name="history">
          <div v-if="!history.length" class="ps-empty">当前论文还没有预审报告。</div>
          <ul v-else class="ps-history">
            <li v-for="r in history" :key="r.id">
              <div class="ps-history-row" @click="openReportId = openReportId === r.id ? null : r.id">
                <span class="ps-h-type">{{ REPORT_LABEL[r.report_type] ?? r.report_type }}</span>
                <span class="ps-h-title">{{ r.title }}</span>
                <span class="ps-h-verdict">{{ r.verdict }}</span>
                <span class="ps-h-time">{{ r.created_at?.slice(0, 16).replace('T', ' ') }}</span>
              </div>
              <pre v-if="openReportId === r.id" class="ps-pre">{{ r.content_md }}</pre>
            </li>
          </ul>
        </el-tab-pane>
      </el-tabs>
    </div>
  </section>
</template>

<style scoped>
.ps-stack { display: flex; flex-direction: column; gap: 18px; }
.ps-card {
  padding: 24px 26px 28px; background: #fff; border: 1px solid #e8eaf0; border-radius: 16px;
  box-shadow: 0 4px 24px rgba(30, 27, 75, 0.06);
}
.ps-head { margin-bottom: 8px; }
.ps-title { margin: 0 0 6px; font-size: 18px; font-weight: 700; color: #1e1b4b; }
.ps-sub { margin: 0; font-size: 13px; color: #64748b; line-height: 1.6; }
.ps-sub-hint { color: #94a3b8; }
.ps-scene {
  padding: 10px 14px; margin-bottom: 16px; font-size: 13px; line-height: 1.7; color: #334155;
  background: #f8fafc; border-left: 3px solid #6366f1; border-radius: 8px;
}
.ps-form { display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-end; margin-bottom: 16px; }
.ps-form--col { flex-direction: column; align-items: stretch; }
.ps-field { display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 600; color: #334155; min-width: 200px; }
.ps-field--wide { flex: 1; min-width: 300px; }
.ps-field--sm { min-width: 120px; }
.ps-result { margin-top: 6px; }
.ps-result-head { display: flex; align-items: center; gap: 14px; margin-bottom: 10px; flex-wrap: wrap; }
.ps-score { font-size: 20px; font-weight: 800; padding: 2px 12px; border-radius: 10px; }
.ps-score--good { color: #047857; background: #d1fae5; }
.ps-score--mid { color: #b45309; background: #fef3c7; }
.ps-score--bad { color: #b91c1c; background: #fee2e2; }
.ps-verdict { font-weight: 700; color: #1e1b4b; font-size: 14px; }
.ps-link { background: none; border: none; color: #6366f1; font-weight: 600; cursor: pointer; margin-left: auto; padding: 0; }
.ps-pre {
  margin: 0; padding: 14px 16px; max-height: 560px; overflow: auto; white-space: pre-wrap; word-break: break-word;
  font: inherit; font-size: 13.5px; line-height: 1.7; color: #1e1b4b; background: #fcfcff; border: 1px solid #e8eaf0; border-radius: 12px;
}
.ps-clean { padding: 20px; text-align: center; color: #047857; background: #ecfdf5; border-radius: 12px; }
.ps-leaks { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 10px; }
.ps-leaks li { padding: 10px 14px; border-radius: 10px; border: 1px solid #e2e8f0; background: #fff; font-size: 13px; line-height: 1.6; }
.ps-leak--high { border-left: 4px solid #dc2626; }
.ps-leak--warn { border-left: 4px solid #f59e0b; }
.ps-leak-top { display: flex; gap: 10px; align-items: center; }
.ps-leak-sev { padding: 1px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; background: #fee2e2; color: #b91c1c; }
.ps-leak--warn .ps-leak-sev { background: #fef3c7; color: #b45309; }
.ps-leak-sec { margin-left: auto; color: #94a3b8; font-size: 12px; }
.ps-leak-snippet code { padding: 1px 6px; background: #f1f5f9; border-radius: 4px; }
.ps-leak-fix { color: #475569; }
.ps-empty { padding: 36px 20px; text-align: center; color: #94a3b8; background: #fafafa; border: 1px dashed #e2e8f0; border-radius: 12px; font-size: 13px; }
.ps-history { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.ps-history-row {
  display: grid; grid-template-columns: 140px 1fr 260px 140px; gap: 12px; padding: 9px 12px; cursor: pointer; font-size: 13px;
  border: 1px solid #f1f5f9; border-radius: 8px;
}
.ps-history-row:hover { background: #f5f3ff; }
.ps-h-type { font-weight: 700; color: #4f46e5; }
.ps-h-title, .ps-h-verdict { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #334155; }
.ps-h-time { color: #94a3b8; text-align: right; }
</style>
