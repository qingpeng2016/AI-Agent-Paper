<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'

const loading = ref(false)
const syncing = ref(false)
const importing = ref(false)
const skills = ref<any[]>([])
const selectedCategory = ref('all')
const keyword = ref('')

const importModal = reactive({
  visible: false,
  url: '',
  raw_markdown: '',
  file_name: '',
  auto_mount_research: true,
})

const skillModal = reactive({
  visible: false,
  id: 0,
  code: '',
  display_name: '',
  category: '学科扩展包',
  when_to_use: '',
  skill_md: '',
  allowed_tools: '',
  discipline_tags: 'all',
  scene_binding: '',
  version: '1.0.0',
  is_enabled: true,
  auto_mount_agent: 'research_agent',
})

const sceneOptions = [
  { label: '不绑定固定工作台按钮（由 Agent 动态选用）', value: '' },
  { label: 'writing_polish · 写作台局部改稿 / 润色 / 英译', value: 'writing_polish' },
  { label: 'writing_draft · 写作台章节初稿生成', value: 'writing_draft' },
  { label: 'audit_gate · 独立只读三门禁证据核对', value: 'audit_gate' },
  { label: 'rebuttal_draft · 审稿意见 Rebuttal 逐点草拟', value: 'rebuttal_draft' },
  { label: 'course_report · 组会/答辩 PPT 大纲与讲稿', value: 'course_report' },
  { label: 'pdf_extract · PDF 精读矩阵结构化抽取', value: 'pdf_extract' },
]

const categories = computed(() => {
  const set = new Set<string>()
  for (const s of skills.value) {
    if (s.category) set.add(s.category)
  }
  return ['all', ...Array.from(set)]
})

const filteredSkills = computed(() => {
  return skills.value.filter((s) => {
    if (selectedCategory.value !== 'all' && s.category !== selectedCategory.value) return false
    const kw = keyword.value.trim().toLowerCase()
    if (!kw) return true
    return (
      (s.code || '').toLowerCase().includes(kw) ||
      (s.display_name || '').toLowerCase().includes(kw) ||
      (s.when_to_use || '').toLowerCase().includes(kw) ||
      (s.scene_binding || '').toLowerCase().includes(kw)
    )
  })
})

async function loadSkills() {
  loading.value = true
  try {
    const res = await adminApi.listSkills()
    skills.value = res.items || []
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载 Skills 失败')
  } finally {
    loading.value = false
  }
}

async function handleSyncDisk() {
  syncing.value = true
  try {
    const res = await adminApi.syncDiskSkills(true)
    ElMessage.success(
      res.synced_count > 0
        ? `热扫描完成：已同步 ${res.synced_count} 个磁盘 SKILL.md（${(res.synced_codes || []).join(', ')}）并自动挂载`
        : '未在 skills/ 目录发现新的 SKILL.md 文件',
    )
    await loadSkills()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '磁盘热扫描失败')
  } finally {
    syncing.value = false
  }
}

function openImportModal() {
  Object.assign(importModal, {
    visible: true,
    url: '',
    raw_markdown: '',
    file_name: '',
    auto_mount_research: true,
  })
}

async function handlePickSkillMdFile(ev: Event) {
  const input = ev.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  importModal.file_name = file.name
  importModal.raw_markdown = await file.text()
  input.value = ''
}

async function submitImportSkill() {
  if (!importModal.url.trim() && !importModal.raw_markdown.trim()) {
    ElMessage.warning('请粘贴 GitHub SKILL.md 链接或选择本地 .md 文件')
    return
  }
  importing.value = true
  try {
    const res = await adminApi.importSkillURL({
      url: importModal.url.trim(),
      raw_markdown: importModal.raw_markdown.trim(),
      file_name: importModal.file_name,
      auto_mount_research: importModal.auto_mount_research,
    })
    ElMessage.success(`导入成功并已热落盘 ${res.saved_path}（当前共 ${res.synced_count} 项磁盘技能）`)
    importModal.visible = false
    await loadSkills()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '导入 SKILL.md 失败')
  } finally {
    importing.value = false
  }
}

function openCreateSkill() {
  Object.assign(skillModal, {
    visible: true,
    id: 0,
    code: '',
    display_name: '',
    category: '学科扩展包',
    when_to_use: '',
    skill_md: '# custom.skill\n## 步骤\n1. 读取当前稿件上下文与已入库精读矩阵。\n2. 严格按学科规范输出结构化建议。\n## 禁止\n- 严禁编造未入库参考文献或虚构实验数值。',
    allowed_tools: '',
    discipline_tags: 'all',
    scene_binding: '',
    version: '1.0.0',
    is_enabled: true,
    auto_mount_agent: 'research_agent',
  })
}

