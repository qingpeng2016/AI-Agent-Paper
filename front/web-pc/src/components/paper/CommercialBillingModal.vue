<script setup lang="ts">
import { ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { commercialApi } from '@/api/graduate'

const props = defineProps<{ modelValue: boolean }>()
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void }>()

const loading = ref(false)
const payingPlanId = ref(0)
const activeSubTab = ref<'plans' | 'quotas' | 'history'>('plans')
const overview = ref<any>(null)
const selectedChannel = ref('sandbox_instant')
const couponCode = ref('')

function fmtTime(t?: string | null) {
  if (!t) return '-'
  return String(t).replace('T', ' ').replace(/\.\d+.*$/, '').replace('Z', '')
}

async function loadOverview() {
  loading.value = true
  try {
    overview.value = await commercialApi.getOverview()
    const chs = overview.value?.channels || []
    if (chs.length && !chs.some((c: any) => c.code === selectedChannel.value)) {
      selectedChannel.value = chs[0].code
    }
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载会员与账单失败')
  } finally {
    loading.value = false
  }
}

watch(
  () => props.modelValue,
  (v) => {
    if (v) void loadOverview()
  },
)

async function buyPlan(plan: any) {
  payingPlanId.value = plan.id
  try {
    const order = await commercialApi.createOrder({
      plan_id: plan.id,
      channel_code: selectedChannel.value,
      coupon_code: couponCode.value.trim(),
    })
    const payRes = await commercialApi.payOrder(order.id)
    if (payRes.paid) {
      ElMessage.success(payRes.message || `已购买「${plan.name}」，算力与会员权益即时到账！`)
    } else {
      ElMessage.info(payRes.message || '订单已创建，请完成扫码支付')
    }
    await loadOverview()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '下单支付失败')
  } finally {
    payingPlanId.value = 0
  }
}
</script>

