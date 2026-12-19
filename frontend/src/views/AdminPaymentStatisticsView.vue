<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import EmptyState from '../components/common/EmptyState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import LoadingState from '../components/common/LoadingState.vue'
import PaginationControls from '../components/common/PaginationControls.js'
import { listEvents } from '../services/adminEventService'
import {
  adminPaymentStatisticsError,
  fetchPaymentStatistics,
} from '../services/adminPaymentStatisticsService'
import {
  defaultDateRange,
  formatDateInTimezone,
  isDateString,
  PAYMENT_TRANSACTION_STATUS_OPTIONS,
  resolveClientTimezone,
  shiftIsoDate,
  STATISTICS_PERIOD_OPTIONS,
  validateStatisticsFilters,
} from '../services/adminPaymentStatisticsValidation'
import { formatStatus } from '../services/display'
import { formatVnd } from '../services/paymentService'

const busy = inject('adminBusy', ref(false))
const auth = inject('adminAuth', null)
const route = useRoute()
const router = useRouter()

const clientTimezone = resolveClientTimezone()
const defaultRange = defaultDateRange(clientTimezone)

function parsePositiveInt(value) {
  if (typeof value !== 'string' || !/^[1-9]\d*$/.test(value.trim())) return ''
  return value.trim()
}

function readFiltersFromQuery(query = {}) {
  return {
    from: isDateString(query.from) ? query.from.trim() : defaultRange.from,
    to: isDateString(query.to) ? query.to.trim() : defaultRange.to,
    period: STATISTICS_PERIOD_OPTIONS.some((item) => item.value === query.period)
      ? query.period
      : 'day',
    eventId: parsePositiveInt(query.event_id),
    page: Math.max(1, Number.parseInt(query.page, 10) || 1),
    transactionKeyword: typeof query.transaction_keyword === 'string'
      ? query.transaction_keyword.trim()
      : '',
    transactionStatus: PAYMENT_TRANSACTION_STATUS_OPTIONS.some((item) => item.value === query.transaction_status)
      ? query.transaction_status
      : '',
    transactionsPage: Math.max(1, Number.parseInt(query.transactions_page, 10) || 1),
  }
}

const initial = readFiltersFromQuery(route?.query)
const fromInput = ref(initial.from)
const toInput = ref(initial.to)
const periodInput = ref(initial.period)
const eventIdInput = ref(initial.eventId)
const transactionKeywordInput = ref(initial.transactionKeyword)
const transactionStatusInput = ref(initial.transactionStatus)

const appliedFilters = ref({
  from: initial.from,
  to: initial.to,
  period: initial.period,
  event_id: initial.eventId,
})
const appliedTransactionFilters = ref({
  keyword: initial.transactionKeyword,
  status: initial.transactionStatus,
})
const requestedPage = ref(initial.page)
const transactionsPage = ref(initial.transactionsPage)

const statistics = ref(null)
const events = ref([])
const eventsError = ref('')
const loading = ref(false)
const transactionsLoading = ref(false)
const errorMessage = ref('')
const transactionsError = ref('')
const filterValidationError = ref('')
const transactionFilterError = ref('')
const activeBucketKey = ref(null)
let controller = null

const overview = computed(() => statistics.value?.overview || null)
const revenueSeries = computed(() => statistics.value?.revenue_series || [])
const statusBreakdown = computed(() => statistics.value?.status_breakdown || [])
const byEvent = computed(() => statistics.value?.by_event || [])
const byEventPagination = computed(() => statistics.value?.by_event_pagination || {
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
  from: null,
  to: null,
})
const transactions = computed(() => statistics.value?.transactions || [])
const transactionsPagination = computed(() => statistics.value?.transactions_pagination || {
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
  from: null,
  to: null,
})
const hasTransactionFilters = computed(() => Boolean(
  appliedTransactionFilters.value.keyword ||
  appliedTransactionFilters.value.status
))

const maxRevenueInSeries = computed(() => {
  let max = 0
  for (const point of revenueSeries.value) {
    const val = Number(point.total_revenue)
    if (Number.isFinite(val) && val > max) max = val
  }
  return max
})

const hasChartRevenue = computed(() => maxRevenueInSeries.value > 0)

const activePoint = computed(() => {
  if (!revenueSeries.value.length) return null
  if (activeBucketKey.value) {
    const found = revenueSeries.value.find((p) => p.bucket === activeBucketKey.value)
    if (found) return found
  }
  return revenueSeries.value.reduce((best, cur) =>
    Number(cur.total_revenue) > Number(best.total_revenue) ? cur : best,
    revenueSeries.value[0]
  )
})

