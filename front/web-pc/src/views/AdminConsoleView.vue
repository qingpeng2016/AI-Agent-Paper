<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import {
  adminApi,
  setAdminToken,
  type AdminDashboardData,
  type AdminProfile,
} from '@/api/admin'
import AdminAgentsPanel from '@/components/admin/AdminAgentsPanel.vue'
import AdminSkillsPanel from '@/components/admin/AdminSkillsPanel.vue'
import AdminCommercialPanel from '@/components/admin/AdminCommercialPanel.vue'

type AdminTab =
  | 'dashboard'
  | 'commercial'
  | 'users'
  | 'manuscripts'
  | 'taxonomy'
  | 'templates'
  | 'agents'
  | 'skills'
  | 'llm'
  | 'engines'
  | 'settings'
  | 'admins'

const router = useRouter()
const activeTab = ref<AdminTab>('dashboard')
const loading = ref(false)
const adminInfo = ref<AdminProfile | null>(null)

const dashboard = ref<AdminDashboardData | null>(null)
const users = ref<any[]>([])
const userSearch = ref('')
const manuscripts = ref<any[]>([])
const auditReports = ref<any[]>([])
const disciplines = ref<any[]>([])
const venues = ref<any[]>([])
const templates = ref<any[]>([])
const llmModels = ref<any[]>([])
const llmRouting = ref<any[]>([])
const strategyRoutes = ref<any[]>([])
const llmLogs = ref<any[]>([])
const testingModelId = ref<number>(0)
const platforms = ref<any[]>([])
const botSchedules = ref<any[]>([])
const settings = ref<any[]>([])
const admins = ref<any[]>([])

const walletModal = reactive({
  visible: false,
  user: null as any,
  delta: 100,
  remark: '超管手工充值补贴',
})

const disciplineModal = reactive({
  visible: false,
  code: '',
  name: '',
  name_en: '',
  sort: 100,
})

const venueModal = reactive({
  visible: false,
  code: '',
  name: '',
  venue_type: 'conference',
  publisher: '',
  strategy_profile_key: 'venue/generic',
  sort: 100,
})

const templateModal = reactive({
  visible: false,
  code: '',
  name: '',
  category: 'thesis',
  citation_style: 'GB/T 7714',
  word_limit: 25000,
  rulesText: '正文宋体小四 1.5 倍行距\n参考文献执行 GB/T 7714-2015\n图下表上规范编号，避免悬空引用',
})

const modelModal = reactive({
  visible: false,
  id: 0,
  label: '',
  scope: 'platform_delegate',
  provider_code: 'openai',
  model_name: '',
  api_base_url: 'https://api.openai.com/v1',
  api_key: '',
  timeout_ms: 120000,
  status: 'active',
})

const adminModal = reactive({
  visible: false,
  username: '',
  password: '',
  nickname: '',
  role: 'operator',
})

const navGroups: Array<{
  label: string
  items: Array<{ id: AdminTab; title: string; subtitle: string }>
}> = [
  {
    label: '运营总览',
    items: [
      { id: 'dashboard', title: '总览看板', subtitle: '平台核心指标、活跃稿件与近期注册动态' },
      {
        id: 'commercial',
        title: '商业化与计费',
        subtitle: '订阅套餐、课题组年卡、微信/支付宝/Stripe 支付通道、按次定价与订单台账',
      },
    ],
  },
  {
    label: '用户与内容',
    items: [
      { id: 'users', title: '用户与额度', subtitle: '账号启停管理、钱包手工调额与稿件活跃统计' },
      { id: 'manuscripts', title: '稿件与核对', subtitle: '全站论文稿件监控与三门禁自动核对审计记录' },
    ],
  },
  {
    label: '学术知识库',
    items: [
      { id: 'taxonomy', title: '学科与期刊', subtitle: '维护学科分类、国际会议与期刊目标 Venue 池' },
      { id: 'templates', title: '格式规范模板', subtitle: '配置高校学位论文与顶会顶刊三门禁核对规范' },
    ],
  },
  {
    label: 'Agent 与 Skills 热插拔',
    items: [
      {
        id: 'agents',
        title: 'Agent 热插拔与挂载',
        subtitle: '主科研 Agent + 独立只读核对 Agent 异构双模型、Skills 挂载卸载与在线试跑',
      },
      {
        id: 'skills',
        title: 'Skills 技能热加载',
        subtitle: '三层渐进加载 SKILL.md 编辑、磁盘目录热扫描与学生端工作台场景绑定',
      },
    ],
  },
  {
    label: '平台引擎',
    items: [
      { id: 'llm', title: '模型与场景路由', subtitle: '大模型池（支持 DeepSeek/OpenAI/Anthropic/Ollama）、连通性测试与分场景路由' },
      { id: 'engines', title: '文献源与 Bot 调度', subtitle: 'OpenAlex/arXiv/Crossref 文献检索源与定时巡检任务' },
      { id: 'settings', title: '全局系统开关', subtitle: '注册开关、默认额度、审核门禁与运营参数' },
      { id: 'admins', title: '管理员账号', subtitle: '超管与运营子账号权限分配、启停管控' },
    ],
  },
]

const currentNavMeta = computed(() => {
  for (const g of navGroups) {
    const found = g.items.find((i) => i.id === activeTab.value)
    if (found) return found
  }
  return navGroups[0].items[0]
})

function fmtTime(t?: string) {
  if (!t) return '-'
  return t.replace('T', ' ').replace(/\.\d+.*$/, '').replace('Z', '')
}

async function loadTab(tab: AdminTab) {
  loading.value = true
  try {
    if (tab === 'dashboard') {
      dashboard.value = await adminApi.dashboard()
    } else if (tab === 'users') {
      const res = await adminApi.listUsers(userSearch.value)
      users.value = res.items || []
    } else if (tab === 'manuscripts') {
      const [m, a] = await Promise.all([adminApi.listManuscripts(), adminApi.listAuditReports()])
      manuscripts.value = m.items || []
      auditReports.value = a.items || []
    } else if (tab === 'taxonomy') {
      const [d, v] = await Promise.all([adminApi.listDisciplines(), adminApi.listVenues()])
      disciplines.value = d.items || []
      venues.value = v.items || []
    } else if (tab === 'templates') {
      const res = await adminApi.listFormatTemplates()
      templates.value = res.items || []
    } else if (tab === 'llm') {
      const [m, r, sr, l] = await Promise.all([
        adminApi.listLLMModels(),
        adminApi.listLLMRouting(),
        adminApi.listStrategyRoutes(),
        adminApi.listLLMLogs(),
      ])
      llmModels.value = m.items || []
      llmRouting.value = r.items || []
      strategyRoutes.value = sr.items || []
      llmLogs.value = l.items || []
    } else if (tab === 'agents' || tab === 'skills' || tab === 'commercial') {
      // Child panels handle their own live reload
    } else if (tab === 'engines') {
      const [p, b] = await Promise.all([
        adminApi.listLiteraturePlatforms(),
        adminApi.listBotSchedules(),
      ])
      platforms.value = p.items || []
      botSchedules.value = b.items || []
    } else if (tab === 'settings') {
      const res = await adminApi.listSettings()
      settings.value = res.items || []
    } else if (tab === 'admins') {
      const res = await adminApi.listAdmins()
      admins.value = res.items || []
    }
  } catch (e) {
    const msg = e instanceof Error ? e.message : '加载失败'
    ElMessage.error(msg)
    if (msg.includes('未登录') || msg.includes('失效') || msg.includes('401')) {
      setAdminToken('')
      void router.push('/admin/login')
    }
  } finally {
    loading.value = false
  }
}

