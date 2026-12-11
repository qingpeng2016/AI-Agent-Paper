<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import {
  lifecycleApi,
  type QuickToolCode,
  type QuickToolResult,
  type QuickToolRun,
} from '@/api/graduate'

type ToolDef = {
  code: QuickToolCode
  name: string
  group: 'daily' | 'pro'
  badge?: string
  when: string
  you_get: string
  placeholder: string
  optionLabel?: string
  options?: { label: string; value: string }[]
}

const TOOLS: ToolDef[] = [
  {
    code: 'humanize_check',
    name: '学术去 AI 味',
    group: 'daily',
    badge: '含数值/引用零篡改校验',
    when: '段落被导师说「AI 味太重」、查 AIGC 率偏高、准备送审前自检时',
    you_get: '改写后的自然学术文风 + 数字/p 值/引用逐项对比校验 + AI 味评分前后对比',
    placeholder: '粘贴需要去 AI 味的中文或英文学术段落…',
  },
  {
    code: 'academic_translate',
    name: '中英学术互译',
    group: 'daily',
    when: '中文初稿要投英文期刊，或读英文文献需要精准中文学术表述时',
    you_get: '地道学术译文，数字、公式符号、引用标记保持原样，并附同样的零篡改校验',
    placeholder: '粘贴需要翻译的学术段落…',
    optionLabel: '翻译方向',
    options: [
      { label: '自动识别方向', value: '' },
      { label: '中文 → 英文（对齐 IEEE / Nature 文风）', value: '中文→英文，对齐 IEEE/Nature 学术文风' },
      { label: '英文 → 中文（对齐中文核心期刊 / 学位论文）', value: '英文→中文，对齐中文核心期刊与学位论文语体' },
    ],
  },
  {
    code: 'academic_email',
    name: '导师 / 期刊邮件',
    group: 'daily',
    when: '要向导师汇报进展、约组会、联系期刊编辑、催审稿、向作者索要数据时',
    you_get: '带 Subject 的礼貌简洁邮件，可直接复制发送',
    placeholder: '用几句话写下要点，例如：实验结果已出，想约本周三汇报，并请教消融实验该怎么设计…',
    optionLabel: '邮件场景',
    options: [
      { label: '向导师汇报进展 / 请教问题', value: '向导师汇报科研进展 / 请教问题' },
      { label: '约组会 / 请假 / 请求推荐信', value: '约组会、请假或请求推荐信' },
      { label: '联系期刊编辑 / 催审稿 / 撤回', value: '联系期刊编辑部（催审稿进度或咨询稿件状态）' },
      { label: '向论文作者索要代码 / 数据', value: '向已发表论文作者礼貌索要代码或数据集' },
    ],
  },
  {
    code: 'deep_read',
    name: '单篇难论文拆解',
    group: 'daily',
    when: '研一/博一被丢了一篇顶会长文，需要 5 分钟读懂直觉、公式与复现要点时',
    you_get: '一句话人话总结、方法三步走、关键公式白话翻译、实验隐藏局限、3 个可借鉴 Idea',
    placeholder: '粘贴论文摘要、方法章节或含公式的关键段落（越完整越准）…',
  },
  {
    code: 'nsfc_grant',
    name: '国自然本子 · 8 红线审计',
    group: 'pro',
    badge: '高阶包',
    when: '帮导师/实验室起草国自然立项依据，或初稿写完想先自己挑刺时',
    you_get: '评审 5 问体检、8 条一票否决红线排查、伪创新识别与逐条润色建议',
    placeholder: '粘贴立项依据 / 研究内容 / 创新点等申请书片段…',
  },
  {
    code: 'patent_disclosure',
    name: '专利技术交底书生成',
    group: 'pro',
    badge: '高阶包',
    when: '成果想申请发明专利，需要整理给专利代理人的技术交底书时',
    you_get: '发明名称/技术领域/背景缺陷/技术方案步骤/有益效果/实施例/权利要求要点的标准六大板块初稿',
    placeholder: '用自己的话写清：要解决什么问题、核心方法步骤、与现有做法的区别、效果数据…',
  },
]

const activeCode = ref<QuickToolCode>('humanize_check')
const input = ref('')
const option = ref('')
const running = ref(false)
const result = ref<QuickToolResult | null>(null)
const history = ref<QuickToolRun[]>([])
const historyLoading = ref(false)

const activeTool = computed(() => TOOLS.find((t) => t.code === activeCode.value)!)
const dailyTools = computed(() => TOOLS.filter((t) => t.group === 'daily'))
const proTools = computed(() => TOOLS.filter((t) => t.group === 'pro'))

function pickTool(code: QuickToolCode) {
  activeCode.value = code
  result.value = null
  option.value = TOOLS.find((t) => t.code === code)?.options?.[0]?.value ?? ''
}

const integrity = computed(() => result.value?.audit?.integrity)
const aiBefore = computed(() => result.value?.audit?.ai_score_before)
const aiAfter = computed(() => result.value?.audit?.ai_score_after)

async function loadHistory() {
  historyLoading.value = true
  try {
    const data = await lifecycleApi.quickHistory()
    history.value = data.items ?? []
  } catch {
    history.value = []
  } finally {
    historyLoading.value = false
  }
}

