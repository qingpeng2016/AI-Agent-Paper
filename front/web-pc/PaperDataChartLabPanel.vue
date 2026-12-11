<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import {
  dataChartApi,
  type ChartPreviewResult,
  type DataChartItem,
} from '@/api/graduate'

const props = defineProps<{
  manuscriptId: string
  manuscriptTitle: string
}>()

const SAMPLE_CSV = `Method,Run1,Run2,Run3,Run4,Run5
Zero-Shot LLM,68.2,69.5,67.8,70.1,68.9
Standard RAG,78.4,79.1,77.9,80.2,78.8
Self-RAG,84.1,85.3,83.8,84.9,85.0
AIRS-Gate (Ours),91.4,92.2,90.8,91.9,92.5`

const form = reactive({
  title: '多智能体证据门禁消融与主实验对比（Citation F1 %）',
  chart_type: 'bar' as 'bar' | 'line',
  x_label: 'Method',
  y_label: 'Citation F1 (%)',
  raw_csv: SAMPLE_CSV,
})

const preview = ref<ChartPreviewResult | null>(null)
const savedCharts = ref<DataChartItem[]>([])
const loadingPreview = ref(false)
const saving = ref(false)
const activeTableTab = ref<'md' | 'tex'>('md')

async function runPreview() {
  if (!form.raw_csv.trim()) {
    ElMessage.warning('请先粘贴或上传 CSV/TSV 实验数据')
    return
  }
  loadingPreview.value = true
  try {
    preview.value = await dataChartApi.preview({
      title: form.title,
      chart_type: form.chart_type,
      x_label: form.x_label,
      y_label: form.y_label,
      raw_csv: form.raw_csv,
    })
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '数据解析失败')
  } finally {
    loadingPreview.value = false
  }
}

async function loadSaved() {
  try {
    const res = await dataChartApi.list(props.manuscriptId)
    savedCharts.value = res.items || []
  } catch {
    /* ignore */
  }
}

async function saveChart() {
  saving.value = true
  try {
    await dataChartApi.create({
      manuscript_id: Number(props.manuscriptId) || 0,
      title: form.title,
      chart_type: form.chart_type,
      x_label: form.x_label,
      y_label: form.y_label,
      raw_csv: form.raw_csv,
    })
    ElMessage.success('实验统计、三线表与高清图表已保存到当前论文')
    await loadSaved()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  } finally {
    saving.value = false
  }
}

async function deleteChart(id: number) {
  try {
    await dataChartApi.remove(id)
    ElMessage.success('已删除图表记录')
    await loadSaved()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '删除失败')
  }
}

function loadFromSaved(item: DataChartItem) {
  form.title = item.title
  form.chart_type = item.chart_type === 'line' ? 'line' : 'bar'
  form.x_label = item.x_label
  form.y_label = item.y_label
  form.raw_csv = item.raw_csv
  void runPreview()
}

function onCSVFileChange(ev: Event) {
  const input = ev.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  const reader = new FileReader()
  reader.onload = () => {
    form.raw_csv = String(reader.result || '')
    if (!form.title) form.title = file.name.replace(/\.(csv|tsv|txt)$/i, '')
    void runPreview()
  }
  reader.readAsText(file)
  input.value = ''
}

function copyText(txt: string, label: string) {
  navigator.clipboard?.writeText(txt)
  ElMessage.success(`已复制 ${label} 到剪贴板`)
}

