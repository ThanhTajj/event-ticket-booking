import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { safeRedirect } from './redirect'

const routes = [
  {
    path: '/',
    name: 'home',
    component: () => import('../views/HomeView.vue'),
    meta: { title: 'Trang chủ' },
  },
  {
    path: '/events',
    name: 'events',
    component: () => import('../views/EventListView.vue'),
    meta: { title: 'Sự kiện' },
  },
  {
    path: '/events/:slug',
    name: 'event-detail',
    component: () => import('../views/EventDetailView.vue'),
    meta: { title: 'Chi tiết sự kiện' },
  },
  {
    path: '/login',
    name: 'login',
    component: () => import('../views/LoginView.vue'),
    meta: { title: 'Đăng nhập', guestOnly: true },
  },
  {
    path: '/register',
    name: 'register',
    component: () => import('../views/RegisterView.vue'),
    meta: { title: 'Đăng ký', guestOnly: true },
  },
  {
    path: '/forbidden',
    name: 'forbidden',
    component: () => import('../views/ForbiddenView.vue'),
    meta: { title: 'Không có quyền truy cập' },
  },
  {
    path: '/auth-unavailable',
    name: 'auth-unavailable',
    component: () => import('../views/AuthUnavailableView.vue'),
    meta: { title: 'Không thể xác thực' },
  },
  {
    path: '/my-bookings',
    name: 'my-bookings',
    component: () => import('../views/MyBookingsView.vue'),
    meta: { title: 'Vé đã đặt', requiresAuth: true },
  },
  {
    path: '/my-bookings/:id',
    name: 'booking-detail',
    component: () => import('../views/BookingDetailView.vue'),
    meta: { title: 'Chi tiết đơn đặt vé', requiresAuth: true },
  },
  {
    path: '/admin',
    component: () => import('../layouts/AdminLayout.vue'),
    meta: { requiresAuth: true, requiresAdmin: true, adminLayout: true },
    children: [
      {
        path: '',
        name: 'admin',
        component: () => import('../views/AdminDashboardView.vue'),
        meta: { title: 'Tổng quan quản trị' },
      },
      {
        path: 'events',
        name: 'admin-events',
        component: () => import('../views/AdminView.vue'),
        meta: { title: 'Quản lý sự kiện' },
      },
    ],
  },
]

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
  scrollBehavior: () => ({ top: 0 }),
})

router.beforeEach(async (to) => {
  if (to.name === 'auth-unavailable') return true

  const auth = useAuthStore()
  try {
    await auth.initialize()
  } catch {
    return { name: 'auth-unavailable', query: { redirect: to.fullPath } }
  }

  if ((to.meta.requiresAuth || to.meta.requiresAdmin) && !auth.isAuthenticated) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }
  if (to.meta.requiresAdmin && !auth.isAdmin) return { name: 'forbidden' }
  if (to.meta.guestOnly && auth.isAuthenticated) return safeRedirect(to.query.redirect, router)
})

router.afterEach((to) => {
  document.title = to.meta.title
    ? `${to.meta.title} | Event Ticket Booking`
    : 'Event Ticket Booking'
})

export default router