function openEditSkill(s: any) {
  Object.assign(skillModal, {
    visible: true,
    id: s.id,
    code: s.code,
    display_name: s.display_name,
    category: s.category || '通用',
    when_to_use: s.when_to_use || '',
    skill_md: s.skill_md || '',
    allowed_tools: s.allowed_tools || '',
    discipline_tags: s.discipline_tags || 'all',
    scene_binding: s.scene_binding || '',
    version: s.version || '1.0.0',
    is_enabled: !!s.is_enabled,
    auto_mount_agent: '',
  })
}

async function submitSkill() {
  if (!skillModal.code.trim() || !skillModal.display_name.trim()) {
    ElMessage.warning('请填写 Skill 编码和名称')
    return
  }
  try {
    await adminApi.saveSkill({
      id: skillModal.id,
      code: skillModal.code.trim(),
      display_name: skillModal.display_name.trim(),
      category: skillModal.category.trim(),
      when_to_use: skillModal.when_to_use.trim(),
      skill_md: skillModal.skill_md,
      allowed_tools: skillModal.allowed_tools.trim(),
      discipline_tags: skillModal.discipline_tags.trim(),
      scene_binding: skillModal.scene_binding,
      version: skillModal.version.trim(),
      is_enabled: skillModal.is_enabled,
      auto_mount_agent: skillModal.id === 0 ? skillModal.auto_mount_agent : '',
    })
    ElMessage.success(skillModal.id ? 'SKILL.md 已热更新（零重启即时生效）' : '新 Skill 已热注册')
    skillModal.visible = false
    await loadSkills()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存 Skill 失败')
  }
}

async function toggleSkillEnabled(s: any) {
  const next = !s.is_enabled
  try {
    await adminApi.saveSkill({
      id: s.id,
      code: s.code,
      display_name: s.display_name,
      category: s.category,
      when_to_use: s.when_to_use,
      skill_md: s.skill_md,
      allowed_tools: s.allowed_tools,
      discipline_tags: s.discipline_tags,
      scene_binding: s.scene_binding,
      version: s.version,
      is_enabled: next,
    })
    s.is_enabled = next
    ElMessage.success(next ? `已热启用 ${s.code}` : `已热停用 ${s.code}`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '操作失败')
  }
}

async function removeSkill(s: any) {
  try {
    await ElMessageBox.confirm(`确认删除 Skill「${s.display_name} (${s.code})」吗？`, '删除 Skill', {
      type: 'warning',
    })
    await adminApi.deleteSkill(s.id)
    ElMessage.success('已删除 Skill')
    await loadSkills()
  } catch (e) {
    if (e !== 'cancel') ElMessage.error(e instanceof Error ? e.message : '删除失败')
  }
}

onMounted(() => void loadSkills())
defineExpose({ reload: loadSkills })
</script>

