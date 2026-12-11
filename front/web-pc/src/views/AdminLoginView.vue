<script setup lang="ts">
import { reactive, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import AuthShell from '@/components/auth/AuthShell.vue'
import { adminApi, setAdminToken } from '@/api/admin'

const router = useRouter()
const loading = ref(false)
const form = reactive({
  username: 'admin',
  password: '',
})

async function onSubmit() {
  if (!form.username.trim() || !form.password.trim()) {
    ElMessage.warning('请输入超管账号与密码')
    return
  }
  loading.value = true
  try {
    const res = await adminApi.login(form.username.trim(), form.password)
    setAdminToken(res.token)
    ElMessage.success(`欢迎进入超管控制台，${res.admin.nickname || res.admin.username}`)
    await router.push('/admin')
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '登录失败')
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <AuthShell title="AIRS 超管控制台">
    <p class="admin-login-sub">
      超级管理员专属入口 · 用户额度、学术规范模板、模型成本与 Bot 引擎全局管控
    </p>

    <form class="auth-form" @submit.prevent="onSubmit">
      <label class="auth-field">
        <span class="auth-field-label">管理员账号</span>
        <el-input
          v-model="form.username"
          autocomplete="username"
          placeholder="admin"
          size="large"
        />
      </label>

      <label class="auth-field">
        <span class="auth-field-label">密码</span>
        <el-input
          v-model="form.password"
          type="password"
          autocomplete="current-password"
          placeholder="请输入超管密码"
          show-password
          size="large"
        />
      </label>

      <button type="submit" class="auth-submit" :disabled="loading">
        {{ loading ? '验证权限中…' : '进入超管后台' }}
      </button>
    </form>

    <p class="auth-foot">
      返回学生端工作台？
      <RouterLink to="/login">普通用户登录</RouterLink>
    </p>
  </AuthShell>
</template>

<style scoped>
.admin-login-sub {
  margin: -6px 0 18px;
  font-size: 13px;
  line-height: 1.55;
  color: #64748b;
}
</style>
