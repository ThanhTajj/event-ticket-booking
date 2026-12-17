<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { bookingError, fetchBookings, formatBookingDate } from '../services/bookingService'
import { formatStatus } from '../services/display'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import EmptyState from '../components/common/EmptyState.vue'
import PaginationControls from '../components/common/PaginationControls.js'

const bookings = ref([])
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const pagination = ref(null)
const page = ref(Math.max(1, parseInt(route?.query?.page, 10) || 1))
const loading = ref(false)
const errorMessage = ref('')
let controller

async function load() {
  controller?.abort()
  const current = new AbortController()
  controller = current
  loading.value = true
  errorMessage.value = ''
  bookings.value = []
  try {
    const data = await fetchBookings(page.value, current.signal)
    if (controller !== current) return
    if (page.value > data.pagination.last_page) {
      page.value = Math.max(1, data.pagination.last_page)
      syncUrl()
      return load()
    }
    bookings.value = data.bookings
    pagination.value = data.pagination
  } catch (error) {
    if (controller !== current || error.code === 'ERR_CANCELED') return
    bookings.value = []
    errorMessage.value = bookingError(error)
  } finally {
    if (controller === current) loading.value = false
  }
}

function goToPage(next) {
  if (loading.value || next < 1 || next > pagination.value.last_page) return
  page.value = next
  syncUrl()
  load()
}

function syncUrl() {
  if (!router) return
  const query = { ...route.query }
  if (page.value > 1) query.page = String(page.value)
  else delete query.page
  router.replace({ query })
}

watch(() => auth.user?.id, (userId) => {
  bookings.value = []
  pagination.value = null
  page.value = Math.max(1, parseInt(route?.query?.page, 10) || 1)
  errorMessage.value = ''
  if (userId == null) {
    controller?.abort()
    loading.value = false
    return
  }
  load()
}, { immediate: true })

if (router) onBeforeRouteUpdate((to) => {
  const nextPage = Math.max(1, parseInt(to.query.page, 10) || 1)
  if (nextPage === page.value || auth.user?.id == null) return
  page.value = nextPage
  load()
})

onBeforeUnmount(() => {
  controller?.abort()
  controller = null
})
</script>

<template>
  <section class="bookings" aria-labelledby="bookings-title">
    <h1 id="bookings-title">Đơn đặt vé</h1>
    <LoadingState v-if="loading" message="Đang tải đơn đặt vé…" />
    <ErrorState v-else-if="errorMessage" title="Không thể tải đơn đặt vé" :message="errorMessage" @retry="load" />
    <EmptyState v-else-if="!bookings.length" title="Bạn chưa có đơn đặt vé nào" description="Các đơn đặt vé của bạn sẽ xuất hiện tại đây." />
    <template v-else>
      <article v-for="booking in bookings" :key="booking.id" class="booking-card">
        <h2><RouterLink :to="{ name: 'booking-detail', params: { id: booking.code } }">{{ booking.code }}</RouterLink></h2>
        <p>{{ booking.event.name }}</p>
        <p>Trạng thái: {{ formatStatus(booking.status) }}</p>
        <p>Tổng tiền: {{ booking.total_amount }}</p>
        <p>Ngày tạo: {{ formatBookingDate(booking.created_at) }}</p>
        <p>Hết hạn: {{ formatBookingDate(booking.expires_at) }}</p>
        <ul><li v-for="item in booking.booking_items" :key="item.ticket_type_id">{{ item.ticket_type_name }} × {{ item.quantity }} — {{ item.subtotal }}</li></ul>
        <RouterLink :to="{ name: 'booking-detail', params: { id: booking.code } }">Xem chi tiết</RouterLink>
      </article>
      <PaginationControls
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        :from="pagination.from"
        :to="pagination.to"
        :loading="loading"
        noun="đơn đặt vé"
        @change="goToPage"
      />
    </template>
  </section>
</template>

<style scoped>
.bookings { display: grid; gap: var(--space-4); }
.booking-card { padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); overflow-wrap: anywhere; }
.booking-card a { color: var(--color-primary); }
</style>