<template>
  <div class="skills-panel" v-loading="loading">
    <div class="panel-card">
      <div class="panel-head">
        <div>
          <h3>Skills 技能热加载中心（三层渐进加载 · SKILL.md 实时生效）</h3>
          <p class="panel-sub">
            第 1 层仅加载「名称 + 何时使用」进目录；第 2 层仅在任务命中时装载完整 SKILL.md；可直接在线编辑或从磁盘 <code>skills/**/SKILL.md</code> 一键热扫描。
          </p>
        </div>
        <div class="head-actions">
          <el-button type="primary" plain @click="openImportModal">🌐 URL / 上传 .md 导入</el-button>
          <el-button :loading="syncing" type="success" plain @click="handleSyncDisk">
            🔄 从磁盘热扫描 SKILL.md
          </el-button>
          <el-button type="primary" @click="openCreateSkill">+ 新建 Skill</el-button>
        </div>
      </div>

      <div class="filter-bar">
        <div class="cat-chips">
          <button
            v-for="cat in categories"
            :key="cat"
            type="button"
            class="cat-chip"
            :class="{ active: selectedCategory === cat }"
            @click="selectedCategory = cat"
          >
            {{ cat === 'all' ? `全部 (${skills.length})` : cat }}
          </button>
        </div>
        <el-input
          v-model="keyword"
          placeholder="搜索编码 / 名称 / 绑定场景..."
          clearable
          style="width: 250px"
        />
      </div>

      <el-table :data="filteredSkills" stripe size="small">
        <el-table-column label="Skill 编码与名称" min-width="220">
          <template #default="{ row }">
            <div class="sk-title-cell">
              <strong>{{ row.display_name }}</strong>
              <div class="sk-sub-row">
                <code>{{ row.code }}</code>
                <span class="ver-tag">v{{ row.version }}</span>
                <span v-if="row.source_path" class="disk-tag" :title="row.source_path">磁盘 SKILL.md</span>
              </div>
            </div>
          </template>
        </el-table-column>
        <el-table-column prop="category" label="分类" width="110" />
        <el-table-column prop="when_to_use" label="第 1 层：何时使用" min-width="240" show-overflow-tooltip />
        <el-table-column label="绑定场景 / 工具" width="170">
          <template #default="{ row }">
            <div class="bind-cell">
              <el-tag v-if="row.scene_binding" size="small" type="primary" effect="plain">
                {{ row.scene_binding }}
              </el-tag>
              <span v-if="row.allowed_tools" class="tools-txt">{{ row.allowed_tools }}</span>
              <span v-if="!row.scene_binding && !row.allowed_tools" style="color: #94a3b8">-</span>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="已挂载 Agent" width="160">
          <template #default="{ row }">
            <div class="agent-chips">
              <el-tag
                v-for="ac in row.mounted_agents || []"
                :key="ac"
                size="small"
                :type="ac === 'verifier_agent' ? 'warning' : 'success'"
                effect="plain"
              >
                {{ ac }}
              </el-tag>
              <span v-if="!(row.mounted_agents || []).length" style="font-size: 12px; color: #94a3b8">未挂载</span>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="热启停" width="85">
          <template #default="{ row }">
            <el-switch :model-value="row.is_enabled" size="small" @change="toggleSkillEnabled(row)" />
          </template>
        </el-table-column>
        <el-table-column label="操作" width="150" fixed="right">
          <template #default="{ row }">
            <el-button size="small" type="primary" link @click="openEditSkill(row)">编辑 SKILL.md</el-button>
            <el-button size="small" type="danger" link @click="removeSkill(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 弹窗：新建 / 编辑 SKILL.md -->
    <el-dialog
      v-model="skillModal.visible"
      :title="skillModal.id ? `编辑 SKILL.md · ${skillModal.code}` : '新建热插拔 Skill'"
      width="780px"
    >
      <div class="modal-form">
        <div class="layer-badge">第 1 层 · 目录元数据（始终加载，尽量精简）</div>
        <div class="field-row">
          <label class="field-item">
            <span>Skill 编码 (如 discipline.econ_did)</span>
            <el-input v-model="skillModal.code" :disabled="skillModal.id > 0" placeholder="唯一技能键" />
          </label>
          <label class="field-item">
            <span>小白友好名称</span>
            <el-input v-model="skillModal.display_name" placeholder="例如：经管 DID 双重差分稳健性检验" />
          </label>
        </div>
        <div class="field-row-3">
          <label class="field-item">
            <span>分类</span>
            <el-input v-model="skillModal.category" placeholder="如 学科扩展包" />
          </label>
          <label class="field-item">
            <span>适用学科标签</span>
            <el-input v-model="skillModal.discipline_tags" placeholder="all 或 cs,med,econ" />
          </label>
          <label class="field-item">
            <span>版本号</span>
            <el-input v-model="skillModal.version" placeholder="1.0.0" />
          </label>
        </div>
        <label class="field-item">
          <span>何时使用（第 1 层目录摘要）</span>
          <el-input v-model="skillModal.when_to_use" placeholder="一句话告诉 Agent 什么时候该激活此 Skill" />
        </label>

        <div class="layer-badge">第 2 层 · 完整 SKILL.md 指令（仅选中时按需加载）</div>
        <el-input
          v-model="skillModal.skill_md"
          type="textarea"
          :rows="9"
          placeholder="使用 Markdown 编写步骤、规范与禁止事项..."
          style="font-family: ui-monospace, SFMono-Regular, Menlo, monospace"
        />

        <div class="layer-badge">第 3 层 · 工具权限与工作台场景绑定</div>
        <div class="field-row">
          <label class="field-item">
            <span>允许调用的工具（逗号分隔）</span>
            <el-input v-model="skillModal.allowed_tools" placeholder="tool.lit_search,tool.pdf_parse,tool.sandbox,tool.export,tool.verify" />
          </label>
          <label class="field-item">
            <span>绑定学生工作台场景（实时生效）</span>
            <el-select v-model="skillModal.scene_binding" style="width: 100%">
              <el-option v-for="o in sceneOptions" :key="o.value" :label="o.label" :value="o.value" />
            </el-select>
          </label>
        </div>
        <label v-if="!skillModal.id" class="field-item">
          <span>创建后自动挂载到</span>
          <el-select v-model="skillModal.auto_mount_agent" style="width: 280px">
            <el-option label="主科研 Agent (research_agent)" value="research_agent" />
            <el-option label="独立只读核对 Agent (verifier_agent)" value="verifier_agent" />
            <el-option label="暂不自动挂载（稍后手工勾选）" value="" />
          </el-select>
        </label>
      </div>
      <template #footer>
        <el-button @click="skillModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitSkill">热保存（零重启生效）</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：从 GitHub URL 或本地 .md 文件一键热导入 SKILL.md -->
    <el-dialog v-model="importModal.visible" title="从 GitHub URL / 本地 .md 热导入 SKILL.md" width="640px">
      <div class="modal-form">
        <p style="margin: 0; font-size: 12.5px; color: #64748b">
          兼容 Claude Code / ARIS / Claude Scientific Skills 标准 SKILL.md（含 YAML frontmatter）。导入后自动持久化到服务器 <code>skills/</code> 目录并热加载入库。
        </p>
        <label class="field-item">
          <span>方式一：粘贴 GitHub URL（支持 blob 或 raw 链接）</span>
          <el-input v-model="importModal.url" placeholder="https://github.com/.../blob/main/skills/xxx/SKILL.md" clearable />
        </label>
        <label class="field-item">
          <span>方式二：上传本地 .md 文件（或直接粘贴 SKILL.md 原文）</span>
          <div style="display: flex; gap: 10px; align-items: center; margin-bottom: 6px">
            <input type="file" accept=".md,.txt" @change="handlePickSkillMdFile" />
            <span v-if="importModal.file_name" style="font-size: 12px; color: #4f46e5">已读取：{{ importModal.file_name }}</span>
          </div>
          <el-input v-model="importModal.raw_markdown" type="textarea" :rows="6" placeholder="---\ncode: discipline.econ_did\ndisplay_name: 经管 DID 双重差分\n---" />
        </label>
        <label style="display: flex; align-items: center; gap: 8px; font-size: 13px">
          <el-switch v-model="importModal.auto_mount_research" />
          <span>导入后自动挂载到「主科研 Agent」</span>
        </label>
      </div>
      <template #footer>
        <el-button @click="importModal.visible = false">取消</el-button>
        <el-button type="primary" :loading="importing" @click="submitImportSkill">立即热导入</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