async function onRun() {
  if (!input.value.trim()) {
    ElMessage.warning('请先粘贴需要处理的内容')
    return
  }
  running.value = true
  try {
    result.value = await lifecycleApi.runQuickTool({
      tool_code: activeCode.value,
      input: input.value,
      option: option.value || undefined,
    })
    void loadHistory()
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '处理失败')
  } finally {
    running.value = false
  }
}

async function copyOutput() {
  if (!result.value) return
  try {
    await navigator.clipboard.writeText(result.value.output_md)
    ElMessage.success('已复制')
  } catch {
    ElMessage.warning('复制失败，请手动选择文本')
  }
}

function restoreRun(run: QuickToolRun) {
  const code = TOOLS.find((t) => t.code === run.tool_code)?.code
  if (code) activeCode.value = code
  input.value = run.input_text
  let audit: QuickToolResult['audit'] = {}
  try {
    audit = run.audit_json ? JSON.parse(run.audit_json) : {}
  } catch {
    audit = {}
  }
  result.value = {
    tool_code: run.tool_code,
    tool_name: run.tool_name,
    output_md: run.output_md,
    audit,
    model_name: run.model_name,
    charged_tokens: run.charged_tokens,
  }
}

onMounted(() => {
  option.value = activeTool.value.options?.[0]?.value ?? ''
  void loadHistory()
})
</script>

<template>
  <section class="qt-stack">
    <div class="qt-card">
      <div class="qt-head">
        <div>
          <h2 class="qt-title">科研快修箱</h2>
          <p class="qt-sub">
            不用建项目，粘贴即用。把研究生/博士生每天最高频的「小而急」需求做成单点工具，用多少扣多少统一 Token。
          </p>
        </div>
      </div>

      <div class="qt-tool-groups">
        <div class="qt-group">
          <div class="qt-group-label">日常快修</div>
          <div class="qt-tool-grid">
            <button
              v-for="t in dailyTools"
              :key="t.code"
              type="button"
              class="qt-tool"
              :class="{ 'qt-tool--active': t.code === activeCode }"
              @click="pickTool(t.code)"
            >
              <span class="qt-tool-name">{{ t.name }}</span>
              <span v-if="t.badge" class="qt-tool-badge">{{ t.badge }}</span>
            </button>
          </div>
        </div>
        <div class="qt-group">
          <div class="qt-group-label">高阶包（高价值场景）</div>
          <div class="qt-tool-grid">
            <button
              v-for="t in proTools"
              :key="t.code"
              type="button"
              class="qt-tool qt-tool--pro"
              :class="{ 'qt-tool--active': t.code === activeCode }"
              @click="pickTool(t.code)"
            >
              <span class="qt-tool-name">{{ t.name }}</span>
              <span v-if="t.badge" class="qt-tool-badge qt-tool-badge--pro">{{ t.badge }}</span>
            </button>
          </div>
        </div>
      </div>

      <div class="qt-scene">
        <div><b>什么时候用：</b>{{ activeTool.when }}</div>
        <div><b>你会得到：</b>{{ activeTool.you_get }}</div>
      </div>

      <div class="qt-work">
        <div class="qt-col">
          <label v-if="activeTool.options" class="qt-field">
            <span>{{ activeTool.optionLabel }}</span>
            <el-select v-model="option" placeholder="请选择">
              <el-option v-for="o in activeTool.options" :key="o.label" :label="o.label" :value="o.value" />
            </el-select>
          </label>
          <label class="qt-field qt-field--grow">
            <span>输入内容</span>
            <el-input
              v-model="input"
              type="textarea"
              :rows="12"
              :placeholder="activeTool.placeholder"
              maxlength="20000"
              show-word-limit
            />
          </label>
          <button type="button" class="paper-btn-primary" :disabled="running" @click="onRun">
            {{ running ? '处理中…' : `运行「${activeTool.name}」` }}
          </button>
        </div>

        <div class="qt-col">
          <div class="qt-out-head">
            <span class="qt-out-title">处理结果</span>
            <div v-if="result" class="qt-out-meta">
              <span>{{ result.model_name }}</span>
              <span v-if="result.charged_tokens">扣除 {{ result.charged_tokens }} Token</span>
              <button type="button" class="qt-link" @click="copyOutput">复制</button>
            </div>
          </div>

          <div v-if="result && (integrity || aiBefore !== undefined)" class="qt-audit">
            <div v-if="integrity" class="qt-audit-row" :class="integrity.passed ? 'qt-ok' : 'qt-bad'">
              {{ integrity.passed ? '✓ 数值与引用零篡改校验通过' : '✗ 发现数值/引用被改动，请人工复核' }}
              （数字 {{ integrity.numbers_preserved }}/{{ integrity.numbers_before }} 保留<template
                v-if="integrity.missing_numbers && integrity.missing_numbers.length"
                >，缺失：{{ integrity.missing_numbers.join('、') }}</template
              >）
            </div>
            <div v-if="aiBefore !== undefined && aiAfter !== undefined" class="qt-audit-row">
              AI 味评分：{{ aiBefore }} → {{ aiAfter }}（越低越自然）
            </div>
          </div>

          <pre v-if="result" class="qt-out">{{ result.output_md }}</pre>
          <div v-else class="qt-empty">运行后结果会显示在这里。</div>
        </div>
      </div>
    </div>

    <div class="qt-card">
      <h3 class="qt-h3">最近使用</h3>
      <div v-if="historyLoading" class="qt-empty">加载中…</div>
      <div v-else-if="!history.length" class="qt-empty">还没有使用记录。</div>
      <ul v-else class="qt-history">
        <li v-for="h in history" :key="h.id" @click="restoreRun(h)">
          <span class="qt-h-tool">{{ h.tool_name }}</span>
          <span class="qt-h-title">{{ h.title }}</span>
          <span class="qt-h-time">{{ h.created_at?.slice(0, 16).replace('T', ' ') }}</span>
        </li>
      </ul>
    </div>
  </section>
