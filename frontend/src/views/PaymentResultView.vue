<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { bookingError, fetchBooking, formatBookingDate } from '../services/bookingService'
import {
  fetchBookingPayment,
  formatVnd,
  paymentError,
  paymentExpired,
  paymentOutcome,
} from '../services/paymentService'
import { confirmedTickets } from '../services/ticketQr'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import TicketCard from '../components/tickets/TicketCard.vue'

const route = useRoute()
const auth = useAuthStore()
const booking = ref(null)
const payment = ref(null)
const loading = ref(false)
const errorMessage = ref('')
const notFound = ref(false)
let controller = null
let generation = 0

const outcome = computed(() => paymentOutcome(booking.value, payment.value))

const canReturnToCheckout = computed(() =>
  booking.value?.status === 'PENDING_PAYMENT' &&
  !paymentExpired(payment.value) &&
  payment.value?.status === 'PENDING',
)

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

async function load() {
  generation++
  const currentGeneration = generation
  controller?.abort()
  const requestController = new AbortController()
  controller = requestController
  loading.value = true
  errorMessage.value = ''
  notFound.value = false

  try {
    const [loadedBooking, loadedPayment] = await Promise.all([
      fetchBooking(route.params.id, requestController.signal),
      fetchBookingPayment(route.params.id, requestController.signal).catch((error) => {
        if (error.apiStatus === 404) return null
        throw error
      }),
    ])
    if (generation !== currentGeneration) return
    if (loadedPayment && loadedPayment.booking_id !== loadedBooking.id) {
      throw new Error('Phản hồi thanh toán không khớp với đơn đặt vé.')
    }
    booking.value = loadedBooking
    payment.value = loadedPayment
  } catch (error) {
    if (generation !== currentGeneration || error.code === 'ERR_CANCELED') return
    booking.value = null
    payment.value = null
    if (error.apiStatus === 404) notFound.value = true
    else errorMessage.value = error.apiCode ? paymentError(error) : bookingError(error)
  } finally {
    if (generation === currentGeneration) loading.value = false
  }
}

watch(() => [route.params.id, auth.user?.id], ([id, userId]) => {
  if (typeof id === 'string' && userId != null) load()
}, { immediate: true })

onBeforeUnmount(() => {
  generation++
  controller?.abort()
})
</script>

