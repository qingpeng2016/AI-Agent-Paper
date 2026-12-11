<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi } from '@/api/admin'

const loading = ref(false)
const kpi = ref({
  total_revenue: 0,
  today_revenue: 0,
  paid_orders: 0,
  active_members: 0,
  total_usage: 0,
  total_charged_tokens: 0,
})
const plans = ref<any[]>([])
const channels = ref<any[]>([])
const pricing = ref<any[]>([])
const tokenRatios = ref<any[]>([])
const orders = ref<any[]>([])
const usage = ref<any[]>([])

const ratioModal = reactive({
  visible: false,
  id: 0,
  model_pattern: '',
  display_name: '',
  provider_hint: '',
  input_ratio: 1.0,
  output_ratio: 2.0,
  min_charge_tokens: 100,
  sort_order: 50,
  is_enabled: true,
  remark: '',
})

const simForm = reactive({
  model_name: 'claude-sonnet-4',
  provider_code: 'anthropic',
  raw_in_tokens: 2000,
  raw_out_tokens: 1000,
})
const simResult = ref<any>(null)

function fmtTokens(n?: number) {
  const v = Number(n || 0)
  if (v >= 1_000_000) return `${(v / 1_000_000).toFixed(2)}M`
  if (v >= 10_000) return `${(v / 10_000).toFixed(1)}万`
  return v.toLocaleString()
}

const planModal = reactive({
  visible: false,
  id: 0,
  code: '',
  name: '',
  plan_type: 'subscription',
  badge: '',
  price_yuan: 99,
  original_yuan: 199,
  grant_balance: 120,
  grant_tokens: 6000000,
  duration_days: 180,
  seat_limit: 1,
  daily_free_bonus: 30,
  featuresText: '赠送算力余额\n每日额外免费额度\n支持高校 Word 母版套版导出',
  sort_order: 50,
  is_enabled: true,
})

function fmtTime(t?: string) {
  if (!t) return '-'
  return String(t).replace('T', ' ').replace(/\.\d+.*$/, '').replace('Z', '')
}

async function loadAll() {
  loading.value = true
  try {
    const res = await adminApi.getCommercialOverview()
    kpi.value = { ...kpi.value, ...(res.kpi || {}) }
    plans.value = res.plans || []
    channels.value = (res.channels || []).map((c: any) => ({ ...c, is_enabled: !!c.is_enabled }))
    pricing.value = (res.pricing || []).map((p: any) => ({ ...p, is_enabled: !!p.is_enabled }))
    tokenRatios.value = (res.token_ratios || []).map((r: any) => ({
      ...r,
      input_ratio: Number(r.input_ratio || 0),
      output_ratio: Number(r.output_ratio || 0),
      min_charge_tokens: Number(r.min_charge_tokens || 0),
      is_enabled: !!r.is_enabled,
    }))
    orders.value = res.orders || []
    usage.value = res.usage || []
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载商业化数据失败')
  } finally {
    loading.value = false
  }
}

function openCreatePlan() {
  Object.assign(planModal, {
    visible: true,
    id: 0,
    code: '',
    name: '',
    plan_type: 'subscription',
    badge: '限时特惠',
    price_yuan: 99,
    original_yuan: 199,
    grant_balance: 120,
    grant_tokens: 6000000,
    duration_days: 180,
    seat_limit: 1,
    daily_free_bonus: 30,
    featuresText: '赠送 ¥120 算力余额\n每日额外 +30 次免费额度\n含去 AI 味与独立三门禁核对',
    sort_order: 50,
    is_enabled: true,
  })
}

function openEditPlan(p: any) {
  let featLines = ''
  try {
    const arr = JSON.parse(p.features_json || '[]')
    if (Array.isArray(arr)) featLines = arr.join('\n')
  } catch {
    featLines = ''
  }
  Object.assign(planModal, {
    visible: true,
    id: p.id,
    code: p.code,
    name: p.name,
    plan_type: p.plan_type || 'subscription',
    badge: p.badge || '',
    price_yuan: Number(p.price_yuan || 0),
    original_yuan: Number(p.original_yuan || 0),
    grant_balance: Number(p.grant_balance || 0),
    grant_tokens: Number(p.grant_tokens || 0),
    duration_days: Number(p.duration_days || 0),
    seat_limit: Number(p.seat_limit || 1),
    daily_free_bonus: Number(p.daily_free_bonus || 0),
    featuresText: featLines,
    sort_order: Number(p.sort_order || 50),
    is_enabled: !!p.is_enabled,
  })
}

