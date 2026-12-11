<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'

const loading = ref(false)
const agents = ref<any[]>([])
const skills = ref<any[]>([])
const llmModels = ref<any[]>([])
const agentRuns = ref<any[]>([])
const heterogeneity = ref<any>(null)

const agentModal = reactive({
  visible: false,
  id: 0,
  code: '',
  name: '',
  role_type: 'specialist',
  description: '',
  model_config_id: 0,
  access_mode: 'read_write',
  temperature: 0.3,
  max_tokens: 2400,
  system_prompt: '',
  is_enabled: true,
})

const mountModal = reactive({
  visible: false,
  agent: null as any,
  selectedIds: [] as number[],
  saving: false,
})

const testModal = reactive({
  visible: false,
  agent: null as any,
  skill_code: '',
  input: '请按当前 SKILL.md 规则审查以下论断：本文提出的检索方法彻底解决了大模型学术幻觉问题，无需额外核查。',
  extra_context: '当前已入库文献键：[@vaswani2017attention], [@lewis2020rag]',
  running: false,
  result: null as any,
})

const skillsByCategory = computed(() => {
  const map: Record<string, any[]> = {}
  for (const s of skills.value) {
    const cat = s.category || '其他'
    if (!map[cat]) map[cat] = []
    map[cat].push(s)
  }
  return Object.entries(map)
})

function fmtTime(t?: string) {
  if (!t) return '-'
  return t.replace('T', ' ').replace(/\.\d+.*$/, '').replace('Z', '')
}

function roleLabel(role: string) {
  if (role === 'primary_research') return '主科研 Agent'
  if (role === 'readonly_verifier') return '独立只读核对 Agent'
  return '扩展专职 Agent'
}

async function loadAll() {
  loading.value = true
  try {
    const [aRes, sRes, mRes, rRes] = await Promise.all([
      adminApi.listAgents(),
      adminApi.listSkills(),
      adminApi.listLLMModels(),
      adminApi.listAgentRuns(),
    ])
    agents.value = aRes.items || []
    heterogeneity.value = aRes.heterogeneity || null
    skills.value = sRes.items || []
    llmModels.value = mRes.items || []
    agentRuns.value = rRes.items || []
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载 Agent 数据失败')
  } finally {
    loading.value = false
  }
}

function openCreateAgent() {
  Object.assign(agentModal, {
    visible: true,
    id: 0,
    code: '',
    name: '',
    role_type: 'specialist',
    description: '',
    model_config_id: 0,
    access_mode: 'read_write',
    temperature: 0.3,
    max_tokens: 2400,
    system_prompt: '你是 AIRS 学术专职 Agent，请严格按已挂载 SKILL.md 步骤执行任务，严禁虚构参考文献或实验数值。',
    is_enabled: true,
  })
}

function openEditAgent(a: any) {
  Object.assign(agentModal, {
    visible: true,
    id: a.id,
    code: a.code,
    name: a.name,
    role_type: a.role_type || 'specialist',
    description: a.description || '',
    model_config_id: Number(a.model_config_id || 0),
    access_mode: a.access_mode || 'read_write',
    temperature: Number(a.temperature || 0.3),
    max_tokens: Number(a.max_tokens || 2400),
    system_prompt: a.system_prompt || '',
    is_enabled: !!a.is_enabled,
  })
}

async function submitAgent() {
  if (!agentModal.code.trim() || !agentModal.name.trim()) {
    ElMessage.warning('请填写 Agent 唯一编码与名称')
    return
  }
  try {
    await adminApi.saveAgent({
      id: agentModal.id,
      code: agentModal.code.trim(),
      name: agentModal.name.trim(),
      role_type: agentModal.role_type,
      description: agentModal.description.trim(),
      model_config_id: agentModal.model_config_id,
      access_mode: agentModal.access_mode,
      temperature: agentModal.temperature,
      max_tokens: agentModal.max_tokens,
      system_prompt: agentModal.system_prompt,
      is_enabled: agentModal.is_enabled,
    })
    ElMessage.success(agentModal.id ? 'Agent 配置已热更新（零重启生效）' : '新 Agent 已注册')
    agentModal.visible = false
    await loadAll()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  }
}

