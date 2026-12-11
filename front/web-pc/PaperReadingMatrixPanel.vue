<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { readingImportApi, readingMatrixApi, type ReadingMatrixItem } from '@/api/graduate'

const props = defineProps<{
  activeManuscriptId: string
  manuscriptTitle: string
}>()

const items = ref<ReadingMatrixItem[]>([])
const loading = ref(false)
const keyword = ref('')
const extracting = ref(false)
const dialogOpen = ref(false)
const saving = ref(false)
const bibDialogOpen = ref(false)
const bibRawText = ref('')
const bibImporting = ref(false)
const doiDialogOpen = ref(false)
const doiValue = ref('')
const doiImporting = ref(false)
const pdfImporting = ref(false)

const form = reactive({
  id: 0,
  paper_title: '',
  authors_year: '',
  bibtex_key: '',
  research_question: '',
  method_summary: '',
  dataset_metrics: '',
  key_findings: '',
  limitations: '',
  quotable_excerpt: '',
  tags: '',
  locked: false,
})

async function loadList() {
  loading.value = true
  try {
    const data = await readingMatrixApi.list({
      manuscript_id: props.activeManuscriptId,
      keyword: keyword.value.trim() || undefined,
    })
    items.value = data.items ?? []
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载精读矩阵失败')
  } finally {
    loading.value = false
  }
}

function openCreate() {
  Object.assign(form, {
    id: 0,
    paper_title: '',
    authors_year: '',
    bibtex_key: '',
    research_question: '',
    method_summary: '',
    dataset_metrics: '',
    key_findings: '',
    limitations: '',
    quotable_excerpt: '',
    tags: '',
    locked: false,
  })
  dialogOpen.value = true
}

function openEdit(row: ReadingMatrixItem) {
  Object.assign(form, {
    id: row.id,
    paper_title: row.paper_title,
    authors_year: row.authors_year,
    bibtex_key: row.bibtex_key,
    research_question: row.research_question,
    method_summary: row.method_summary,
    dataset_metrics: row.dataset_metrics,
    key_findings: row.key_findings,
    limitations: row.limitations,
    quotable_excerpt: row.quotable_excerpt,
    tags: row.tags,
    locked: Boolean(row.locked),
  })
  dialogOpen.value = true
}

async function onSave() {
  if (!form.paper_title.trim()) {
    ElMessage.warning('请填写论文标题')
    return
  }
  saving.value = true
  try {
    const payload = {
      manuscript_id: Number(props.activeManuscriptId || 0),
      paper_title: form.paper_title.trim(),
      authors_year: form.authors_year.trim(),
      bibtex_key: form.bibtex_key.trim(),
      research_question: form.research_question,
      method_summary: form.method_summary,
      dataset_metrics: form.dataset_metrics,
      key_findings: form.key_findings,
      limitations: form.limitations,
      quotable_excerpt: form.quotable_excerpt,
      tags: form.tags.trim(),
      locked: form.locked,
    }
    if (form.id > 0) {
      await readingMatrixApi.update(form.id, payload)
      ElMessage.success('精读条目已更新')
    } else {
      await readingMatrixApi.create(payload)
      ElMessage.success('已加入精读矩阵')
    }
    dialogOpen.value = false
    await loadList()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  } finally {
    saving.value = false
  }
}

async function onDelete(row: ReadingMatrixItem) {
  try {
    await ElMessageBox.confirm(`确认删除《${row.paper_title}》的精读卡片？`, '删除确认', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
    await readingMatrixApi.remove(row.id)
    ElMessage.success('已删除')
    await loadList()
  } catch {
    /* cancelled */
  }
}

async function onAutoExtract() {
  extracting.value = true
  try {
    const res = await readingMatrixApi.autoExtract(props.activeManuscriptId)
    ElMessage.success(`已智能抽取 ${res.created} 条精读卡片`)
    await loadList()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '抽取失败')
  } finally {
    extracting.value = false
  }
}

async function onExportBibtex() {
  try {
    await readingMatrixApi.exportBibtex(props.activeManuscriptId)
    ElMessage.success('已导出 references.bib（可直接导入 Zotero / LaTeX）')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '导出失败')
  }
}

