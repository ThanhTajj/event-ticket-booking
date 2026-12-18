<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import EmptyState from '../components/common/EmptyState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import LoadingState from '../components/common/LoadingState.vue'
import PaginationControls from '../components/common/PaginationControls.js'
import { listEvents } from '../services/adminEventService'
import { adminSoldTicketError, listSoldTickets } from '../services/adminSoldTicketService'
import {
  CHECK_IN_STATUS_OPTIONS,
  TICKET_STATUS_OPTIONS,
  validateSoldTicketFilters,
} from '../services/adminSoldTicketValidation'
import { listTicketTypes } from '../services/adminTicketTypeService'
import { formatBookingDate } from '../services/bookingService'
import { formatStatus } from '../services/display'

const busy = inject('adminBusy', ref(false))
const auth = inject('adminAuth', null)
const route = useRoute()
const router = useRouter()

function parseQueryPositiveInt(value) {
  if (typeof value !== 'string' || !/^[1-9]\d*$/.test(value.trim())) return ''
  return value.trim()
}

function readFiltersFromQuery(query = {}) {
  return {
    keyword: typeof query.keyword === 'string' ? query.keyword.trim() : '',
    eventId: parseQueryPositiveInt(query.event_id),
    ticketTypeId: parseQueryPositiveInt(query.ticket_type_id),
    status: TICKET_STATUS_OPTIONS.some((item) => item.value === query.status) ? query.status : '',
    checkInStatus: CHECK_IN_STATUS_OPTIONS.some((item) => item.value === query.check_in_status)
      ? query.check_in_status
      : '',
    page: Math.max(1, Number.parseInt(query.page, 10) || 1),
  }
}

const initial = readFiltersFromQuery(route?.query)
const keywordInput = ref(initial.keyword)
const eventIdInput = ref(initial.eventId)
const ticketTypeIdInput = ref(initial.ticketTypeId)
const statusInput = ref(initial.status)
const checkInStatusInput = ref(initial.checkInStatus)

const appliedFilters = ref({
  keyword: initial.keyword,
  event_id: initial.eventId,
  ticket_type_id: initial.ticketTypeId,
  status: initial.status,
  check_in_status: initial.checkInStatus,
})
const requestedPage = ref(initial.page)

const tickets = ref([])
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
const ticketTypes = ref([])
const ticketTypesLoading = ref(false)
const ticketTypesError = ref('')

const loading = ref(false)
const errorMessage = ref('')
const filterValidationError = ref('')

let ticketsController = null
let ticketTypesGeneration = 0

const hasActiveFilters = computed(() => Boolean(
  appliedFilters.value.keyword ||
  appliedFilters.value.event_id ||
  appliedFilters.value.ticket_type_id ||
  appliedFilters.value.status ||
  appliedFilters.value.check_in_status
))

function ticketStatusClass(status) {
  if (status === 'VALID') return 'status-valid'
  if (status === 'USED') return 'status-used'
  if (status === 'VOID') return 'status-void'
  return ''
}

