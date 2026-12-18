<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { bookingError, canCancelBookingStatus, fetchBooking, formatBookingDate } from '../services/bookingService'
import { formatStatus, formatStatusReason } from '../services/display'
import { useBookingStore } from '../stores/booking'
import { confirmedTickets } from '../services/ticketQr'
import { confirmDialog } from '../composables/useDialog'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import EmptyState from '../components/common/EmptyState.vue'
import TicketCard from '../components/tickets/TicketCard.vue'

const route = useRoute()
const auth = useAuthStore()
const bookingStore = useBookingStore()
const booking = ref(null)
const loading = ref(false)
const errorMessage = ref('')
const cancelError = ref('')
const notFound = ref(false)
let controller
let generation = 0

function resolveTicketTypeName(ticket, items) {
  const direct =
    ticket?.ticket_type_name ||
    ticket?.ticketTypeName ||
    ticket?.ticket_type?.name ||
    ticket?.type_name
  if (direct) return direct

  if (!Array.isArray(items) || !items.length) return ''

  const matchedItem =
    items.find((item) => ticket?.booking_item_id != null && item.id === ticket.booking_item_id) ||
    items.find((item) => ticket?.ticket_type_id != null && item.ticket_type_id === ticket.ticket_type_id) ||
    (items.length === 1 ? items[0] : null)

  return matchedItem?.ticket_type_name || matchedItem?.ticket_type?.name || ''
}

const issuedTickets = computed(() => {
  const currentBooking = booking.value
  const tickets = confirmedTickets(currentBooking) || []
  const items = currentBooking?.booking_items || []

  return tickets.map((ticket) => ({
    ...ticket,
    ticket_type_name: resolveTicketTypeName(ticket, items),
  }))
})

const canManageBooking = computed(() => {
  return (
    booking.value?.status === 'PENDING_PAYMENT' &&
    booking.value?.expires_at &&
    new Date(booking.value.expires_at).getTime() > Date.now()
  )
})

async function load() {
  controller?.abort()
  const current = new AbortController()
  controller = current
  loading.value = true
  errorMessage.value = ''
  notFound.value = false
  try {
    const result = await fetchBooking(route.params.id, current.signal)
    if (controller === current) booking.value = result
  } catch (error) {
    if (controller !== current || error.code === 'ERR_CANCELED') return
    booking.value = null
    if (error.apiStatus === 404) notFound.value = true
    else errorMessage.value = bookingError(error)
  } finally {
    if (controller === current) loading.value = false
  }
}

async function cancel() {
  if (!canManageBooking.value ||
    !canCancelBookingStatus(booking.value.status) ||
    bookingStore.isCancelling(booking.value.code)) return
  return confirmDialog({
    title: 'Xác nhận hủy đơn đặt vé?',
    message: 'Bạn có chắc chắn muốn hủy đơn đặt vé này? Vé đang giữ sẽ được hoàn lại và thao tác không thể hoàn tác.',
    confirmLabel: 'Xác nhận hủy',
    cancelLabel: 'Giữ đơn đặt vé',
    variant: 'danger',
    loadingLabel: 'Đang hủy…',
    onConfirm: async () => {
      const currentGeneration = generation
      const code = booking.value.code
      cancelError.value = ''
      try {
        const result = await bookingStore.cancel(code)
        if (generation === currentGeneration && result) booking.value = result
      } catch (error) {
        if (generation !== currentGeneration) return
        cancelError.value = bookingError(error)
        if (error.apiCode === 'BOOKING_NOT_CANCELLABLE' || !error.apiStatus || error.apiStatus >= 500) await load()
      }
    },
  })
}

watch(() => [route.params.id, auth.user?.id], ([id, userId]) => {
  generation++
  booking.value = null
  cancelError.value = ''
  if (typeof id === 'string' && userId != null) load()
}, { immediate: true })
onBeforeUnmount(() => {
  generation++
  controller?.abort()
  controller = null
})
</script>

