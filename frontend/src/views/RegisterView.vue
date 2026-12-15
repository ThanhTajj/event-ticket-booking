<script setup>
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { requestError, validationErrors } from '../services/display'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const name = ref('')
const email = ref('')
const password = ref('')
const confirmation = ref('')
const loading = ref(false)
const message = ref('')
const errors = ref({})

async function submit() {
  if (loading.value) return
  message.value = ''
  errors.value = {}
  if (password.value !== confirmation.value) {
    errors.value = { password_confirmation: ['Mật khẩu xác nhận không khớp.'] }
    return
  }
  loading.value = true
  try {
    await auth.register({ name: name.value, email: email.value, password: password.value })
    await router.replace({ name: 'login', query: { registered: '1', redirect: route.query.redirect } })
  } catch (error) {
    message.value = requestError(error)
    errors.value = validationErrors(error.apiErrors)
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <section class="auth-card" aria-labelledby="register-title">
    <h1 id="register-title">Đăng ký</h1>
    <p v-if="message" class="auth-error" role="alert">{{ message }}</p>
    <form class="auth-form" @submit.prevent="submit">
      <div class="auth-field">
        <label for="register-name">Họ tên</label>
        <input id="register-name" v-model="name" autocomplete="name" maxlength="255" required
          :aria-invalid="Boolean(errors.name)" :aria-describedby="errors.name ? 'register-name-error' : undefined">
        <p v-if="errors.name" id="register-name-error" class="auth-error">{{ errors.name.join(' ') }}</p>
      </div>
      <div class="auth-field">
        <label for="register-email">Email</label>
        <input id="register-email" v-model="email" type="email" autocomplete="email" maxlength="255" required
          :aria-invalid="Boolean(errors.email)" :aria-describedby="errors.email ? 'register-email-error' : undefined">
        <p v-if="errors.email" id="register-email-error" class="auth-error">{{ errors.email.join(' ') }}</p>
      </div>
      <div class="auth-field">
        <label for="register-password">Mật khẩu</label>
        <input id="register-password" v-model="password" type="password" autocomplete="new-password" maxlength="255" required
          :aria-invalid="Boolean(errors.password)" :aria-describedby="errors.password ? 'register-password-error' : undefined">
        <p v-if="errors.password" id="register-password-error" class="auth-error">{{ errors.password.join(' ') }}</p>
      </div>
      <div class="auth-field">
        <label for="register-confirmation">Xác nhận mật khẩu</label>
        <input id="register-confirmation" v-model="confirmation" type="password" autocomplete="new-password" maxlength="255" required
          :aria-invalid="Boolean(errors.password_confirmation)"
          :aria-describedby="errors.password_confirmation ? 'register-confirmation-error' : undefined">
        <p v-if="errors.password_confirmation" id="register-confirmation-error" class="auth-error">{{ errors.password_confirmation.join(' ') }}</p>
      </div>
      <button type="submit" :disabled="loading">{{ loading ? 'Đang tạo tài khoản…' : 'Đăng ký' }}</button>
    </form>
    <p>Đã có tài khoản? <RouterLink class="auth-link" :to="{ name: 'login', query: { redirect: route.query.redirect } }">Đăng nhập</RouterLink></p>
  </section>
</template>

<style scoped>

</style>