async function onImportBibTeX() {
  if (!bibRawText.value.trim()) {
    ElMessage.warning('请粘贴 BibTeX 或 RIS 题录文本')
    return
  }
  bibImporting.value = true
  try {
    const res = await readingImportApi.importBibTeX(props.activeManuscriptId, bibRawText.value)
    ElMessage.success(`已成功解析并导入 ${res.imported} 篇文献`)
    bibDialogOpen.value = false
    bibRawText.value = ''
    await loadList()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '导入失败')
  } finally {
    bibImporting.value = false
  }
}

async function onImportDOI() {
  if (!doiValue.value.trim()) {
    ElMessage.warning('请输入 DOI（如 10.1038/nature14539）')
    return
  }
  doiImporting.value = true
  try {
    const row = await readingImportApi.importDOI(props.activeManuscriptId, doiValue.value.trim())
    ElMessage.success(`已通过 DOI 抓取入库：《${row.paper_title}》`)
    doiDialogOpen.value = false
    doiValue.value = ''
    await loadList()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : 'DOI 抓取失败')
  } finally {
    doiImporting.value = false
  }
}

async function onPDFSelected(ev: Event) {
  const input = ev.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  pdfImporting.value = true
  try {
    const res = await readingImportApi.importPDF(props.activeManuscriptId, file)
    const tip = res.used_live_llm
      ? `已用模型 ${res.model_name} 智能拆解 PDF：《${res.item.paper_title}》`
      : `已提取 PDF 文本（${res.extracted_len} 字）并建卡：《${res.item.paper_title}》`
    ElMessage.success(tip)
    await loadList()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : 'PDF 解析失败')
  } finally {
    pdfImporting.value = false
    input.value = ''
  }
}

function copyCiteKey(key: string) {
  if (!key) return
  navigator.clipboard?.writeText(`[@${key}]`)
  ElMessage.success(`已复制引用键 [@${key}]`)
}

watch(() => props.activeManuscriptId, () => void loadList())
onMounted(() => void loadList())
</script>

