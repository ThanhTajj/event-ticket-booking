<script setup>
import { provide, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { alertDialog } from '../composables/useDialog'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const menuOpen = ref(false)
const loggingOut = ref(false)
const busy = ref(false)
provide('adminBusy', busy)
provide('adminAuth', auth)

watch(() => route.fullPath, () => { menuOpen.value = false })

async function logout() {
  if (loggingOut.value) return
  loggingOut.value = true
  const revoked = await auth.logout()
  if (!revoked) {
    await alertDialog({
      title: 'Đăng xuất chưa được xác nhận',
      message: 'Bạn đã đăng xuất trên thiết bị này, nhưng máy chủ chưa xác nhận thu hồi mã truy cập. Mã có thể vẫn còn hiệu lực cho đến khi bị thu hồi hoặc hết hạn.',
      confirmLabel: 'Đã hiểu',
      variant: 'warning',
    })
  }
  await router.replace('/')
}
</script>

<template>
  <div class="admin-shell">
    <header class="admin-header">
      <button class="button-secondary admin-menu" type="button" :aria-expanded="menuOpen"
        aria-controls="admin-navigation" @click="menuOpen = !menuOpen">
        {{ menuOpen ? 'Đóng danh mục' : 'Danh mục' }}
      </button>
      <strong>Quản trị hệ thống</strong>
      <div class="admin-account">
        <span>{{ auth.user?.name }}</span>
        <button type="button" class="button-secondary" :disabled="loggingOut || busy" @click="logout">
          {{ loggingOut ? 'Đang đăng xuất…' : 'Đăng xuất' }}
        </button>
      </div>
    </header>
    <div class="admin-body">
      <nav id="admin-navigation" class="admin-navigation" :class="{ open: menuOpen }" aria-label="Điều hướng quản trị">
        <RouterLink :to="{ name: 'admin' }" exact-active-class="active">Tổng quan</RouterLink>
        <RouterLink :to="{ name: 'admin-events' }" exact-active-class="active">Quản lý sự kiện</RouterLink>
        <RouterLink :to="{ name: 'admin-tickets' }" active-class="active">Vé đã bán</RouterLink>
        <RouterLink :to="{ name: 'admin-payment-reviews' }" active-class="active">Kiểm tra thanh toán</RouterLink>
        <RouterLink :to="{ name: 'admin-payment-statistics' }" exact-active-class="active">Thống kê thanh toán</RouterLink>
        <RouterLink :to="{ name: 'admin-check-in' }" exact-active-class="active">Check-in</RouterLink>
        <RouterLink :to="{ name: 'admin-check-in-history' }" exact-active-class="active">Lịch sử check-in</RouterLink>
        <RouterLink to="/">Quay lại trang chủ</RouterLink>
      </nav>
      <main id="main-content" class="admin-content"><RouterView /></main>
    </div>
  </div>
</template>

<style scoped>
.admin-shell { min-height: 100vh; }
.admin-header { display: flex; align-items: center; gap: var(--space-4); padding: var(--space-4) var(--space-6); background: var(--color-surface); border-bottom: 1px solid var(--color-border); }
.admin-account { margin-left: auto; display: flex; align-items: center; gap: var(--space-3); overflow-wrap: anywhere; }
.admin-body { display: flex; min-height: calc(100vh - 75px); }
.admin-navigation { flex: 0 0 230px; padding: var(--space-6) var(--space-4); background: var(--color-surface); border-right: 1px solid var(--color-border); }
.admin-navigation a { display: block; padding: var(--space-3); border-radius: var(--radius-sm); font-weight: 650; }
.admin-navigation a:hover, .admin-navigation a.active { color: var(--color-primary); background: rgba(79, 70, 229, 0.07); }
.admin-content { flex: 1; min-width: 0; padding: var(--space-8); }
.admin-menu { display: none; }
@media (max-width: 768px) {
  .admin-header { flex-wrap: wrap; padding: var(--space-4); }
  .admin-menu { display: inline-flex; }
  .admin-account { width: 100%; justify-content: space-between; }
  .admin-body { display: block; }
  .admin-navigation { display: none; border-right: 0; border-bottom: 1px solid var(--color-border); }
  .admin-navigation.open { display: block; }
  .admin-content { padding: var(--space-6) var(--space-4); }
}
</style>
