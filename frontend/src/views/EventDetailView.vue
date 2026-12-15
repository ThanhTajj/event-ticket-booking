<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { fetchEvent, resolveEventImageUrl } from '../services/eventService'
import { bookingError } from '../services/bookingService'
import { requestError } from '../services/display'
import { useAuthStore } from '../stores/auth'
import { useBookingStore } from '../stores/booking'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import EmptyState from '../components/common/EmptyState.vue'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const bookingStore = useBookingStore()
const event = ref(null)
const quantities = ref({})
const quantityErrors = ref({})
const loading = ref(false)
const errorMessage = ref('')
const notFound = ref(false)
const imageFailed = ref(false)
const bookingErrorMessage = ref('')
let controller = null

const dateTimeFormat = new Intl.DateTimeFormat('vi-VN', {
  dateStyle: 'medium',
  timeStyle: 'short',
})

function formatDate(value) {
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '' : dateTimeFormat.format(date)
}

function priceInCents(price) {
  const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(String(price))
  if (!match) throw new Error('Giá vé không hợp lệ. Vui lòng thử lại.')
  return BigInt(match[1]) * 100n + BigInt((match[2] || '').padEnd(2, '0'))
}

function formatPrice(cents) {
  return `${(cents / 100n).toLocaleString('vi-VN')},${String(cents % 100n).padStart(2, '0')}`
}

const imageUrl = computed(() => {
  const path = resolveEventImageUrl(event.value?.image_path)
  if (!path) return null
  try {
    const url = new URL(path, window.location.origin)
    return ['http:', 'https:'].includes(url.protocol) ? url.href : null
  } catch {
    return null
  }
})

const totalQuantity = computed(() =>
  Object.values(quantities.value).reduce((total, quantity) => total + BigInt(quantity), 0n),
)
const totalPrice = computed(() =>
  event.value.ticket_types.reduce(
    (total, ticket) => total + priceInCents(ticket.price) * BigInt(quantities.value[ticket.id]),
    0n,
  ),
)
const unresolvedAttempt = computed(() =>
  bookingStore.attempt && ['pending', 'processing'].includes(bookingStore.attempt.status)
    ? bookingStore.attempt
    : null,
)
const attemptTotalPrice = computed(() =>
  unresolvedAttempt.value
    ? unresolvedAttempt.value.snapshot.items.reduce(
      (total, item) => total + priceInCents(item.unit_price) * BigInt(item.quantity),
      0n,
    )
    : 0n,
)

async function load() {
  controller?.abort()
  const current = new AbortController()
  controller = current
  loading.value = true
  event.value = null
  quantities.value = {}
  quantityErrors.value = {}
  imageFailed.value = false
  errorMessage.value = ''
  notFound.value = false

  try {
    const result = await fetchEvent(route.params.slug, current.signal)
    if (controller !== current) return
    for (const ticket of result.ticket_types) priceInCents(ticket.price)
    const saved = auth.user?.id == null
      ? {}
      : bookingStore.selections[String(auth.user.id)]?.[route.params.slug] || {}
    quantities.value = Object.fromEntries(result.ticket_types.map((ticket) => {
      const quantity = saved[ticket.id]
      return [ticket.id, Number.isSafeInteger(quantity) && quantity >= 0 &&
        (ticket.available_quantity == null || quantity <= ticket.available_quantity) ? quantity : 0]
    }))
    event.value = result
  } catch (error) {
    if (controller !== current || error.code === 'ERR_CANCELED') return
    if (error.apiStatus === 404) notFound.value = true
    else errorMessage.value = error.isAxiosError
      ? requestError(error)
      : error.message || 'Đã xảy ra lỗi. Vui lòng thử lại.'
  } finally {
    if (controller === current) loading.value = false
  }
}

function updateQuantity(ticket, input) {
  const value = input.value
  const quantity = value === '' ? 0 : Number(value)
  const max = ticket.available_quantity
  if (!/^\d*$/.test(value) || !Number.isSafeInteger(quantity) || quantity < 0) {
    quantityErrors.value[ticket.id] = 'Vui lòng nhập số lượng vé là số nguyên không âm.'
  } else if (max != null && quantity > max) {
    quantityErrors.value[ticket.id] = `Chỉ còn ${max} vé.`
  } else {
    quantities.value[ticket.id] = quantity
    quantityErrors.value[ticket.id] = ''
    bookingStore.saveSelection(auth.user?.id, route.params.slug, quantities.value)
  }
  input.value = String(quantities.value[ticket.id])
}

