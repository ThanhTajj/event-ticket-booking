<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import EmptyState from '../components/common/EmptyState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import LoadingState from '../components/common/LoadingState.vue'
import PaginationControls from '../components/common/PaginationControls.js'
import { listEvents } from '../services/adminEventService'
import { adminPaymentReviewError, listPaymentReviews } from '../services/adminPaymentReviewService'
import {
  resolveClientTimezone,
  REVIEW_BOOKING_STATUS_OPTIONS,
  REVIEW_PAYMENT_STATUS_OPTIONS,
  validatePaymentReviewFilters,
} from '../services/adminPaymentReviewValidation'
import { formatBookingDate } from '../services/bookingService'
import { formatStatus } from '../services/display'
import { formatVnd } from '../services/paymentService'

const busy = inject('adminBusy', ref(false))
const auth = inject('adminAuth', null)
const route = useRoute()
const router = useRouter()

const clientTimezone = resolveClientTimezone()

function parsePositiveInt(value) {
  if (typeof value !== 'string' || !/^[1-9]\d*$/.test(value.trim())) return ''
  return value.trim()
}

function parseDateParam(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value.trim())) return ''
  return value.trim()
}

function readFiltersFromQuery(query = {}) {
  return {
    keyword: typeof query.keyword === 'string' ? query.keyword.trim() : '',
    eventId: parsePositiveInt(query.event_id),
    bookingStatus: REVIEW_BOOKING_STATUS_OPTIONS.some((item) => item.value === query.booking_status)
      ? query.booking_status
      : '',
    paymentStatus: REVIEW_PAYMENT_STATUS_OPTIONS.some((item) => item.value === query.payment_status)
      ? query.payment_status
      : '',
    from: parseDateParam(query.from),
    to: parseDateParam(query.to),
    page: Math.max(1, Number.parseInt(query.page, 10) || 1),
  }
}

const initial = readFiltersFromQuery(route?.query)
const keywordInput = ref(initial.keyword)
const eventIdInput = ref(initial.eventId)
const bookingStatusInput = ref(initial.bookingStatus)
const paymentStatusInput = ref(initial.paymentStatus)
const fromInput = ref(initial.from)
const toInput = ref(initial.to)

const appliedFilters = ref({
  keyword: initial.keyword,
  event_id: initial.eventId,
  booking_status: initial.bookingStatus,
  payment_status: initial.paymentStatus,
  from: initial.from,
  to: initial.to,
})
const requestedPage = ref(initial.page)

const paymentReviews = ref([])
const pagination = ref({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
  from: null,
  to: null,
})

const events = ref([])
const eventsError = ref('')
const loading = ref(false)
const errorMessage = ref('')
const filterValidationError = ref('')
let controller = null

const hasActiveFilters = computed(() => Boolean(
  appliedFilters.value.keyword ||
  appliedFilters.value.event_id ||
  appliedFilters.value.booking_status ||
  appliedFilters.value.payment_status ||
  appliedFilters.value.from ||
  appliedFilters.value.to
))

function bookingStatusClass(status) {
  if (status === 'PAYMENT_REVIEW') return 'status-review'
  if (status === 'CONFIRMED') return 'status-confirmed'
  if (status === 'CANCELLED') return 'status-cancelled'
  return ''
}

function paymentStatusClass(status) {
  if (status === 'SUCCEEDED') return 'status-confirmed'
  if (status === 'REFUND_PENDING') return 'status-review'
  if (status === 'REFUNDED') return 'status-refunded'
  if (status === 'FAILED') return 'status-cancelled'
  return ''
}

function summarizeTickets(items = []) {
  if (!items.length) return '—'
  return items.map((item) => `${item.ticket_type_name} × ${item.quantity}`).join(', ')
}

function syncUrl() {
  if (!router) return
  const query = {}
  if (appliedFilters.value.keyword) query.keyword = appliedFilters.value.keyword
  if (appliedFilters.value.event_id) query.event_id = String(appliedFilters.value.event_id)
  if (appliedFilters.value.booking_status) query.booking_status = appliedFilters.value.booking_status
  if (appliedFilters.value.payment_status) query.payment_status = appliedFilters.value.payment_status
  if (appliedFilters.value.from) query.from = appliedFilters.value.from
  if (appliedFilters.value.to) query.to = appliedFilters.value.to
  if (requestedPage.value > 1) query.page = String(requestedPage.value)
  router.replace({ query })
}