watch(activeTab, (tab) => void loadTab(tab))

onMounted(async () => {
  try {
    adminInfo.value = await adminApi.me()
    await loadTab(activeTab.value)
  } catch {
    setAdminToken('')
    await router.push('/admin/login')
  }
})

async function toggleUserStatus(u: any) {
  const next = u.status === 'active' ? 'disabled' : 'active'
  try {
    await adminApi.updateUserStatus(u.id, next)
    u.status = next
    ElMessage.success(next === 'active' ? '已启用账号' : '已禁用账号')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '操作失败')
  }
}

function openWalletDialog(u: any) {
  walletModal.user = u
  walletModal.delta = 100
  walletModal.remark = '超管手工充值补贴'
  walletModal.visible = true
}

async function submitWalletAdjust() {
  if (!walletModal.user) return
  try {
    await adminApi.adjustUserWallet(walletModal.user.id, walletModal.delta, walletModal.remark)
    ElMessage.success('钱包余额已更新并写入流水')
    walletModal.visible = false
    await loadTab('users')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '更新失败')
  }
}

async function submitDiscipline() {
  if (!disciplineModal.code.trim() || !disciplineModal.name.trim()) {
    ElMessage.warning('请填写学科编码与中文名')
    return
  }
  try {
    await adminApi.saveDiscipline({
      code: disciplineModal.code.trim(),
      name: disciplineModal.name.trim(),
      name_en: disciplineModal.name_en.trim(),
      sort: disciplineModal.sort,
      status: 'active',
    })
    ElMessage.success('已新增学科')
    disciplineModal.visible = false
    disciplineModal.code = ''
    disciplineModal.name = ''
    disciplineModal.name_en = ''
    await loadTab('taxonomy')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '新增失败')
  }
}

async function submitVenue() {
  if (!venueModal.code.trim() || !venueModal.name.trim()) {
    ElMessage.warning('请填写编码与名称')
    return
  }
  try {
    await adminApi.saveVenue({
      code: venueModal.code.trim(),
      name: venueModal.name.trim(),
      venue_type: venueModal.venue_type,
      publisher: venueModal.publisher.trim(),
      strategy_profile_key: venueModal.strategy_profile_key.trim() || 'venue/generic',
      sort: venueModal.sort,
      status: 'active',
    })
    ElMessage.success('已新增会议/期刊')
    venueModal.visible = false
    venueModal.code = ''
    venueModal.name = ''
    await loadTab('taxonomy')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '新增失败')
  }
}

async function submitTemplate() {
  if (!templateModal.code.trim() || !templateModal.name.trim()) {
    ElMessage.warning('请填写模板编码与名称')
    return
  }
  const rules = templateModal.rulesText
    .split(/\n+/)
    .map((s) => s.trim())
    .filter(Boolean)
  try {
    await adminApi.saveFormatTemplate({
      code: templateModal.code.trim(),
      name: templateModal.name.trim(),
      category: templateModal.category,
      citation_style: templateModal.citation_style,
      word_limit: templateModal.word_limit,
      rules,
      status: 'active',
    })
    ElMessage.success('已创建格式规范模板（学生端立即可选）')
    templateModal.visible = false
    templateModal.code = ''
    templateModal.name = ''
    await loadTab('templates')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '创建失败')
  }
}

function openCreateModel() {
  Object.assign(modelModal, {
    visible: true,
    id: 0,
    label: '',
    scope: 'platform_delegate',
    provider_code: 'openai_compatible',
    model_name: '',
    api_base_url: 'https://api.deepseek.com/v1',
    api_key: '',
    timeout_ms: 120000,
    status: 'active',
  })
}

function openEditModel(row: any) {
  Object.assign(modelModal, {
    visible: true,
    id: row.id,
    label: row.label,
    scope: row.scope || 'platform_delegate',
    provider_code: row.provider_code || 'openai',
    model_name: row.model_name,
    api_base_url: row.api_base_url || '',
    api_key: '',
    timeout_ms: row.timeout_ms || 120000,
    status: row.status || 'active',
  })
}

async function submitModel() {
  if (!modelModal.label.trim() || !modelModal.model_name.trim()) {
    ElMessage.warning('请填写展示名与模型名')
    return
  }
  try {
    await adminApi.saveLLMModel({ ...modelModal })
    ElMessage.success(modelModal.id > 0 ? '模型配置已更新' : '已新增大模型路由配置')
    modelModal.visible = false
    await loadTab('llm')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  }
}

async function testModelConn(row: any) {
  testingModelId.value = row.id
  try {
    const res = await adminApi.testLLMModel(row.id)
    ElMessage.success(`连通成功！模型 ${res.model_name} · 延迟 ${res.latency_ms}ms · 回复：${res.reply}`)
    await loadTab('llm')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '连通性测试失败')
  } finally {
    testingModelId.value = 0
  }
}

async function deleteModel(row: any) {
  try {
    await adminApi.deleteLLMModel(row.id)
    ElMessage.success('已删除模型配置')
    await loadTab('llm')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '删除失败')
  }
}

