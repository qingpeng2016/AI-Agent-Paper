<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import { ElMessage } from 'element-plus'
import {
  publicAdvisorApi,
  type AdvisorCommentItem,
  type AdvisorReviewItem,
  type WritingSectionItem,
} from '@/api/graduate'

const route = useRoute()
const token = computed(() => String(route.params.token || ''))

const loading = ref(true)
const errorMsg = ref('')
const review = ref<AdvisorReviewItem | null>(null)
const manuscriptTitle = ref('')
const sections = ref<WritingSectionItem[]>([])
const comments = ref<AdvisorCommentItem[]>([])
const activeSectionId = ref<number>(0)
const submitting = ref(false)

const form = reactive({
  author_name: '',
  quote_text: '',
  comment_body: '',
  severity: 'suggestion' as 'must_fix' | 'suggestion' | 'praise',
})

const activeSection = computed(() => sections.value.find((s) => s.id === activeSectionId.value) ?? sections.value[0] ?? null)

const activeComments = computed(() => {
  if (!activeSection.value) return comments.value
  return comments.value.filter((c) => c.section_id === activeSection.value!.id || c.section_id === 0)
})

async function load() {
  loading.value = true
  errorMsg.value = ''
  try {
    const res = await publicAdvisorApi.get(token.value)
    review.value = res.review
    manuscriptTitle.value = res.manuscript_title
    sections.value = res.sections || []
    comments.value = res.comments || []
    if (!form.author_name && res.review?.advisor_name) {
      form.author_name = res.review.advisor_name
    }
    if (sections.value.length && !activeSectionId.value) {
      activeSectionId.value = sections.value[0].id
    }
  } catch (e) {
    errorMsg.value = e instanceof Error ? e.message : '无法加载审阅链接'
  } finally {
    loading.value = false
  }
}

async function submitComment() {
  if (!form.comment_body.trim()) {
    ElMessage.warning('请填写批注意见')
    return
  }
  submitting.value = true
  try {
    const created = await publicAdvisorApi.postComment(token.value, {
      section_id: activeSection.value?.id ?? 0,
      author_name: form.author_name.trim() || '导师',
      quote_text: form.quote_text.trim(),
      comment_body: form.comment_body.trim(),
      severity: form.severity,
    })
    comments.value.unshift(created)
    form.quote_text = ''
    form.comment_body = ''
    ElMessage.success('批注已提交，学生端论文写作台实时可见')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '提交失败')
  } finally {
    submitting.value = false
  }
}

onMounted(() => void load())
</script>

<template>
  <div class="advisor-shell" v-loading="loading">
    <header class="advisor-header">
      <div class="brand">
        <span class="logo">A</span>
        <div>
          <div class="brand-title">AIRS · 导师/同门免登录在线批注</div>
          <div class="brand-sub">{{ manuscriptTitle || '学术论文审阅工作台' }}</div>
        </div>
      </div>
      <div v-if="review" class="review-chip">
        审阅人：{{ review.advisor_name }} · {{ review.note || '欢迎批注指正' }}
      </div>
    </header>

    <div v-if="errorMsg" class="error-card">
      <h2>链接暂不可用</h2>
      <p>{{ errorMsg }}</p>
    </div>

    <main v-else class="advisor-body">
      <aside class="sec-nav">
        <div class="sec-nav-title">论文章节</div>
        <button
          v-for="s in sections"
          :key="s.id"
          type="button"
          class="sec-btn"
          :class="{ active: activeSection?.id === s.id }"
          @click="activeSectionId = s.id"
        >
          <span>{{ s.section_title }}</span>
          <span class="sec-words">{{ s.word_count }} 字</span>
        </button>
      </aside>

      <article v-if="activeSection" class="manuscript-card">
        <h1>{{ activeSection.section_title }}</h1>
        <div class="manuscript-text">{{ activeSection.body_md || '（该章节暂未撰写）' }}</div>
      </article>

      <aside class="comment-pane">
        <div class="pane-card">
          <h3>添加本节批注</h3>
          <div class="form-col">
            <el-input v-model="form.author_name" placeholder="您的称呼（如：张老师）" />
            <el-select v-model="form.severity" style="width: 100%">
              <el-option label="🔴 必改问题 (Must Fix)" value="must_fix" />
              <el-option label="🟣 完善建议 (Suggestion)" value="suggestion" />
              <el-option label="🟢 肯定亮点 (Praise)" value="praise" />
            </el-select>
            <el-input v-model="form.quote_text" placeholder="可选：摘录要批注的原句片段" />
            <el-input
              v-model="form.comment_body"
              type="textarea"
              :rows="4"
              placeholder="请输入详细修改意见、补充实验建议或逻辑疑问…"
            />
            <button type="button" class="btn-primary-pill" :disabled="submitting" @click="submitComment">
              {{ submitting ? '提交中…' : '提交批注给学生' }}
            </button>
          </div>
        </div>

        <div class="pane-card">
          <h3>本节批注记录（{{ activeComments.length }}）</h3>
          <div v-if="!activeComments.length" class="empty-tip">本节暂无批注</div>
          <div v-for="c in activeComments" :key="c.id" class="comment-item" :class="c.severity">
            <div class="c-head">
              <strong>{{ c.author_name }}</strong>
              <el-tag
                size="small"
                :type="c.severity === 'must_fix' ? 'danger' : c.severity === 'praise' ? 'success' : 'primary'"
              >
                {{ c.severity === 'must_fix' ? '必改' : c.severity === 'praise' ? '亮点' : '建议' }}
              </el-tag>
              <el-tag v-if="c.status === 'resolved'" size="small" type="info">学生已改</el-tag>
            </div>
            <blockquote v-if="c.quote_text" class="c-quote">“{{ c.quote_text }}”</blockquote>
            <p class="c-body">{{ c.comment_body }}</p>
          </div>
        </div>
      </aside>
    </main>
  </div>