function downloadSVG() {
  if (!preview.value?.svg) return
  const blob = new Blob([preview.value.svg], { type: 'image/svg+xml;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `${form.title || 'airs-chart'}.svg`
  a.click()
  URL.revokeObjectURL(url)
}

function downloadHighResPNG() {
  if (!preview.value?.svg) return
  const svgBlob = new Blob([preview.value.svg], { type: 'image/svg+xml;charset=utf-8' })
  const url = URL.createObjectURL(svgBlob)
  const img = new Image()
  img.onload = () => {
    const scale = 3 // 3x -> publication 300dpi crispness
    const canvas = document.createElement('canvas')
    canvas.width = 760 * scale
    canvas.height = 420 * scale
    const ctx = canvas.getContext('2d')
    if (ctx) {
      ctx.fillStyle = '#ffffff'
      ctx.fillRect(0, 0, canvas.width, canvas.height)
      ctx.scale(scale, scale)
      ctx.drawImage(img, 0, 0, 760, 420)
      canvas.toBlob((pngBlob) => {
        if (!pngBlob) return
        const pngUrl = URL.createObjectURL(pngBlob)
        const a = document.createElement('a')
        a.href = pngUrl
        a.download = `${form.title || 'airs-chart'}-300dpi.png`
        a.click()
        URL.revokeObjectURL(pngUrl)
      }, 'image/png')
    }
    URL.revokeObjectURL(url)
  }
  img.src = url
}

watch(() => props.manuscriptId, () => void loadSaved())

onMounted(() => {
  void runPreview()
  void loadSaved()
})
</script>

<template>
  <div class="chart-lab">
    <div class="lab-banner">
      <div>
        <h2>实验数据统计 · 学术三线表与顶刊出图工坊</h2>
        <p>
          上传或粘贴 CSV/TSV 实验结果，自动计算 Mean ± SD、中位数与 Welch t-test 显著性（* / ** / ***），一键生成学术三线表（Markdown &amp; LaTeX）和 300-DPI 高清图。
        </p>
      </div>
      <div class="banner-actions">
        <label class="btn-soft upload-label">
          导入 CSV / TSV
          <input type="file" accept=".csv,.tsv,.txt" hidden @change="onCSVFileChange" />
        </label>
        <button type="button" class="btn-soft" @click="form.raw_csv = SAMPLE_CSV; runPreview()">
          载入示例数据
        </button>
        <button type="button" class="btn-primary-pill" :disabled="saving" @click="saveChart">
          {{ saving ? '保存中…' : '保存到当前论文' }}
        </button>
      </div>
    </div>

    <div class="lab-grid">
      <!-- 左侧：数据输入与参数 -->
      <section class="lab-card">
        <div class="card-head">
          <h3>1. 实验原始数据（支持 Method,Run1,Run2... 或 Group,Value）</h3>
        </div>
        <div class="field-grid">
          <label class="field">
            <span>图表 / 表格标题</span>
            <el-input v-model="form.title" />
          </label>
          <label class="field">
            <span>图表类型</span>
            <el-select v-model="form.chart_type" style="width: 100%" @change="runPreview">
              <el-option label="柱状对比图（含误差棒 ±SD 与显著性星号）" value="bar" />
              <el-option label="折线趋势图（含误差棒 ±SD）" value="line" />
            </el-select>
          </label>
          <label class="field">
            <span>横轴名称 (X)</span>
            <el-input v-model="form.x_label" />
          </label>
          <label class="field">
            <span>纵轴指标 (Y)</span>
            <el-input v-model="form.y_label" />
          </label>
        </div>

        <label class="field" style="margin-top: 10px">
          <span>CSV / TSV 原始实验数据</span>
          <el-input v-model="form.raw_csv" type="textarea" :rows="8" class="mono-area" />
        </label>

        <div class="card-foot">
          <button type="button" class="btn-primary-pill" :disabled="loadingPreview" @click="runPreview">
            {{ loadingPreview ? '计算统计与出图中…' : '计算统计并生成图表' }}
          </button>
        </div>
      </section>

      <!-- 右侧：实时顶刊级 SVG 图表 -->
      <section class="lab-card">
        <div class="card-head">
          <h3>2. 学术出版级图表预览（矢量 SVG / 300-DPI PNG）</h3>
          <div class="inline-btns">
            <button type="button" class="btn-soft-sm" :disabled="!preview" @click="downloadSVG">
              下载 SVG
            </button>
            <button type="button" class="btn-soft-sm" :disabled="!preview" @click="downloadHighResPNG">
              下载 300-DPI PNG
            </button>
          </div>
        </div>

        <div v-if="preview?.summary" class="summary-pill">{{ preview.summary }}</div>
        <div v-if="preview?.svg" class="svg-stage" v-html="preview.svg" />
        <div v-else class="empty-stage">点击左侧「计算统计并生成图表」预览结果</div>
      </section>
    </div>

    <!-- 下方：统计表 + Markdown/LaTeX 三线表 -->
    <section v-if="preview" class="lab-card">
      <div class="card-head">
        <h3>3. 自动统计检验与学术三线表（对照第 1 行 Baseline 做 Welch t-test）</h3>
        <div class="inline-btns">
          <button
            type="button"
            class="tab-pill"
            :class="{ active: activeTableTab === 'md' }"
            @click="activeTableTab = 'md'"
          >
            Markdown 三线表
          </button>
          <button
            type="button"
            class="tab-pill"
            :class="{ active: activeTableTab === 'tex' }"
            @click="activeTableTab = 'tex'"
          >
            LaTeX booktabs 代码
          </button>
          <button
            type="button"
            class="btn-soft-sm"
            @click="copyText(activeTableTab === 'md' ? preview.three_line_md : preview.three_line_tex, activeTableTab === 'md' ? 'Markdown 表格' : 'LaTeX 三线表')"
          >
            一键复制代码
          </button>
        </div>
      </div>

      <el-table :data="preview.stats" stripe size="small" style="margin-bottom: 14px">
        <el-table-column prop="group" label="实验组 / 方法" min-width="150" />
        <el-table-column prop="n" label="样本 N" width="76" />
        <el-table-column label="Mean ± SD" width="160">
          <template #default="{ row }">
            <strong>{{ row.mean.toFixed(3) }} ± {{ row.sd.toFixed(3) }}</strong>
          </template>
        </el-table-column>
        <el-table-column prop="median" label="中位数" width="96" />
        <el-table-column label="区间 [Min, Max]" width="160">
          <template #default="{ row }">[{{ row.min }}, {{ row.max }}]</template>
        </el-table-column>
        <el-table-column label="p-value" width="100">
          <template #default="{ row }">
            {{ row.sig_mark === 'Baseline' ? '-' : row.p_value.toFixed(4) }}
          </template>
        </el-table-column>
        <el-table-column label="显著性" width="100">
          <template #default="{ row }">
            <el-tag
              size="small"
              :type="row.sig_mark.includes('*') ? 'success' : row.sig_mark === 'Baseline' ? 'info' : 'warning'"
            >
              {{ row.sig_mark }}
            </el-tag>
          </template>
        </el-table-column>
      </el-table>

      <pre class="code-box">{{ activeTableTab === 'md' ? preview.three_line_md : preview.three_line_tex }}</pre>
    </section>

    <!-- 已保存图表记录 -->
    <section v-if="savedCharts.length" class="lab-card">
      <div class="card-head">
        <h3>已保存的实验图表资产（{{ savedCharts.length }}）</h3>
      </div>
      <div class="saved-list">
        <div v-for="c in savedCharts" :key="c.id" class="saved-item">
          <div>
            <div class="saved-title">{{ c.title }}</div>
            <div class="saved-meta">{{ c.chart_type.toUpperCase() }} · {{ c.x_label }} vs {{ c.y_label }}</div>
          </div>
          <div class="inline-btns">
            <button type="button" class="btn-soft-sm" @click="loadFromSaved(c)">加载预览</button>
            <button type="button" class="btn-soft-sm danger" @click="deleteChart(c.id)">删除</button>
          </div>
        </div>
      </div>
    </section>
  </div>
</template>

<style scoped>
.chart-lab {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.lab-banner {
  background: #ffffff;
  border-radius: 16px;
  padding: 18px 22px;
  border: 1px solid rgba(99, 102, 241, 0.12);
  box-shadow: 0 6px 20px rgba(99, 102, 241, 0.06);
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  flex-wrap: wrap;
}

.lab-banner h2 {
  margin: 0;
  font-size: 17px;
  color: #1e1b4b;
}

.lab-banner p {
  margin: 4px 0 0;
  font-size: 13px;
  color: #64748b;
}

.banner-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.lab-grid {
  display: grid;
  grid-template-columns: minmax(360px, 1fr) minmax(420px, 1.15fr);
  gap: 18px;
}

@media (max-width: 1080px) {
  .lab-grid {
    grid-template-columns: 1fr;
  }
}

.lab-card {
  background: #ffffff;
  border-radius: 16px;
  padding: 18px 20px;
  border: 1px solid rgba(99, 102, 241, 0.1);
  box-shadow: 0 6px 20px rgba(99, 102, 241, 0.05);
}

.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 12px;
  flex-wrap: wrap;
}

.card-head h3 {
  margin: 0;
  font-size: 14.5px;
  font-weight: 700;
  color: #1e1b4b;
}

.field-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 5px;
  font-size: 12.5px;
  color: #475569;
}

.mono-area :deep(textarea) {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12.5px;
}

.card-foot {
  margin-top: 12px;
  display: flex;
  justify-content: flex-end;
}

.summary-pill {
  background: #f5f3ff;
  color: #3730a3;
  border-radius: 10px;
  padding: 9px 12px;
  font-size: 12.5px;
  margin-bottom: 12px;
}

.svg-stage {
  border: 1px solid #ede9fe;
  border-radius: 12px;
  overflow: hidden;
  background: #fff;
  display: flex;
  justify-content: center;
  padding: 8px;
}

.svg-stage :deep(svg) {
  max-width: 100%;
  height: auto;
}

.empty-stage {
  height: 280px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #94a3b8;
  font-size: 13px;
}

.inline-btns {
  display: flex;
  align-items: center;
  gap: 8px;
}

.btn-primary-pill {
  padding: 8px 18px;
  border-radius: 999px;
  border: none;
  background: linear-gradient(135deg, #6366f1 0%, #4f46e5 100%);
  color: #fff;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.btn-soft,
.upload-label {
  padding: 7px 14px;
  border-radius: 999px;
  border: 1px solid rgba(99, 102, 241, 0.25);
  background: #fff;
  color: #4f46e5;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
}

.btn-soft-sm,
.tab-pill {
  padding: 5px 12px;
  border-radius: 999px;
  border: 1px solid rgba(99, 102, 241, 0.22);
  background: #fff;
  color: #4f46e5;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.tab-pill.active {
  background: #4f46e5;
  color: #fff;
  border-color: #4f46e5;
}

.btn-soft-sm.danger {
  color: #dc2626;
  border-color: rgba(220, 38, 38, 0.25);
}

.code-box {
  margin: 0;
  background: #0f172a;
  color: #e2e8f0;
  padding: 14px 16px;
  border-radius: 12px;
  font-size: 12.5px;
  overflow-x: auto;
  line-height: 1.55;
}

.saved-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.saved-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 10px 14px;
  border-radius: 12px;
  background: #f8f7ff;
  border: 1px solid rgba(99, 102, 241, 0.1);
}

.saved-title {
  font-size: 13.5px;
  font-weight: 600;
  color: #1e1b4b;
}

.saved-meta {
  font-size: 12px;
  color: #64748b;
}
</style>
