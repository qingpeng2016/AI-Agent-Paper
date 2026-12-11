<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { courseReportApi, type CourseReportItem } from '@/api/graduate'

const REPORT_TYPES = [
  { value: 'group_meeting', label: '每周组会进展汇报' },
  { value: 'paper_reading', label: '论文精读组会分享' },
  { value: 'proposal', label: '开题报告答辩 PPT' },
  { value: 'midterm', label: '中期考核汇报' },
  { value: 'course', label: '研究生课程汇报' },
  { value: 'defense', label: '学位论文毕业答辩' },
] as const

const items = ref<CourseReportItem[]>([])
const loading = ref(false)
const submitting = ref(false)
const activeItem = ref<CourseReportItem | null>(null)

const createForm = reactive({
  title: '',
  report_type: 'group_meeting' as CourseReportItem['report_type'],
  course_name: '',
  note: '',
})

async function loadList() {
  loading.value = true
  try {
    const res = await courseReportApi.list()
    items.value = res.items ?? []
    if (!activeItem.value && items.value.length) {
      activeItem.value = { ...items.value[0] }
    }
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载汇报列表失败')
  } finally {
    loading.value = false
  }
}

async function onCreateDraft() {
  if (!createForm.title.trim()) {
    ElMessage.warning('请填写汇报标题')
    return
  }
  submitting.value = true
  try {
    const created = await courseReportApi.create({
      title: createForm.title.trim(),
      report_type: createForm.report_type,
      course_name: createForm.course_name.trim(),
      note: createForm.note.trim(),
    })
    createForm.title = ''
    createForm.note = ''
    ElMessage.success('已按场景自动生成 PPT 大纲与逐页讲稿')
    await loadList()
    activeItem.value = { ...created }
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '创建失败')
  } finally {
    submitting.value = false
  }
}

async function onSaveActive() {
  if (!activeItem.value) return
  try {
    const updated = await courseReportApi.update(activeItem.value.id, activeItem.value)
    const idx = items.value.findIndex((x) => x.id === updated.id)
    if (idx >= 0) items.value[idx] = updated
    activeItem.value = { ...updated }
    ElMessage.success('大纲与讲稿已保存')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  }
}

async function onDelete(row: CourseReportItem) {
  try {
    await ElMessageBox.confirm(`确认删除汇报《${row.title}》？`, '删除确认', { type: 'warning' })
    await courseReportApi.remove(row.id)
    if (activeItem.value?.id === row.id) activeItem.value = null
    await loadList()
  } catch {
    /* ignore */
  }
}

async function onExport(row: CourseReportItem, format: 'md' | 'pptx' = 'md') {
  try {
    await courseReportApi.exportReport(row.id, row.title, format)
    ElMessage.success(format === 'pptx' ? '已导出 16:9 原生 PowerPoint (.pptx，含演讲者备注讲稿)' : '已导出 Markdown 幻灯大纲与讲稿')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '导出失败')
  }
}

function typeLabel(t: string): string {
  return REPORT_TYPES.find((x) => x.value === t)?.label ?? t
}

onMounted(() => void loadList())
</script>