async function submitPlan() {
  if (!planModal.code.trim() || !planModal.name.trim()) {
    ElMessage.warning('请填写套餐编码与名称')
    return
  }
  try {
    const features = planModal.featuresText
      .split('\n')
      .map((s) => s.trim())
      .filter(Boolean)
    await adminApi.saveCommercialPlan({
      id: planModal.id,
      code: planModal.code.trim(),
      name: planModal.name.trim(),
      plan_type: planModal.plan_type,
      badge: planModal.badge.trim(),
      price_yuan: planModal.price_yuan,
      original_yuan: planModal.original_yuan,
      grant_balance: planModal.grant_balance,
      grant_tokens: planModal.grant_tokens,
      duration_days: planModal.duration_days,
      seat_limit: planModal.seat_limit,
      daily_free_bonus: planModal.daily_free_bonus,
      features,
      sort_order: planModal.sort_order,
      is_enabled: planModal.is_enabled,
    })
    ElMessage.success('套餐已热更新生效')
    planModal.visible = false
    await loadAll()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存套餐失败')
  }
}

async function removePlan(p: any) {
  try {
    await ElMessageBox.confirm(`确认删除套餐「${p.name}」吗？`, '删除套餐', { type: 'warning' })
    await adminApi.deleteCommercialPlan(p.id)
    ElMessage.success('已删除套餐')
    await loadAll()
  } catch (e) {
    if (e !== 'cancel') ElMessage.error(e instanceof Error ? e.message : '删除失败')
  }
}

async function saveChannel(row: any) {
  try {
    await adminApi.updatePaymentChannel(row.code, {
      name: row.name,
      mode: row.mode,
      app_id: row.app_id,
      mch_id: row.mch_id,
      api_secret: row.api_secret || '',
      notify_url: row.notify_url,
      is_enabled: row.is_enabled,
    })
    ElMessage.success(`支付渠道「${row.name}」已热保存`)
    await loadAll()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存渠道失败')
  }
}

async function savePricing(row: any) {
  try {
    await adminApi.updatePricingRule(row.action_code, {
      action_name: row.action_name,
      price_yuan: Number(row.price_yuan),
      free_daily_quota: Number(row.free_daily_quota),
      is_enabled: row.is_enabled,
    })
    ElMessage.success(`定价规则「${row.action_name}」已生效`)
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败')
  }
}

function openCreateRatio() {
  Object.assign(ratioModal, {
    visible: true,
    id: 0,
    model_pattern: '',
    display_name: '',
    provider_hint: '',
    input_ratio: 1.0,
    output_ratio: 2.0,
    min_charge_tokens: 100,
    sort_order: 50,
    is_enabled: true,
    remark: '',
  })
}

async function saveRatioRow(row: any) {
  try {
    await adminApi.saveModelTokenRatio({
      id: row.id,
      model_pattern: row.model_pattern,
      display_name: row.display_name,
      provider_hint: row.provider_hint,
      input_ratio: Number(row.input_ratio),
      output_ratio: Number(row.output_ratio),
      min_charge_tokens: Number(row.min_charge_tokens),
      sort_order: Number(row.sort_order || 50),
      is_enabled: row.is_enabled,
      remark: row.remark || '',
    })
    ElMessage.success(`模型倍率「${row.model_pattern}」已热更新生效`)
    await loadAll()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存倍率失败')
  }
}

async function submitRatioModal() {
  if (!ratioModal.model_pattern.trim()) {
    ElMessage.warning('请填写模型名称或前缀通配符')
    return
  }
  await saveRatioRow({ ...ratioModal })
  ratioModal.visible = false
}

async function removeRatioRow(row: any) {
  try {
    await ElMessageBox.confirm(`确认删除模型倍率「${row.model_pattern}」吗？`, '删除模型倍率', { type: 'warning' })
    await adminApi.deleteModelTokenRatio(row.id)
    ElMessage.success('已删除模型倍率')
    await loadAll()
  } catch (e) {
    if (e !== 'cancel') ElMessage.error(e instanceof Error ? e.message : '删除失败')
  }
}