async function loadEventOptions() {
  eventsError.value = ''
  try {
    const collected = []
    let page = 1
    let lastPage = 1
    do {
      const result = await listEvents({ page, perPage: 100 })
      collected.push(...result.events)
      lastPage = Math.min(result.pagination.last_page, 5)
      page += 1
    } while (page <= lastPage)
    events.value = collected
  } catch {
    events.value = []
    eventsError.value = 'Không thể tải danh sách sự kiện để lọc.'
  }
}

async function load(page = requestedPage.value) {
  const candidate = {
    ...appliedFilters.value,
    timezone: clientTimezone,
    page,
    per_page: 15,
  }
  const validation = validatePaymentReviewFilters(candidate)
  if (!validation.valid) {
    filterValidationError.value = Object.values(validation.errors)[0] || 'Bộ lọc không hợp lệ.'
    return
  }

  filterValidationError.value = ''
  controller?.abort()
  const currentController = new AbortController()
  controller = currentController

  requestedPage.value = Math.max(1, page)
  syncUrl()
  loading.value = true
  busy.value = true
  errorMessage.value = ''

  try {
    let result = await listPaymentReviews(candidate, currentController.signal)
    if (controller !== currentController) return

    if (requestedPage.value > result.pagination.last_page) {
      requestedPage.value = Math.max(1, result.pagination.last_page)
      syncUrl()
      result = await listPaymentReviews(
        { ...appliedFilters.value, timezone: clientTimezone, page: requestedPage.value, per_page: 15 },
        currentController.signal
      )
      if (controller !== currentController) return
    }

    paymentReviews.value = result.paymentReviews
    pagination.value = result.pagination
  } catch (error) {
    if (controller !== currentController || error.code === 'ERR_CANCELED') return
    paymentReviews.value = []
    errorMessage.value = adminPaymentReviewError(error)
  } finally {
    if (controller === currentController) {
      loading.value = false
      busy.value = false
    }
  }
}

function applyFilters() {
  const nextFilters = {
    keyword: keywordInput.value.trim(),
    event_id: eventIdInput.value,
    booking_status: bookingStatusInput.value,
    payment_status: paymentStatusInput.value,
    from: fromInput.value,
    to: toInput.value,
  }

  const validation = validatePaymentReviewFilters({
    ...nextFilters,
    timezone: clientTimezone,
    page: 1,
    per_page: 15,
  })
  if (!validation.valid) {
    filterValidationError.value = Object.values(validation.errors)[0] || 'Bộ lọc không hợp lệ.'
    return
  }

  appliedFilters.value = nextFilters
  load(1)
}

function resetFilters() {
  keywordInput.value = ''
  eventIdInput.value = ''
  bookingStatusInput.value = ''
  paymentStatusInput.value = ''
  fromInput.value = ''
  toInput.value = ''
  filterValidationError.value = ''
  appliedFilters.value = {
    keyword: '',
    event_id: '',
    booking_status: '',
    payment_status: '',
    from: '',
    to: '',
  }
  load(1)
}

onMounted(() => {
  loadEventOptions()
  load(requestedPage.value)
})

if (router) {
  onBeforeRouteUpdate((to) => {
    const next = readFiltersFromQuery(to.query)
    if (
      next.page === requestedPage.value &&
      next.keyword === appliedFilters.value.keyword &&
      next.eventId === appliedFilters.value.event_id &&
      next.bookingStatus === appliedFilters.value.booking_status &&
      next.paymentStatus === appliedFilters.value.payment_status &&
      next.from === appliedFilters.value.from &&
      next.to === appliedFilters.value.to
    ) {
      return
    }

    keywordInput.value = next.keyword
    eventIdInput.value = next.eventId
    bookingStatusInput.value = next.bookingStatus
    paymentStatusInput.value = next.paymentStatus
    fromInput.value = next.from
    toInput.value = next.to
    appliedFilters.value = {
      keyword: next.keyword,
      event_id: next.eventId,
      booking_status: next.bookingStatus,
      payment_status: next.paymentStatus,
      from: next.from,
      to: next.to,
    }
    load(next.page)
  })
}

onBeforeRouteLeave(() => {
  if (busy.value && auth?.isAuthenticated) return false
})

onBeforeUnmount(() => {
  controller?.abort()
  controller = null
  busy.value = false
})
</script>

