import { createRouter, createWebHistory } from 'vue-router'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  scrollBehavior() {
    return { top: 0, left: 0 }
  },
  routes: [
    { path: '/', redirect: '/workbench' },
    {
      path: '/',
      component: () => import('@/layouts/AuthLayout.vue'),
      children: [
        { path: 'login', name: 'login', component: () => import('@/views/LoginView.vue') },
        { path: 'register', name: 'register', component: () => import('@/views/RegisterView.vue') },
        {
          path: 'admin/login',
          name: 'admin-login',
          component: () => import('@/views/AdminLoginView.vue'),
        },
      ],
    },
    {
      path: '/admin',
      name: 'admin-console',
      component: () => import('@/views/AdminConsoleView.vue'),
      meta: { requiresAdminAuth: true },
    },
    {
      path: '/review/:token',
      name: 'advisor-review',
      component: () => import('@/views/AdvisorReviewView.vue'),
    },
    {
      path: '/workbench',
      component: () => import('@/layouts/WorkbenchLayout.vue'),
      children: [
        {
          path: '',
          name: 'paper-workbench',
          component: () => import('@paper/PaperWorkbenchView.vue'),
          meta: { requiresAuth: true },
        },
      ],
    },
  ],
})

export default router