<template>
  <el-dialog
    :model-value="modelValue"
    title="💎 AIRS 会员订阅、算力充值与每日配额"
    width="880px"
    top="5vh"
    @update:model-value="(v: boolean) => emit('update:modelValue', v)"
  >
    <div v-loading="loading" class="billing-wrap">
      <!-- 顶部账户权益条 -->
      <div v-if="overview" class="account-banner">
        <div class="acc-item">
          <span class="acc-k">当前会员权益</span>
          <strong class="acc-v">
            {{ overview.membership?.plan_name || '免费体验版' }}
            <el-tag v-if="overview.membership?.is_active" size="small" type="success" effect="dark" style="margin-left: 6px">生效中</el-tag>
          </strong>
          <span v-if="overview.membership?.expires_at" class="acc-sub">有效期至 {{ fmtTime(overview.membership.expires_at).slice(0, 10) }}</span>
        </div>
        <div class="acc-item">
          <span class="acc-k">可用算力余额</span>
          <strong class="acc-v money">¥{{ Number(overview.wallet_balance || 0).toFixed(2) }}</strong>
          <span class="acc-sub">每日免费额度用完后按次扣减</span>
        </div>
        <div class="acc-item">
          <span class="acc-k">会员每日额外赠额</span>
          <strong class="acc-v">+{{ overview.membership?.daily_free_bonus || 0 }} 次/天</strong>
          <span class="acc-sub">席位数：{{ overview.membership?.seat_limit || 1 }} 人</span>
        </div>
      </div>

      <!-- 子切换 -->
      <div class="sub-tabs">
        <button type="button" class="sub-tab" :class="{ active: activeSubTab === 'plans' }" @click="activeSubTab = 'plans'">
          购买套餐与算力包
        </button>
        <button type="button" class="sub-tab" :class="{ active: activeSubTab === 'quotas' }" @click="activeSubTab = 'quotas'">
          今日免费配额明细
        </button>
        <button type="button" class="sub-tab" :class="{ active: activeSubTab === 'history' }" @click="activeSubTab = 'history'">
          我的订单与消费账单
        </button>
      </div>

      <!-- Tab 1: 套餐选购 -->
      <div v-if="activeSubTab === 'plans' && overview">
        <div class="checkout-bar">
          <div class="checkout-field">
            <span>支付方式：</span>
            <el-radio-group v-model="selectedChannel" size="small">
              <el-radio-button v-for="ch in overview.channels || []" :key="ch.code" :value="ch.code">
                {{ ch.name }}
              </el-radio-button>
            </el-radio-group>
          </div>
          <div class="checkout-field">
            <span>优惠码：</span>
            <el-input v-model="couponCode" size="small" placeholder="试填 AIRS2026（8折）或 LAB50" style="width: 210px" clearable />
          </div>
        </div>

        <div class="plan-grid">
          <article
            v-for="p in overview.plans || []"
            :key="p.id"
            class="plan-card"
            :class="{ featured: p.code === 'semester_pro_99' }"
          >
            <div class="plan-head">
              <h4>{{ p.name }}</h4>
              <span v-if="p.badge" class="plan-badge">{{ p.badge }}</span>
            </div>
            <div class="plan-price">
              <span class="yen">¥</span>
              <strong>{{ Number(p.price_yuan).toFixed(0) }}</strong>
              <span v-if="Number(p.original_yuan) > Number(p.price_yuan)" class="orig">¥{{ Number(p.original_yuan).toFixed(0) }}</span>
              <span class="grant">含 ¥{{ Number(p.grant_balance).toFixed(0) }} 算力</span>
            </div>
            <ul class="plan-feats">
              <li v-for="(f, idx) in p.features || []" :key="idx">✓ {{ f }}</li>
            </ul>
            <el-button
              type="primary"
              class="buy-btn"
              :loading="payingPlanId === p.id"
              @click="buyPlan(p)"
            >
              立即开通 / 充值
            </el-button>
          </article>
        </div>
      </div>

      <!-- Tab 2: 今日免费配额 -->
      <div v-if="activeSubTab === 'quotas' && overview">
        <el-table :data="overview.quotas || []" stripe size="small">
          <el-table-column prop="action_name" label="功能项" min-width="220" />
          <el-table-column label="今日已用 / 免费总额" width="160">
            <template #default="{ row }">
              <strong>{{ row.used_today }}</strong> / {{ row.total_free }} 次
            </template>
          </el-table-column>
          <el-table-column label="今日剩余免费" width="120">
            <template #default="{ row }">
              <el-tag :type="row.remaining > 0 ? 'success' : 'warning'" size="small">剩 {{ row.remaining }} 次</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="超出按次单价" width="120">
            <template #default="{ row }">
              {{ Number(row.price_yuan) > 0 ? `¥${Number(row.price_yuan).toFixed(2)}/次` : '免费' }}
            </template>
          </el-table-column>
        </el-table>
      </div>

      <!-- Tab 3: 订单与消费流水 -->
      <div v-if="activeSubTab === 'history' && overview" class="history-wrap">
        <h4 style="margin: 0 0 8px; color: #1e1b4b">充值与套餐订单</h4>
        <el-table :data="overview.orders || []" stripe size="small" empty-text="暂无订单">
          <el-table-column prop="order_no" label="单号" width="175" />
          <el-table-column prop="plan_name" label="套餐" min-width="150" />
          <el-table-column label="实付" width="85">
            <template #default="{ row }">¥{{ Number(row.payable_yuan).toFixed(2) }}</template>
          </el-table-column>
          <el-table-column label="到账算力" width="90">
            <template #default="{ row }">¥{{ Number(row.grant_balance).toFixed(2) }}</template>
          </el-table-column>
          <el-table-column label="状态" width="85">
            <template #default="{ row }">
              <el-tag size="small" :type="row.status === 'paid' ? 'success' : 'warning'">{{ row.status }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="时间" width="150">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </el-table-column>
        </el-table>

        <h4 style="margin: 16px 0 8px; color: #1e1b4b">最近功能调用账单</h4>
        <el-table :data="overview.usage || []" stripe size="small" empty-text="暂无消费记录">
          <el-table-column prop="action_name" label="功能" min-width="190" />
          <el-table-column prop="remark" label="备注" min-width="160" show-overflow-tooltip />
          <el-table-column label="扣费" width="100">
            <template #default="{ row }">
              <el-tag v-if="row.is_free_quota" size="small" type="success" effect="plain">免费配额</el-tag>
              <strong v-else style="color: #dc2626">-¥{{ Number(row.charged_yuan).toFixed(2) }}</strong>
            </template>
          </el-table-column>
          <el-table-column label="时间" width="150">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </el-table-column>
        </el-table>
      </div>
    </div>
  </el-dialog>
</template>

<style scoped>
.billing-wrap {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.account-banner {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 12px;
  padding: 16px 18px;
  border-radius: 16px;
  background: linear-gradient(135deg, #1e1b4b 0%, #4f46e5 55%, #6366f1 100%);
  color: #ffffff;
}

.acc-item {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.acc-k {
  font-size: 11.5px;
  color: rgba(255, 255, 255, 0.78);
}

.acc-v {
  font-size: 18px;
  display: flex;
  align-items: center;
}

.acc-v.money {
  font-size: 24px;
  color: #fde68a;
}

.acc-sub {
  font-size: 11px;
  color: rgba(255, 255, 255, 0.7);
}

.sub-tabs {
  display: flex;
  gap: 8px;
  border-bottom: 1px solid #ede9fe;
  padding-bottom: 10px;
}

.sub-tab {
  border: 1px solid #e0e7ff;
  background: #f5f3ff;
  color: #4338ca;
  padding: 6px 14px;
  border-radius: 999px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.sub-tab.active {
  background: linear-gradient(135deg, #4f46e5, #6366f1);
  color: #ffffff;
  border-color: transparent;
}

.checkout-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 12px;
  padding: 10px 14px;
  background: #f8fafc;
  border-radius: 12px;
  border: 1px solid #e2e8f0;
}

.checkout-field {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12.5px;
  color: #334155;
}

.plan-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.plan-card {
  border: 1px solid #e0e7ff;
  border-radius: 14px;
  padding: 16px;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.plan-card.featured {
  border: 2px solid #6366f1;
  background: linear-gradient(180deg, #ffffff 0%, #f5f3ff 100%);
}

.plan-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.plan-head h4 {
  margin: 0;
  font-size: 15px;
  color: #1e1b4b;
}

.plan-badge {
  font-size: 11px;
  padding: 2px 8px;
  border-radius: 999px;
  background: #ede9fe;
  color: #4f46e5;
  font-weight: 700;
}

.plan-price {
  display: flex;
  align-items: baseline;
  gap: 4px;
}

.plan-price .yen {
  font-size: 14px;
  color: #4f46e5;
  font-weight: 700;
}

.plan-price strong {
  font-size: 28px;
  color: #1e1b4b;
}

.plan-price .orig {
  font-size: 12px;
  color: #94a3b8;
  text-decoration: line-through;
  margin-left: 4px;
}

.plan-price .grant {
  margin-left: auto;
  font-size: 11.5px;
  background: #dcfce7;
  color: #15803d;
  padding: 2px 7px;
  border-radius: 6px;
  font-weight: 600;
}

.plan-feats {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 5px;
  font-size: 12.5px;
  color: #475569;
  flex: 1;
}

.buy-btn {
  width: 100%;
  border-radius: 999px;
}

.history-wrap {
  max-height: 460px;
  overflow-y: auto;
}
</style>
