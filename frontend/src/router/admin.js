import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import AdminLoginView from '../views/AdminLoginView.vue'
import AdminMenuView from '../views/AdminMenuView.vue'
import AdminOrdersView from '../views/AdminOrdersView.vue'
import AdminUsersView from '../views/AdminUsersView.vue'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/login',
      name: 'login',
      component: AdminLoginView,
      meta: { guest: true },
    },
    {
      path: '/',
      redirect: { name: 'admin-orders' },
    },
    {
      path: '/admin/orders',
      name: 'admin-orders',
      component: AdminOrdersView,
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/kds',
      name: 'admin-kds',
      component: () => import('../views/AdminKdsView.vue'),
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/tables',
      name: 'admin-tables',
      component: () => import('../views/AdminTablesView.vue'),
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/menu',
      name: 'admin-menu',
      component: AdminMenuView,
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/reports',
      name: 'admin-reports',
      component: () => import('../views/AdminReportsView.vue'),
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/ai-inspector',
      name: 'admin-ai-inspector',
      redirect: { name: 'admin-reports', query: { tab: 'inspector' } },
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/users',
      name: 'admin-users',
      component: AdminUsersView,
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/:pathMatch(.*)*',
      redirect: { name: 'admin-orders' },
    },
  ],
})

router.beforeEach((to) => {
  const auth = useAuthStore()

  if (to.meta.requiresAuth && !auth.isAuthenticated) {
    return { name: 'login' }
  }

  if (to.meta.requiresAdmin && auth.user?.role !== 'admin') {
    auth.clear()
    return { name: 'login' }
  }

  if (to.meta.guest && auth.isAuthenticated) {
    if (auth.user?.role === 'admin') {
      return { name: 'admin-orders' }
    }
    auth.clear()
  }
})

export default router