<template>
  <section class="admin-page" aria-labelledby="payment-reviews-title">
    <header class="page-heading">
      <div>
        <p class="eyebrow">Quản trị thanh toán</p>
        <h1 id="payment-reviews-title">Quản lý đơn đặt vé</h1>
        <p>Theo dõi tất cả đơn đặt vé, trạng thái booking và tình trạng thanh toán.</p>
      </div>
    </header>

    <form class="filter-card" @submit.prevent="applyFilters">
      <div class="filter-grid">
        <div class="field">
          <label for="review-keyword">Tìm kiếm</label>
          <input
            id="review-keyword"
            v-model="keywordInput"
            type="search"
            maxlength="255"
            placeholder="Mã đơn (BK-…), tên hoặc email khách hàng"
          >
        </div>

        <div class="field">
          <label for="review-event">Sự kiện</label>
          <select id="review-event" v-model="eventIdInput">
            <option value="">Tất cả sự kiện</option>
            <option v-for="event in events" :key="event.id" :value="String(event.id)">
              {{ event.name }}
            </option>
          </select>
          <small v-if="eventsError" class="field-hint">{{ eventsError }}</small>
        </div>

        <div class="field">
          <label for="review-booking-status">Trạng thái đơn</label>
          <select id="review-booking-status" v-model="bookingStatusInput">
            <option value="">Tất cả trạng thái rà soát</option>
            <option v-for="opt in REVIEW_BOOKING_STATUS_OPTIONS" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </option>
          </select>
        </div>

        <div class="field">
          <label for="review-payment-status">Trạng thái thanh toán</label>
          <select id="review-payment-status" v-model="paymentStatusInput">
            <option value="">Tất cả trạng thái thanh toán</option>
            <option v-for="opt in REVIEW_PAYMENT_STATUS_OPTIONS" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </option>
          </select>
        </div>

        <div class="field">
          <label for="review-from">Từ ngày</label>
          <input id="review-from" v-model="fromInput" type="date">
        </div>

        <div class="field">
          <label for="review-to">Đến ngày</label>
          <input id="review-to" v-model="toInput" type="date">
        </div>
      </div>

      <p v-if="filterValidationError" class="filter-error" role="alert">
        {{ filterValidationError }}
      </p>

      <div class="filter-actions">
        <button type="submit" :disabled="loading">Áp dụng bộ lọc</button>
        <button
          type="button"
          class="button-secondary"
          :disabled="loading && !hasActiveFilters"
          @click="resetFilters"
        >
          Đặt lại
        </button>
      </div>
    </form>

    <LoadingState v-if="loading" message="Đang tải danh sách đơn đặt vé…" />

    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải danh sách kiểm tra thanh toán"
      :message="errorMessage"
      @retry="load(requestedPage)"
    />

    <EmptyState
      v-else-if="!paymentReviews.length"
      title="Không có đơn đặt vé"
      :description="hasActiveFilters
        ? 'Không tìm thấy đơn đặt vé nào khớp với bộ lọc hiện tại.'
        : 'Hiện chưa có đơn đặt vé nào.'"
    >
      <button
        v-if="hasActiveFilters"
        type="button"
        class="button-secondary"
        @click="resetFilters"
      >
        Xóa bộ lọc
      </button>
    </EmptyState>

    <template v-else>
      <div class="table-summary">
        <strong>{{ pagination.total }} đơn đặt vé</strong>
        <span>Trang {{ pagination.current_page }} / {{ pagination.last_page }} · Múi giờ {{ clientTimezone }}</span>
      </div>

      <div class="table-wrapper">
        <table>
          <thead>
            <tr>
              <th scope="col" class="booking-code-column">Mã đơn</th>
              <th scope="col">Khách hàng</th>
              <th scope="col">Sự kiện &amp; vé</th>
              <th scope="col">Số tiền</th>
              <th scope="col">Thanh toán</th>
              <th scope="col">Trạng thái đơn</th>
              <th scope="col">Thời điểm thanh toán</th>
              <th scope="col">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="review in paymentReviews" :key="review.id">
              <td data-label="Mã đơn" class="booking-code-column">
                <strong class="mono" :title="review.code">{{ review.code }}</strong>
                <small
                  v-if="review.payment"
                  class="mono"
                  :title="review.payment.payment_code"
                >
                  {{ review.payment.payment_code }}
                </small>
              </td>
              <td data-label="Khách hàng">
                <strong>{{ review.customer.name }}</strong>
                <small>{{ review.customer.email }}</small>
              </td>
              <td data-label="Sự kiện &amp; vé">
                <strong>{{ review.event.name }}</strong>
                <small class="muted-note">Mã sự kiện: #{{ review.event.id }}</small>
                <small>{{ summarizeTickets(review.ticket_items) }}</small>
              </td>
              <td data-label="Số tiền">
                <strong>{{ formatVnd(review.total_amount) }}</strong>
                <!-- <small v-if="review.payment?.amount_received">
                  Thực nhận: {{ formatVnd(review.payment.amount_received) }}
                </small> -->
              </td>
              <td data-label="Thanh toán">
                <span
                  v-if="review.payment"
                  class="status-pill"
                  :class="paymentStatusClass(review.payment.status)"
                >
                  {{ formatStatus(review.payment.status) }}
                </span>
                <span v-else>—</span>
              </td>
              <td data-label="Trạng thái đơn">
                <span class="status-pill" :class="bookingStatusClass(review.status)">
                  {{ formatStatus(review.status) }}
                </span>
              </td>
              <td data-label="Thời điểm thanh toán">
                {{ formatBookingDate(review.paid_at || review.reviewed_at || review.created_at) }}
              </td>
              <td data-label="Thao tác">
                <RouterLink
                  v-if="review.status === 'PAYMENT_REVIEW'"
                  :to="{ name: 'admin-payment-review-detail', params: { id: review.id } }"
                  class="button button-secondary action-link"
                >
                  Xem &amp; xử lý
                </RouterLink>
                <span v-else>—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <PaginationControls
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        :from="pagination.from"
        :to="pagination.to"
        :loading="loading"
        noun="đơn kiểm tra"
        @change="load"
      />
    </template>
  </section>