.skills-panel {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.panel-card {
  background: #ffffff;
  border-radius: 16px;
  padding: 20px;
  box-shadow: 0 4px 20px rgba(79, 70, 229, 0.05);
  border: 1px solid #ede9fe;
}

.panel-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.panel-head h3 {
  margin: 0;
  font-size: 16px;
  color: #1e1b4b;
}

.panel-sub {
  margin: 4px 0 0;
  font-size: 12.5px;
  color: #64748b;
}

.head-actions {
  display: flex;
  gap: 8px;
}

.filter-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
  flex-wrap: wrap;
}

.cat-chips {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}

.cat-chip {
  border: 1px solid #e0e7ff;
  background: #f5f3ff;
  color: #4338ca;
  border-radius: 999px;
  padding: 5px 12px;
  font-size: 12px;
  cursor: pointer;
  transition: all 0.15s;
}

.cat-chip.active {
  background: linear-gradient(135deg, #4f46e5, #6366f1);
  color: #ffffff;
  border-color: transparent;
}

.sk-title-cell {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.sk-sub-row {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.sk-sub-row code {
  font-size: 11px;
  background: #ede9fe;
  color: #4f46e5;
  padding: 1px 6px;
  border-radius: 4px;
}

.ver-tag {
  font-size: 11px;
  color: #64748b;
}

.disk-tag {
  font-size: 10.5px;
  background: #dcfce7;
  color: #15803d;
  padding: 1px 6px;
  border-radius: 999px;
}

.bind-cell {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.tools-txt {
  font-size: 11px;
  color: #64748b;
  word-break: break-all;
}

.agent-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.modal-form {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.layer-badge {
  font-size: 12px;
  font-weight: 700;
  color: #4338ca;
  background: #eef2ff;
  border-left: 3px solid #6366f1;
  padding: 5px 10px;
  border-radius: 6px;
}

.field-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}

.field-row-3 {
  display: grid;
  grid-template-columns: 1fr 1fr 120px;
  gap: 12px;
}

.field-item {
  display: flex;
  flex-direction: column;
  gap: 5px;
  font-size: 13px;
  color: #334155;
}
</style>