async function continueSelection() {
  if (bookingStore.creating ||
      (!unresolvedAttempt.value && Object.values(quantityErrors.value).some(Boolean))) return
  if (unresolvedAttempt.value && unresolvedAttempt.value.slug !== route.params.slug) return
  const items = event.value.ticket_types
    .map((ticket) => ({ ticket_type_id: ticket.id, quantity: quantities.value[ticket.id] }))
    .filter((item) => item.quantity > 0)
  if (!items.length && !unresolvedAttempt.value) return
  bookingStore.saveSelection(auth.user?.id, route.params.slug, quantities.value)
  if (!auth.isAuthenticated) {
    await router.push({ name: 'login', query: { redirect: route.fullPath } })
    return
  }
  bookingErrorMessage.value = ''
  try {
    const snapshot = {
      eventName: event.value.name,
      items: items.map((item) => {
        const ticket = event.value.ticket_types.find((entry) => entry.id === item.ticket_type_id)
        return {
          ...item,
          ticket_type_name: ticket.name,
          unit_price: String(ticket.price),
        }
      }),
    }
    const booking = await bookingStore.submit(
      event.value.id, items, auth.user.id, route.params.slug, snapshot,
    )
    if (booking) await router.push({ name: 'booking-detail', params: { id: booking.code } })
  } catch (error) {
    bookingErrorMessage.value = bookingError(error)
    if (error.apiStatus === 401) {
      await router.push({ name: 'login', query: { redirect: route.fullPath } })
    }
  }
}

watch(() => auth.user?.id, (userId, previousUserId) => {
  try {
    bookingStore.setAccount(userId)
    if (previousUserId !== undefined && String(userId) !== String(previousUserId) && event.value) {
      bookingErrorMessage.value = ''
      load()
    }
  } catch (error) {
    bookingErrorMessage.value = error.message || 'Không thể khôi phục yêu cầu đặt vé đã lưu.'
  }
}, { immediate: true })
watch(() => route.params.slug, (slug) => {
  if (typeof slug === 'string') load()
}, { immediate: true })
onBeforeUnmount(() => controller?.abort())
</script>

