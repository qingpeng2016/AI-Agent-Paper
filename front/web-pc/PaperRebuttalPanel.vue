<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { lifecycleApi, rebuttalApi, type RebuttalItem } from '@/api/graduate'

const props = defineProps<{
  manuscriptId: string
  manuscriptTitle: string
}>()

const items = ref<RebuttalItem[]>([])
const loading = ref(false)
const dialogOpen = ref(false)
const saving = ref(false)

const form = reactive({
  id: 0,
  reviewer_label: 'Reviewer #1',
  comment_no: 'W1',
  severity: 'major' as 'major' | 'minor' | 'question',
  reviewer_comment: '',
  author_response: '',
  manuscript_change: '',
  status: 'todo' as 'todo' | 'drafted' | 'done',
})

async function loadList() {
  loading.value = true
  try {
    const data = await rebuttalApi.list(props.manuscriptId || undefined)
    items.value = data.items ?? []
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载审稿意见失败')
  } finally {
    loading.value = false
  }
}

function openCreate() {
  Object.assign(form, {
    id: 0,
    reviewer_label: 'Reviewer #1',
    comment_no: `C${items.value.length + 1}`,
    severity: 'major',
    reviewer_comment: '',
    author_response: '',
    manuscript_change: '',
    status: 'todo',
  })
  dialogOpen.value = true
}

function openEdit(row: RebuttalItem) {
  Object.assign(form, {
    id: row.id,
    reviewer_label: row.reviewer_label,
    comment_no: row.comment_no,
    severity: row.severity,
    reviewer_comment: row.reviewer_comment,
    author_response: row.author_response,
    manuscript_change: row.manuscript_change,
    status: row.status,
  })
  dialogOpen.value = true
}

async function onSave() {
  if (!form.reviewer_comment.trim()) {
    ElMessage.warning('请粘贴审稿人意见')
    return
  }
  saving.value = true
  try {
    const payload = {
      manuscript_id: Number(props.manuscriptId || 0),
      reviewer_label: form.reviewer_label.trim() || 'Reviewer #1',
      comment_no: form.comment_no.trim() || 'C1',
      severity: form.severity,
      reviewer_comment: form.reviewer_comment,
      author_response: form.author_response,
      manuscript_change: form.manuscript_change,
      status: form.status,
    }
    if (form.id > 0) {
      await rebuttalApi.update(form.id, payload)
      ElMessage.success('已更新')
    } else {
      await rebuttalApi.create(payload)
      ElMessage.success('已添加审稿意见')
    }
    dialogOpen.value = false
    await loadList()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  } finally {
    saving.value = false
  }
}

async function onAutoDraft(row: RebuttalItem) {
  try {
    const updated = await rebuttalApi.draftResponse(row.id)
    const idx = items.value.findIndex((x) => x.id === updated.id)
    if (idx >= 0) items.value[idx] = updated
    ElMessage.success('已生成礼貌结构化回复草稿，请结合实验数据微调')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '生成失败')
  }
}

async function onMarkDone(row: RebuttalItem) {
  try {
    const updated = await rebuttalApi.update(row.id, { ...row, status: 'done' })
    const idx = items.value.findIndex((x) => x.id === updated.id)
    if (idx >= 0) items.value[idx] = updated
    ElMessage.success('已标记为完成修改')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '更新失败')
  }
}

async function onDelete(row: RebuttalItem) {
  try {
    await ElMessageBox.confirm(`确认删除 ${row.reviewer_label} · ${row.comment_no}？`, '删除确认', { type: 'warning' })
    await rebuttalApi.remove(row.id)
    await loadList()
  } catch {
    /* ignore */
  }
}

async function onExport() {
  try {
    await rebuttalApi.exportLetter(props.manuscriptId || undefined)
    ElMessage.success('已导出 Response_to_Reviewers.md')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '导出失败')
  }
}

async function onExportBlindTable() {
  if (!props.manuscriptId) {
    ElMessage.warning('请先选择当前论文')
    return
  }
  try {
    await lifecycleApi.exportBlindTable(props.manuscriptId)
    ElMessage.success('已导出《盲审意见逐条修改对照表》Word')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '导出失败')
  }
}