<template>
  <section class="rm-stack">
    <div class="rm-card">
      <div class="rm-head">
        <div>
          <h2 class="rm-title">文献精读矩阵 · 横向对比</h2>
          <p class="rm-sub">
            将多篇论文拆解为「研究问题 / 方法 / 数据指标 / 结论 / 局限 / 原文摘录」，为写作提供可追溯的 BibTeX 引用键。
          </p>
        </div>
        <div class="rm-ops">
          <label class="paper-btn-secondary" style="cursor: pointer">
            {{ pdfImporting ? '解析 PDF 中…' : '上传 PDF 智能解析' }}
            <input type="file" accept=".pdf,application/pdf" hidden :disabled="pdfImporting" @change="onPDFSelected" />
          </label>
          <button type="button" class="paper-btn-secondary" @click="bibDialogOpen = true">
            导入 BibTeX / RIS
          </button>
          <button type="button" class="paper-btn-secondary" @click="doiDialogOpen = true">
            DOI 一键导入
          </button>
          <button type="button" class="paper-btn-secondary" :disabled="extracting" @click="onAutoExtract">
            {{ extracting ? '抽取中…' : '从文献库一键抽取' }}
          </button>
          <button type="button" class="paper-btn-secondary" @click="onExportBibtex">
            导出 BibTeX (.bib)
          </button>
          <button type="button" class="paper-btn-primary" @click="openCreate">
            + 新增精读卡片
          </button>
        </div>
      </div>

      <div class="rm-filter-bar">
        <el-input
          v-model="keyword"
          placeholder="搜索论文标题、作者年份、BibTeX 键、标签…"
          clearable
          style="max-width: 340px"
          @keyup.enter="loadList"
          @clear="loadList"
        />
        <button type="button" class="paper-btn-secondary" @click="loadList">查询</button>
        <span class="rm-count">共 <strong>{{ items.length }}</strong> 篇已拆解文献</span>
      </div>

      <div v-if="loading" class="rm-empty">加载中…</div>
      <div v-else-if="!items.length" class="rm-empty">
        暂无精读记录。点击右上角「从文献库一键抽取」或「新增精读卡片」建立你的文献横向对比表。
      </div>
      <div v-else class="rm-table-wrap">
        <table class="rm-table">
          <thead>
            <tr>
              <th style="width: 22%">论文 &amp; 引文键</th>
              <th style="width: 18%">研究问题</th>
              <th style="width: 20%">核心方法 &amp; 数据指标</th>
              <th style="width: 22%">主要结论 &amp; 局限</th>
              <th style="width: 18%">操作</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in items" :key="row.id">
              <td>
                <div class="rm-paper-title">{{ row.paper_title }}</div>
                <div class="rm-meta-row">
                  <span>{{ row.authors_year || '—' }}</span>
                  <button
                    v-if="row.bibtex_key"
                    type="button"
                    class="rm-cite-pill"
                    title="点击复制引用键"
                    @click="copyCiteKey(row.bibtex_key)"
                  >
                    [@{{ row.bibtex_key }}]
                  </button>
                </div>
                <div v-if="row.tags" class="rm-tags">
                  <span v-for="t in row.tags.split(',').filter(Boolean)" :key="t" class="rm-tag">{{ t.trim() }}</span>
                </div>
              </td>
              <td class="rm-cell-text">{{ row.research_question || '—' }}</td>
              <td class="rm-cell-text">
                <div><strong>方法：</strong>{{ row.method_summary || '—' }}</div>
                <div v-if="row.dataset_metrics" class="rm-cell-muted"><strong>指标：</strong>{{ row.dataset_metrics }}</div>
              </td>
              <td class="rm-cell-text">
                <div><strong>结论：</strong>{{ row.key_findings || '—' }}</div>
                <div v-if="row.limitations" class="rm-cell-warn"><strong>局限：</strong>{{ row.limitations }}</div>
              </td>
              <td>
                <div class="rm-row-actions">
                  <button type="button" class="rm-link-btn" @click="openEdit(row)">编辑</button>
                  <button type="button" class="rm-link-btn rm-link-btn--danger" @click="onDelete(row)">删除</button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <el-dialog v-model="dialogOpen" :title="form.id ? '编辑精读卡片' : '新增精读卡片'" width="720px" destroy-on-close>
      <div class="rm-form-grid">
        <label class="rm-field rm-field--full">
          <span>论文标题 *</span>
          <el-input v-model="form.paper_title" placeholder="输入完整中英文标题" />
        </label>
        <label class="rm-field">
          <span>作者与年份</span>
          <el-input v-model="form.authors_year" placeholder="例：Lewis et al., 2020" />
        </label>
        <label class="rm-field">
          <span>BibTeX 引用键（写作门禁核对依据）</span>
          <el-input v-model="form.bibtex_key" placeholder="留空自动生成，如 lewis2020rag" />
        </label>
        <label class="rm-field rm-field--full">
          <span>研究问题 (Research Question)</span>
          <el-input v-model="form.research_question" type="textarea" :rows="2" />
        </label>
        <label class="rm-field rm-field--full">
          <span>核心方法 (Method)</span>
          <el-input v-model="form.method_summary" type="textarea" :rows="2" />
        </label>
        <label class="rm-field rm-field--full">
          <span>数据集与评价指标 (Datasets &amp; Metrics)</span>
          <el-input v-model="form.dataset_metrics" type="textarea" :rows="2" />
        </label>
        <label class="rm-field">
          <span>主要结论 (Key Findings)</span>
          <el-input v-model="form.key_findings" type="textarea" :rows="3" />
        </label>
        <label class="rm-field">
          <span>局限与缺口 (Limitations / Gap)</span>
          <el-input v-model="form.limitations" type="textarea" :rows="3" />
        </label>
        <label class="rm-field rm-field--full">
          <span>原文可追溯摘录 (Quotable Excerpt)</span>
          <el-input v-model="form.quotable_excerpt" type="textarea" :rows="2" placeholder="粘贴原文关键句及页码，写作时一键核对" />
        </label>
        <label class="rm-field rm-field--full">
          <span>标签（逗号分隔）</span>
          <el-input v-model="form.tags" placeholder="例：RAG,基线,消融实验" />
        </label>
      </div>
      <template #footer>
        <button type="button" class="paper-btn-secondary" @click="dialogOpen = false">取消</button>
        <button type="button" class="paper-btn-primary" style="margin-left: 10px" :disabled="saving" @click="onSave">
          {{ saving ? '保存中…' : '保存卡片' }}
        </button>
      </template>
    </el-dialog>
    <!-- 弹窗：导入 BibTeX / RIS -->
    <el-dialog v-model="bibDialogOpen" title="批量导入 BibTeX / RIS（支持 Zotero / Google Scholar / 知网）" width="560px">
      <el-input
        v-model="bibRawText"
        type="textarea"
        :rows="9"
        placeholder="@inproceedings{lewis2020rag,&#10;  title={Retrieval-Augmented Generation for Knowledge-Intensive NLP Tasks},&#10;  author={Lewis, Patrick and others},&#10;  year={2020}&#10;}"
      />
      <template #footer>
        <el-button @click="bibDialogOpen = false">取消</el-button>
        <el-button type="primary" :loading="bibImporting" @click="onImportBibTeX">解析并入库</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：DOI 一键导入 -->
    <el-dialog v-model="doiDialogOpen" title="通过 DOI 一键抓取文献题录" width="460px">
      <el-input
        v-model="doiValue"
        placeholder="输入 DOI，例如：10.1038/nature14539 或 https://doi.org/..."
        @keyup.enter="onImportDOI"
      />
      <template #footer>
        <el-button @click="doiDialogOpen = false">取消</el-button>
        <el-button type="primary" :loading="doiImporting" @click="onImportDOI">立即抓取入库</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.rm-stack { display: flex; flex-direction: column; gap: 18px; }
