<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { useAuthStore } from '../stores/auth'
import { bookingError, fetchBookings, formatBookingDate } from '../services/bookingService'
import { formatStatus } from '../services/display'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import EmptyState from '../components/common/EmptyState.vue'

const bookings = ref([])
const auth = useAuthStore()
const pagination = ref(null)
const page = ref(1)
const loading = ref(false)
const errorMessage = ref('')
let controller

async function load() {
  controller?.abort()
  const current = new AbortController()
  controller = current
  loading.value = true
  errorMessage.value = ''
  try {
    const data = await fetchBookings(page.value, current.signal)
    if (controller !== current) return
    if (page.value > data.pagination.last_page) {
      page.value = Math.max(1, data.pagination.last_page)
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
  load()
}

watch(() => auth.user?.id, (userId) => {
  bookings.value = []
  pagination.value = null
  page.value = 1
  errorMessage.value = ''
  if (userId == null) {
    controller?.abort()
    loading.value = false
    return
  }
  load()
}, { immediate: true })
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
      <nav class="pagination" aria-label="Phân trang đơn đặt vé">
        <button type="button" :disabled="page <= 1" @click="goToPage(page - 1)">Trước</button>
        <span>Trang {{ pagination.current_page }} / {{ pagination.last_page }} ({{ pagination.total }} đơn đặt vé)</span>
        <button type="button" :disabled="page >= pagination.last_page" @click="goToPage(page + 1)">Tiếp theo</button>
      </nav>
    </template>
  </section>
</template>

<style scoped>
.bookings { display: grid; gap: var(--space-4); }
.booking-card { padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); overflow-wrap: anywhere; }
.booking-card a { color: var(--color-primary); }
.pagination { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: var(--space-4); }
button:disabled { opacity: 0.5; cursor: not-allowed; }
</style>