function syncUrl() {
  if (!router) return
  const query = {}
  if (appliedFilters.value.keyword) query.keyword = appliedFilters.value.keyword
  if (appliedFilters.value.event_id) query.event_id = String(appliedFilters.value.event_id)
  if (appliedFilters.value.ticket_type_id) query.ticket_type_id = String(appliedFilters.value.ticket_type_id)
  if (appliedFilters.value.status) query.status = appliedFilters.value.status
  if (appliedFilters.value.check_in_status) query.check_in_status = appliedFilters.value.check_in_status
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

async function loadTicketTypeOptions(eventId) {
  const currentGeneration = ++ticketTypesGeneration
  ticketTypes.value = []
  ticketTypesError.value = ''

  if (!eventId) {
    ticketTypesLoading.value = false
    return
  }

  ticketTypesLoading.value = true
  try {
    const collected = []
    let page = 1
    let lastPage = 1
    do {
      const result = await listTicketTypes(Number(eventId), { page, perPage: 100 })
      if (currentGeneration !== ticketTypesGeneration) return
      collected.push(...result.ticketTypes)
      lastPage = Math.min(result.pagination.last_page, 5)
      page += 1
    } while (page <= lastPage)

    if (currentGeneration !== ticketTypesGeneration) return
    ticketTypes.value = collected
  } catch {
    if (currentGeneration !== ticketTypesGeneration) return
    ticketTypes.value = []
    ticketTypesError.value = 'Không thể tải danh sách loại vé của sự kiện đã chọn.'
  } finally {
    if (currentGeneration === ticketTypesGeneration) {
      ticketTypesLoading.value = false
    }
  }
}

function handleEventFilterChange() {
  ticketTypeIdInput.value = ''
  loadTicketTypeOptions(eventIdInput.value)
}

async function load(page = requestedPage.value) {
  const candidate = {
    ...appliedFilters.value,
    page,
    per_page: 15,
  }
  const validation = validateSoldTicketFilters(candidate)
  if (!validation.valid) {
    filterValidationError.value = Object.values(validation.errors)[0] || 'Bộ lọc không hợp lệ.'
    return
  }

  filterValidationError.value = ''
  ticketsController?.abort()
  const currentController = new AbortController()
  ticketsController = currentController

  requestedPage.value = Math.max(1, page)
  syncUrl()
  loading.value = true
  busy.value = true
  errorMessage.value = ''

  try {
    let result = await listSoldTickets(
      { ...appliedFilters.value, page: requestedPage.value, per_page: 15 },
      currentController.signal
    )
    if (ticketsController !== currentController) return

    if (requestedPage.value > result.pagination.last_page) {
      requestedPage.value = Math.max(1, result.pagination.last_page)
      syncUrl()
      result = await listSoldTickets(
        { ...appliedFilters.value, page: requestedPage.value, per_page: 15 },
        currentController.signal
      )
      if (ticketsController !== currentController) return
    }

    tickets.value = result.tickets
    pagination.value = result.pagination
  } catch (error) {
    if (ticketsController !== currentController || error.code === 'ERR_CANCELED') return
    tickets.value = []
    errorMessage.value = adminSoldTicketError(error)
  } finally {
    if (ticketsController === currentController) {
      loading.value = false
      busy.value = false
    }
  }
}

function applyFilters() {
  const nextFilters = {
    keyword: keywordInput.value.trim(),
    event_id: eventIdInput.value,
    ticket_type_id: ticketTypeIdInput.value,
    status: statusInput.value,
    check_in_status: checkInStatusInput.value,
  }

  const validation = validateSoldTicketFilters({ ...nextFilters, page: 1, per_page: 15 })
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
  ticketTypeIdInput.value = ''
  statusInput.value = ''
  checkInStatusInput.value = ''
  filterValidationError.value = ''
  appliedFilters.value = {
    keyword: '',
    event_id: '',
    ticket_type_id: '',
    status: '',
    check_in_status: '',
  }
  loadTicketTypeOptions('')
  load(1)
}

onMounted(() => {
  loadEventOptions()
  if (eventIdInput.value) {
    loadTicketTypeOptions(eventIdInput.value)
  }
  load(requestedPage.value)
})

if (router) {
  onBeforeRouteUpdate((to) => {
    const next = readFiltersFromQuery(to.query)
    if (
      next.page === requestedPage.value &&
      next.keyword === appliedFilters.value.keyword &&
      next.eventId === appliedFilters.value.event_id &&
      next.ticketTypeId === appliedFilters.value.ticket_type_id &&
      next.status === appliedFilters.value.status &&
      next.checkInStatus === appliedFilters.value.check_in_status
    ) {
      return
    }

    const previousEventId = appliedFilters.value.event_id
    keywordInput.value = next.keyword
    eventIdInput.value = next.eventId
    ticketTypeIdInput.value = next.ticketTypeId
    statusInput.value = next.status
    checkInStatusInput.value = next.checkInStatus
    appliedFilters.value = {
      keyword: next.keyword,
      event_id: next.eventId,
      ticket_type_id: next.ticketTypeId,
      status: next.status,
      check_in_status: next.checkInStatus,
    }
    if (next.eventId !== previousEventId) {
      loadTicketTypeOptions(next.eventId)
    }
    load(next.page)
  })
}

onBeforeRouteLeave(() => {
  if (busy.value && auth?.isAuthenticated) return false
})

onBeforeUnmount(() => {
  ticketsController?.abort()
  ticketsController = null
  busy.value = false
})
</script>

<template>
  <section class="admin-page" aria-labelledby="admin-sold-tickets-title">
    <div class="page-heading">
      <div>
        <p class="eyebrow">Quản trị</p>
        <h1 id="admin-sold-tickets-title">Vé đã bán</h1>
        <p>Quản lý danh sách vé đã phát hành, tra cứu chủ sở hữu và tình trạng check-in.</p>
      </div>
    </div>

    <form class="filters-card" role="search" @submit.prevent="applyFilters">
      <div class="filters-grid">
        <div class="filter-field filter-keyword">
          <label for="sold-ticket-keyword">Tìm kiếm</label>
          <input
            id="sold-ticket-keyword"
            v-model="keywordInput"
            type="search"
            maxlength="255"
            placeholder="Mã vé, tên hoặc email chủ vé…"
          >
        </div>

        <div class="filter-field">
          <label for="sold-ticket-event">Sự kiện</label>
          <select
            id="sold-ticket-event"
            v-model="eventIdInput"
            @change="handleEventFilterChange"
          >
            <option value="">Tất cả sự kiện</option>
            <option v-for="event in events" :key="event.id" :value="String(event.id)">
              {{ event.name }}
            </option>
          </select>
          <small v-if="eventsError" class="filter-hint error">{{ eventsError }}</small>
        </div>

        <div class="filter-field">
          <label for="sold-ticket-type">Loại vé</label>
          <select
            id="sold-ticket-type"
            v-model="ticketTypeIdInput"
            :disabled="!eventIdInput || ticketTypesLoading"
          >
            <option value="">
              {{
                !eventIdInput
                  ? 'Chọn sự kiện để lọc loại vé'
                  : (ticketTypesLoading ? 'Đang tải loại vé…' : 'Tất cả loại vé')
              }}
            </option>
            <option v-for="type in ticketTypes" :key="type.id" :value="String(type.id)">
              {{ type.name }}
            </option>
          </select>
          <small v-if="ticketTypesError" class="filter-hint error">{{ ticketTypesError }}</small>
        </div>

        <div class="filter-field">
          <label for="sold-ticket-status">Trạng thái vé</label>
          <select id="sold-ticket-status" v-model="statusInput">
            <option value="">Tất cả trạng thái</option>
            <option v-for="option in TICKET_STATUS_OPTIONS" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </div>

        <div class="filter-field">
          <label for="sold-ticket-check-in">Trạng thái check-in</label>
          <select id="sold-ticket-check-in" v-model="checkInStatusInput">
            <option value="">Tất cả</option>
            <option v-for="option in CHECK_IN_STATUS_OPTIONS" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </div>
      </div>

      <p v-if="filterValidationError" class="auth-error" role="alert">{{ filterValidationError }}</p>

      <div class="filter-actions">
        <button type="submit" :disabled="loading">Tìm kiếm &amp; lọc</button>
        <button
          v-if="hasActiveFilters || keywordInput || eventIdInput || ticketTypeIdInput || statusInput || checkInStatusInput"
          type="button"
          class="button-secondary"
          :disabled="loading"
          @click="resetFilters"
        >
          Đặt lại bộ lọc
        </button>
      </div>
    </form>

    <LoadingState v-if="loading" message="Đang tải danh sách vé đã bán…" />

    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải danh sách vé đã bán"
      :message="errorMessage"
      @retry="load(requestedPage)"
    />

    <EmptyState
      v-else-if="!tickets.length"
      title="Chưa có vé đã bán phù hợp"
      :description="hasActiveFilters
        ? 'Không tìm thấy vé nào khớp với bộ lọc hiện tại.'
        : 'Các vé được phát hành từ đơn đặt vé đã xác nhận sẽ hiển thị tại đây.'"
    >
      <button v-if="hasActiveFilters" type="button" class="button-secondary" @click="resetFilters">
        Xóa bộ lọc
      </button>
    </EmptyState>

    <template v-else>
      <div class="table-summary">
        <strong>{{ pagination.total }} vé đã bán</strong>
        <span>Trang {{ pagination.current_page }} / {{ pagination.last_page }}</span>
      </div>

      <div class="tickets-table-wrapper">
        <table>
          <thead>
            <tr>
              <th scope="col">Mã vé</th>
              <th scope="col">Sự kiện</th>
              <th scope="col">Loại vé</th>
              <th scope="col">Chủ sở hữu</th>
              <th scope="col">Ngày phát hành</th>
              <th scope="col">Trạng thái vé</th>
              <th scope="col">Check-in</th>
              <th scope="col">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="ticket in tickets" :key="ticket.id">
              <td data-label="Mã vé">
                <strong class="mono">{{ ticket.ticket_code }}</strong>
              </td>
              <td data-label="Sự kiện">
                <strong>{{ ticket.event.name }}</strong>
                <small>{{ ticket.event.location }}</small>
              </td>
              <td data-label="Loại vé">{{ ticket.ticket_type.name }}</td>
              <td data-label="Chủ sở hữu">
                <strong>{{ ticket.owner.name }}</strong>
                <small>{{ ticket.owner.email }}</small>
              </td>
              <td data-label="Ngày phát hành">
                <time :datetime="ticket.issued_at || undefined">
                  {{ formatBookingDate(ticket.issued_at) }}
                </time>
              </td>
              <td data-label="Trạng thái vé">
                <span class="status-pill" :class="ticketStatusClass(ticket.status)">
                  {{ formatStatus(ticket.status) }}
                </span>
              </td>
              <td data-label="Check-in">
                <span class="status-pill" :class="ticket.is_checked_in ? 'checkin-done' : 'checkin-pending'">
                  {{ ticket.is_checked_in ? 'Đã check-in' : 'Chưa check-in' }}
                </span>
                <small v-if="ticket.check_in?.checked_in_at">
                  {{ formatBookingDate(ticket.check_in.checked_in_at) }}
                </small>
              </td>
              <td data-label="Thao tác">
                <RouterLink
                  class="button button-secondary action-link"
                  :to="{ name: 'admin-ticket-detail', params: { id: ticket.id } }"
                >
                  Xem chi tiết
                </RouterLink>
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
        noun="vé đã bán"
        @change="load"
      />
    </template>
  </section>
</template>

<style scoped>
.admin-page { display: grid; gap: var(--space-5); max-width: 1240px; }
.page-heading { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: var(--space-4); }
.page-heading p:not(.eyebrow) { margin-top: var(--space-2); color: var(--color-text-muted); }

.filters-card {
  display: grid;
  gap: var(--space-4);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
  padding: 20px;
}

.filters-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
  gap: var(--space-4);
}