<template>
  <section class="result-page" aria-label="Kết quả thanh toán">
    <LoadingState v-if="loading" message="Đang kiểm tra kết quả thanh toán…" />
    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải kết quả"
      :message="errorMessage"
      @retry="load"
    />
    <div v-else-if="notFound" class="result-card result-error" role="alert">
      <h1>Không tìm thấy đơn thanh toán</h1>
      <p>Đơn đặt vé không tồn tại hoặc không thuộc tài khoản hiện tại.</p>
      <RouterLink class="button button-secondary" :to="{ name: 'my-bookings' }">Về đơn đã đặt</RouterLink>
    </div>

    <article v-else-if="booking" class="result-card" :class="`result-${outcome}`">
      <div class="result-icon" aria-hidden="true">
        {{ outcome === 'success' ? '✓' : outcome === 'waiting' ? '…' : '!' }}
      </div>

      <template v-if="outcome === 'success'">
        <p class="eyebrow">Thanh toán thành công</p>
        <h1>Đơn đặt vé đã được xác nhận</h1>
        <p>Backend đã xác minh giao dịch và phát hành vé cho đơn {{ booking.code }}.</p>
        <div class="booking-summary">
          <div><span>Mã đơn</span><strong>{{ booking.code }}</strong></div>
          <div><span>Sự kiện</span><strong>{{ booking.event.name }}</strong></div>
          <div><span>Số tiền</span><strong>{{ formatVnd(booking.total_amount) }}</strong></div>
        </div>
        <section v-if="issuedTickets.length" class="tickets" aria-labelledby="tickets-title">
          <h2 id="tickets-title">Vé đã phát hành</h2>
          <div class="ticket-list">
            <TicketCard v-for="ticket in issuedTickets" :key="ticket.id" :ticket="ticket" />
          </div>
        </section>
        <div class="actions">
          <RouterLink class="button" :to="{ name: 'booking-detail', params: { id: booking.code } }">Xem vé</RouterLink>
          <RouterLink class="button button-secondary" :to="{ name: 'home' }">Khám phá sự kiện khác</RouterLink>
        </div>
      </template>

      <template v-else-if="outcome === 'review'">
        <p class="eyebrow">Cần đối soát</p>
        <h1>Giao dịch đang được kiểm tra</h1>
        <p>
          Backend đã ghi nhận thanh toán, nhưng đơn không còn đủ điều kiện để tự động phát hành vé.
          Không có vé hợp lệ nào được tạo trong trạng thái này.
        </p>
        <div class="booking-summary">
          <div><span>Mã đơn</span><strong>{{ booking.code }}</strong></div>
          <div><span>Trạng thái</span><strong>Chờ đối soát thanh toán</strong></div>
        </div>
        <p class="support-note">
          Vui lòng liên hệ bộ phận hỗ trợ và cung cấp mã đơn cùng thời điểm chuyển khoản. Không thực hiện thêm giao dịch cho đơn này nếu chưa được hướng dẫn.
        </p>
        <div class="actions">
          <RouterLink class="button button-secondary" :to="{ name: 'booking-detail', params: { id: booking.code } }">Xem chi tiết đơn</RouterLink>
          <RouterLink class="button button-secondary" :to="{ name: 'home' }">Danh sách sự kiện</RouterLink>
        </div>
      </template>

      <template v-else-if="outcome === 'expired'">
        <p class="eyebrow">Thanh toán hết hạn</p>
        <h1>Đơn đặt vé đã hết thời hạn</h1>
        <p>
          Đơn {{ booking.code }} không còn thời gian thanh toán. Vé đang được giữ đã được hoặc sẽ được hoàn kho theo xử lý của backend.
        </p>
        <div class="booking-summary">
          <div><span>Mã đơn</span><strong>{{ booking.code }}</strong></div>
          <div><span>Hết hạn</span><strong>{{ formatBookingDate(booking.expires_at) }}</strong></div>
        </div>
        <div class="actions">
          <RouterLink class="button" :to="{ name: 'event-detail', params: { slug: booking.event.slug } }">Đặt vé lại nếu còn chỗ</RouterLink>
          <RouterLink class="button button-secondary" :to="{ name: 'my-bookings' }">Đơn đã đặt</RouterLink>
        </div>
      </template>

      <template v-else-if="outcome === 'cancelled'">
        <p class="eyebrow">Đơn đã hủy</p>
        <h1>Đơn đặt vé đã bị hủy</h1>
        <p>Đơn {{ booking.code }} không còn khả dụng để thanh toán và không có vé được phát hành.</p>
        <div class="actions">
          <RouterLink class="button" :to="{ name: 'event-detail', params: { slug: booking.event.slug } }">Đặt vé lại nếu còn chỗ</RouterLink>
          <RouterLink class="button button-secondary" :to="{ name: 'my-bookings' }">Đơn đã đặt</RouterLink>
        </div>
      </template>

      <template v-else-if="outcome === 'failed'">
        <p class="eyebrow">Thanh toán thất bại</p>
        <h1>Giao dịch chưa được xác nhận</h1>
        <p>Không có trạng thái thanh toán thành công hoặc vé được phát hành cho đơn {{ booking.code }}.</p>
        <div class="actions">
          <button type="button" class="button" @click="load">Kiểm tra lại</button>
          <RouterLink class="button button-secondary" :to="{ name: 'my-bookings' }">Đơn đã đặt</RouterLink>
        </div>
      </template>

      <template v-else>
        <p class="eyebrow">Đang chờ xác nhận</p>
        <h1>Hệ thống đang chờ ngân hàng</h1>
        <p>
          Giao dịch của đơn {{ booking.code }} chưa được backend xác nhận. Bạn có thể quay lại Checkout nếu thời gian thanh toán còn hiệu lực.
        </p>
        <div class="actions">
          <RouterLink
            v-if="canReturnToCheckout"
            class="button"
            :to="{ name: 'checkout', params: { id: booking.code } }"
          >
            Quay lại Checkout
          </RouterLink>
          <button v-else type="button" class="button" @click="load">Tải lại trạng thái</button>
          <RouterLink class="button button-secondary" :to="{ name: 'booking-detail', params: { id: booking.code } }">Chi tiết đơn</RouterLink>
        </div>
      </template>
    </article>
  </section>
</template>

<style scoped>
.result-page { max-width: 820px; margin: 0 auto; }
.result-card { display: grid; gap: var(--space-4); justify-items: center; padding: var(--space-12) var(--space-8); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); box-shadow: var(--shadow-sm); text-align: center; }
.result-card h1 { font-size: clamp(1.75rem, 5vw, 2.5rem); line-height: 1.15; }
.result-card > p:not(.eyebrow) { max-width: 640px; color: var(--color-text-muted); line-height: 1.6; }
.result-icon { width: 72px; height: 72px; display: grid; place-items: center; border-radius: 50%; color: #166534; background: #dcfce7; font-size: 2rem; font-weight: 800; }
.result-waiting .result-icon { color: #92400e; background: #fef3c7; }
.result-review .result-icon, .result-expired .result-icon, .result-cancelled .result-icon, .result-failed .result-icon, .result-error .result-icon { color: #991b1b; background: #fee2e2; }
.booking-summary { width: 100%; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--space-3); padding: var(--space-4); border-radius: var(--radius-md); background: var(--color-background); }
.booking-summary > div { display: grid; gap: var(--space-1); min-width: 0; }
.booking-summary span { color: var(--color-text-muted); font-size: 0.875rem; }
.booking-summary strong { overflow-wrap: anywhere; }
.tickets { width: 100%; text-align: left; }
.tickets h2 { margin-bottom: var(--space-3); text-align: center; }
.ticket-list { display: grid; gap: var(--space-4); }
.support-note { padding: var(--space-4); border-radius: var(--radius-sm); background: #fffbeb; color: #92400e !important; }
.actions { display: flex; flex-wrap: wrap; justify-content: center; gap: var(--space-3); }
@media (max-width: 600px) {
  .result-card { padding: var(--space-8) var(--space-4); }
  .booking-summary { grid-template-columns: 1fr; }
  .actions { flex-direction: column; }
  .actions .button { width: 100%; }
}
</style>
