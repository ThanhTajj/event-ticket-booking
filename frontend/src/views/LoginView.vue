<script setup>
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { safeRedirect } from '../router/redirect'
import { requestError, validationErrors } from '../services/display'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const email = ref('')
const password = ref('')
const showPassword = ref(false)
const loading = ref(false)
const message = ref('')
const errors = ref({})

async function submit() {
  if (loading.value) return
  loading.value = true
  message.value = ''
  errors.value = {}
  try {
    await auth.login({ email: email.value, password: password.value })
    await router.replace(safeRedirect(route.query.redirect, router))
  } catch (error) {
    if (error.authVerificationError) {
      const redirect = typeof route.query.redirect === 'string' ? route.query.redirect : '/'
      await router.replace({ name: 'auth-unavailable', query: { redirect } })
      return
    }
    message.value = error.apiStatus === 401
      ? 'Email hoặc mật khẩu không chính xác.'
      : requestError(error)
    errors.value = validationErrors(error.apiErrors)
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <section class="auth-card" aria-labelledby="login-title">
    <h1 id="login-title">Đăng nhập</h1>
    <p v-if="route.query.registered === '1'" class="auth-success" role="status">
      Tài khoản đã được tạo. Vui lòng đăng nhập.
    </p>
    <p v-if="message" class="auth-error" role="alert">{{ message }}</p>
    <form class="auth-form" @submit.prevent="submit">
      <div class="auth-field">
        <label for="login-email">Email</label>
        <input id="login-email" v-model="email" type="email" autocomplete="email" maxlength="255" required
          :aria-invalid="Boolean(errors.email)" :aria-describedby="errors.email ? 'login-email-error' : undefined">
        <p v-if="errors.email" id="login-email-error" class="auth-error">{{ errors.email.join(' ') }}</p>
      </div>
      <div class="auth-field">
        <label for="login-password">Mật khẩu</label>
        <div class="password-input">
          <input id="login-password" v-model="password" :type="showPassword ? 'text' : 'password'"
            autocomplete="current-password" maxlength="255" required :aria-invalid="Boolean(errors.password)"
            :aria-describedby="errors.password ? 'login-password-error' : undefined">
          <button type="button" class="password-toggle" :aria-label="showPassword ? 'Ẩn mật khẩu' : 'Hiện mật khẩu'"
            :aria-pressed="showPassword" @mousedown.prevent @click="showPassword = !showPassword">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
              stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z" />
              <circle cx="12" cy="12" r="3" />
              <path v-if="showPassword" d="M3 3l18 18" />
            </svg>
          </button>
        </div>
        <p v-if="errors.password" id="login-password-error" class="auth-error">{{ errors.password.join(' ') }}</p>
      </div>
      <button type="submit" :disabled="loading">{{ loading ? 'Đang đăng nhập…' : 'Đăng nhập' }}</button>
    </form>
    <p>Chưa có tài khoản? <RouterLink class="auth-link" :to="{ name: 'register', query: { redirect: route.query.redirect } }">Đăng ký</RouterLink></p>
  </section>
</template>

<style scoped>
.password-input {
  position: relative;
  display: block;
}

.password-input input {
  padding-right: 3rem;
}

.password-toggle {
  position: absolute;
  top: 50%;
  right: 2px;
  transform: translateY(-50%);
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  min-height: 0;
  padding: 0;
  border: 0;
  color: var(--color-text-muted);
  background: transparent;
}

.password-toggle:hover {
  color: var(--color-primary);
  background: rgba(79, 70, 229, 0.07);
}

.password-toggle:focus-visible {
  outline-offset: -3px;
}

.password-toggle svg {
  width: 20px;
  height: 20px;
}

/* Ẩn nút hiện mật khẩu và nút xóa mặc định trên Microsoft Edge / IE */
#login-password::-ms-reveal,
#login-password::-ms-clear {
  display: none;
}

/* Chừa khoảng trống bên phải cho nút .password-toggle tùy chỉnh */
.password-input {
  position: relative;
  display: inline-flex;
  align-items: center;
}

.password-input input {
  padding-right: 2.5rem;
}

.password-toggle {
  position: absolute;
  right: 0.5rem;
}
</style>