const chartLayout = computed(() => {
  const points = revenueSeries.value
  const barWidth = points.length > 24 ? 18 : (points.length > 12 ? 26 : 38)
  const gap = points.length > 24 ? 8 : 14
  const padLeft = 16
  const padRight = 16
  const padTop = 16
  const padBottom = 38
  const plotHeight = 190
  const plotWidth = Math.max(520, points.length * (barWidth + gap) + padLeft + padRight)
  const slotWidth = (plotWidth - padLeft - padRight) / Math.max(points.length, 1)
  const maxVal = maxRevenueInSeries.value > 0 ? maxRevenueInSeries.value : 1
  const labelStep = points.length > 16
    ? Math.ceil(points.length / 8)
    : 1

  const lastIndex = points.length - 1
  const labelIndices = new Set()

  for (let index = 0; index < points.length; index += labelStep) {
    labelIndices.add(index)
  }

  if (lastIndex >= 0) {
    for (const index of labelIndices) {
      if (lastIndex - index < labelStep) {
        labelIndices.delete(index)
      }
    }

    labelIndices.add(lastIndex)
  }

  const bars = points.map((point, index) => {
    const value = Number(point.total_revenue) || 0
    const height = value > 0 ? Math.max(4, Math.round((value / maxVal) * plotHeight)) : 0
    const x = padLeft + index * slotWidth + (slotWidth - barWidth) / 2
    const y = padTop + (plotHeight - height)
    const showLabel = labelIndices.has(index)
    return {
      ...point,
      value,
      x,
      y,
      width: barWidth,
      height,
      showLabel,
      shortLabel: point.label.length > 12 ? point.label.slice(0, 12) : point.label,
    }
  })

  const gridLines = [0, 0.25, 0.5, 0.75, 1].map((ratio) => ({
    y: Math.round(padTop + plotHeight * (1 - ratio)),
    value: Math.round(maxVal * ratio),
  }))

  return {
    width: plotWidth,
    height: padTop + plotHeight + padBottom,
    plotHeight,
    padTop,
    padLeft,
    bars,
    gridLines,
  }
})

const totalBreakdownCount = computed(() =>
  statusBreakdown.value.reduce((acc, row) => acc + row.count, 0)
)

function statusClass(status) {
  if (status === 'SUCCEEDED') return 'status-succeeded'
  if (status === 'PENDING') return 'status-pending'
  if (status === 'FAILED') return 'status-failed'
  if (status === 'REFUND_PENDING') return 'status-refund-pending'
  if (status === 'REFUNDED') return 'status-refunded'
  return ''
}

function bookingStatusClass(status) {
  if (status === 'CONFIRMED') return 'status-succeeded'
  if (status === 'PAYMENT_REVIEW') return 'status-pending'
  if (status === 'EXPIRED') return 'status-expired'
  if (status === 'CANCELLED') return 'status-failed'
  return ''
}

function formatTransactionDate(value) {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  const timezone = statistics.value?.filters?.timezone || clientTimezone
  try {
    return date.toLocaleString('vi-VN', { timeZone: timezone })
  } catch {
    return date.toLocaleString('vi-VN')
  }
}

function buildRequestParams(eventPage = requestedPage.value, txPage = transactionsPage.value) {
  return {
    ...appliedFilters.value,
    timezone: clientTimezone,
    page: eventPage,
    per_page: 15,
    transaction_keyword: appliedTransactionFilters.value.keyword,
    transaction_status: appliedTransactionFilters.value.status,
    transactions_page: txPage,
    transactions_per_page: 15,
  }
}

