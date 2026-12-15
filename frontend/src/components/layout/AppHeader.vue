<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '../../stores/auth'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const isMenuOpen = ref(false)
const isLoggingOut = ref(false)
const logoutNotice = ref('')
const logoutSucceeded = ref(false)

const primaryLinks = computed(() => [
  { label: 'Trang chủ', to: '/' },
  { label: 'Sự kiện', to: '/events' },
  ...(auth.isAuthenticated ? [{ label: 'Vé đã đặt', to: '/my-bookings' }] : []),
  ...(auth.isAdmin ? [{ label: 'Quản trị', to: '/admin' }] : []),
])

async function logout() {
  if (isLoggingOut.value) return
  isLoggingOut.value = true
  try {
    logoutSucceeded.value = await auth.logout()
    logoutNotice.value = logoutSucceeded.value
      ? 'Bạn đã đăng xuất.'
      : 'Bạn đã đăng xuất trên thiết bị này, nhưng máy chủ chưa xác nhận thu hồi mã truy cập. Mã có thể vẫn còn hiệu lực cho đến khi bị thu hồi hoặc hết hạn.'
  } finally {
    closeMenu()
    isLoggingOut.value = false
  }
  await router.replace('/')
}

// Event detail is a sibling route of /events, so Events is highlighted there explicitly.
function isEventDetail(link) {
  return link.to === '/events' && route.name === 'event-detail'
}

function closeMenu() {
  isMenuOpen.value = false
}

function toggleMenu() {
  isMenuOpen.value = !isMenuOpen.value
}

function handleKeydown(event) {
  if (event.key === 'Escape') {
    closeMenu()
  }
}

function handleResize() {
  if (window.innerWidth > 768) {
    closeMenu()
  }
}

watch(
  () => route.fullPath,
  () => closeMenu(),
)

onMounted(() => {
  window.addEventListener('keydown', handleKeydown)
  window.addEventListener('resize', handleResize)
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown)
  window.removeEventListener('resize', handleResize)
})
</script>

<template>
  <header class="app-header">
    <div class="header-inner">
      <RouterLink
        class="brand"
        to="/"
        aria-label="Trang chủ Event Booking"
        @click="closeMenu"
      >
        <span class="brand-mark" aria-hidden="true">EB</span>
        <span>Event Booking</span>
      </RouterLink>

      <nav class="desktop-navigation" aria-label="Điều hướng chính">
        <RouterLink
          v-for="link in primaryLinks"
          :key="`${link.label}-${link.to}`"
          class="nav-link"
          :active-class="link.to === '/' ? 'nav-link-inactive' : 'nav-link-active'"
          :class="{ 'nav-link-active': isEventDetail(link) }"
          exact-active-class="nav-link-active"
          :to="link.to"
        >
          {{ link.label }}
        </RouterLink>
      </nav>

      <div class="account-actions">
        <span v-if="auth.isAuthenticated" class="account-placeholder">{{ auth.user.name }}</span>
        <button v-if="auth.isAuthenticated" class="button-secondary" type="button" :disabled="isLoggingOut" @click="logout">
          {{ isLoggingOut ? 'Đang đăng xuất…' : 'Đăng xuất' }}
        </button>
        <RouterLink v-if="!auth.isAuthenticated" class="button button-secondary" to="/login">
          Đăng nhập
        </RouterLink>
        <RouterLink v-if="!auth.isAuthenticated" class="button" to="/register">
          Đăng ký
        </RouterLink>
      </div>

      <button
        class="menu-toggle"
        type="button"
        :aria-label="isMenuOpen ? 'Đóng menu điều hướng' : 'Mở menu điều hướng'"
        :aria-expanded="isMenuOpen"
        aria-controls="mobile-navigation"
        @click="toggleMenu"
      >
        <span aria-hidden="true">{{ isMenuOpen ? 'Đóng' : 'Danh mục' }}</span>
      </button>
    </div>

    <nav
      v-if="isMenuOpen"
      id="mobile-navigation"
      class="mobile-navigation"
      aria-label="Điều hướng trên điện thoại"
    >
      <RouterLink
        v-for="link in primaryLinks"
        :key="`mobile-${link.label}-${link.to}`"
        class="mobile-nav-link"
        :active-class="link.to === '/' ? 'mobile-nav-link-inactive' : 'mobile-nav-link-active'"
        :class="{ 'mobile-nav-link-active': isEventDetail(link) }"
        exact-active-class="mobile-nav-link-active"
        :to="link.to"
      >
        {{ link.label }}
      </RouterLink>

      <span v-if="auth.isAuthenticated" class="mobile-account-placeholder">{{ auth.user.name }}</span>

      <div class="mobile-auth-actions">
        <button v-if="auth.isAuthenticated" class="button-secondary" type="button" :disabled="isLoggingOut" @click="logout">
          {{ isLoggingOut ? 'Đang đăng xuất…' : 'Đăng xuất' }}
        </button>
        <RouterLink v-if="!auth.isAuthenticated" class="button button-secondary" to="/login">
          Đăng nhập
        </RouterLink>
        <RouterLink v-if="!auth.isAuthenticated" class="button" to="/register">
          Đăng ký
        </RouterLink>
      </div>
    </nav>
    <p
      v-if="logoutNotice"
      class="header-error"
      :class="logoutSucceeded ? 'auth-success' : 'auth-error'"
      :role="logoutSucceeded ? 'status' : 'alert'"
    >
      {{ logoutNotice }}
    </p>
  </header>
</template>
