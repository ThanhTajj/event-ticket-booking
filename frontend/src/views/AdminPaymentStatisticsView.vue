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
  }
}

const initial = readFiltersFromQuery(route?.query)
const fromInput = ref(initial.from)
const toInput = ref(initial.to)
const periodInput = ref(initial.period)
const eventIdInput = ref(initial.eventId)

const appliedFilters = ref({
  from: initial.from,
  to: initial.to,
  period: initial.period,
  event_id: initial.eventId,
})
const requestedPage = ref(initial.page)

const statistics = ref(null)
const events = ref([])
const eventsError = ref('')
const loading = ref(false)
const errorMessage = ref('')
const filterValidationError = ref('')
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
    const x = padLeft + index * (barWidth + gap)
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

  const validation = validateStatisticsFilters(candidate)
  if (!validation.valid) {
    filterValidationError.value = Object.values(validation.errors)[0] || 'Bộ lọc thống kê không hợp lệ.'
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
    let result = await fetchPaymentStatistics(candidate, currentController.signal)
    if (controller !== currentController) return

    if (requestedPage.value > result.by_event_pagination.last_page) {
      requestedPage.value = Math.max(1, result.by_event_pagination.last_page)
      syncUrl()
      result = await fetchPaymentStatistics(
        {
          ...appliedFilters.value,
          timezone: clientTimezone,
          page: requestedPage.value,
          per_page: 15,
        },
        currentController.signal
      )
      if (controller !== currentController) return
    }

    statistics.value = result
    activeBucketKey.value = null
  } catch (error) {
    if (controller !== currentController || error.code === 'ERR_CANCELED') return
    statistics.value = null
    errorMessage.value = adminPaymentStatisticsError(error)
  } finally {
    if (controller === currentController) {
      loading.value = false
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
  })
  if (!validation.valid) {
    filterValidationError.value = Object.values(validation.errors)[0] || 'Bộ lọc thống kê không hợp lệ.'
    return
  }

  appliedFilters.value = nextFilters
  load(1)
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
      next.from === appliedFilters.value.from &&
      next.to === appliedFilters.value.to &&
      next.period === appliedFilters.value.period &&
      next.eventId === appliedFilters.value.event_id
    ) {
      return
    }

    fromInput.value = next.from
    toInput.value = next.to
    periodInput.value = next.period
    eventIdInput.value = next.eventId
    appliedFilters.value = {
      from: next.from,
      to: next.to,
      period: next.period,
      event_id: next.eventId,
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
  <section class="admin-page" aria-labelledby="payment-stats-title">
    <header class="page-heading">
      <div>
        <p class="eyebrow">Báo cáo tài chính</p>
        <h1 id="payment-stats-title">Thống kê thanh toán</h1>
        <p>
          Theo dõi doanh thu từ các giao dịch thanh toán thành công (tính theo thời điểm thanh toán thực tế
          <code>paid_at</code>), tỷ lệ trạng thái giao dịch và hiệu suất theo từng sự kiện.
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
          <label for="stats-period">Nhóm biểu đồ theo</label>
          <select id="stats-period" v-model="periodInput">
            <option v-for="opt in STATISTICS_PERIOD_OPTIONS" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </option>
          </select>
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
      @retry="load(requestedPage)"
    />

    <template v-else-if="statistics && overview">
      <div class="kpi-grid" aria-label="Chỉ số tổng quan thanh toán">
        <article class="kpi-card kpi-primary">
          <span class="kpi-label">Tổng số tiền thanh toán thành công</span>
          <strong class="kpi-value">{{ formatVnd(overview.total_revenue) }}</strong>
          <small class="kpi-hint">Chỉ tính từ giao dịch SUCCEEDED thực tế</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Số giao dịch thành công</span>
          <strong class="kpi-value text-success">{{ overview.successful_payments }}</strong>
          <small class="kpi-hint">Trung bình: {{ formatVnd(overview.average_payment) }} / giao dịch</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Số giao dịch thất bại</span>
          <strong class="kpi-value text-danger">{{ overview.failed_payments }}</strong>
          <small class="kpi-hint">Không tính vào doanh thu</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Giao dịch chờ còn hiệu lực</span>
          <strong class="kpi-value text-warn">{{ overview.active_pending_payments }}</strong>
          <small class="kpi-hint">Booking đang chờ thanh toán và cả hai hạn chưa hết</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Giao dịch chờ đã hết hiệu lực</span>
          <strong class="kpi-value text-muted">{{ overview.expired_pending_payments }}</strong>
          <small class="kpi-hint">Payment hoặc booking đã hết hạn hoặc booking đã EXPIRED</small>
        </article>

        <article class="kpi-card">
          <span class="kpi-label">Giao dịch chờ thuộc booking đã hủy</span>
          <strong class="kpi-value text-danger">{{ overview.cancelled_pending_payments }}</strong>
          <small class="kpi-hint">Payment vẫn PENDING nhưng booking đã CANCELLED</small>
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
              Tổng cộng {{ totalBreakdownCount }} lượt giao dịch trong khoảng thời gian đã chọn. Hoàn tiền (nếu có) là dữ liệu ghi nhận thủ công.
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
              <tr v-for="row in statusBreakdown" :key="row.status">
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
            @change="load"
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
.revenue-chart { width: 100%; min-width: 520px; height: auto; display: block; }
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
}
.status-succeeded { background: #dcfce7; color: #166534; }
.status-pending { background: #fef3c7; color: #92400e; }
.status-failed { background: #fee2e2; color: #991b1b; }
.status-refund-pending { background: #ffedd5; color: #9a3412; }
.status-refunded { background: #dbeafe; color: #1e40af; }

@media (max-width: 760px) {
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
@media (max-width: 520px) {
  .filter-actions button { width: 100%; }
  td { grid-template-columns: 1fr; gap: var(--space-1); }
}
</style>