.rm-card {
  padding: 24px 26px 28px;
  background: #fff;
  border: 1px solid #e8eaf0;
  border-radius: 16px;
  box-shadow: 0 4px 24px rgba(30, 27, 75, 0.06);
}
.rm-head { display: flex; flex-wrap: wrap; gap: 14px; justify-content: space-between; align-items: flex-start; margin-bottom: 18px; }
.rm-title { margin: 0 0 6px; font-size: 18px; font-weight: 700; color: #1e1b4b; }
.rm-sub { margin: 0; font-size: 13px; color: #64748b; line-height: 1.5; max-width: 620px; }
.rm-ops { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
.rm-filter-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 16px; }
.rm-count { margin-left: auto; font-size: 13px; color: #64748b; }
.rm-empty { padding: 36px 20px; text-align: center; color: #64748b; font-size: 14px; background: #fafafa; border: 1px dashed #e2e8f0; border-radius: 12px; }
.rm-table-wrap { overflow-x: auto; }
.rm-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.rm-table th { text-align: left; padding: 11px 12px; background: #f8f7ff; color: #475569; font-weight: 700; border-bottom: 1px solid #e8eaf0; }
.rm-table td { padding: 14px 12px; border-bottom: 1px solid #f1f5f9; vertical-align: top; line-height: 1.55; color: #1e1b4b; }
.rm-paper-title { font-weight: 700; color: #1e1b4b; margin-bottom: 6px; }
.rm-meta-row { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 12px; color: #64748b; }
.rm-cite-pill {
  padding: 2px 8px; border-radius: 999px; border: 1px solid #ddd6fe; background: #f5f3ff; color: #6d28d9;
  font-family: ui-monospace, SFMono-Regular, monospace; font-size: 11px; font-weight: 600; cursor: pointer;
}
.rm-cite-pill:hover { background: #ede9fe; }
.rm-tags { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px; }
.rm-tag { padding: 2px 7px; border-radius: 6px; background: #f1f5f9; color: #475569; font-size: 11px; }
.rm-cell-text { color: #334155; }
.rm-cell-muted { margin-top: 6px; color: #64748b; }
.rm-cell-warn { margin-top: 6px; color: #b45309; }
.rm-row-actions { display: flex; gap: 10px; }
.rm-link-btn { background: none; border: none; color: #6366f1; font-weight: 600; font-size: 13px; cursor: pointer; padding: 0; }
.rm-link-btn:hover { text-decoration: underline; }
.rm-link-btn--danger { color: #dc2626; }
.rm-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
.rm-field { display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 600; color: #334155; }
.rm-field--full { grid-column: 1 / -1; }
</style>