async function quickSwapModel(a: any, modelId: number) {
  try {
    const res = await adminApi.saveAgent({
      id: a.id,
      code: a.code,
      name: a.name,
      role_type: a.role_type,
      description: a.description,
      model_config_id: modelId,
      access_mode: a.access_mode,
      temperature: a.temperature,
      max_tokens: a.max_tokens,
      system_prompt: a.system_prompt,
      is_enabled: a.is_enabled,
    })
    heterogeneity.value = res.heterogeneity
    ElMessage.success(`已为「${a.name}」热切换底层模型`)
    await loadAll()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '切换模型失败')
  }
}

async function quickToggleEnabled(a: any) {
  const next = !a.is_enabled
  try {
    await adminApi.saveAgent({
      id: a.id,
      code: a.code,
      name: a.name,
      role_type: a.role_type,
      description: a.description,
      model_config_id: a.model_config_id,
      access_mode: a.access_mode,
      temperature: a.temperature,
      max_tokens: a.max_tokens,
      system_prompt: a.system_prompt,
      is_enabled: next,
    })
    a.is_enabled = next
    ElMessage.success(next ? `已启用 ${a.name}` : `已停用 ${a.name}`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '操作失败')
  }
}

async function removeAgent(a: any) {
  try {
    await ElMessageBox.confirm(`确认删除专职 Agent「${a.name}」及其 Skill 挂载关系吗？`, '删除 Agent', {
      type: 'warning',
    })
    await adminApi.deleteAgent(a.id)
    ElMessage.success('已删除 Agent')
    await loadAll()
  } catch (e) {
    if (e !== 'cancel') ElMessage.error(e instanceof Error ? e.message : '删除失败')
  }
}

function openMountModal(a: any) {
  mountModal.agent = a
  mountModal.selectedIds = [...(a.mounted_skill_ids || [])]
  mountModal.visible = true
}

function toggleSkillSelection(skillId: number) {
  const idx = mountModal.selectedIds.indexOf(skillId)
  if (idx >= 0) {
    mountModal.selectedIds.splice(idx, 1)
  } else {
    mountModal.selectedIds.push(skillId)
  }
}

async function submitMountSkills() {
  if (!mountModal.agent) return
  mountModal.saving = true
  try {
    await adminApi.updateAgentSkills(mountModal.agent.id, mountModal.selectedIds)
    ElMessage.success(`已热更新「${mountModal.agent.name}」挂载技能（共 ${mountModal.selectedIds.length} 项）`)
    mountModal.visible = false
    await loadAll()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存挂载失败')
  } finally {
    mountModal.saving = false
  }
}

function openTestModal(a: any) {
  testModal.agent = a
  const firstSkill = (a.mounted_skills || []).find((s: any) => s.is_enabled)
  testModal.skill_code = firstSkill ? firstSkill.code : ''
  testModal.result = null
  testModal.visible = true
}

async function runAgentTest() {
  if (!testModal.agent || !testModal.skill_code) {
    ElMessage.warning('请先选择一个已挂载的 Skill')
    return
  }
  testModal.running = true
  testModal.result = null
  try {
    testModal.result = await adminApi.testAgentSkill(testModal.agent.id, {
      skill_code: testModal.skill_code,
      input: testModal.input,
      extra_context: testModal.extra_context,
    })
    ElMessage.success('热插拔三层渐进加载试跑完成')
    const rRes = await adminApi.listAgentRuns()
    agentRuns.value = rRes.items || []
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '试跑失败')
  } finally {
    testModal.running = false
  }
}

onMounted(() => void loadAll())
defineExpose({ reload: loadAll })
</script>