async function saveRouting(r: any) {
  try {
    await adminApi.updateLLMRouting(r.scene_code, {
      model_config_id: Number(r.model_config_id) || 0,
      temperature: Number(r.temperature),
      max_tokens: Number(r.max_tokens),
      system_prompt: r.system_prompt,
      is_enabled: r.is_enabled,
    })
    ElMessage.success(`场景「${r.scene_name}」路由已保存生效`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存路由失败')
  }
}

async function saveStrategyRoute(row: any) {
  try {
    await adminApi.saveStrategyRoute({
      id: row.id,
      stage_code: row.stage_code,
      model_config_id: Number(row.model_config_id) || 0,
      priority: Number(row.priority) || 10,
      enabled: row.enabled,
    })
    ElMessage.success(`环节「${row.stage_code}」策略路由已热更新`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存策略路由失败')
  }
}

async function removeTemplate(id: number) {
  try {
    await adminApi.deleteFormatTemplate(id)
    ElMessage.success('已删除格式模板')
    await loadTab('templates')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '删除失败')
  }
}

async function handleUploadTemplateDocx(row: any, ev: Event) {
  const input = ev.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  try {
    await adminApi.uploadFormatTemplateDocx(row.id, file)
    ElMessage.success(`已为「${row.name}」绑定真实高校 Word 母版（学生导出将自动继承样式与页眉页脚）`)
    await loadTab('templates')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '上传母版失败')
  } finally {
    input.value = ''
  }
}

async function submitNewAdmin() {
  if (!adminModal.username.trim() || adminModal.password.length < 6) {
    ElMessage.warning('请填写管理员用户名（>=3位）与密码（>=6位）')
    return
  }
  try {
    await adminApi.createAdmin({
      username: adminModal.username.trim(),
      password: adminModal.password,
      nickname: adminModal.nickname.trim(),
      role: adminModal.role,
    })
    ElMessage.success('已创建管理员账号')
    adminModal.visible = false
    adminModal.username = ''
    adminModal.password = ''
    adminModal.nickname = ''
    await loadTab('admins')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '创建失败')
  }
}

async function toggleAdminStatus(row: any) {
  const next = row.status === 'active' ? 'disabled' : 'active'
  try {
    await adminApi.updateAdminStatus(row.id, next)
    row.status = next
    ElMessage.success(next === 'active' ? '已启用管理员' : '已禁用管理员')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '操作失败')
  }
}