watch(() => props.manuscriptId, () => void loadList())
onMounted(() => void loadList())
</script>

<template>
  <section class="rb-stack">
    <div class="rb-card">
      <div class="rb-head">
        <div>
          <h2 class="rb-title">审稿修回 · Rebuttal 逐条回复工作台</h2>
          <p class="rb-sub">
            将 Reviewer 意见逐条拆解、生成有理有据的学术回复草稿、记录正文修改位置，一键导出标准 Response Letter。
          </p>
        </div>
        <div class="rb-ops">
          <button type="button" class="paper-btn-secondary" @click="onExport">导出回复信 (.md)</button>
          <button type="button" class="paper-btn-secondary" title="中文硕博盲审：逐条意见 + 修改说明 + 正文定位，学位办/复审可直接用" @click="onExportBlindTable">
            导出盲审修改对照表 (.docx)
          </button>
          <button type="button" class="paper-btn-primary" @click="openCreate">+ 添加审稿意见</button>
        </div>
      </div>

      <div v-if="loading" class="rb-empty">加载中…</div>
      <div v-else-if="!items.length" class="rb-empty">
        还没有审稿意见记录。收到大修/小修或 Rebuttal 时，点右上角逐条录入并自动草拟回复。
      </div>
      <div v-else class="rb-list">
        <article v-for="row in items" :key="row.id" class="rb-item">
          <div class="rb-item-head">
            <div class="rb-badges">
              <span class="rb-reviewer">{{ row.reviewer_label }}</span>
              <span class="rb-no">{{ row.comment_no }}</span>
              <span class="rb-sev" :class="`rb-sev--${row.severity}`">
                {{ row.severity === 'major' ? 'Major 重要问题' : row.severity === 'minor' ? 'Minor 细节修改' : 'Question 提问' }}
              </span>
              <span class="rb-status" :class="`rb-status--${row.status}`">
                {{ row.status === 'done' ? '已定稿' : row.status === 'drafted' ? '已草拟' : '待处理' }}
              </span>
            </div>
            <div class="rb-actions">
              <button type="button" class="rb-btn-link" @click="onAutoDraft(row)">AI 草拟回复</button>
              <button v-if="row.status !== 'done'" type="button" class="rb-btn-link" @click="onMarkDone(row)">标记完成</button>
              <button type="button" class="rb-btn-link" @click="openEdit(row)">编辑</button>
              <button type="button" class="rb-btn-link rb-btn-link--danger" @click="onDelete(row)">删除</button>
            </div>
          </div>

          <div class="rb-block">
            <div class="rb-label">审稿人意见</div>
            <p class="rb-text">{{ row.reviewer_comment }}</p>
          </div>
          <div v-if="row.author_response" class="rb-block rb-block--resp">
            <div class="rb-label">作者回复 (Response)</div>
            <p class="rb-text">{{ row.author_response }}</p>
          </div>
          <div v-if="row.manuscript_change" class="rb-block rb-block--change">
            <div class="rb-label">正文修改定位 (Action Taken)</div>
            <p class="rb-text">{{ row.manuscript_change }}</p>
          </div>
        </article>
      </div>
    </div>

    <el-dialog v-model="dialogOpen" :title="form.id ? '编辑审稿意见与回复' : '录入审稿意见'" width="680px" destroy-on-close>
      <div class="rb-form">
        <div class="rb-form-row">
          <label class="rb-field">
            <span>审稿人</span>
            <el-input v-model="form.reviewer_label" placeholder="Reviewer #1" />
          </label>
          <label class="rb-field">
            <span>问题编号</span>
            <el-input v-model="form.comment_no" placeholder="W1 / Q1 / C1" />
          </label>
          <label class="rb-field">
            <span>重要程度</span>
            <el-select v-model="form.severity">
              <el-option label="Major 重要" value="major" />
              <el-option label="Minor 细节" value="minor" />
              <el-option label="Question 提问" value="question" />
            </el-select>
          </label>
        </div>
        <label class="rb-field">
          <span>审稿人原话 *</span>
          <el-input v-model="form.reviewer_comment" type="textarea" :rows="3" />
        </label>
        <label class="rb-field">
          <span>作者回复内容</span>
          <el-input v-model="form.author_response" type="textarea" :rows="4" placeholder="可保存后点「AI 草拟回复」自动生成" />
        </label>
        <label class="rb-field">
          <span>正文修订说明（页码/章节/新增表格）</span>
          <el-input v-model="form.manuscript_change" type="textarea" :rows="2" />
        </label>
      </div>
      <template #footer>
        <button type="button" class="paper-btn-secondary" @click="dialogOpen = false">取消</button>
        <button type="button" class="paper-btn-primary" style="margin-left: 10px" :disabled="saving" @click="onSave">
          {{ saving ? '保存中…' : '保存' }}
        </button>
      </template>
    </el-dialog>
  </section>