<template>
  <section class="cr-layout">
    <!-- 左：新建 + 历史列表 -->
    <div class="cr-col-left">
      <div class="cr-card">
        <h2 class="cr-title">新建组会 / 答辩 / 课程汇报</h2>
        <p class="cr-lead">按研究生高频汇报场景一键生成 PPT 分页大纲与口播讲稿。</p>
        <label class="cr-field">
          <span class="cr-label">汇报场景</span>
          <el-select v-model="createForm.report_type" style="width: 100%">
            <el-option v-for="t in REPORT_TYPES" :key="t.value" :label="t.label" :value="t.value" />
          </el-select>
        </label>
        <label class="cr-field">
          <span class="cr-label">汇报标题 *</span>
          <input v-model="createForm.title" type="text" class="cr-input" placeholder="例：第 10 周组会实验进展汇报" />
        </label>
        <label class="cr-field">
          <span class="cr-label">课题组 / 课程名称</span>
          <input v-model="createForm.course_name" type="text" class="cr-input" placeholder="例：AI4Science 课题组" />
        </label>
        <label class="cr-field">
          <span class="cr-label">备注（时长/重点）</span>
          <input v-model="createForm.note" type="text" class="cr-input" placeholder="例：10 分钟，重点讨论消融结果" />
        </label>
        <button type="button" class="paper-btn-primary cr-submit" :disabled="submitting" @click="onCreateDraft">
          {{ submitting ? '生成中…' : '一键生成大纲与讲稿' }}
        </button>
      </div>

      <div class="cr-card">
        <h3 class="cr-sub-title">历史汇报（{{ items.length }}）</h3>
        <div v-if="loading" class="cr-meta">加载中…</div>
        <div v-else-if="!items.length" class="cr-meta">暂无历史汇报</div>
        <ul v-else class="cr-list">
          <li
            v-for="row in items"
            :key="row.id"
            class="cr-list-item"
            :class="{ 'cr-list-item--active': activeItem?.id === row.id }"
            @click="activeItem = { ...row }"
          >
            <div class="cr-list-title">{{ row.title }}</div>
            <div class="cr-list-meta">
              <span class="cr-pill">{{ typeLabel(row.report_type) }}</span>
              <span v-if="row.course_name">{{ row.course_name }}</span>
            </div>
          </li>
        </ul>
      </div>
    </div>

    <!-- 右：编辑与导出区 -->
    <div class="cr-card cr-col-right">
      <div v-if="!activeItem" class="cr-empty">在左侧创建或选择一条汇报记录即可编辑 PPT 大纲与逐页讲稿。</div>
      <template v-else>
        <div class="cr-edit-head">
          <div>
            <h2 class="cr-title">{{ activeItem.title }}</h2>
            <p class="cr-meta">{{ typeLabel(activeItem.report_type) }} · {{ activeItem.course_name || '未填课题组/课程' }}</p>
          </div>
          <div class="cr-edit-ops">
            <button type="button" class="paper-btn-primary" @click="onExport(activeItem, 'pptx')">导出真 PPT (.pptx)</button>
            <button type="button" class="paper-btn-secondary" @click="onExport(activeItem, 'md')">导出 Markdown</button>
            <button type="button" class="paper-btn-secondary" @click="onDelete(activeItem)">删除</button>
            <button type="button" class="paper-btn-secondary" @click="onSaveActive">保存修改</button>
          </div>
        </div>
        <label class="cr-field">
          <span class="cr-label">PPT 分页大纲 (Markdown Slides)</span>
          <textarea v-model="activeItem.outline_md" class="cr-textarea" rows="12" />
        </label>
        <label class="cr-field">
          <span class="cr-label">逐页口播讲稿 (Speaker Notes)</span>
          <textarea v-model="activeItem.speaker_notes" class="cr-textarea" rows="6" />
        </label>
      </template>
    </div>
  </section>
</template>

<style scoped>
.cr-layout { display: grid; grid-template-columns: 360px minmax(0, 1fr); gap: 18px; align-items: start; }
@media (max-width: 1020px) { .cr-layout { grid-template-columns: 1fr; } }
.cr-col-left { display: flex; flex-direction: column; gap: 16px; }
.cr-card {
  padding: 22px 24px; background: #fff; border: 1px solid #e8eaf0; border-radius: 16px;
  box-shadow: 0 4px 24px rgba(30, 27, 75, 0.06);
}
.cr-title { margin: 0 0 6px; font-size: 17px; font-weight: 700; color: #1e1b4b; }
.cr-sub-title { margin: 0 0 12px; font-size: 15px; font-weight: 700; color: #1e1b4b; }
.cr-lead { margin: 0 0 16px; font-size: 13px; color: #64748b; line-height: 1.5; }
.cr-field { display: flex; flex-direction: column; gap: 6px; margin-bottom: 12px; }
.cr-label { font-size: 13px; font-weight: 600; color: #334155; }
.cr-input, .cr-textarea {
  width: 100%; box-sizing: border-box; padding: 10px 12px; font-size: 14px; color: #1e1b4b;
  border: 1px solid #e2e8f0; border-radius: 10px; font-family: inherit;
}
.cr-textarea { line-height: 1.65; resize: vertical; }
.cr-submit { width: 100%; margin-top: 4px; }
.cr-meta { margin: 0; font-size: 12px; color: #64748b; }
.cr-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.cr-list-item { padding: 12px; border: 1px solid #e8eaf0; border-radius: 12px; cursor: pointer; transition: all 0.15s; }
.cr-list-item:hover { background: #f8f7ff; }
.cr-list-item--active { background: #ede9fe; border-color: #c4b5fd; }
.cr-list-title { font-size: 13px; font-weight: 700; color: #1e1b4b; margin-bottom: 4px; }
.cr-list-meta { display: flex; flex-wrap: wrap; gap: 6px; font-size: 11px; color: #64748b; align-items: center; }
.cr-pill { padding: 2px 7px; border-radius: 999px; background: #fff; color: #6d28d9; font-weight: 600; }
.cr-edit-head { display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; align-items: flex-start; margin-bottom: 16px; }
.cr-edit-ops { display: flex; flex-wrap: wrap; gap: 8px; }
.cr-empty { padding: 48px 20px; text-align: center; color: #64748b; font-size: 14px; }
</style>