</template>

<style scoped>
.admin-page { display: grid; gap: var(--space-5); max-width: 1220px; }
.page-heading p:not(.eyebrow) { margin-top: var(--space-2); color: var(--color-text-muted); }

.filter-card {
  display: grid;
  gap: var(--space-4);
  padding: 20px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}
.filter-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
  gap: var(--space-4);
}
.field { display: grid; gap: var(--space-2); align-content: start; }
.field label { font-weight: 650; font-size: 0.9rem; }
.field-hint { color: var(--color-text-muted); font-size: 0.85rem; }
.filter-error { color: var(--color-danger); font-weight: 650; }
.filter-actions { display: flex; flex-wrap: wrap; gap: var(--space-3); }

.table-summary {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-3);
  color: var(--color-text-muted);
}

.table-wrapper {
  overflow-x: auto;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}
table {
  width: 100%;
  border-collapse: collapse;
  table-layout: auto;
}
th, td {
  padding: var(--space-4);
  border-bottom: 1px solid var(--color-border);
  text-align: left;
  vertical-align: top;
}
th {
  color: var(--color-text-muted);
  background: rgba(79, 70, 229, 0.04);
  font-size: 0.875rem;
  white-space: nowrap;
}
tr:last-child td { border-bottom: 0; }
td strong, td small { display: block; }
td small { margin-top: var(--space-1); color: var(--color-text-muted); }
.mono { font-family: ui-monospace, monospace; font-size: 0.875rem; }
.booking-code-column {
  min-width: 120px;
  max-width: 160px;
}

.booking-code-column .mono {
  display: block;
  max-width: 100%;
  overflow-wrap: anywhere;
  word-break: break-word;
  white-space: normal;
}
.status-pill {
  display: inline-block;
  padding: 0.25rem 0.65rem;
  border-radius: 999px;
  font-size: 0.8rem;
  font-weight: 700;
  background: #f1f5f9;
  color: #475569;
  white-space: nowrap;
}
.status-review { background: #fef3c7; color: #92400e; }
.status-confirmed { background: #dcfce7; color: #166534; }
.status-cancelled { background: #fee2e2; color: #991b1b; }
.status-refunded { background: #dbeafe; color: #1e40af; }

.action-link { white-space: nowrap; min-height: 36px; padding: 0.5rem 0.85rem; font-size: 0.875rem; }

@media (max-width: 960px) {
  .table-wrapper { overflow: visible; border: 0; background: transparent; }
  table, tbody, tr, td { display: block; width: 100%; }
  thead { display: none; }
  tbody { display: grid; gap: var(--space-4); }
  tr {
    padding: var(--space-4);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-surface);
  }
  td {
    display: grid;
    grid-template-columns: minmax(130px, 0.7fr) minmax(0, 1.3fr);
    gap: var(--space-3);
    padding: var(--space-2) 0;
    border: 0;
    overflow-wrap: anywhere;
  }
  td::before {
    content: attr(data-label);
    color: var(--color-text-muted);
    font-weight: 650;
  }
}
@media (max-width: 520px) {
  .filter-actions button { width: 100%; }
  td { grid-template-columns: 1fr; gap: var(--space-1); }
}
</style>