</template>

<style scoped>
.rb-stack { display: flex; flex-direction: column; gap: 18px; }
.rb-card {
  padding: 24px 26px 28px; background: #fff; border: 1px solid #e8eaf0; border-radius: 16px;
  box-shadow: 0 4px 24px rgba(30, 27, 75, 0.06);
}
.rb-head { display: flex; flex-wrap: wrap; gap: 14px; justify-content: space-between; align-items: flex-start; margin-bottom: 18px; }
.rb-title { margin: 0 0 6px; font-size: 18px; font-weight: 700; color: #1e1b4b; }
.rb-sub { margin: 0; font-size: 13px; color: #64748b; max-width: 640px; line-height: 1.5; }
.rb-ops { display: flex; flex-wrap: wrap; gap: 10px; }
.rb-empty { padding: 36px 20px; text-align: center; color: #64748b; background: #fafafa; border: 1px dashed #e2e8f0; border-radius: 12px; }
.rb-list { display: flex; flex-direction: column; gap: 14px; }
.rb-item { padding: 18px 20px; border: 1px solid #e8eaf0; border-radius: 14px; background: #fcfcff; }
.rb-item-head { display: flex; flex-wrap: wrap; gap: 10px; justify-content: space-between; align-items: center; margin-bottom: 12px; }
.rb-badges { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.rb-reviewer { font-weight: 700; color: #1e1b4b; font-size: 14px; }
.rb-no { padding: 2px 8px; border-radius: 6px; background: #ede9fe; color: #6d28d9; font-size: 12px; font-weight: 700; }
.rb-sev { padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; }
.rb-sev--major { background: #fee2e2; color: #b91c1c; }
.rb-sev--minor { background: #fef3c7; color: #b45309; }
.rb-sev--question { background: #e0f2fe; color: #0369a1; }
.rb-status { padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; background: #f1f5f9; color: #475569; }
.rb-status--drafted { background: #ede9fe; color: #6d28d9; }
.rb-status--done { background: #d1fae5; color: #047857; }
.rb-actions { display: flex; gap: 12px; }
.rb-btn-link { background: none; border: none; color: #6366f1; font-size: 13px; font-weight: 600; cursor: pointer; padding: 0; }
.rb-btn-link:hover { text-decoration: underline; }
.rb-btn-link--danger { color: #dc2626; }
.rb-block { margin-top: 10px; padding: 10px 14px; border-radius: 10px; background: #fff; border: 1px solid #f1f5f9; }
.rb-block--resp { border-left: 3px solid #7c3aed; }
.rb-block--change { border-left: 3px solid #10b981; }
.rb-label { font-size: 12px; font-weight: 700; color: #64748b; margin-bottom: 4px; }
.rb-text { margin: 0; font-size: 13px; line-height: 1.6; color: #1e1b4b; white-space: pre-wrap; }
.rb-form { display: flex; flex-direction: column; gap: 14px; }
.rb-form-row { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.rb-field { display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 600; color: #334155; }
</style>