async function runRatioSimulate() {
  try {
    simResult.value = await adminApi.simulateModelTokenCharge({
      model_name: simForm.model_name.trim(),
      provider_code: simForm.provider_code.trim(),
      raw_in_tokens: Number(simForm.raw_in_tokens || 0),
      raw_out_tokens: Number(simForm.raw_out_tokens || 0),
    })
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '试算失败')
  }
}

async function confirmOrder(o: any) {
  try {
    await adminApi.confirmOrder(o.id)
    ElMessage.success(`订单 ${o.order_no} 已手工核销并到账`)
    await loadAll()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '确认失败')
  }
}

async function refundOrder(o: any) {
  try {
    await ElMessageBox.confirm(`确认对订单 ${o.order_no} 执行退款并冲正余额 ¥${o.grant_balance} 吗？`, '订单退款', {
      type: 'warning',
    })
    await adminApi.refundOrder(o.id)
    ElMessage.success('退款与余额冲正完成')
    await loadAll()
  } catch (e) {
    if (e !== 'cancel') ElMessage.error(e instanceof Error ? e.message : '退款失败')
  }
}

onMounted(() => void loadAll())
defineExpose({ reload: loadAll })
</script>

<template>
  <div class="commercial-panel" v-loading="loading">
    <!-- 营收 KPI 卡片 -->
    <div class="kpi-grid">
      <div class="kpi-card primary">
        <span class="kpi-label">累计实收营收</span>
        <strong class="kpi-val">¥{{ Number(kpi.total_revenue || 0).toFixed(2) }}</strong>
      </div>
      <div class="kpi-card">
        <span class="kpi-label">今日实收</span>
        <strong class="kpi-val">¥{{ Number(kpi.today_revenue || 0).toFixed(2) }}</strong>
      </div>
      <div class="kpi-card">
        <span class="kpi-label">已支付订单</span>
        <strong class="kpi-val">{{ kpi.paid_orders }}</strong>
      </div>
      <div class="kpi-card">
        <span class="kpi-label">在期付费会员</span>
        <strong class="kpi-val">{{ kpi.active_members }}</strong>
      </div>
      <div class="kpi-card">
        <span class="kpi-label">按次/Token 总调用</span>
        <strong class="kpi-val">{{ kpi.total_usage }}</strong>
      </div>
      <div class="kpi-card">
        <span class="kpi-label">累计扣除统一 Token</span>
        <strong class="kpi-val" style="color: #4f46e5">{{ fmtTokens(kpi.total_charged_tokens) }}</strong>
      </div>
    </div>

    <!-- 0. 多模型统一 Token 折算倍率映射表（核心） -->
    <div class="panel-card">
      <div class="panel-head">
        <div>
          <h3>⚖️ 多模型 → 统一平台 Token 折算倍率映射表</h3>
          <p class="panel-sub">
            用户充值统一平台 Token；调用不同大模型后按 <code>扣除统一 Token = ⌈原始输入 × 输入倍率 + 原始输出 × 输出倍率⌉</code> 实时结算，支持精确名或前缀通配符（如 <code>claude-sonnet*</code> / <code>ollama/*</code> / <code>*</code>）。
          </p>
        </div>
        <div class="head-actions">
          <el-button type="primary" @click="openCreateRatio">+ 新增模型倍率</el-button>
        </div>
      </div>

      <!-- 实时扣费试算条 -->
      <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 10px 12px; background: #f8fafc; border-radius: 10px; border: 1px solid #e2e8f0; margin-bottom: 12px">
        <span style="font-size: 12.5px; font-weight: 600; color: #312e81">🧮 倍率试算：</span>
        <el-input v-model="simForm.model_name" size="small" placeholder="模型名 如 claude-sonnet-4" style="width: 175px" />
        <el-input-number v-model="simForm.raw_in_tokens" size="small" :min="0" :step="500" controls-position="right" style="width: 115px" />
        <span style="font-size: 12px; color: #64748b">输入 +</span>
        <el-input-number v-model="simForm.raw_out_tokens" size="small" :min="0" :step="500" controls-position="right" style="width: 115px" />
        <span style="font-size: 12px; color: #64748b">输出</span>
        <el-button size="small" type="primary" plain @click="runRatioSimulate">立即试算</el-button>
        <span v-if="simResult" style="font-size: 12.5px; color: #4338ca; font-weight: 600; margin-left: 4px">
          命中 <code>{{ simResult.matched_pattern }}</code>（{{ simResult.input_ratio }}x / {{ simResult.output_ratio }}x）→ 实扣
          <strong style="color: #dc2626">{{ Number(simResult.charged_tokens).toLocaleString() }}</strong> 统一 Token
        </span>
      </div>

      <el-table :data="tokenRatios" stripe size="small">
        <el-table-column prop="model_pattern" label="模型匹配规则" width="165" />
        <el-table-column prop="display_name" label="展示名称" min-width="180" show-overflow-tooltip />
        <el-table-column label="输入倍率 (x)" width="135">
          <template #default="{ row }">
            <el-input-number v-model="row.input_ratio" size="small" :min="0" :max="200" :step="0.5" :precision="2" controls-position="right" style="width: 105px" />
          </template>
        </el-table-column>
        <el-table-column label="输出倍率 (x)" width="135">
          <template #default="{ row }">
            <el-input-number v-model="row.output_ratio" size="small" :min="0" :max="500" :step="0.5" :precision="2" controls-position="right" style="width: 105px" />
          </template>
        </el-table-column>
        <el-table-column label="单次保底 Token" width="130">
          <template #default="{ row }">
            <el-input-number v-model="row.min_charge_tokens" size="small" :min="0" :max="10000" :step="50" controls-position="right" style="width: 100px" />
          </template>
        </el-table-column>
        <el-table-column label="启用" width="68">
          <template #default="{ row }"><el-switch v-model="row.is_enabled" size="small" /></template>
        </el-table-column>
        <el-table-column label="操作" width="118" fixed="right">
          <template #default="{ row }">
            <el-button size="small" type="primary" link @click="saveRatioRow(row)">保存</el-button>
            <el-button v-if="row.model_pattern !== '*'" size="small" type="danger" link @click="removeRatioRow(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 1. 套餐与算力包 -->
    <div class="panel-card">
      <div class="panel-head">
        <div>
          <h3>商业化套餐与课题组年卡（支持个人订阅 / 算力包 / 课题组多席位）</h3>
          <p class="panel-sub">学生端「会员与算力」收银台实时读取本表；支持内置优惠码 AIRS2026（8折）/ LAB50（满99减50）。</p>
        </div>
        <div class="head-actions">
          <el-button @click="loadAll">刷新</el-button>
          <el-button type="primary" @click="openCreatePlan">+ 新增套餐</el-button>
        </div>
      </div>
      <el-table :data="plans" stripe size="small">
        <el-table-column prop="code" label="编码" width="145" />
        <el-table-column prop="name" label="套餐名称" min-width="170" />
        <el-table-column prop="plan_type" label="类型" width="110">
          <template #default="{ row }">
            <el-tag size="small" :type="row.plan_type === 'lab_team' ? 'warning' : row.plan_type === 'subscription' ? 'primary' : 'success'">
              {{ row.plan_type }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="售价 / 原价" width="130">
          <template #default="{ row }">
            <strong style="color: #4f46e5">¥{{ Number(row.price_yuan).toFixed(2) }}</strong>
            <span style="font-size: 11px; color: #94a3b8; margin-left: 4px; text-decoration: line-through">¥{{ Number(row.original_yuan).toFixed(0) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="到账算力 / Token" width="150">
          <template #default="{ row }">
            <div>¥{{ Number(row.grant_balance).toFixed(0) }}</div>
            <div style="font-size: 11.5px; color: #4f46e5; font-weight: 600">+{{ fmtTokens(row.grant_tokens) }} Token</div>
          </template>
        </el-table-column>
        <el-table-column label="有效期 / 席位" width="120">
          <template #default="{ row }">
            {{ row.duration_days > 0 ? `${row.duration_days}天` : '永久余额' }} · {{ row.seat_limit }}席
          </template>
        </el-table-column>
        <el-table-column label="每日赠额" width="90">
          <template #default="{ row }">+{{ row.daily_free_bonus }}次</template>
        </el-table-column>
        <el-table-column label="状态" width="80">
          <template #default="{ row }">
            <el-tag size="small" :type="row.is_enabled ? 'success' : 'info'">{{ row.is_enabled ? '上架' : '下架' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="120" fixed="right">
          <template #default="{ row }">
            <el-button size="small" type="primary" link @click="openEditPlan(row)">编辑</el-button>
            <el-button size="small" type="danger" link @click="removePlan(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 2. 支付通道配置 -->
    <div class="panel-card">
      <div class="panel-head">
        <div>
          <h3>支付通道网关配置（微信支付 / 支付宝 / Stripe / 沙箱即时体验）</h3>
          <p class="panel-sub">沙箱模式用于内测与演示（点击支付即刻到账）；填入正式 AppID/商户号/密钥并切换为 live 即可对接正式收款。</p>
        </div>
      </div>
      <el-table :data="channels" stripe size="small">
        <el-table-column prop="code" label="通道编码" width="130" />
        <el-table-column prop="name" label="通道名称" width="180" />
        <el-table-column label="模式" width="115">
          <template #default="{ row }">
            <el-select v-model="row.mode" size="small" style="width: 95px">
              <el-option label="sandbox" value="sandbox" />
              <el-option label="live" value="live" />
            </el-select>
          </template>
        </el-table-column>
        <el-table-column label="AppID" min-width="140">
          <template #default="{ row }"><el-input v-model="row.app_id" size="small" placeholder="AppID / PublishableKey" /></template>
        </el-table-column>
        <el-table-column label="商户号 (MchID)" min-width="130">
          <template #default="{ row }"><el-input v-model="row.mch_id" size="small" placeholder="商户号" /></template>
        </el-table-column>
        <el-table-column label="密钥（留空保留原值）" min-width="150">
          <template #default="{ row }"><el-input v-model="row.api_secret" size="small" type="password" show-password :placeholder="row.api_secret_masked || '填入 API Secret'" /></template>
        </el-table-column>
        <el-table-column label="启用" width="70">
          <template #default="{ row }"><el-switch v-model="row.is_enabled" size="small" /></template>
        </el-table-column>
        <el-table-column label="操作" width="76" fixed="right">
          <template #default="{ row }">
            <el-button size="small" type="primary" link @click="saveChannel(row)">保存</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 3. 按次计费与每日免费配额 -->
    <div class="panel-card">
      <div class="panel-head">
        <div>
          <h3>按次计费定价与每日免费配额（超过免费次数后自动扣减钱包余额）</h3>
          <p class="panel-sub">可在「全局系统开关」通过 <code>billing_enforce_enabled</code> 一键启停全站强制计费拦截。</p>
        </div>
      </div>
      <el-table :data="pricing" stripe size="small">
        <el-table-column prop="action_code" label="功能编码" width="150" />
        <el-table-column prop="action_name" label="功能名称" min-width="220" />
        <el-table-column label="超出单价（元/次）" width="150">
          <template #default="{ row }">
            <el-input-number v-model="row.price_yuan" size="small" :min="0" :max="100" :step="0.1" :precision="2" controls-position="right" style="width: 115px" />
          </template>
        </el-table-column>
        <el-table-column label="每日免费次数" width="140">
          <template #default="{ row }">
            <el-input-number v-model="row.free_daily_quota" size="small" :min="0" :max="999" controls-position="right" style="width: 105px" />
          </template>
        </el-table-column>
        <el-table-column label="启用计费" width="90">
          <template #default="{ row }"><el-switch v-model="row.is_enabled" size="small" /></template>
        </el-table-column>
        <el-table-column label="操作" width="76" fixed="right">
          <template #default="{ row }">
            <el-button size="small" type="primary" link @click="savePricing(row)">保存</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 4. 订单台账 & 消费明细 -->
    <div class="split-2">
      <div class="panel-card">
        <div class="panel-head">
          <h3>订单台账（最近 50 笔）</h3>
        </div>
        <el-table :data="orders" stripe size="small" empty-text="暂无订单">
          <el-table-column prop="order_no" label="单号" width="155" show-overflow-tooltip />
          <el-table-column prop="plan_name" label="套餐" min-width="120" show-overflow-tooltip />
          <el-table-column label="实付" width="80">
            <template #default="{ row }">¥{{ Number(row.payable_yuan).toFixed(2) }}</template>
          </el-table-column>
          <el-table-column label="状态" width="85">
            <template #default="{ row }">
              <el-tag size="small" :type="row.status === 'paid' ? 'success' : row.status === 'refunded' ? 'danger' : 'warning'">
                {{ row.status }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="105">
            <template #default="{ row }">
              <el-button v-if="row.status === 'pending'" size="small" type="success" link @click="confirmOrder(row)">核销到账</el-button>
              <el-button v-if="row.status === 'paid'" size="small" type="danger" link @click="refundOrder(row)">退款冲正</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="panel-card">
        <div class="panel-head">
          <h3>实时计费与配额消费流水（最近 50 笔）</h3>
        </div>
        <el-table :data="usage" stripe size="small" empty-text="暂无调用消费">
          <el-table-column prop="user_id" label="用户" width="58" />
          <el-table-column label="功能 / 模型" min-width="155" show-overflow-tooltip>
            <template #default="{ row }">
              <div>{{ row.action_name }}</div>
              <div v-if="row.model_name" style="font-size: 11px; color: #64748b">
                {{ row.model_name }} · {{ row.raw_in_tokens }}/{{ row.raw_out_tokens }} ({{ Number(row.input_ratio).toFixed(1) }}x/{{ Number(row.output_ratio).toFixed(1) }}x)
              </div>
            </template>
          </el-table-column>
          <el-table-column label="扣减" width="115">
            <template #default="{ row }">
              <strong v-if="row.billing_type === 'token' || Number(row.charged_tokens) > 0" style="color: #4f46e5">
                -{{ Number(row.charged_tokens || 0).toLocaleString() }} Tok
              </strong>
              <el-tag v-else-if="row.is_free_quota" size="small" type="success" effect="plain">免费配额</el-tag>
              <strong v-else style="color: #dc2626">-¥{{ Number(row.charged_yuan).toFixed(2) }}</strong>
            </template>
          </el-table-column>
          <el-table-column label="时间" width="140">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </el-table-column>
        </el-table>
      </div>
    </div>

    <!-- 弹窗：新增/编辑套餐 -->
    <el-dialog v-model="planModal.visible" :title="planModal.id ? '编辑商业化套餐' : '新增商业化套餐'" width="580px">
      <div class="modal-form">
        <div class="field-row">
          <label class="field-item">
            <span>套餐编码</span>
            <el-input v-model="planModal.code" :disabled="planModal.id > 0" placeholder="如 semester_pro_99" />
          </label>
          <label class="field-item">
            <span>展示名称</span>
            <el-input v-model="planModal.name" placeholder="例如：硕博学期卡" />
          </label>
        </div>
        <div class="field-row">
          <label class="field-item">
            <span>类型</span>
            <el-select v-model="planModal.plan_type" style="width: 100%">
              <el-option label="个人订阅 (subscription)" value="subscription" />
              <el-option label="算力充值包 (credit_pack)" value="credit_pack" />
              <el-option label="课题组年卡 (lab_team)" value="lab_team" />
            </el-select>
          </label>
          <label class="field-item">
            <span>角标文案</span>
            <el-input v-model="planModal.badge" placeholder="如 最受欢迎 / 导师报销" />
          </label>
        </div>
        <div class="field-row-3">
          <label class="field-item">
            <span>售价（元）</span>
            <el-input-number v-model="planModal.price_yuan" :min="0" :step="10" style="width: 100%" />
          </label>
          <label class="field-item">
            <span>划线原价（元）</span>
            <el-input-number v-model="planModal.original_yuan" :min="0" :step="10" style="width: 100%" />
          </label>
          <label class="field-item">
            <span>到账算力（元）</span>
            <el-input-number v-model="planModal.grant_balance" :min="0" :step="10" style="width: 100%" />
          </label>
        </div>
        <label class="field-item">
          <span>到账统一平台 Token 数（如 6000000 = 600万 Token）</span>
          <el-input-number v-model="planModal.grant_tokens" :min="0" :step="500000" style="width: 100%" />
        </label>
        <div class="field-row-3">
          <label class="field-item">
            <span>有效天数（0=仅充余额）</span>
            <el-input-number v-model="planModal.duration_days" :min="0" :step="30" style="width: 100%" />
          </label>
          <label class="field-item">
            <span>席位数</span>
            <el-input-number v-model="planModal.seat_limit" :min="1" :max="200" style="width: 100%" />
          </label>
          <label class="field-item">
            <span>每日额外免费次数</span>
            <el-input-number v-model="planModal.daily_free_bonus" :min="0" :step="10" style="width: 100%" />
          </label>
        </div>
        <label class="field-item">
          <span>套餐卖点清单（每行一条）</span>
          <el-input v-model="planModal.featuresText" type="textarea" :rows="4" />
        </label>
        <label style="display: flex; align-items: center; gap: 8px; font-size: 13px">
          <el-switch v-model="planModal.is_enabled" />
          <span>立即上架对学生可见</span>
        </label>
      </div>
      <template #footer>
        <el-button @click="planModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitPlan">保存套餐</el-button>
      </template>
    </el-dialog>

    <!-- 弹窗：新增模型 Token 倍率映射 -->
    <el-dialog v-model="ratioModal.visible" title="新增模型 → 统一平台 Token 折算倍率" width="520px">
      <div class="modal-form">
        <div class="field-row">
          <label class="field-item">
            <span>模型匹配规则（支持 * 前缀）</span>
            <el-input v-model="ratioModal.model_pattern" placeholder="如 claude-sonnet* / deepseek-chat" />
          </label>
          <label class="field-item">
            <span>厂商标识（可选）</span>
            <el-input v-model="ratioModal.provider_hint" placeholder="deepseek / openai / anthropic" />
          </label>
        </div>
        <label class="field-item">
          <span>展示名称（对学生透明展示）</span>
          <el-input v-model="ratioModal.display_name" placeholder="例如：Anthropic Claude Sonnet 4" />
        </label>
        <div class="field-row-3">
          <label class="field-item">
            <span>输入倍率 (x)</span>
            <el-input-number v-model="ratioModal.input_ratio" :min="0" :max="200" :step="0.5" :precision="2" style="width: 100%" />
          </label>
          <label class="field-item">
            <span>输出倍率 (x)</span>
            <el-input-number v-model="ratioModal.output_ratio" :min="0" :max="500" :step="0.5" :precision="2" style="width: 100%" />
          </label>
          <label class="field-item">
            <span>单次保底 Token</span>
            <el-input-number v-model="ratioModal.min_charge_tokens" :min="0" :step="50" style="width: 100%" />
          </label>
        </div>
        <label class="field-item">
          <span>备注说明</span>
          <el-input v-model="ratioModal.remark" placeholder="例如：长文英文润色推荐模型" />
        </label>
      </div>
      <template #footer>
        <el-button @click="ratioModal.visible = false">取消</el-button>
        <el-button type="primary" @click="submitRatioModal">保存生效</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
.commercial-panel {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
  gap: 12px;
}

.kpi-card {
  background: #ffffff;
  border-radius: 16px;
  padding: 16px 18px;
  border: 1px solid #ede9fe;
  box-shadow: 0 4px 16px rgba(79, 70, 229, 0.05);
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.kpi-card.primary {
  background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%);
  color: #ffffff;
  border-color: transparent;
}

.kpi-card.primary .kpi-label {
  color: rgba(255, 255, 255, 0.85);
}

.kpi-card.primary .kpi-val {
  color: #ffffff;
}

.kpi-label {
  font-size: 12px;
  color: #64748b;
}

.kpi-val {
  font-size: 24px;
  color: #1e1b4b;
}

.panel-card {
  background: #ffffff;
  border-radius: 16px;
  padding: 18px 20px;
  border: 1px solid #ede9fe;
  box-shadow: 0 4px 20px rgba(79, 70, 229, 0.05);
}

.panel-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
  margin-bottom: 14px;
}

.panel-head h3 {
  margin: 0;
  font-size: 15.5px;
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

.split-2 {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(460px, 1fr));
  gap: 16px;
}

.modal-form {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.field-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}

.field-row-3 {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 10px;
}

.field-item {
  display: flex;
  flex-direction: column;
  gap: 5px;
  font-size: 12.5px;
  color: #334155;
}
</style>