</template>

<style scoped>
.qt-stack { display: flex; flex-direction: column; gap: 18px; }
.qt-card {
  padding: 24px 26px 28px; background: #fff; border: 1px solid #e8eaf0; border-radius: 16px;
  box-shadow: 0 4px 24px rgba(30, 27, 75, 0.06);
}
.qt-head { margin-bottom: 16px; }
.qt-title { margin: 0 0 6px; font-size: 18px; font-weight: 700; color: #1e1b4b; }
.qt-sub { margin: 0; font-size: 13px; color: #64748b; line-height: 1.5; max-width: 720px; }
.qt-h3 { margin: 0 0 12px; font-size: 15px; color: #1e1b4b; }
.qt-tool-groups { display: flex; flex-wrap: wrap; gap: 20px 32px; margin-bottom: 14px; }
.qt-group-label { font-size: 12px; font-weight: 700; color: #64748b; margin-bottom: 8px; }
.qt-tool-grid { display: flex; flex-wrap: wrap; gap: 10px; }
.qt-tool {
  display: flex; flex-direction: column; align-items: flex-start; gap: 4px; padding: 10px 14px; min-width: 150px;
  background: #fafaff; border: 1px solid #e0e0f0; border-radius: 12px; cursor: pointer; text-align: left;
  transition: all 0.15s;
}
.qt-tool:hover { border-color: #a5b4fc; }
.qt-tool--active { border-color: #6366f1; background: #eef2ff; box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.15); }
.qt-tool--pro.qt-tool--active { border-color: #d97706; background: #fffbeb; box-shadow: 0 0 0 2px rgba(217, 119, 6, 0.15); }
.qt-tool-name { font-size: 14px; font-weight: 700; color: #1e1b4b; }
.qt-tool-badge { font-size: 11px; color: #4f46e5; background: #e0e7ff; border-radius: 999px; padding: 1px 8px; }
.qt-tool-badge--pro { color: #b45309; background: #fef3c7; }
.qt-scene {
  display: flex; flex-direction: column; gap: 4px; padding: 10px 14px; margin-bottom: 16px; font-size: 13px;
  color: #334155; background: #f8fafc; border-left: 3px solid #6366f1; border-radius: 8px; line-height: 1.6;
}
.qt-work { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 20px; }
@media (max-width: 1100px) { .qt-work { grid-template-columns: 1fr; } }
.qt-col { display: flex; flex-direction: column; gap: 12px; min-width: 0; }
.qt-field { display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 600; color: #334155; }
.qt-out-head { display: flex; justify-content: space-between; align-items: center; }
.qt-out-title { font-size: 13px; font-weight: 700; color: #334155; }
.qt-out-meta { display: flex; gap: 12px; align-items: center; font-size: 12px; color: #64748b; }
.qt-link { background: none; border: none; color: #6366f1; font-weight: 600; cursor: pointer; padding: 0; }
.qt-audit { padding: 10px 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; font-size: 12.5px; }
.qt-audit-row + .qt-audit-row { margin-top: 4px; }
.qt-ok { color: #047857; font-weight: 600; }
.qt-bad { color: #b91c1c; font-weight: 600; }
.qt-out {
  margin: 0; padding: 14px 16px; min-height: 280px; max-height: 520px; overflow: auto; white-space: pre-wrap;
  word-break: break-word; font: inherit; font-size: 13.5px; line-height: 1.7; color: #1e1b4b; background: #fcfcff;
  border: 1px solid #e8eaf0; border-radius: 12px;
}
.qt-empty { padding: 36px 20px; text-align: center; color: #94a3b8; background: #fafafa; border: 1px dashed #e2e8f0; border-radius: 12px; font-size: 13px; }
.qt-history { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.qt-history li {
  display: grid; grid-template-columns: 200px 1fr 140px; gap: 12px; padding: 8px 12px; font-size: 13px; cursor: pointer;
  border: 1px solid #f1f5f9; border-radius: 8px;
}
.qt-history li:hover { background: #f5f3ff; }
.qt-h-tool { font-weight: 600; color: #4f46e5; }
.qt-h-title { color: #334155; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.qt-h-time { color: #94a3b8; text-align: right; }
</style>