async function savePlatform(p: any) {
  try {
    await adminApi.updateLiteraturePlatform(p.id, {
      base_url: p.base_url,
      sort: p.sort,
      default_selected: p.default_selected,
      status: p.status,
    })
    ElMessage.success(`文献源 ${p.name} 配置已保存`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  }
}

async function saveBotSchedule(b: any) {
  try {
    await adminApi.updateBotSchedule(b.id, {
      interval_seconds: b.interval_seconds,
      is_enabled: b.is_enabled,
      is_strategy_enabled: b.is_strategy_enabled,
    })
    ElMessage.success(`定时任务 ${b.task_name} 已更新`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  }
}

async function saveSetting(s: any) {
  try {
    await adminApi.updateSettings({ [s.setting_key]: String(s.setting_value ?? '') })
    ElMessage.success(`配置项 ${s.setting_key} 已生效`)
    await loadTab('settings')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  }
}

function logout() {
  setAdminToken('')
  ElMessage.success('已安全退出超管后台')
  void router.push('/admin/login')
}
</script>

<template>
  <div class="airs-admin-shell">
    <!-- 左侧紫色渐变导航栏（AIRS 品牌风格） -->
    <aside class="admin-sidebar">
      <div class="sidebar-brand">
        <div class="brand-logo">A</div>
        <div>
          <div class="brand-name">AIRS Admin</div>
          <div class="brand-sub">超管运营控制台</div>
        </div>
      </div>

      <nav class="sidebar-nav">
        <div v-for="group in navGroups" :key="group.label" class="nav-group">
          <div class="nav-group-label">{{ group.label }}</div>
          <button
            v-for="item in group.items"
            :key="item.id"
            type="button"
            class="nav-item"
            :class="{ active: activeTab === item.id }"
            @click="activeTab = item.id"
          >
            <span class="nav-dot" />
            <span>{{ item.title }}</span>
          </button>
        </div>
      </nav>

      <div class="sidebar-footer">
        <div class="admin-badge">
          <div class="admin-avatar">
            {{ (adminInfo?.nickname || adminInfo?.username || 'A').slice(0, 1).toUpperCase() }}
          </div>
          <div class="admin-meta">
            <div class="admin-name">{{ adminInfo?.nickname || adminInfo?.username || 'Super Admin' }}</div>
            <div class="admin-role">{{ adminInfo?.role || 'super_admin' }}</div>
          </div>
        </div>
        <div class="sidebar-footer-actions">
          <button type="button" class="footer-link-btn" @click="router.push('/workbench')">
            学生端工作台
          </button>
          <button type="button" class="footer-link-btn danger" @click="logout">退出登录</button>
        </div>
      </div>
    </aside>

    <!-- 主内容区（淡紫底色 + 16px 圆角白卡） -->
    <div class="admin-main">
      <header class="admin-topbar">
        <div>
          <h1 class="topbar-title">{{ currentNavMeta.title }}</h1>
          <p class="topbar-sub">{{ currentNavMeta.subtitle }}</p>
        </div>
        <div class="topbar-actions">
          <button type="button" class="btn-soft" :disabled="loading" @click="loadTab(activeTab)">
            {{ loading ? '刷新中…' : '刷新数据' }}
          </button>
        </div>
      </header>

      <main class="admin-content" v-loading="loading">
        <!-- 1. 总览看板 -->
        <section v-if="activeTab === 'dashboard' && dashboard" class="tab-section">
          <div class="kpi-grid">
            <div class="kpi-card">
              <div class="kpi-label">注册用户总数</div>
              <div class="kpi-value">{{ dashboard.kpi.users_total }}</div>
              <div class="kpi-foot">学生与导师账号</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">在研论文稿件</div>
              <div class="kpi-value">{{ dashboard.kpi.manuscripts_total }}</div>
              <div class="kpi-foot">图表资产 {{ dashboard.kpi.figures_total }} 张</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">文献库总量</div>
              <div class="kpi-value">{{ dashboard.kpi.literature_total }}</div>
              <div class="kpi-foot">三门禁核对 {{ dashboard.kpi.audit_reports_total }} 次</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">AI 模型累计调用</div>
              <div class="kpi-value">{{ dashboard.kpi.llm_calls_total }}</div>
              <div class="kpi-foot">Token {{ dashboard.kpi.llm_tokens_total.toLocaleString() }}</div>
            </div>
            <div class="kpi-card">
              <div class="kpi-label">审稿修回项</div>
              <div class="kpi-value">{{ dashboard.kpi.rebuttals_total }}</div>
              <div class="kpi-foot">组会/答辩汇报 {{ dashboard.kpi.course_reports }} 份</div>
            </div>
          </div>

          <div class="two-col">
            <div class="airs-card">
              <div class="card-head">
                <h3>近期注册用户</h3>
                <button type="button" class="link-btn" @click="activeTab = 'users'">查看全部</button>
              </div>
              <el-table :data="dashboard.recent_users" stripe size="small">
                <el-table-column prop="id" label="ID" width="60" />
                <el-table-column prop="email" label="邮箱" min-width="150" />
                <el-table-column prop="nickname" label="昵称" width="110" />
                <el-table-column label="余额" width="90">
                  <template #default="{ row }">¥{{ Number(row.wallet_balance || 0).toFixed(2) }}</template>
                </el-table-column>
                <el-table-column label="状态" width="80">
                  <template #default="{ row }">
                    <el-tag :type="row.status === 'active' ? 'success' : 'danger'" size="small">
                      {{ row.status === 'active' ? '正常' : '禁用' }}
                    </el-tag>
                  </template>
                </el-table-column>
              </el-table>
            </div>

            <div class="airs-card">
              <div class="card-head">
                <h3>近期活跃论文稿件</h3>
                <button type="button" class="link-btn" @click="activeTab = 'manuscripts'">查看全部</button>
              </div>
              <el-table :data="dashboard.recent_manuscripts" stripe size="small">
                <el-table-column prop="id" label="ID" width="60" />
                <el-table-column prop="title" label="标题" min-width="160" show-overflow-tooltip />
                <el-table-column prop="draft_word_count" label="字数" width="80" />
                <el-table-column prop="draft_status" label="写作态" width="100" />
              </el-table>
            </div>
          </div>
        </section>

        <!-- 1.5 商业化与计费 -->
        <section v-if="activeTab === 'commercial'" class="tab-section">
          <AdminCommercialPanel />
        </section>

        <!-- 2. 用户与额度 -->
        <section v-if="activeTab === 'users'" class="tab-section">
          <div class="airs-card">
            <div class="card-head">
              <h3>平台用户与钱包额度管理</h3>
              <div class="inline-actions">
                <el-input
                  v-model="userSearch"
                  placeholder="搜索邮箱 / 昵称 / 手机号"
                  clearable
                  style="width: 240px"
                  @keyup.enter="loadTab('users')"
                />
                <button type="button" class="btn-primary-pill" @click="loadTab('users')">搜索</button>
              </div>
            </div>

            <el-table :data="users" stripe>
              <el-table-column prop="id" label="ID" width="66" />
              <el-table-column prop="email" label="邮箱" min-width="180" />
              <el-table-column prop="nickname" label="昵称" width="130" />
              <el-table-column label="钱包余额" width="115">
                <template #default="{ row }">
                  <strong style="color: #4f46e5">¥{{ Number(row.wallet_balance || 0).toFixed(2) }}</strong>
                </template>
              </el-table-column>
              <el-table-column label="返利余额" width="105">
                <template #default="{ row }">¥{{ Number(row.commission_balance || 0).toFixed(2) }}</template>
              </el-table-column>
              <el-table-column prop="manuscript_count" label="稿件数" width="84" />
              <el-table-column label="状态" width="90">
                <template #default="{ row }">
                  <el-tag :type="row.status === 'active' ? 'success' : 'danger'" size="small">
                    {{ row.status === 'active' ? '正常' : '禁用' }}
                  </el-tag>
                </template>
              </el-table-column>
              <el-table-column label="注册时间" width="168">
                <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
              </el-table-column>
              <el-table-column label="操作" width="170" fixed="right">
                <template #default="{ row }">
                  <el-button size="small" type="primary" link @click="openWalletDialog(row)">
                    手工调额
                  </el-button>
                  <el-button
                    size="small"
                    :type="row.status === 'active' ? 'danger' : 'success'"
                    link
                    @click="toggleUserStatus(row)"
                  >
                    {{ row.status === 'active' ? '禁用' : '启用' }}
                  </el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>
        </section>

        <!-- 3. 稿件与核对 -->
        <section v-if="activeTab === 'manuscripts'" class="tab-section">
          <div class="airs-card">
            <div class="card-head">
              <h3>全站论文稿件列表</h3>
              <span class="muted-tag">共 {{ manuscripts.length }} 篇</span>
            </div>
            <el-table :data="manuscripts" stripe>
              <el-table-column prop="id" label="ID" width="68" />
              <el-table-column prop="title" label="稿件标题" min-width="240" show-overflow-tooltip />
              <el-table-column prop="user_email" label="作者账号" width="170" />
              <el-table-column prop="language" label="语种" width="76" />
              <el-table-column prop="draft_word_count" label="字数" width="88" />
              <el-table-column prop="draft_status" label="写作状态" width="110">
                <template #default="{ row }">
                  <el-tag size="small" effect="plain">{{ row.draft_status }}</el-tag>
                </template>
              </el-table-column>
              <el-table-column prop="submission_status" label="投稿状态" width="110" />
              <el-table-column label="最后更新" width="168">
                <template #default="{ row }">{{ fmtTime(row.updated_at) }}</template>
              </el-table-column>
            </el-table>
          </div>

          <div class="airs-card">
            <div class="card-head">
              <h3>三门禁自动核对审计记录</h3>
              <span class="muted-tag">共 {{ auditReports.length }} 次核对</span>
            </div>
            <el-table :data="auditReports" stripe empty-text="暂无核对报告（在学生端论文写作运行三门禁核对后即展示）">
              <el-table-column prop="id" label="ID" width="66" />
              <el-table-column prop="manuscript_title" label="稿件" min-width="190" show-overflow-tooltip />
              <el-table-column prop="user_email" label="用户" width="150" />
              <el-table-column prop="template_code" label="依据模板" width="140" />
              <el-table-column label="三门禁结果" width="210">
                <template #default="{ row }">
                  <el-tag :type="row.citation_passed ? 'success' : 'danger'" size="small" style="margin-right: 4px">
                    引用
                  </el-tag>
                  <el-tag :type="row.claim_passed ? 'success' : 'danger'" size="small" style="margin-right: 4px">
                    论断
                  </el-tag>
                  <el-tag :type="row.format_passed ? 'success' : 'danger'" size="small">格式</el-tag>
                </template>
              </el-table-column>
              <el-table-column label="综合分" width="86">
                <template #default="{ row }">
                  <el-tag :type="row.score >= 85 ? 'success' : 'warning'" size="small">{{ row.score }} 分</el-tag>
                </template>
              </el-table-column>
              <el-table-column prop="summary" label="摘要" min-width="200" show-overflow-tooltip />
              <el-table-column label="核对时间" width="160">
                <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
              </el-table-column>
            </el-table>
          </div>
        </section>

        <!-- 4. 学科与期刊 -->
        <section v-if="activeTab === 'taxonomy'" class="tab-section">
          <div class="two-col">
            <div class="airs-card">
              <div class="card-head">
                <h3>学科分类字典（paper_ref_discipline）</h3>
                <button type="button" class="btn-primary-pill" @click="disciplineModal.visible = true">
                  + 新增学科
                </button>
              </div>
              <el-table :data="disciplines" stripe size="small">
                <el-table-column prop="id" label="ID" width="60" />
                <el-table-column prop="code" label="编码" width="110" />
                <el-table-column prop="name" label="中文名" min-width="130" />
                <el-table-column prop="name_en" label="英文名" min-width="130" />
              </el-table>
            </div>

            <div class="airs-card">
              <div class="card-head">
                <h3>会议与期刊池（paper_ref_venue）</h3>
                <button type="button" class="btn-primary-pill" @click="venueModal.visible = true">
                  + 新增期刊/会议
                </button>
              </div>
              <el-table :data="venues" stripe size="small">
                <el-table-column prop="code" label="编码" width="100" />
                <el-table-column prop="name" label="名称" min-width="140" />
                <el-table-column prop="venue_type" label="类型" width="96" />
                <el-table-column prop="publisher" label="出版方" width="110" />
              </el-table>
            </div>
          </div>
        </section>

        <!-- 5. 格式规范模板 -->
        <section v-if="activeTab === 'templates'" class="tab-section">
          <div class="airs-card">
            <div class="card-head">
              <h3>论文格式与三门禁核对模板库（学生端实时同步）</h3>
              <button type="button" class="btn-primary-pill" @click="templateModal.visible = true">
                + 新增学校/期刊模板
              </button>
            </div>
            <el-table :data="templates" stripe>
              <el-table-column prop="code" label="编码" width="140" />
              <el-table-column prop="name" label="模板名称" min-width="220" />
              <el-table-column prop="category" label="类别" width="105" />
              <el-table-column prop="citation_style" label="引用标准" width="130" />
              <el-table-column prop="word_limit" label="建议字数" width="100" />
              <el-table-column prop="rules_json" label="规则清单(JSON)" min-width="200" show-overflow-tooltip />
              <el-table-column label="真实高校 Word 母版 (.docx)" width="210">
                <template #default="{ row }">
                  <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap">
                    <el-tag size="small" :type="row.template_docx_path ? 'success' : 'info'" effect="plain">
                      {{ row.template_docx_path ? '已绑定母版' : '默认标准排版' }}
                    </el-tag>
                    <label style="color: #4f46e5; font-size: 12px; cursor: pointer; font-weight: 600">
                      上传 .docx
                      <input type="file" accept=".docx" style="display: none" @change="(e) => handleUploadTemplateDocx(row, e)" />
                    </label>
                  </div>
                </template>
              </el-table-column>
              <el-table-column label="操作" width="80">
                <template #default="{ row }">
                  <el-button type="danger" size="small" link @click="removeTemplate(row.id)">删除</el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>
        </section>

        <!-- 5.5 Agent 热插拔与挂载 -->
        <section v-if="activeTab === 'agents'" class="tab-section">
          <AdminAgentsPanel />
        </section>

        <!-- 5.6 Skills 技能热加载 -->
        <section v-if="activeTab === 'skills'" class="tab-section">
          <AdminSkillsPanel />
        </section>

        <!-- 6. 模型、场景路由与调用日志 -->
        <section v-if="activeTab === 'llm'" class="tab-section">
          <div class="airs-card">
            <div class="card-head">
              <h3>平台大模型池配置（配置 Key 后学生端润色/Rebuttal/PPT/PDF解析自动切换真大模型）</h3>
              <button type="button" class="btn-primary-pill" @click="openCreateModel">
                + 新增模型端点
              </button>
            </div>
            <el-table :data="llmModels" stripe>
              <el-table-column prop="label" label="展示名称" min-width="140" />
              <el-table-column prop="provider_code" label="厂商" width="120" />
              <el-table-column prop="model_name" label="模型标识" min-width="140" />
              <el-table-column prop="api_base_url" label="API Base URL" min-width="190" show-overflow-tooltip />
              <el-table-column prop="api_key" label="密钥(脱敏)" width="115" />
              <el-table-column label="累计 Token" width="140">
                <template #default="{ row }">
                  In: {{ row.use_in_tokens }} / Out: {{ row.use_out_tokens }}
                </template>
              </el-table-column>
              <el-table-column label="状态" width="80">
                <template #default="{ row }">
                  <el-tag :type="row.status === 'active' ? 'success' : 'info'" size="small">
                    {{ row.status }}
                  </el-tag>
                </template>
              </el-table-column>
              <el-table-column label="操作" width="200" fixed="right">
                <template #default="{ row }">
                  <el-button
                    size="small"
                    type="success"
                    link
                    :loading="testingModelId === row.id"
                    @click="testModelConn(row)"
                  >
                    测试连通
                  </el-button>
                  <el-button size="small" type="primary" link @click="openEditModel(row)">编辑</el-button>
                  <el-button size="small" type="danger" link @click="deleteModel(row)">删除</el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>

          <div class="airs-card">
            <div class="card-head">
              <h3>AI 场景模型路由表（按业务场景绑定专属模型、温度与系统提示词）</h3>
            </div>
            <el-table :data="llmRouting" stripe>
              <el-table-column prop="scene_name" label="业务场景" min-width="190" />
              <el-table-column label="绑定模型" width="210">
                <template #default="{ row }">
                  <el-select v-model="row.model_config_id" size="small" style="width: 100%">
                    <el-option :value="0" label="自动选首个可用活跃模型" />
                    <el-option
                      v-for="m in llmModels"
                      :key="m.id"
                      :value="m.id"
                      :label="`${m.label} (${m.model_name})`"
                    />
                  </el-select>
                </template>
              </el-table-column>
              <el-table-column label="温度" width="110">
                <template #default="{ row }">
                  <el-input-number v-model="row.temperature" size="small" :min="0" :max="1.5" :step="0.1" :precision="2" style="width: 92px" />
                </template>
              </el-table-column>
              <el-table-column label="Max Tokens" width="125">
                <template #default="{ row }">
                  <el-input-number v-model="row.max_tokens" size="small" :min="256" :max="16000" :step="256" style="width: 108px" />
                </template>
              </el-table-column>
              <el-table-column label="系统提示词 (System Prompt)" min-width="240">
                <template #default="{ row }">
                  <el-input v-model="row.system_prompt" size="small" />
                </template>
              </el-table-column>
              <el-table-column label="启用" width="76">
                <template #default="{ row }">
                  <el-switch v-model="row.is_enabled" />
                </template>
              </el-table-column>
              <el-table-column label="操作" width="84" fixed="right">
                <template #default="{ row }">
                  <el-button type="primary" size="small" link @click="saveRouting(row)">保存</el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>

          <div v-if="strategyRoutes.length" class="airs-card">
            <div class="card-head">
              <div>
                <h3>论文工作流环节策略路由（paper_llm_strategy_route）</h3>
                <p style="margin: 4px 0 0; font-size: 12.5px; color: #64748b">
                  统一纳管全站分阶段工作流路由（与上方新场景路由协同，支持零重启切换底层模型）
                </p>
              </div>
            </div>
            <el-table :data="strategyRoutes" stripe size="small">
              <el-table-column prop="stage_code" label="阶段编码 (stage_code)" width="180" />
              <el-table-column label="绑定模型" min-width="240">
                <template #default="{ row }">
                  <el-select v-model="row.model_config_id" size="small" style="width: 100%">
                    <el-option :value="0" label="自动选择活跃模型" />
                    <el-option
                      v-for="m in llmModels"
                      :key="m.id"
                      :value="m.id"
                      :label="`${m.label || m.model_name} (${m.model_name})`"
                    />
                  </el-select>
                </template>
              </el-table-column>
              <el-table-column label="优先级" width="110">
                <template #default="{ row }">
                  <el-input-number v-model="row.priority" size="small" :min="1" :max="999" controls-position="right" style="width: 90px" />
                </template>
              </el-table-column>
              <el-table-column label="启用" width="80">
                <template #default="{ row }">
                  <el-switch v-model="row.enabled" />
                </template>
              </el-table-column>
              <el-table-column label="操作" width="84" fixed="right">
                <template #default="{ row }">
                  <el-button type="primary" size="small" link @click="saveStrategyRoute(row)">保存</el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>

          <div class="airs-card">
            <div class="card-head">
              <h3>AI 调用审计日志（最近 50 条）</h3>
            </div>
            <el-table :data="llmLogs" stripe size="small" empty-text="暂无大模型调用日志">
              <el-table-column prop="id" label="ID" width="66" />
              <el-table-column prop="manuscript_id" label="稿件ID" width="80" />
              <el-table-column prop="stage_code" label="环节" width="120" />
              <el-table-column prop="model_name" label="模型" min-width="140" />
              <el-table-column prop="in_tokens" label="Input" width="90" />
              <el-table-column prop="out_tokens" label="Output" width="90" />
              <el-table-column prop="latency_ms" label="延迟(ms)" width="90" />
              <el-table-column label="时间" width="166">
                <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
              </el-table-column>
            </el-table>
          </div>
        </section>

        <!-- 7. 文献源与 Bot 调度 -->
        <section v-if="activeTab === 'engines'" class="tab-section">
          <div class="airs-card">
            <div class="card-head">
              <h3>外部文献检索源配置（paper_literature_platform）</h3>
            </div>
            <el-table :data="platforms" stripe>
              <el-table-column prop="code" label="编码" width="120" />
              <el-table-column prop="name" label="文献平台" width="160" />
              <el-table-column label="API Base URL" min-width="230">
                <template #default="{ row }">
                  <el-input v-model="row.base_url" size="small" />
                </template>
              </el-table-column>
              <el-table-column label="默认勾选" width="95">
                <template #default="{ row }">
                  <el-switch v-model="row.default_selected" />
                </template>
              </el-table-column>
              <el-table-column label="排序" width="115">
                <template #default="{ row }">
                  <el-input-number v-model="row.sort" size="small" :min="0" :max="999" />
                </template>
              </el-table-column>
              <el-table-column label="状态" width="120">
                <template #default="{ row }">
                  <el-select v-model="row.status" size="small">
                    <el-option label="active" value="active" />
                    <el-option label="disabled" value="disabled" />
                  </el-select>
                </template>
              </el-table-column>
              <el-table-column label="操作" width="84">
                <template #default="{ row }">
                  <el-button type="primary" size="small" link @click="savePlatform(row)">保存</el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>

          <div class="airs-card">
            <div class="card-head">
              <h3>Bot 后台定时任务调度表（bot_schedule_config）</h3>
            </div>
            <el-table :data="botSchedules" stripe>
              <el-table-column prop="module" label="模块" width="140" />
              <el-table-column prop="task_name" label="任务名" min-width="180" />
              <el-table-column label="轮询间隔(秒)" width="150">
                <template #default="{ row }">
                  <el-input-number v-model="row.interval_seconds" size="small" :min="5" :step="10" />
                </template>
              </el-table-column>
              <el-table-column label="主开关" width="95">
                <template #default="{ row }">
                  <el-switch v-model="row.is_enabled" />
                </template>
              </el-table-column>
              <el-table-column label="策略开关" width="95">
                <template #default="{ row }">
                  <el-switch v-model="row.is_strategy_enabled" />
                </template>
              </el-table-column>
              <el-table-column label="操作" width="84">
                <template #default="{ row }">
                  <el-button type="primary" size="small" link @click="saveBotSchedule(row)">保存</el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>
        </section>

        <!-- 8. 全局系统开关 -->
        <section v-if="activeTab === 'settings'" class="tab-section">
          <div class="airs-card">
            <div class="card-head">
              <h3>全局运营参数与系统开关（admin_system_settings）</h3>
            </div>
            <el-table :data="settings" stripe>
              <el-table-column prop="group_name" label="分组" width="120" />
              <el-table-column prop="setting_key" label="配置键" width="240" />
              <el-table-column prop="description" label="说明" min-width="240" />
              <el-table-column label="当前值" width="220">
                <template #default="{ row }">
                  <el-input v-model="row.setting_value" size="small" />
                </template>
              </el-table-column>
              <el-table-column label="更新时间" width="162">
                <template #default="{ row }">{{ fmtTime(row.updated_at) }}</template>
              </el-table-column>
              <el-table-column label="操作" width="84">
                <template #default="{ row }">
                  <el-button type="primary" size="small" link @click="saveSetting(row)">保存</el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>
        </section>

        <!-- 9. 管理员账号管理 -->
        <section v-if="activeTab === 'admins'" class="tab-section">
          <div class="airs-card">
            <div class="card-head">
              <h3>超管与运营子账号管理（admin_users）</h3>
              <button type="button" class="btn-primary-pill" @click="adminModal.visible = true">
                + 新增管理员
              </button>
            </div>
            <el-table :data="admins" stripe>
              <el-table-column prop="id" label="ID" width="70" />
              <el-table-column prop="username" label="账号" width="160" />
              <el-table-column prop="nickname" label="昵称" min-width="150" />
              <el-table-column prop="role" label="角色" width="130">
                <template #default="{ row }">
                  <el-tag size="small" :type="row.role === 'super_admin' ? 'danger' : 'primary'">
                    {{ row.role }}
                  </el-tag>
                </template>
              </el-table-column>
              <el-table-column label="状态" width="90">
                <template #default="{ row }">
                  <el-tag :type="row.status === 'active' ? 'success' : 'info'" size="small">
                    {{ row.status }}
                  </el-tag>
                </template>
              </el-table-column>
              <el-table-column label="最近登录" width="170">
                <template #default="{ row }">{{ fmtTime(row.last_login_at) }}</template>
              </el-table-column>
              <el-table-column label="操作" width="110">
                <template #default="{ row }">
                  <el-button
                    v-if="row.id !== 1"
                    size="small"
                    :type="row.status === 'active' ? 'danger' : 'success'"
                    link
                    @click="toggleAdminStatus(row)"
                  >
                    {{ row.status === 'active' ? '禁用' : '启用' }}
                  </el-button>
                  <span v-else style="font-size: 12px; color: #94a3b8">主超管</span>
                </template>
              </el-table-column>
            </el-table>
          </div>
        </section>
      </main>
    </div>

    <!-- 弹窗：调整用户钱包 -->
    <el-dialog v-model="walletModal.visible" title="调整用户钱包余额" width="440px">
      <div v-if="walletModal.user" class="modal-form">
        <p class="modal-tip">
          目标账号：<strong>{{ walletModal.user.email || walletModal.user.nickname }}</strong>
          （当前余额 ¥{{ Number(walletModal.user.wallet_balance || 0).toFixed(2) }}）
        </p>
        <label class="field-item">
          <span>增减金额（正数充值，负数扣减）</span>
          <el-input-number v-model="walletModal.delta" :step="50" style="width: 100%" />
        </label>
        <label class="field-item">
          <span>流水备注</span>
          <el-input v-model="walletModal.remark" placeholder="例如：新学期算力补贴" />
        </label>
      </div>
      <template #footer>
        <el-button @click="walletModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitWalletAdjust">确认入账</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：新增学科 -->
    <el-dialog v-model="disciplineModal.visible" title="新增学科分类" width="440px">
      <div class="modal-form">
        <label class="field-item">
          <span>学科编码（如 CS_NLP）</span>
          <el-input v-model="disciplineModal.code" placeholder="唯一编码" />
        </label>
        <label class="field-item">
          <span>中文名称</span>
          <el-input v-model="disciplineModal.name" placeholder="例如：自然语言处理" />
        </label>
        <label class="field-item">
          <span>英文名称</span>
          <el-input v-model="disciplineModal.name_en" placeholder="Natural Language Processing" />
        </label>
      </div>
      <template #footer>
        <el-button @click="disciplineModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitDiscipline">确认创建</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：新增期刊/会议 -->
    <el-dialog v-model="venueModal.visible" title="新增会议 / 期刊" width="460px">
      <div class="modal-form">
        <label class="field-item">
          <span>编码（如 ACL / TPAMI）</span>
          <el-input v-model="venueModal.code" />
        </label>
        <label class="field-item">
          <span>完整名称</span>
          <el-input v-model="venueModal.name" />
        </label>
        <div class="field-row">
          <label class="field-item">
            <span>类型</span>
            <el-select v-model="venueModal.venue_type" style="width: 100%">
              <el-option label="会议 (conference)" value="conference" />
              <el-option label="期刊 (journal)" value="journal" />
            </el-select>
          </label>
          <label class="field-item">
            <span>出版方</span>
            <el-input v-model="venueModal.publisher" placeholder="IEEE / ACM / Springer" />
          </label>
        </div>
      </div>
      <template #footer>
        <el-button @click="venueModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitVenue">确认创建</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：新增格式规范模板 -->
    <el-dialog v-model="templateModal.visible" title="新增高校 / 期刊格式规范模板" width="540px">
      <div class="modal-form">
        <div class="field-row">
          <label class="field-item">
            <span>模板编码</span>
            <el-input v-model="templateModal.code" placeholder="如 thu_master_2026" />
          </label>
          <label class="field-item">
            <span>类别</span>
            <el-select v-model="templateModal.category" style="width: 100%">
              <el-option label="学位论文 (thesis)" value="thesis" />
              <el-option label="国际会议 (conference)" value="conference" />
              <el-option label="期刊论文 (journal)" value="journal" />
            </el-select>
          </label>
        </div>
        <label class="field-item">
          <span>模板名称</span>
          <el-input v-model="templateModal.name" placeholder="例如：XX大学硕士学位论文规范（2026版）" />
        </label>
        <div class="field-row">
          <label class="field-item">
            <span>引用标准</span>
            <el-input v-model="templateModal.citation_style" placeholder="GB/T 7714 / IEEE / APA" />
          </label>
          <label class="field-item">
            <span>建议字数上限</span>
            <el-input-number v-model="templateModal.word_limit" :step="1000" style="width: 100%" />
          </label>
        </div>
        <label class="field-item">
          <span>核对规则（每行一条）</span>
          <el-input v-model="templateModal.rulesText" type="textarea" :rows="4" />
        </label>
      </div>
      <template #footer>
        <el-button @click="templateModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitTemplate">保存模板</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：新增 / 编辑大模型 -->
    <el-dialog v-model="modelModal.visible" :title="modelModal.id > 0 ? '编辑大模型端点配置' : '新增大模型端点配置'" width="500px">
      <div class="modal-form">
        <label class="field-item">
          <span>展示名称</span>
          <el-input v-model="modelModal.label" placeholder="如 DeepSeek-V3 / GPT-4o / Claude-3.7 / 本地 Ollama" />
        </label>
        <div class="field-row">
          <label class="field-item">
            <span>厂商协议</span>
            <el-select v-model="modelModal.provider_code" style="width: 100%">
              <el-option label="OpenAI 兼容 (DeepSeek / Qwen / 代理)" value="openai_compatible" />
              <el-option label="OpenAI 官方" value="openai" />
              <el-option label="Anthropic Claude" value="anthropic" />
              <el-option label="本地 Ollama (免 Key)" value="ollama" />
            </el-select>
          </label>
          <label class="field-item">
            <span>状态</span>
            <el-select v-model="modelModal.status" style="width: 100%">
              <el-option label="启用 (active)" value="active" />
              <el-option label="停用 (disabled)" value="disabled" />
            </el-select>
          </label>
        </div>
        <label class="field-item">
          <span>模型标识 (model)</span>
          <el-input v-model="modelModal.model_name" placeholder="deepseek-chat / gpt-4o-mini / claude-3-7-sonnet-20250219" />
        </label>
        <label class="field-item">
          <span>API Base URL</span>
          <el-input v-model="modelModal.api_base_url" placeholder="https://api.deepseek.com/v1 或 http://127.0.0.1:11434/v1" />
        </label>
        <label class="field-item">
          <span>API Key（编辑时留空则保持原密钥不变）</span>
          <el-input v-model="modelModal.api_key" type="password" show-password placeholder="sk-..." />
        </label>
      </div>
      <template #footer>
        <el-button @click="modelModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitModel">保存配置</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：新增管理员 -->
    <el-dialog v-model="adminModal.visible" title="新增后台管理员账号" width="440px">
      <div class="modal-form">
        <label class="field-item">
          <span>管理员用户名</span>
          <el-input v-model="adminModal.username" placeholder="至少 3 位英文/数字" />
        </label>
        <label class="field-item">
          <span>初始密码</span>
          <el-input v-model="adminModal.password" type="password" show-password placeholder="至少 6 位" />
        </label>
        <label class="field-item">
          <span>昵称</span>
          <el-input v-model="adminModal.nickname" placeholder="如：教研运营" />
        </label>
        <label class="field-item">
          <span>角色</span>
          <el-select v-model="adminModal.role" style="width: 100%">
            <el-option label="运营人员 (operator)" value="operator" />
            <el-option label="审核员 (auditor)" value="auditor" />
            <el-option label="超级管理员 (super_admin)" value="super_admin" />
          </el-select>
        </label>
      </div>
      <template #footer>
        <el-button @click="adminModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitNewAdmin">确认创建</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
.airs-admin-shell {
  min-height: 100vh;
  display: flex;
  background: #f5f3ff;
  color: #1e1b4b;
}

.admin-sidebar {
  width: 248px;
  flex-shrink: 0;
  background: linear-gradient(165deg, #1e1b4b 0%, #5b21b6 58%, #6366f1 100%);
  color: #f8fafc;
  display: flex;
  flex-direction: column;
  padding: 20px 14px;
  box-shadow: 4px 0 24px rgba(30, 27, 75, 0.14);
}

.sidebar-brand {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 6px 10px 18px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.14);
}

.brand-logo {
  width: 38px;
  height: 38px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.2);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 800;
  font-size: 18px;
  color: #fff;
}

.brand-name {
  font-size: 16px;
  font-weight: 700;
  letter-spacing: 0.02em;
}

.brand-sub {
  font-size: 11px;
  color: rgba(224, 231, 255, 0.85);
}

.sidebar-nav {
  flex: 1;
  overflow-y: auto;
  padding: 16px 0;
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.nav-group-label {
  font-size: 11px;
  font-weight: 600;
  color: rgba(224, 231, 255, 0.65);
  padding: 0 12px 6px;
  letter-spacing: 0.06em;
}

.nav-item {
  width: 100%;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 12px;
  border: none;
  background: transparent;
  color: rgba(241, 245, 249, 0.9);
  font-size: 13.5px;
  font-weight: 500;
  cursor: pointer;
  transition: all 0.18s ease;
  text-align: left;
}

.nav-item:hover {
  background: rgba(255, 255, 255, 0.12);
}

.nav-item.active {
  background: rgba(255, 255, 255, 0.22);
  color: #ffffff;
  font-weight: 600;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.16);
}

.nav-dot {
  width: 7px;
  height: 7px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.45);
}