<template>
  <div class="agents-panel" v-loading="loading">
    <!-- 异构双模型架构横幅 -->
    <div
      v-if="heterogeneity"
      class="hetero-banner"
      :class="{ ok: heterogeneity.is_heterogeneous }"
    >
      <div class="hetero-left">
        <div class="hetero-title">
          <span class="hetero-dot" :class="{ ok: heterogeneity.is_heterogeneous }" />
          <span>4 层热插拔架构 · 异构双模型核对状态</span>
          <el-tag :type="heterogeneity.is_heterogeneous ? 'success' : 'warning'" size="small" effect="plain">
            {{ heterogeneity.is_heterogeneous ? '已实现异构双模型' : '待分离双模型' }}
          </el-tag>
        </div>
        <p class="hetero-desc">{{ heterogeneity.message }}</p>
      </div>
      <div class="hetero-right">
        <div class="hetero-chip">
          <span class="chip-k">主科研 Agent 模型</span>
          <strong class="chip-v">{{ heterogeneity.research_model_name }}</strong>
        </div>
        <div class="hetero-chip">
          <span class="chip-k">独立只读核对模型</span>
          <strong class="chip-v">{{ heterogeneity.verifier_model_name }}</strong>
        </div>
      </div>
    </div>

    <!-- 操作栏 -->
    <div class="panel-card">
      <div class="panel-head">
        <div>
          <h3>热插拔 Agent 注册表（零重启切换模型与挂载 Skills）</h3>
          <p class="panel-sub">
            遵循「1 个主科研 Agent + 1 个独立只读核对 Agent + 可扩展专职 Agent」架构，所有挂载变更实时生效。
          </p>
        </div>
        <div class="head-actions">
          <el-button @click="loadAll">刷新</el-button>
          <el-button type="primary" @click="openCreateAgent">+ 新增专职 Agent</el-button>
        </div>
      </div>

      <div class="agent-grid">
        <article
          v-for="a in agents"
          :key="a.id"
          class="agent-card"
          :class="{ verifier: a.access_mode === 'read_only', disabled: !a.is_enabled }"
        >
          <div class="agent-card-top">
            <div class="agent-title-wrap">
              <div class="agent-name-row">
                <h4>{{ a.name }}</h4>
                <code class="agent-code">{{ a.code }}</code>
              </div>
              <div class="agent-badges">
                <el-tag
                  size="small"
                  :type="a.role_type === 'primary_research' ? 'primary' : a.role_type === 'readonly_verifier' ? 'warning' : 'info'"
                >
                  {{ roleLabel(a.role_type) }}
                </el-tag>
                <el-tag size="small" :type="a.access_mode === 'read_only' ? 'danger' : 'success'" effect="plain">
                  {{ a.access_mode === 'read_only' ? '🔒 只读权限 (read_only)' : '✏️ 读写权限 (read_write)' }}
                </el-tag>
              </div>
            </div>
            <el-switch
              :model-value="a.is_enabled"
              inline-prompt
              active-text="启用"
              inactive-text="停用"
              @change="quickToggleEnabled(a)"
            />
          </div>

          <p class="agent-desc">{{ a.description || '暂无描述' }}</p>

          <div class="agent-model-row">
            <span class="field-lbl">绑定底层模型（热切换）</span>
            <el-select
              :model-value="Number(a.model_config_id || 0)"
              size="small"
              style="flex: 1"
              @change="(val: number) => quickSwapModel(a, val)"
            >
              <el-option :value="0" label="自动路由（默认活跃模型）" />
              <el-option
                v-for="m in llmModels"
                :key="m.id"
                :value="m.id"
                :label="`${m.label || m.model_name} (${m.provider_code} / ${m.model_name})`"
              />
            </el-select>
          </div>

          <div class="agent-meta-strip">
            <span>Temperature: <strong>{{ a.temperature }}</strong></span>
            <span>Max Tokens: <strong>{{ a.max_tokens }}</strong></span>
            <span>已挂载 Skills: <strong>{{ (a.mounted_skills || []).length }} 项</strong></span>
          </div>

          <div class="mounted-skills-box">
            <div class="mounted-label">第 1 层目录（已挂载 Skills）：</div>
            <div class="mounted-tags">
              <el-tag
                v-for="sk in (a.mounted_skills || []).slice(0, 10)"
                :key="sk.id"
                size="small"
                :type="sk.is_enabled ? 'info' : 'danger'"
                effect="plain"
              >
                {{ sk.code }} · {{ sk.display_name }}
              </el-tag>
              <span v-if="(a.mounted_skills || []).length > 10" class="more-chip">
                +{{ a.mounted_skills.length - 10 }} 项
              </span>
              <span v-if="!(a.mounted_skills || []).length" class="empty-tip">尚未挂载任何 Skill</span>
            </div>
          </div>

          <div class="agent-card-actions">
            <el-button size="small" type="primary" plain @click="openMountModal(a)">
              热插拔挂载 Skills ({{ (a.mounted_skills || []).length }})
            </el-button>
            <el-button size="small" type="success" plain @click="openTestModal(a)">
              在线试跑 (3层加载)
            </el-button>
            <el-button size="small" @click="openEditAgent(a)">编辑配置</el-button>
            <el-button
              v-if="a.code !== 'research_agent' && a.code !== 'verifier_agent'"
              size="small"
              type="danger"
              link
              @click="removeAgent(a)"
            >
              删除
            </el-button>
          </div>
        </article>
      </div>
    </div>

    <!-- Agent + Skill 执行追踪日志 -->
    <div class="panel-card">
      <div class="panel-head">
        <div>
          <h3>实时执行追踪（ai_agent_runs）</h3>
          <p class="panel-sub">涵盖学生端写作/修回/汇报自动调度与超管后台在线试跑记录，验证热插拔即刻生效。</p>
        </div>
        <el-button size="small" @click="loadAll">刷新追踪</el-button>
      </div>
      <el-table :data="agentRuns" stripe size="small">
        <el-table-column prop="id" label="ID" width="60" />
        <el-table-column prop="agent_code" label="Agent" width="145" />
        <el-table-column prop="skill_code" label="激活 Skill" width="160" />
        <el-table-column prop="model_name" label="实际模型" width="150" show-overflow-tooltip />
        <el-table-column label="第1层目录" width="95">
          <template #default="{ row }">{{ row.layer1_catalog_n }} 项</template>
        </el-table-column>
        <el-table-column label="模式" width="105">
          <template #default="{ row }">
            <el-tag :type="row.used_live_llm ? 'success' : 'info'" size="small">
              {{ row.used_live_llm ? '真大模型' : '本地兜底' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="latency_ms" label="耗时(ms)" width="90" />
        <el-table-column prop="input_preview" label="输入摘要" min-width="190" show-overflow-tooltip />
        <el-table-column label="时间" width="155">
          <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 弹窗：新增 / 编辑 Agent -->
    <el-dialog v-model="agentModal.visible" :title="agentModal.id ? '编辑 Agent 配置' : '新增热插拔专职 Agent'" width="620px">
      <div class="modal-form">
        <div class="field-row">
          <label class="field-item">
            <span>唯一编码 (code)</span>
            <el-input v-model="agentModal.code" :disabled="agentModal.id > 0" placeholder="如 grant_reviewer_agent" />
          </label>
          <label class="field-item">
            <span>展示名称</span>
            <el-input v-model="agentModal.name" placeholder="例如：国自然基金评审 Agent" />
          </label>
        </div>
        <div class="field-row">
          <label class="field-item">
            <span>角色定位</span>
            <el-select v-model="agentModal.role_type" style="width: 100%" :disabled="agentModal.code === 'research_agent' || agentModal.code === 'verifier_agent'">
              <el-option label="主科研 Agent (primary_research)" value="primary_research" />
              <el-option label="独立只读核对 (readonly_verifier)" value="readonly_verifier" />
              <el-option label="领域专职 Agent (specialist)" value="specialist" />
            </el-select>
          </label>
          <label class="field-item">
            <span>权限隔离模式</span>
            <el-select v-model="agentModal.access_mode" style="width: 100%" :disabled="agentModal.code === 'verifier_agent'">
              <el-option label="读写权限 (read_write)" value="read_write" />
              <el-option label="严格只读 (read_only)" value="read_only" />
            </el-select>
          </label>
        </div>
        <div class="field-row">
          <label class="field-item">
            <span>绑定底层模型</span>
            <el-select v-model="agentModal.model_config_id" style="width: 100%">
              <el-option :value="0" label="自动路由（默认活跃模型）" />
              <el-option
                v-for="m in llmModels"
                :key="m.id"
                :value="m.id"
                :label="`${m.label || m.model_name} (${m.model_name})`"
              />
            </el-select>
          </label>
          <label class="field-item">
            <span>Temperature / MaxTokens</span>
            <div style="display: flex; gap: 8px">
              <el-input-number v-model="agentModal.temperature" :min="0" :max="1.5" :step="0.05" style="width: 120px" />
              <el-input-number v-model="agentModal.max_tokens" :min="256" :max="32000" :step="256" style="flex: 1" />
            </div>
          </label>
        </div>
        <label class="field-item">
          <span>职能描述</span>
          <el-input v-model="agentModal.description" placeholder="说明该 Agent 的职责边界与适用场景" />
        </label>
        <label class="field-item">
          <span>System Prompt（基础人设与安全护栏）</span>
          <el-input v-model="agentModal.system_prompt" type="textarea" :rows="4" />
        </label>
      </div>
      <template #footer>
        <el-button @click="agentModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitAgent">热保存生效</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：热插拔挂载 / 卸载 Skills -->
    <el-dialog v-model="mountModal.visible" :title="`热插拔挂载 Skills · ${mountModal.agent?.name || ''}`" width="760px">
      <p class="modal-tip">
        勾选的 Skill 将即时挂载到该 Agent 的第 1 层技能目录，取消勾选即刻卸载，无需重启后端服务。
      </p>
      <div class="mount-groups">
        <div v-for="[cat, list] in skillsByCategory" :key="cat" class="mount-cat">
          <div class="mount-cat-title">{{ cat }}（{{ list.length }}）</div>
          <div class="mount-skill-grid">
            <label
              v-for="sk in list"
              :key="sk.id"
              class="mount-skill-item"
              :class="{ checked: mountModal.selectedIds.includes(sk.id) }"
            >
              <input
                type="checkbox"
                :checked="mountModal.selectedIds.includes(sk.id)"
                @change="toggleSkillSelection(sk.id)"
              />
              <div class="mount-skill-body">
                <div class="mount-skill-head">
                  <strong>{{ sk.display_name }}</strong>
                  <code>{{ sk.code }}</code>
                </div>
                <p>{{ sk.when_to_use }}</p>
              </div>
            </label>
          </div>
        </div>
      </div>
      <template #footer>
        <span style="float: left; font-size: 13px; color: #64748b">
          已选 {{ mountModal.selectedIds.length }} 项技能
        </span>
        <el-button @click="mountModal.visible = false">取消</el-button>
        <el-button type="primary" :loading="mountModal.saving" @click="submitMountSkills">
          保存挂载（即时生效）
        </el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：在线三层渐进加载试跑 -->
    <el-dialog v-model="testModal.visible" :title="`在线试跑 · ${testModal.agent?.name || ''}`" width="760px">
      <div class="modal-form">
        <label class="field-item">
          <span>选择要激活的已挂载 Skill（第 2 层按需加载 SKILL.md）</span>
          <el-select v-model="testModal.skill_code" style="width: 100%" placeholder="选择 Skill">
            <el-option
              v-for="sk in testModal.agent?.mounted_skills || []"
              :key="sk.code"
              :value="sk.code"
              :label="`${sk.code} · ${sk.display_name}`"
            />
          </el-select>
        </label>
        <label class="field-item">
          <span>测试任务输入</span>
          <el-input v-model="testModal.input" type="textarea" :rows="3" />
        </label>
        <label class="field-item">
          <span>第 3 层按需挂载上下文（可选，如精读矩阵键/实验指标）</span>
          <el-input v-model="testModal.extra_context" placeholder="例如：已入库文献键 [@vaswani2017attention]" />
        </label>
        <div>
          <el-button type="primary" :loading="testModal.running" @click="runAgentTest">
            ▶ 执行三层渐进加载试跑
          </el-button>
        </div>

        <div v-if="testModal.result" class="test-trace-box">
          <div class="trace-metrics">
            <el-tag type="primary" size="small">第 1 层目录：{{ testModal.result.layer1_catalog_count }} 项</el-tag>
            <el-tag type="warning" size="small">第 2 层按需加载：{{ testModal.result.layer2_skill_md_chars }} 字符</el-tag>
            <el-tag :type="testModal.result.used_live_llm ? 'success' : 'info'" size="small">
              {{ testModal.result.used_live_llm ? `真大模型：${testModal.result.model_name}` : '本地兜底引擎' }}
            </el-tag>
            <el-tag size="small" effect="plain">耗时 {{ testModal.result.latency_ms }} ms</el-tag>
          </div>
          <pre class="trace-output">{{ testModal.result.output }}</pre>
        </div>
      </div>
    </el-dialog>
  </div>
</template>

<style scoped>
.agents-panel {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.hetero-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 16px 20px;
  border-radius: 16px;
  background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%);
  border: 1px solid #fcd34d;
  flex-wrap: wrap;
}

.hetero-banner.ok {
  background: linear-gradient(135deg, #ecfdf5 0%, #eef2ff 100%);
  border-color: #a5b4fc;
}

.hetero-left {
  flex: 1;
  min-width: 240px;
}

.hetero-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 14px;
  font-weight: 700;
  color: #1e1b4b;
  flex-wrap: wrap;
}

.hetero-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  background: #f59e0b;
}