</template>

<style scoped>
.advisor-shell {
  min-height: 100vh;
  background: #f5f3ff;
  color: #1e1b4b;
}

.advisor-header {
  background: linear-gradient(135deg, #1e1b4b 0%, #5b21b6 60%, #6366f1 100%);
  color: #fff;
  padding: 16px 28px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  flex-wrap: wrap;
}

.brand {
  display: flex;
  align-items: center;
  gap: 12px;
}

.logo {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.22);
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 800;
}

.brand-title {
  font-size: 13px;
  opacity: 0.85;
}

.brand-sub {
  font-size: 17px;
  font-weight: 700;
}

.review-chip {
  background: rgba(255, 255, 255, 0.16);
  padding: 7px 14px;
  border-radius: 999px;
  font-size: 12.5px;
}

.error-card {
  max-width: 500px;
  margin: 80px auto;
  background: #fff;
  padding: 28px;
  border-radius: 16px;
  text-align: center;
}

.advisor-body {
  max-width: 1440px;
  margin: 0 auto;
  padding: 22px 24px 40px;
  display: grid;
  grid-template-columns: 230px minmax(0, 1fr) 360px;
  gap: 18px;
}

@media (max-width: 1080px) {
  .advisor-body {
    grid-template-columns: 1fr;
  }
}

.sec-nav,
.manuscript-card,
.pane-card {
  background: #fff;
  border-radius: 16px;
  padding: 18px;
  border: 1px solid rgba(99, 102, 241, 0.1);
  box-shadow: 0 6px 20px rgba(99, 102, 241, 0.05);
}

.sec-nav {
  display: flex;
  flex-direction: column;
  gap: 6px;
  height: fit-content;
}

.sec-nav-title {
  font-size: 12px;
  font-weight: 700;
  color: #64748b;
  margin-bottom: 6px;
}

.sec-btn {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 9px 11px;
  border-radius: 10px;
  border: none;
  background: transparent;
  cursor: pointer;
  text-align: left;
  font-size: 13px;
  color: #334155;
}

.sec-btn.active {
  background: #eef2ff;
  color: #4338ca;
  font-weight: 600;
}

.sec-words {
  font-size: 11px;
  color: #94a3b8;
}

.manuscript-card h1 {
  margin: 0 0 14px;
  font-size: 20px;
  color: #1e1b4b;
}

.manuscript-text {
  white-space: pre-wrap;
  line-height: 1.9;
  font-size: 15px;
  color: #1e293b;
}

.comment-pane {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.pane-card h3 {
  margin: 0 0 12px;
  font-size: 14.5px;
}

.form-col {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.btn-primary-pill {
  padding: 9px 18px;
  border-radius: 999px;
  border: none;
  background: linear-gradient(135deg, #6366f1 0%, #4f46e5 100%);
  color: #fff;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.empty-tip {
  font-size: 12.5px;
  color: #94a3b8;
}

.comment-item {
  border-radius: 12px;
  padding: 10px 12px;
  background: #f8fafc;
  border-left: 3px solid #6366f1;
  margin-bottom: 10px;
}

.comment-item.must_fix {
  border-left-color: #ef4444;
  background: #fef2f2;
}

.comment-item.praise {
  border-left-color: #10b981;
  background: #ecfdf5;
}

.c-head {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12.5px;
  margin-bottom: 6px;
}

.c-quote {
  margin: 4px 0 6px;
  padding: 4px 8px;
  background: rgba(255, 255, 255, 0.7);
  border-radius: 6px;
  font-size: 12px;
  color: #475569;
}

.c-body {
  margin: 0;
  font-size: 13px;
  line-height: 1.55;
  color: #1e293b;
}
</style>