function syncUrl() {
  if (!router) return
  const query = {}
  if (appliedFilters.value.from) query.from = appliedFilters.value.from
  if (appliedFilters.value.to) query.to = appliedFilters.value.to
  if (appliedFilters.value.period && appliedFilters.value.period !== 'day') {
    query.period = appliedFilters.value.period
  }
  if (appliedFilters.value.event_id) query.event_id = String(appliedFilters.value.event_id)
  if (requestedPage.value > 1) query.page = String(requestedPage.value)
  if (appliedTransactionFilters.value.keyword) {
    query.transaction_keyword = appliedTransactionFilters.value.keyword
  }
  if (appliedTransactionFilters.value.status) {
    query.transaction_status = appliedTransactionFilters.value.status
  }
  if (transactionsPage.value > 1) {
    query.transactions_page = String(transactionsPage.value)
  }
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

async function load(
  page = requestedPage.value,
  txPage = transactionsPage.value,
  { transactionsOnly = false } = {}
) {
  const onlyTransactions = transactionsOnly && Boolean(statistics.value)
  const candidate = buildRequestParams(page, txPage)

  const validation = validateStatisticsFilters(candidate)
  if (!validation.valid) {
    const message = Object.values(validation.errors)[0] || 'Bộ lọc thống kê không hợp lệ.'
    if (onlyTransactions) {
      transactionFilterError.value = message
    } else {
      filterValidationError.value = message
    }
    return
  }

  filterValidationError.value = ''
  transactionFilterError.value = ''
  controller?.abort()
  const currentController = new AbortController()
  controller = currentController

  requestedPage.value = Math.max(1, page)
  transactionsPage.value = Math.max(1, txPage)
  syncUrl()

  if (onlyTransactions) {
    transactionsLoading.value = true
    transactionsError.value = ''
  } else {
    loading.value = true
    transactionsLoading.value = false
    errorMessage.value = ''
    transactionsError.value = ''
  }
  busy.value = true

  try {
    let result = await fetchPaymentStatistics(candidate, currentController.signal)
    if (controller !== currentController) return

    const clampedEventPage = requestedPage.value > result.by_event_pagination.last_page
      ? Math.max(1, result.by_event_pagination.last_page)
      : requestedPage.value
    const clampedTxPage = transactionsPage.value > result.transactions_pagination.last_page
      ? Math.max(1, result.transactions_pagination.last_page)
      : transactionsPage.value

    if (clampedEventPage !== requestedPage.value || clampedTxPage !== transactionsPage.value) {
      requestedPage.value = clampedEventPage
      transactionsPage.value = clampedTxPage
      syncUrl()
      result = await fetchPaymentStatistics(
        buildRequestParams(requestedPage.value, transactionsPage.value),
        currentController.signal
      )
      if (controller !== currentController) return
    }

    statistics.value = result
    if (!onlyTransactions) {
      activeBucketKey.value = null
    }
  } catch (error) {
    if (controller !== currentController || error.code === 'ERR_CANCELED') return
    if (onlyTransactions) {
      transactionsError.value = adminPaymentStatisticsError(error)
    } else {
      statistics.value = null
      errorMessage.value = adminPaymentStatisticsError(error)
    }
  } finally {
    if (controller === currentController) {
      loading.value = false
      transactionsLoading.value = false
      busy.value = false
    }
  }
}

function applyFilters() {
  const nextFilters = {
    from: fromInput.value,
    to: toInput.value,
    period: periodInput.value || 'day',
    event_id: eventIdInput.value,
  }

  const validation = validateStatisticsFilters({
    ...nextFilters,
    timezone: clientTimezone,
    page: 1,
    per_page: 15,
    transaction_keyword: appliedTransactionFilters.value.keyword,
    transaction_status: appliedTransactionFilters.value.status,
    transactions_page: 1,
    transactions_per_page: 15,
  })
  if (!validation.valid) {
    filterValidationError.value = Object.values(validation.errors)[0] || 'Bộ lọc thống kê không hợp lệ.'
    return
  }

  appliedFilters.value = nextFilters
  load(1, 1)
}

function applyQuickPreset(preset) {
  const today = formatDateInTimezone(new Date(), clientTimezone)
  if (preset === '7d') {
    fromInput.value = shiftIsoDate(today, -6)
    toInput.value = today
    periodInput.value = 'day'
  } else if (preset === '30d') {
    fromInput.value = shiftIsoDate(today, -29)
    toInput.value = today
    periodInput.value = 'day'
  } else if (preset === 'month') {
    fromInput.value = `${today.slice(0, 8)}01`
    toInput.value = today
    periodInput.value = 'day'
  } else if (preset === 'year') {
    fromInput.value = `${today.slice(0, 4)}-01-01`
    toInput.value = today
    periodInput.value = 'month'
  }
  applyFilters()
}

function resetFilters() {
  const range = defaultDateRange(clientTimezone)
  fromInput.value = range.from
  toInput.value = range.to
  periodInput.value = 'day'
  eventIdInput.value = ''
  filterValidationError.value = ''
  appliedFilters.value = {
    from: range.from,
    to: range.to,
    period: 'day',
    event_id: '',
  }
  load(1, 1)
}

function applyTransactionFilters() {
  const nextKeyword = transactionKeywordInput.value.trim()
  const nextStatus = transactionStatusInput.value || ''

  const validation = validateStatisticsFilters({
    ...appliedFilters.value,
    timezone: clientTimezone,
    page: requestedPage.value,
    per_page: 15,
    transaction_keyword: nextKeyword,
    transaction_status: nextStatus,
    transactions_page: 1,
    transactions_per_page: 15,
  })
  if (!validation.valid) {
    transactionFilterError.value = Object.values(validation.errors)[0] || 'Bộ lọc giao dịch không hợp lệ.'
    return
  }

  appliedTransactionFilters.value = {
    keyword: nextKeyword,
    status: nextStatus,
  }
  load(requestedPage.value, 1, { transactionsOnly: true })
}

function resetTransactionFilters() {
  transactionKeywordInput.value = ''
  transactionStatusInput.value = ''
  transactionFilterError.value = ''
  appliedTransactionFilters.value = {
    keyword: '',
    status: '',
  }
  load(requestedPage.value, 1, { transactionsOnly: true })
}

function changeByEventPage(nextPage) {
  load(nextPage, transactionsPage.value)
}

function changeTransactionsPage(nextPage) {
  load(requestedPage.value, nextPage, { transactionsOnly: true })
}

onMounted(() => {
  loadEventOptions()
  load(requestedPage.value, transactionsPage.value)
})

if (router) {
  onBeforeRouteUpdate((to) => {
    const next = readFiltersFromQuery(to.query)
    if (
      next.page === requestedPage.value &&
      next.from === appliedFilters.value.from &&
      next.to === appliedFilters.value.to &&
      next.period === appliedFilters.value.period &&
      next.eventId === appliedFilters.value.event_id &&
      next.transactionKeyword === appliedTransactionFilters.value.keyword &&
      next.transactionStatus === appliedTransactionFilters.value.status &&
      next.transactionsPage === transactionsPage.value
    ) {
      return
    }

    fromInput.value = next.from
    toInput.value = next.to
    periodInput.value = next.period
    eventIdInput.value = next.eventId
    transactionKeywordInput.value = next.transactionKeyword
    transactionStatusInput.value = next.transactionStatus
    appliedFilters.value = {
      from: next.from,
      to: next.to,
      period: next.period,
      event_id: next.eventId,
    }
    appliedTransactionFilters.value = {
      keyword: next.transactionKeyword,
      status: next.transactionStatus,
    }
    load(next.page, next.transactionsPage)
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
  <section class="admin-page" aria-labelledby="payment-stats-title">
    <header class="page-heading">
      <div>
        <p class="eyebrow">Báo cáo tài chính</p>
        <h1 id="payment-stats-title">Thống kê thanh toán</h1>
        <p>
          Theo dõi doanh thu từ các giao dịch thanh toán thành công, tỷ lệ trạng thái giao dịch và hiệu suất theo từng sự kiện.
        </p>
      </div>
    </header>

    <form class="filter-card" @submit.prevent="applyFilters">
      <div class="preset-row" aria-label="Chọn nhanh khoảng thời gian">
        <button type="button" class="button-secondary preset-btn" :disabled="loading" @click="applyQuickPreset('7d')">
          7 ngày qua
        </button>
        <button type="button" class="button-secondary preset-btn" :disabled="loading" @click="applyQuickPreset('30d')">
          30 ngày qua
        </button>
        <button type="button" class="button-secondary preset-btn" :disabled="loading" @click="applyQuickPreset('month')">
          Tháng này
        </button>
        <button type="button" class="button-secondary preset-btn" :disabled="loading" @click="applyQuickPreset('year')">
          Năm nay (theo tháng)
        </button>
      </div>

      <div class="filter-grid">
        <div class="field">
          <label for="stats-from">Ngày bắt đầu</label>
          <input id="stats-from" v-model="fromInput" type="date" required>
        </div>

        <div class="field">
          <label for="stats-to">Ngày kết thúc</label>
          <input id="stats-to" v-model="toInput" type="date" required>
        </div>

        <div class="field">
          <label for="stats-event">Sự kiện</label>
          <select id="stats-event" v-model="eventIdInput">
            <option value="">Tất cả sự kiện</option>
            <option v-for="event in events" :key="event.id" :value="String(event.id)">
              {{ event.name }}
            </option>
          </select>
          <small v-if="eventsError" class="field-hint">{{ eventsError }}</small>
        </div>
      </div>

      <p v-if="filterValidationError" class="filter-error" role="alert">
        {{ filterValidationError }}
      </p>

      <div class="filter-footer">
        <div class="filter-actions">
          <button type="submit" :disabled="loading">Xem thống kê</button>
          <button type="button" class="button-secondary" :disabled="loading" @click="resetFilters">
            Đặt lại mặc định
          </button>
        </div>
        <span class="timezone-note">Múi giờ áp dụng: <strong>{{ statistics?.filters?.timezone || clientTimezone }}</strong></span>
      </div>
    </form>

    <LoadingState v-if="loading" message="Đang tổng hợp dữ liệu thống kê thanh toán…" />

    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải thống kê thanh toán"
      :message="errorMessage"
      @retry="load(requestedPage, transactionsPage)"
    />

    <template v-else-if="statistics && overview">
      <div class="kpi-grid" aria-label="Chỉ số tổng quan thanh toán">
        <article class="kpi-card kpi-primary">
          <span class="kpi-label">Tổng số tiền thanh toán thành công</span>
          <strong class="kpi-value">{{ formatVnd(overview.total_revenue) }}</strong>
          <small class="kpi-hint">Chỉ tính từ giao dịch thành công thực tế</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Số giao dịch thành công</span>
          <strong class="kpi-value text-success">{{ overview.successful_payments }}</strong>
          <small class="kpi-hint">Trung bình: {{ formatVnd(overview.average_payment) }} / giao dịch</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Số giao dịch thất bại</span>
          <strong class="kpi-value text-danger">{{ overview.failed_payments }}</strong>
          <small class="kpi-hint">Gồm thanh toán lỗi và giao dịch chờ từ đơn đã hết hạn hoặc đã hủy</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Giao dịch chờ còn hiệu lực</span>
          <strong class="kpi-value text-warn">{{ overview.active_pending_payments }}</strong>
          <small class="kpi-hint">Booking đang chờ thanh toán và chưa hết hạn</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Giao dịch chờ đã hết hiệu lực</span>
          <strong class="kpi-value text-muted">{{ overview.expired_pending_payments }}</strong>
          <small class="kpi-hint">Giao dịch chờ quá hạn</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Giao dịch chờ thuộc booking đã hủy</span>
          <strong class="kpi-value text-danger">{{ overview.cancelled_pending_payments }}</strong>
          <small class="kpi-hint">Dữ liệu cũ còn chờ trên booking đã hủy</small>
        </article>
      </div>

      <section class="panel-card" aria-labelledby="chart-title">
        <div class="panel-header">
          <div>
            <h2 id="chart-title">Biểu đồ doanh thu</h2>
            <p class="muted-note">
              Khoảng thời gian: {{ statistics.filters.from }} → {{ statistics.filters.to }}
              ({{ STATISTICS_PERIOD_OPTIONS.find((p) => p.value === statistics.filters.period)?.label || statistics.filters.period }})
            </p>
          </div>
          <div v-if="activePoint" class="active-point-badge">
            <strong>{{ activePoint.label }}</strong>:
            <span>{{ formatVnd(activePoint.total_revenue) }}</span>
            <small>({{ activePoint.successful_payments }} giao dịch)</small>
          </div>
        </div>

        <EmptyState
          v-if="!hasChartRevenue"
          title="Chưa có doanh thu trong khoảng thời gian này"
          description="Không có giao dịch thanh toán thành công nào được ghi nhận cho bộ lọc đã chọn."
        />

        <div v-else class="chart-scroll">
          <svg
            class="revenue-chart"
            :viewBox="`0 0 ${chartLayout.width} ${chartLayout.height}`"
            :style="{ width: `${chartLayout.width}px` }"
            role="img"
            aria-label="Biểu đồ doanh thu theo thời gian"
          >
            <g class="grid-lines">
              <line
                v-for="line in chartLayout.gridLines"
                :key="line.y"
                :x1="chartLayout.padLeft"
                :x2="chartLayout.width - 16"
                :y1="line.y"
                :y2="line.y"
                stroke="#e2e8f0"
                stroke-dasharray="4 4"
              />
            </g>
            <g v-for="bar in chartLayout.bars" :key="bar.bucket">
              <rect
                :x="bar.x"
                :y="bar.height > 0 ? bar.y : chartLayout.padTop + chartLayout.plotHeight - 2"
                :width="bar.width"
                :height="bar.height > 0 ? bar.height : 2"
                :rx="4"
                :class="['chart-bar', { 'chart-bar-active': activePoint?.bucket === bar.bucket, 'chart-bar-empty': bar.height === 0 }]"
                tabindex="0"
                @mouseenter="activeBucketKey = bar.bucket"
                @focus="activeBucketKey = bar.bucket"
              >
                <title>{{ bar.label }}: {{ formatVnd(bar.total_revenue) }} ({{ bar.successful_payments }} giao dịch)</title>
              </rect>
              <text
                v-if="bar.showLabel"
                :x="bar.isLastLabel
                  ? chartLayout.width - 16
                  : bar.x + bar.width / 2"
                :y="chartLayout.padTop + chartLayout.plotHeight + 22"
                :text-anchor="bar.isLastLabel ? 'end' : 'middle'"
                class="chart-label"
              >
                {{ bar.shortLabel }}
              </text>
            </g>
          </svg>
        </div>
      </section>

      <section class="panel-card" aria-labelledby="status-breakdown-title">
        <div class="panel-header">
          <div>
            <h2 id="status-breakdown-title">Phân bổ theo trạng thái giao dịch</h2>
            <p class="muted-note">
              Tổng cộng {{ totalBreakdownCount }} lượt giao dịch trong khoảng thời gian đã chọn.
            </p>
          </div>
        </div>

        <div class="table-wrapper">
          <table>
            <thead>
              <tr>
                <th scope="col">Trạng thái</th>
                <th scope="col">Số giao dịch</th>
                <th scope="col">Tổng giá trị</th>
                <th scope="col">Tỷ lệ</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in statusBreakdown.filter(
                  row => !['REFUND_PENDING', 'REFUNDED'].includes(row.status)
                )"
                :key="row.status"
              >
                <td data-label="Trạng thái">
                  <span class="status-pill" :class="statusClass(row.status)">
                    {{ formatStatus(row.status) }}
                  </span>
                </td>
                <td data-label="Số giao dịch">{{ row.count }}</td>
                <td data-label="Tổng giá trị"><strong>{{ formatVnd(row.total_amount) }}</strong></td>
                <td data-label="Tỷ lệ">{{ row.percentage.toFixed(2) }}%</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel-card" aria-labelledby="by-event-title">
        <div class="panel-header">
          <div>
            <h2 id="by-event-title">Thống kê doanh thu theo sự kiện</h2>
            <p class="muted-note">
              Chỉ tổng hợp từ các giao dịch thanh toán Thành công (SUCCEEDED) thuộc từng sự kiện.
            </p>
          </div>
          <span class="muted-note" v-if="byEventPagination.total > 0">
            {{ byEventPagination.total }} sự kiện có doanh thu
          </span>
        </div>

        <EmptyState
          v-if="!byEvent.length"
          title="Chưa có dữ liệu theo sự kiện"
          description="Không có sự kiện nào phát sinh giao dịch thanh toán thành công trong khoảng thời gian này."
        />

        <template v-else>
          <div class="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th scope="col">Sự kiện</th>
                  <th scope="col">Số giao dịch thành công</th>
                  <th scope="col">Tổng doanh thu</th>
                  <th scope="col">Trung bình / giao dịch</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="ev in byEvent" :key="ev.event_id">
                  <td data-label="Sự kiện">
                    <strong>{{ ev.event_name }}</strong>
                    <small class="muted-note">Mã sự kiện: #{{ ev.event_id }}</small>
                  </td>
                  <td data-label="Số giao dịch thành công">{{ ev.successful_payments }}</td>
                  <td data-label="Tổng doanh thu"><strong>{{ formatVnd(ev.total_revenue) }}</strong></td>
                  <td data-label="Trung bình / giao dịch">{{ formatVnd(ev.average_payment) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <PaginationControls
            v-if="byEventPagination.last_page > 1"
            :current-page="byEventPagination.current_page"
            :last-page="byEventPagination.last_page"
            :total="byEventPagination.total"
            :from="byEventPagination.from"
            :to="byEventPagination.to"
            :loading="loading"
            noun="sự kiện"
            @change="changeByEventPage"
          />
        </template>
      </section>

      <section class="panel-card" aria-labelledby="transactions-list-title">
        <div class="panel-header">
          <div>
            <h2 id="transactions-list-title">Danh sách giao dịch thanh toán</h2>
            <p class="muted-note">
              Hiển thị toàn bộ giao dịch trong khoảng thời gian đã chọn (bao gồm giao dịch thành công của đơn đang chờ kiểm tra thanh toán).
            </p>
          </div>
          <span v-if="transactionsPagination.total > 0" class="muted-note">
            {{ transactionsPagination.total }} giao dịch · Trang {{ transactionsPagination.current_page }} / {{ transactionsPagination.last_page }}
          </span>
        </div>

        <form class="tx-filter-bar" @submit.prevent="applyTransactionFilters">
          <div class="field tx-search-field">
            <label for="tx-keyword">Tìm kiếm giao dịch</label>
            <input
              id="tx-keyword"
              v-model="transactionKeywordInput"
              type="search"
              maxlength="255"
              placeholder="Mã giao dịch, mã NCC, mã booking, khách hàng hoặc sự kiện"
            >
          </div>

          <div class="field tx-status-field">
            <label for="tx-status">Trạng thái giao dịch</label>
            <select id="tx-status" v-model="transactionStatusInput">
              <option value="">Tất cả trạng thái</option>
              <option
                v-for="opt in PAYMENT_TRANSACTION_STATUS_OPTIONS.filter(
                  opt => !['REFUND_PENDING', 'REFUNDED'].includes(opt.value)
                )"
                :key="opt.value"
                :value="opt.value"
              >
                {{ opt.label }}
              </option>
            </select>
          </div>

          <div class="tx-filter-actions">
            <button type="submit" :disabled="transactionsLoading">Tìm kiếm</button>
            <button
              v-if="hasTransactionFilters || transactionKeywordInput || transactionStatusInput"
              type="button"
              class="button-secondary"
              :disabled="transactionsLoading"
              @click="resetTransactionFilters"
            >
              Xóa lọc
            </button>
          </div>
        </form>

        <p v-if="transactionFilterError" class="filter-error" role="alert">
          {{ transactionFilterError }}
        </p>

        <LoadingState v-if="transactionsLoading && !transactions.length" message="Đang tải danh sách giao dịch thanh toán…" />

        <ErrorState
          v-else-if="transactionsError"
          title="Không thể tải danh sách giao dịch thanh toán"
          :message="transactionsError"
          @retry="load(requestedPage, transactionsPage, { transactionsOnly: true })"
        />

        <EmptyState
          v-else-if="!transactions.length"
          :title="hasTransactionFilters ? 'Không tìm thấy giao dịch phù hợp' : 'Chưa có giao dịch thanh toán nào'"
          :description="hasTransactionFilters
            ? 'Không có giao dịch nào khớp với từ khóa hoặc trạng thái đã chọn trong khoảng thời gian này.'
            : 'Không có giao dịch thanh toán nào được ghi nhận cho bộ lọc thống kê hiện tại.'"
        >
          <button
            v-if="hasTransactionFilters"
            type="button"
            class="button-secondary"
            @click="resetTransactionFilters"
          >
            Xóa bộ lọc giao dịch
          </button>
        </EmptyState>

        <template v-else>
          <div class="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th scope="col">Mã giao dịch</th>
                  <th scope="col">Mã NCC</th>
                  <th scope="col">Booking</th>
                  <th scope="col">Khách hàng</th>
                  <th scope="col">Sự kiện</th>
                  <th scope="col">Số tiền</th>
                  <th scope="col">Trạng thái</th>
                  <th scope="col">Ngày tạo</th>
                  <th scope="col">Ngày thanh toán</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="tx in transactions" :key="tx.id">
                  <td data-label="Mã giao dịch" class="transaction-code-cell">
                    <strong class="mono transaction-code">{{ tx.transaction_code }}</strong>
                  </td>
                  <td data-label="Mã NCC">
                    <span class="mono">{{ tx.provider_transaction_id || '—' }}</span>
                  </td>
                  <td data-label="Booking">
                    <strong class="mono">{{ tx.booking.code }}</strong>
                    <small class="booking-status-note">
                      <span
                        class="status-pill status-pill-compact"
                        :class="bookingStatusClass(tx.booking.status)"
                      >
                        {{ formatStatus(tx.booking.status) }}
                      </span>
                    </small>
                  </td>
                  <td data-label="Khách hàng">
                    <strong>{{ tx.customer.name }}</strong>
                    <small class="muted-note">{{ tx.customer.email }}</small>
                  </td>
                  <td data-label="Sự kiện">
                    <strong>{{ tx.event.name }}</strong>
                    <small class="muted-note">Mã sự kiện: #{{ tx.event.id }}</small>
                  </td>
                  <td data-label="Số tiền" class="nowrap">
                    <strong>{{ formatVnd(tx.amount) }}</strong>
                  </td>
                  <td data-label="Trạng thái">
                    <span class="status-pill" :class="statusClass(tx.status)">
                      {{ formatStatus(tx.status) }}
                    </span>
                  </td>
                  <td data-label="Ngày tạo" class="nowrap">
                    {{ formatTransactionDate(tx.created_at) }}
                  </td>
                  <td data-label="Ngày thanh toán" class="nowrap">
                    {{ formatTransactionDate(tx.paid_at) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <PaginationControls
            v-if="transactionsPagination.last_page > 1"
            :current-page="transactionsPagination.current_page"
            :last-page="transactionsPagination.last_page"
            :total="transactionsPagination.total"
            :from="transactionsPagination.from"
            :to="transactionsPagination.to"
            :loading="transactionsLoading"
            noun="giao dịch"
            @change="changeTransactionsPage"
          />
        </template>
      </section>
    </template>
  </section>
</template>

<style scoped>
.admin-page { display: grid; gap: 20px; max-width: 1220px; }
.page-heading p:not(.eyebrow) { margin-top: var(--space-2); color: var(--color-text-muted); }

.filter-card, .panel-card {
  display: grid;
  gap: var(--space-4);
  padding: 20px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

.preset-row { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.preset-btn { min-height: 36px; padding: 0.4rem 0.8rem; font-size: 0.875rem; }

.filter-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: var(--space-4);
}
.field { display: grid; gap: var(--space-2); align-content: start; }
.field label { font-weight: 650; font-size: 0.9rem; }
.field-hint, .muted-note { color: var(--color-text-muted); font-size: 0.88rem; }
.filter-error { color: var(--color-danger); font-weight: 650; }
.filter-footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-3);
}
.filter-actions { display: flex; flex-wrap: wrap; gap: var(--space-3); }
.timezone-note { color: var(--color-text-muted); font-size: 0.875rem; }

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: var(--space-4);
}
.kpi-card {
  display: grid;
  gap: var(--space-2);
  padding: 20px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}
.kpi-primary { border-color: rgba(79, 70, 229, 0.35); background: rgba(79, 70, 229, 0.03); }
.kpi-label { color: var(--color-text-muted); font-weight: 650; font-size: 0.9rem; }
.kpi-value { font-size: 1.55rem; font-weight: 800; letter-spacing: -0.02em; }
.kpi-hint { color: var(--color-text-muted); font-size: 0.82rem; }
.text-success { color: #166534; }
.text-danger { color: #b91c1c; }
.text-warn { color: #b45309; }
.text-muted { color: #64748b; }

.panel-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-3);
}
.panel-header h2 { font-size: 1.15rem; }

.active-point-badge {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
  padding: 0.4rem 0.75rem;
  border-radius: var(--radius-sm);
  background: rgba(79, 70, 229, 0.08);
  color: var(--color-primary);
  font-size: 0.9rem;
}

.chart-scroll { overflow-x: auto; padding-bottom: var(--space-2); }

.revenue-chart {
  display: block;
  min-width: 520px;
  max-width: none;
  height: auto;
}

.chart-bar { fill: rgba(79, 70, 229, 0.78); transition: fill 120ms ease; cursor: pointer; }
.chart-bar:hover, .chart-bar:focus, .chart-bar-active { fill: var(--color-primary); outline: none; }
.chart-bar-empty { fill: #e2e8f0; }
.chart-label { fill: #64748b; font-size: 11px; font-weight: 600; }

.table-wrapper {
  overflow-x: auto;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
}
table { width: 100%; border-collapse: collapse; }
th, td {
  padding: var(--space-3) var(--space-4);
  border-bottom: 1px solid var(--color-border);
  text-align: left;
  vertical-align: top;
}
th { background: rgba(79, 70, 229, 0.04); color: var(--color-text-muted); font-size: 0.875rem; }
tr:last-child td { border-bottom: 0; }
td strong, td small { display: block; }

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
.status-pill-compact {
  padding: 0.15rem 0.5rem;
  font-size: 0.74rem;
}
.booking-status-note { margin-top: var(--space-1); }
.mono { font-family: ui-monospace, monospace; font-size: 0.85rem; overflow-wrap: anywhere; }
.nowrap { white-space: nowrap; }

.tx-filter-bar {
  display: grid;
  grid-template-columns: minmax(220px, 1.4fr) minmax(180px, 0.8fr) auto;
  gap: var(--space-3);
  align-items: end;
}
.tx-filter-actions { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.status-succeeded { background: #dcfce7; color: #166534; }
.status-pending { background: #fef3c7; color: #92400e; }
.status-expired { background: #e2e8f0; color: #334155; }
.status-failed { background: #fee2e2; color: #991b1b; }
.status-refund-pending { background: #ffedd5; color: #9a3412; }
.status-refunded { background: #dbeafe; color: #1e40af; }

@media (max-width: 760px) {
  .tx-filter-bar { grid-template-columns: 1fr; }
  .table-wrapper { overflow: visible; border: 0; }
  table, tbody, tr, td { display: block; width: 100%; }
  thead { display: none; }
  tbody { display: grid; gap: var(--space-3); }
  tr {
    padding: var(--space-3);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-sm);
    background: var(--color-background);
  }
  td {
    display: grid;
    grid-template-columns: minmax(120px, 0.7fr) minmax(0, 1.3fr);
    gap: var(--space-2);
    padding: var(--space-2) 0;
    border: 0;
  }
  td::before {
    content: attr(data-label);
    color: var(--color-text-muted);
    font-weight: 650;
  }
}

.transaction-code-cell {
  max-width: 160px;
  min-width: 120px;
}

.transaction-code {
  display: inline-block;
  max-width: 100%;
  overflow-wrap: anywhere;
  word-break: break-word;
  white-space: normal;
}

@media (max-width: 520px) {
  .filter-actions button { width: 100%; }
  td { grid-template-columns: 1fr; gap: var(--space-1); }
}
</style>