.hetero-dot.ok {
  background: #10b981;
}

.hetero-desc {
  margin: 4px 0 0;
  font-size: 12.5px;
  color: #475569;
}

.hetero-right {
  display: flex;
  gap: 12px;
  flex-wrap: wrap;
}

.hetero-chip {
  background: rgba(255, 255, 255, 0.85);
  border: 1px solid rgba(99, 102, 241, 0.18);
  border-radius: 12px;
  padding: 8px 12px;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.chip-k {
  font-size: 11px;
  color: #64748b;
}

.chip-v {
  font-size: 12.5px;
  color: #1e1b4b;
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
  margin-bottom: 16px;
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

.agent-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(430px, 1fr));
  gap: 16px;
}

.agent-card {
  border: 1px solid #e0e7ff;
  border-radius: 16px;
  padding: 18px;
  background: linear-gradient(180deg, #ffffff 0%, #faf8ff 100%);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.agent-card.verifier {
  border-color: #fde68a;
  background: linear-gradient(180deg, #ffffff 0%, #fffdf5 100%);
}

.agent-card.disabled {
  opacity: 0.65;
}

.agent-card-top {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}

.agent-name-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.agent-name-row h4 {
  margin: 0;
  font-size: 15.5px;
  color: #1e1b4b;
}

.agent-code {
  font-size: 11.5px;
  padding: 2px 7px;
  border-radius: 6px;
  background: #ede9fe;
  color: #4f46e5;
}

.agent-badges {
  display: flex;
  gap: 6px;
  margin-top: 6px;
  flex-wrap: wrap;
}

.agent-desc {
  margin: 0;
  font-size: 13px;
  color: #475569;
  line-height: 1.55;
}

.agent-model-row {
  display: flex;
  align-items: center;
  gap: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 8px 10px;
}

.field-lbl {
  font-size: 12px;
  color: #475569;
  white-space: nowrap;
  font-weight: 600;
}

.agent-meta-strip {
  display: flex;
  gap: 16px;
  font-size: 12px;
  color: #64748b;
}

.mounted-skills-box {
  background: #ffffff;
  border: 1px dashed #c7d2fe;
  border-radius: 12px;
  padding: 10px 12px;
}

.mounted-label {
  font-size: 12px;
  font-weight: 600;
  color: #4338ca;
  margin-bottom: 6px;
}

.mounted-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
}

.more-chip {
  font-size: 12px;
  color: #6366f1;
  font-weight: 600;
}

.empty-tip {
  font-size: 12px;
  color: #94a3b8;
}

.agent-card-actions {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
  padding-top: 4px;
}

.modal-form {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.field-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}

.field-item {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13px;
  color: #334155;
}

.modal-tip {
  margin: 0 0 12px;
  font-size: 13px;
  color: #64748b;
}

.mount-groups {
  max-height: 460px;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding-right: 4px;
}

.mount-cat-title {
  font-size: 13px;
  font-weight: 700;
  color: #312e81;
  margin-bottom: 8px;
}

.mount-skill-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.mount-skill-item {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 10px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  cursor: pointer;
  background: #ffffff;
  transition: border-color 0.15s, background 0.15s;
}

.mount-skill-item.checked {
  border-color: #6366f1;
  background: #eef2ff;
}

.mount-skill-body {
  min-width: 0;
}

.mount-skill-head {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  font-size: 12.5px;
  color: #1e293b;
}

.mount-skill-head code {
  font-size: 11px;
  color: #4f46e5;
  background: rgba(99, 102, 241, 0.1);
  padding: 1px 5px;
  border-radius: 4px;
}

.mount-skill-body p {
  margin: 4px 0 0;
  font-size: 11.5px;
  color: #64748b;
  line-height: 1.4;
}

.test-trace-box {
  background: #0f172a;
  color: #e2e8f0;
  border-radius: 12px;
  padding: 14px;
}

.trace-metrics {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}

.trace-output {
  margin: 0;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12.5px;
  line-height: 1.6;
  max-height: 280px;
  overflow-y: auto;
}
</style>