<template>
  <section class="detail-page" aria-label="Chi tiết sự kiện">
    <RouterLink class="back-link" :to="{ name: 'events' }">← Quay lại danh sách sự kiện</RouterLink>

    <LoadingState v-if="loading" />
    <EmptyState
      v-else-if="notFound"
      title="Không tìm thấy sự kiện"
      description="Sự kiện không tồn tại hoặc không còn khả dụng."
    />
    <ErrorState v-else-if="errorMessage" :message="errorMessage" @retry="load" />

    <template v-else-if="event">
      <article class="event-detail">
        <div class="event-media">
          <img v-if="imageUrl && !imageFailed" :src="imageUrl" :alt="event.name" @error="imageFailed = true" />
          <span v-else class="event-media-fallback" aria-hidden="true">{{ event.name?.charAt(0)?.toUpperCase() }}</span>
        </div>
        <div class="event-content">
          <p class="eyebrow">Chi tiết sự kiện</p>
          <h1>{{ event.name }}</h1>
          <dl class="event-meta">
            <div><dt>Địa điểm</dt><dd>{{ event.location }}</dd></div>
            <div><dt>Thời gian bắt đầu</dt><dd><time :datetime="event.start_at">{{ formatDate(event.start_at) }}</time></dd></div>
            <div><dt>Thời gian kết thúc</dt><dd><time :datetime="event.end_at">{{ formatDate(event.end_at) }}</time></dd></div>
          </dl>
          <p v-if="event.description" class="description">{{ event.description }}</p>
        </div>
      </article>

      <section class="tickets" aria-labelledby="tickets-title">
        <div class="section-header">
          <h2 id="tickets-title">Chọn vé</h2>
          <p>Chọn loại vé và số lượng bạn muốn đặt.</p>
        </div>
        <EmptyState
          v-if="event.ticket_types.length === 0"
          title="Không có vé khả dụng"
          description="Hiện không có loại vé nào cho sự kiện này."
        />
        <div v-else class="ticket-list">
          <article v-for="ticket in event.ticket_types" :key="ticket.id" class="ticket-card">
            <div class="ticket-info">
              <h3>{{ ticket.name }}</h3>
              <p v-if="ticket.description" class="ticket-description">{{ ticket.description }}</p>
              <p class="ticket-price">{{ formatPrice(priceInCents(ticket.price)) }}</p>
              <p v-if="ticket.sale_start_at" class="ticket-meta">Mở bán: <time :datetime="ticket.sale_start_at">{{ formatDate(ticket.sale_start_at) }}</time></p>
              <p v-if="ticket.sale_end_at" class="ticket-meta">Kết thúc bán: <time :datetime="ticket.sale_end_at">{{ formatDate(ticket.sale_end_at) }}</time></p>
              <p v-if="ticket.available_quantity != null" class="ticket-meta">Còn {{ ticket.available_quantity }} vé</p>
            </div>
            <div class="quantity-control">
              <label :for="`quantity-${ticket.id}`">Số lượng</label>
              <input
                :id="`quantity-${ticket.id}`"
                :value="quantities[ticket.id]"
                type="text"
                inputmode="numeric"
                pattern="[0-9]*"
                :aria-label="`Số lượng vé ${ticket.name}`"
                :aria-invalid="!!quantityErrors[ticket.id]"
                :aria-describedby="quantityErrors[ticket.id] ? `quantity-error-${ticket.id}` : undefined"
                :disabled="bookingStore.creating"
                @input="updateQuantity(ticket, $event.target)"
              />
              <p v-if="quantityErrors[ticket.id]" :id="`quantity-error-${ticket.id}`" class="quantity-error" role="alert">{{ quantityErrors[ticket.id] }}</p>
            </div>
          </article>
        </div>

        <div v-if="unresolvedAttempt" class="attempt-summary" role="status">
          <h3>Yêu cầu đặt vé đang cần xác minh</h3>
          <p>{{ unresolvedAttempt.snapshot.eventName }}</p>
          <ul>
            <li v-for="item in unresolvedAttempt.snapshot.items" :key="item.ticket_type_id">
              {{ item.ticket_type_name }} × {{ item.quantity }}
            </li>
          </ul>
          <p class="summary-label">Tổng tiền theo ảnh chụp khi gửi yêu cầu</p>
          <p class="summary-total">{{ formatPrice(attemptTotalPrice) }}</p>
          <p class="summary-hint">
            {{ unresolvedAttempt.status === 'processing'
              ? 'Máy chủ đang xử lý yêu cầu. Thử lại sẽ dùng cùng mã và lựa chọn đã lưu.'
              : 'Kết quả đặt vé trước chưa được xác nhận. Thử lại sẽ dùng cùng mã và lựa chọn đã lưu; trang không tự gửi lại khi tải.' }}
          </p>
        </div>

        <div class="selection-summary">
          <div>
            <p class="summary-label">{{ unresolvedAttempt ? 'Tổng tiền lựa chọn hiện tại (chưa gửi)' : 'Tổng tiền dự kiến' }}</p>
            <p class="summary-total" aria-live="polite">{{ formatPrice(totalPrice) }}</p>
            <p v-if="totalQuantity === 0n" class="summary-hint">Chọn ít nhất một vé để tiếp tục.</p>
            <p v-else class="summary-hint">Vé chưa được giữ cho đến khi đơn đặt vé được tạo.</p>
            <p v-if="bookingStore.attempt?.status === 'failed'" class="summary-hint" role="status">
              Máy chủ đã xác nhận yêu cầu trước không được tạo. Bạn có thể điều chỉnh lựa chọn và gửi yêu cầu mới.
            </p>
            <p v-if="bookingErrorMessage" class="quantity-error" role="alert">{{ bookingErrorMessage }}</p>
          </div>
          <div>
            <button type="button"
              :disabled="bookingStore.creating || (!unresolvedAttempt && (totalQuantity === 0n || Object.values(quantityErrors).some(Boolean))) || (unresolvedAttempt && unresolvedAttempt.slug !== route.params.slug)"
              @click="continueSelection">
              {{ bookingStore.creating ? 'Đang gửi yêu cầu…' : unresolvedAttempt ? 'Thử lại yêu cầu cần xác minh' : bookingStore.attempt?.status === 'failed' ? 'Gửi yêu cầu mới' : auth.isAuthenticated ? 'Đặt vé' : 'Đăng nhập để tiếp tục' }}
            </button>
            <RouterLink v-if="unresolvedAttempt && unresolvedAttempt.slug !== route.params.slug"
              :to="{ name: 'event-detail', params: { slug: unresolvedAttempt.slug } }">Quay lại sự kiện cần xác minh</RouterLink>
          </div>
        </div>
      </section>
    </template>
  </section>