<template>
  <section class="detail" aria-label="Chi tiết đơn đặt vé">
    <RouterLink :to="{ name: 'my-bookings' }">← Đơn đặt vé</RouterLink>
    <LoadingState v-if="loading" message="Đang tải đơn đặt vé…" />
    <EmptyState v-else-if="notFound" title="Không tìm thấy đơn đặt vé" description="Đơn đặt vé không tồn tại hoặc không còn khả dụng." />
    <ErrorState v-else-if="errorMessage" title="Không thể tải đơn đặt vé" :message="errorMessage" @retry="load" />
    <article v-else-if="booking" class="card">
      <h1>Mã đặt vé: {{ booking.code }}</h1>
      <h2>{{ booking.event.name }}</h2>
      <p>{{ booking.event.location }} · {{ formatBookingDate(booking.event.start_at) }}</p>
      <p>Trạng thái: {{ formatStatus(booking.status) }}</p>
      <p v-if="booking.status === 'EXPIRED'" class="expired-notice" role="status">
        Đơn đặt vé đã hết hạn thanh toán. Vé đã giữ đã được hoàn lại vào kho.
      </p>
      <p>Tổng tiền: {{ booking.total_amount }}</p>
      <p>Ngày tạo: {{ formatBookingDate(booking.created_at) }}</p>
      <p>Hết hạn: {{ formatBookingDate(booking.expires_at) }}</p>
      <h2>Danh sách vé</h2>
      <ul><li v-for="item in booking.booking_items" :key="item.id">{{ item.ticket_type_name }} × {{ item.quantity }} — Đơn giá: {{ item.unit_price_snapshot }}, thành tiền: {{ item.subtotal }}</li></ul>
      <template v-if="booking.payments?.length">
        <h2>Thanh toán</h2>
        <ul><li v-for="payment in booking.payments" :key="payment.id">{{ payment.provider }} — {{ formatStatus(payment.status) }} — {{ payment.amount }} ({{ formatBookingDate(payment.paid_at || payment.created_at) }})</li></ul>
      </template>
      <template v-if="booking.status_history?.length">
        <h2>Lịch sử trạng thái</h2>
        <ul><li v-for="(entry, index) in booking.status_history" :key="index">{{ entry.from_status ? formatStatus(entry.from_status) : 'Đã tạo' }} → {{ formatStatus(entry.to_status) }} — {{ formatBookingDate(entry.created_at) }} <span v-if="entry.reason">({{ formatStatusReason(entry.reason) }})</span></li></ul>
      </template>
      <section v-if="issuedTickets.length" class="issued-tickets" aria-labelledby="issued-tickets-title">
        <h2 id="issued-tickets-title">Vé đã phát hành</h2>
        <div class="ticket-list">
          <TicketCard v-for="ticket in issuedTickets" :key="ticket.id" :ticket="ticket" />
        </div>
      </section>
      <p v-if="cancelError" class="error" role="alert">{{ cancelError }}</p>
      <RouterLink
        v-if="canManageBooking"
        class="button"
        :to="{ name: 'checkout', params: { id: booking.code } }"
      >
        Tiếp tục thanh toán
      </RouterLink>
      <button v-if="canManageBooking && canCancelBookingStatus(booking.status)" type="button" :disabled="bookingStore.isCancelling(booking.code)" @click="cancel">{{ bookingStore.isCancelling(booking.code) ? 'Đang hủy…' : 'Hủy đặt vé' }}</button>
    </article>
  </section>
</template>

<style scoped>
.detail { display: grid; gap: var(--space-4); }
.detail > a { color: var(--color-primary); }
.card { display: grid; gap: var(--space-3); padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); overflow-wrap: anywhere; }
.card h2 { margin-top: var(--space-3); }
.card button { justify-self: start; }
.issued-tickets { display: grid; gap: var(--space-3); }
.ticket-list { display: grid; gap: var(--space-4); }
.error { color: var(--color-danger); }
.expired-notice { color: var(--color-text-muted); font-weight: 700; }
button:disabled { opacity: 0.5; cursor: not-allowed; }
</style>