.filter-keyword { grid-column: span 2; }
.filter-field { display: grid; gap: var(--space-2); align-content: start; }
.filter-field label { font-weight: 650; font-size: 0.9rem; }
.filter-hint { font-size: 0.8rem; color: var(--color-text-muted); }
.filter-hint.error { color: var(--color-danger); }
.filter-actions { display: flex; flex-wrap: wrap; gap: var(--space-3); }

.table-summary {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  color: var(--color-text-muted);
}

.tickets-table-wrapper {
  overflow-x: auto;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

table { width: 100%; border-collapse: collapse; }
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
td small { margin-top: var(--space-1); color: var(--color-text-muted); overflow-wrap: anywhere; }
.mono { font-family: ui-monospace, monospace; font-size: 0.9rem; overflow-wrap: anywhere; }

.status-pill {
  display: inline-block;
  padding: 0.25rem 0.625rem;
  border-radius: 999px;
  font-size: 0.8rem;
  font-weight: 700;
  white-space: nowrap;
  background: rgba(79, 70, 229, 0.08);
  color: var(--color-primary);
}
.status-valid, .checkin-done { background: #dcfce7; color: #166534; }
.status-used { background: #dbeafe; color: #1e40af; }
.status-void { background: #fee2e2; color: #991b1b; }
.checkin-pending { background: #f1f5f9; color: #475569; }

.action-link { white-space: nowrap; min-height: 36px; padding: 0.5rem 0.875rem; font-size: 0.875rem; }

@media (max-width: 960px) {
  .filter-keyword { grid-column: span 1; }
  .tickets-table-wrapper { overflow: visible; border: 0; background: transparent; }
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
    grid-template-columns: minmax(120px, 0.7fr) minmax(0, 1.3fr);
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
  .table-summary { align-items: flex-start; flex-direction: column; }
  .filter-actions button { width: 100%; }
  td { grid-template-columns: 1fr; gap: var(--space-1); }
}
</style>