</template>

<style scoped>
.detail-page { display: grid; gap: var(--space-6); }
.back-link { justify-self: start; color: var(--color-primary); font-weight: 700; }
.back-link:hover { text-decoration: underline; }
.event-detail, .ticket-card, .selection-summary {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
  box-shadow: var(--shadow-sm);
}
.attempt-summary {
  padding: var(--space-6);
  border: 1px solid var(--color-warning, #d97706);
  border-radius: var(--radius-md);
  background: var(--color-surface);
  overflow-wrap: anywhere;
}
.attempt-summary ul { margin: var(--space-3) 0; padding-left: var(--space-6); }
.attempt-summary .summary-total { margin: 0; }
.event-detail { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); overflow: hidden; }
.event-media { min-height: 260px; display: flex; align-items: center; justify-content: center; background: rgba(79, 70, 229, 0.08); }
.event-media img { width: 100%; height: 100%; object-fit: cover; }
.event-media-fallback { color: var(--color-primary); font-size: 4rem; font-weight: 800; }
.event-content { padding: var(--space-8); min-width: 0; }
h1 { margin: var(--space-2) 0 var(--space-6); font-size: clamp(1.75rem, 4vw, 2.5rem); line-height: 1.15; overflow-wrap: anywhere; }
.event-meta { display: grid; gap: var(--space-3); }
.event-meta dt, .summary-label { color: var(--color-text-muted); font-size: 0.875rem; font-weight: 700; }
.event-meta dd { margin: 0; overflow-wrap: anywhere; }
.description, .ticket-description { white-space: pre-wrap; overflow-wrap: anywhere; }
.description { margin-top: var(--space-6); }
.tickets { display: grid; gap: var(--space-4); }
.section-header p, .ticket-description, .ticket-meta, .summary-hint { color: var(--color-text-muted); }
.section-header p { margin-top: var(--space-1); }
.ticket-list { display: grid; gap: var(--space-3); }
.ticket-card { display: flex; justify-content: space-between; gap: var(--space-6); padding: var(--space-6); }
.ticket-info { min-width: 0; overflow-wrap: anywhere; }
.ticket-description { margin-top: var(--space-2); }
.ticket-price { margin: var(--space-3) 0; color: var(--color-primary); font-size: 1.25rem; font-weight: 800; }
.ticket-meta { font-size: 0.875rem; }
.quantity-control { flex: 0 0 150px; }
.quantity-control label { display: block; margin-bottom: var(--space-2); font-weight: 700; }
.quantity-error { margin-top: var(--space-2); color: var(--color-danger); font-size: 0.875rem; }
.selection-summary { display: flex; align-items: center; justify-content: space-between; gap: var(--space-4); padding: var(--space-6); }
.summary-total { font-size: 1.5rem; font-weight: 800; }
.summary-hint { font-size: 0.875rem; }
.selection-summary button:disabled { cursor: not-allowed; opacity: 0.5; }
@media (max-width: 768px) {
  .event-detail { grid-template-columns: 1fr; }
  .event-media { aspect-ratio: 16 / 9; min-height: 0; }
  .event-content { padding: var(--space-6); }
}
@media (max-width: 480px) {
  .ticket-card, .selection-summary { flex-direction: column; align-items: stretch; }
  .quantity-control { flex-basis: auto; }
}
</style>