.nav-item.active .nav-dot {
  background: #a5f3fc;
  box-shadow: 0 0 8px #a5f3fc;
}

.sidebar-footer {
  border-top: 1px solid rgba(255, 255, 255, 0.14);
  padding-top: 14px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.admin-badge {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 6px 8px;
}

.admin-avatar {
  width: 34px;
  height: 34px;
  border-radius: 999px;
  background: linear-gradient(135deg, #a78bfa, #6366f1);
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
}

.admin-name {
  font-size: 13px;
  font-weight: 600;
}

.admin-role {
  font-size: 11px;
  color: rgba(224, 231, 255, 0.72);
}

.sidebar-footer-actions {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}

.footer-link-btn {
  padding: 7px 8px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.22);
  background: rgba(255, 255, 255, 0.1);
  color: #fff;
  font-size: 12px;
  cursor: pointer;
}

.footer-link-btn:hover {
  background: rgba(255, 255, 255, 0.2);
}

.footer-link-btn.danger:hover {
  background: rgba(239, 68, 68, 0.35);
}

.admin-main {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}

.admin-topbar {
  background: rgba(255, 255, 255, 0.88);
  backdrop-filter: blur(10px);
  border-bottom: 1px solid rgba(99, 102, 241, 0.12);
  padding: 18px 28px;
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.topbar-title {
  margin: 0;
  font-size: 20px;
  font-weight: 700;
  color: #1e1b4b;
}

.topbar-sub {
  margin: 4px 0 0;
  font-size: 13px;
  color: #64748b;
}

.admin-content {
  padding: 24px 28px 40px;
  flex: 1;
}

.tab-section {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
  gap: 16px;
}

.kpi-card {
  background: #ffffff;
  border-radius: 16px;
  padding: 18px 20px;
  border: 1px solid rgba(99, 102, 241, 0.1);
  box-shadow: 0 6px 20px rgba(99, 102, 241, 0.06);
}

.kpi-label {
  font-size: 12.5px;
  color: #64748b;
  font-weight: 500;
}

.kpi-value {
  font-size: 28px;
  font-weight: 800;
  color: #4f46e5;
  margin: 6px 0 4px;
}

.kpi-foot {
  font-size: 12px;
  color: #94a3b8;
}

.two-col {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(420px, 1fr));
  gap: 20px;
}

.airs-card {
  background: #ffffff;
  border-radius: 16px;
  padding: 20px 22px;
  border: 1px solid rgba(99, 102, 241, 0.1);
  box-shadow: 0 8px 24px rgba(99, 102, 241, 0.06);
}

.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 16px;
}

.card-head h3 {
  margin: 0;
  font-size: 15.5px;
  font-weight: 700;
  color: #1e1b4b;
}

.inline-actions {
  display: flex;
  align-items: center;
  gap: 10px;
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
  box-shadow: 0 4px 12px rgba(79, 70, 229, 0.28);
}

.btn-primary-pill:hover {
  filter: brightness(1.06);
}

.btn-soft {
  padding: 8px 16px;
  border-radius: 999px;
  border: 1px solid rgba(99, 102, 241, 0.25);
  background: #fff;
  color: #4f46e5;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.link-btn {
  border: none;
  background: transparent;
  color: #6366f1;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.muted-tag {
  font-size: 12.5px;
  color: #64748b;
  background: #f5f3ff;
  padding: 4px 10px;
  border-radius: 999px;
}

.modal-form {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.modal-tip {
  margin: 0;
  font-size: 13px;
  color: #475569;
  background: #f5f3ff;
  padding: 10px 12px;
  border-radius: 10px;
}

.field-item {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13px;
  color: #334155;
  flex: 1;
}

.field-row {
  display: flex;
  gap: 12px;
}
</style>
