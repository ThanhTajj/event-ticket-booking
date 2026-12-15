<script setup>
import { useRoute, useRouter } from 'vue-router'
import { safeRedirect } from '../router/redirect'

const route = useRoute()
const router = useRouter()

function retry() {
  router.replace(safeRedirect(route.query.redirect, router, { allowGuest: true }))
}
</script>

<template>
  <section class="placeholder-view">
    <h1>Không thể xác minh phiên đăng nhập</h1>
    <p>Vui lòng kiểm tra kết nối và thử lại.</p>
    <button type="button" @click="retry">Thử lại</button>
  </section>
</template>
