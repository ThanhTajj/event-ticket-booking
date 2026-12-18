<script setup>
import { inject, onBeforeUnmount, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute } from 'vue-router'
import EmptyState from '../components/common/EmptyState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import LoadingState from '../components/common/LoadingState.vue'
import TicketQRCode from '../components/tickets/TicketQRCode.vue'
import { adminSoldTicketError, fetchSoldTicket } from '../services/adminSoldTicketService'
import { formatBookingDate } from '../services/bookingService'
import { formatStatus } from '../services/display'
import { formatVnd } from '../services/paymentService'

const busy = inject('adminBusy', ref(false))
const auth = inject('adminAuth', null)
const route = useRoute()

const ticket = ref(null)
const loading = ref(false)
const errorMessage = ref('')
const notFound = ref(false)
let controller = null

function ticketStatusClass(status) {
  if (status === 'VALID') return 'status-valid'
  if (status === 'USED') return 'status-used'
  if (status === 'VOID') return 'status-void'
  return ''
}

async function load() {
  controller?.abort()
  const currentController = new AbortController()
  controller = currentController
  loading.value = true
  busy.value = true
  errorMessage.value = ''
  notFound.value = false

  try {
    const result = await fetchSoldTicket(route.params.id, currentController.signal)
    if (controller === currentController) {
      ticket.value = result
    }
  } catch (error) {
    if (controller !== currentController || error.code === 'ERR_CANCELED') return
    ticket.value = null
    if (error.apiStatus === 404) {
      notFound.value = true
    } else {
      errorMessage.value = adminSoldTicketError(error)
    }
  } finally {
    if (controller === currentController) {
      loading.value = false
      busy.value = false
    }
  }
}

watch(
  () => [route.params.id, auth?.user?.id],
  ([id, userId]) => {
    ticket.value = null
    errorMessage.value = ''
    notFound.value = false
    if (typeof id === 'string' && userId != null) {
      load()
    }
  },
  { immediate: true }
)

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
  <section class="admin-detail" aria-label="Chi tiết vé đã bán">
    <div class="back-bar">
      <RouterLink :to="{ name: 'admin-tickets' }" class="back-link">
        ← Quay lại danh sách vé đã bán
      </RouterLink>
    </div>

    <LoadingState v-if="loading" message="Đang tải chi tiết vé đã bán…" />

    <EmptyState
      v-else-if="notFound"
      title="Không tìm thấy vé đã bán"
      description="Vé không tồn tại hoặc thuộc đơn đặt vé chưa được xác nhận phát hành."
    >
      <RouterLink :to="{ name: 'admin-tickets' }" class="button button-secondary">
        Quay lại danh sách
      </RouterLink>
    </EmptyState>

    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải chi tiết vé"
      :message="errorMessage"
      @retry="load"
    />

    <article v-else-if="ticket" class="detail-content">
      <header class="hero-card">
        <div class="hero-meta">
          <p class="eyebrow">Vé đã phát hành #{{ ticket.id }}</p>
          <h1 class="mono">{{ ticket.ticket_code }}</h1>
          <p class="subtitle">{{ ticket.event.name }} · {{ ticket.ticket_type.name }}</p>
          <div class="badge-row">
            <span class="status-pill" :class="ticketStatusClass(ticket.status)">
              {{ formatStatus(ticket.status) }}
            </span>
            <span class="status-pill" :class="ticket.is_checked_in ? 'checkin-done' : 'checkin-pending'">
              {{ ticket.is_checked_in ? 'Đã check-in' : 'Chưa check-in' }}
            </span>
          </div>
          <dl class="quick-meta">
            <div>
              <dt>Ngày phát hành</dt>
              <dd>{{ formatBookingDate(ticket.issued_at) }}</dd>
            </div>
            <div>
              <dt>Mã đơn đặt vé</dt>
              <dd class="mono">{{ ticket.booking.code }}</dd>
            </div>
          </dl>
        </div>

        <div class="qr-box">
          <TicketQRCode :ticket="{ id: ticket.id, ticket_code: ticket.qr_payload || ticket.ticket_code }" />
        </div>
      </header>

      <div class="info-grid">
        <section class="info-card" aria-labelledby="owner-section-title">
          <h2 id="owner-section-title">Thông tin chủ sở hữu</h2>
          <dl>
            <div>
              <dt>Họ tên</dt>
              <dd>{{ ticket.owner.name }}</dd>
            </div>
            <div>
              <dt>Email</dt>
              <dd>{{ ticket.owner.email }}</dd>
            </div>
            <div>
              <dt>Mã tài khoản</dt>
              <dd>#{{ ticket.owner.id }}</dd>
            </div>
          </dl>
        </section>

        <section class="info-card" aria-labelledby="event-section-title">
          <h2 id="event-section-title">Thông tin sự kiện &amp; loại vé</h2>
          <dl>
            <div>
              <dt>Sự kiện</dt>
              <dd>{{ ticket.event.name }}</dd>
            </div>
            <div>
              <dt>Địa điểm</dt>
              <dd>{{ ticket.event.location }}</dd>
            </div>
            <div>
              <dt>Bắt đầu</dt>
              <dd>{{ formatBookingDate(ticket.event.start_at) }}</dd>
            </div>
            <div>
              <dt>Kết thúc</dt>
              <dd>{{ formatBookingDate(ticket.event.end_at) }}</dd>
            </div>
            <div>
              <dt>Loại vé</dt>
              <dd>{{ ticket.ticket_type.name }}</dd>
            </div>
            <div>
              <dt>Giá vé</dt>
              <dd>{{ formatVnd(ticket.ticket_type.price) }}</dd>
            </div>
          </dl>
        </section>

        <section class="info-card" aria-labelledby="booking-section-title">
          <h2 id="booking-section-title">Thông tin đơn đặt vé &amp; thanh toán</h2>
          <dl>
            <div>
              <dt>Mã đơn</dt>
              <dd class="mono">{{ ticket.booking.code }}</dd>
            </div>
            <div>
              <dt>Trạng thái đơn</dt>
              <dd>{{ formatStatus(ticket.booking.status) }}</dd>
            </div>
            <div>
              <dt>Tổng tiền đơn</dt>
              <dd>{{ formatVnd(ticket.booking.total_amount) }}</dd>
            </div>
            <div>
              <dt>Ngày tạo đơn</dt>
              <dd>{{ formatBookingDate(ticket.booking.created_at) }}</dd>
            </div>
            <div>
              <dt>Xác nhận lúc</dt>
              <dd>{{ formatBookingDate(ticket.booking.confirmed_at) }}</dd>
            </div>
          </dl>

          <template v-if="ticket.payment">
            <h3>Thông tin thanh toán</h3>
            <dl>
              <div>
                <dt>Mã giao dịch</dt>
                <dd class="mono">{{ ticket.payment.payment_code }}</dd>
              </div>
              <div>
                <dt>Cổng thanh toán</dt>
                <dd>{{ ticket.payment.provider }}</dd>
              </div>
              <div>
                <dt>Số tiền</dt>
                <dd>{{ formatVnd(ticket.payment.amount) }}</dd>
              </div>
              <div>
                <dt>Trạng thái</dt>
                <dd>{{ formatStatus(ticket.payment.status) }}</dd>
              </div>
              <div>
                <dt>Thanh toán lúc</dt>
                <dd>{{ formatBookingDate(ticket.payment.paid_at) }}</dd>
              </div>
            </dl>
          </template>
          <p v-else class="muted-note">Không có bản ghi thanh toán gắn với đơn đặt vé này.</p>
        </section>

        <section class="info-card" aria-labelledby="checkin-section-title">
          <h2 id="checkin-section-title">Lịch sử check-in</h2>
          <div v-if="ticket.check_in_history.length" class="checkin-list">
            <div v-for="entry in ticket.check_in_history" :key="entry.id" class="checkin-entry">
              <dl>
                <div>
                  <dt>Thời gian check-in</dt>
                  <dd>{{ formatBookingDate(entry.checked_in_at) }}</dd>
                </div>
                <div>
                  <dt>Người thực hiện</dt>
                  <dd>{{ entry.checked_in_by ? entry.checked_in_by.name : 'Không xác định' }}</dd>
                </div>
              </dl>
            </div>
          </div>
          <p v-else class="muted-note">Vé chưa được check-in.</p>
        </section>
      </div>
    </article>
  </section>
</template>

<style scoped>
.admin-detail { display: grid; gap: var(--space-5); max-width: 1120px; }
.back-bar { display: flex; align-items: center; }
.back-link { color: var(--color-primary); font-weight: 650; }
.detail-content { display: grid; gap: 20px; }

.hero-card {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(220px, 280px);
  align-items: center;
  gap: 20px;
  padding: var(--space-6);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

.hero-meta { display: grid; gap: var(--space-3); min-width: 0; }
.hero-meta h1 { font-size: clamp(1.25rem, 2.5vw, 1.75rem); overflow-wrap: anywhere; }
.subtitle { color: var(--color-text-muted); font-weight: 600; }
.badge-row { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.quick-meta { margin-top: var(--space-2); }
.qr-box { display: flex; justify-content: center; }

.info-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
  gap: 20px;
}

.info-card {
  display: grid;
  gap: var(--space-3);
  align-content: start;
  padding: var(--space-6);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

.info-card h2 { font-size: 1.125rem; }
.info-card h3 { font-size: 1rem; margin-top: var(--space-3); padding-top: var(--space-3); border-top: 1px solid var(--color-border); }

dl { display: grid; gap: var(--space-2); margin: 0; }
dl > div {
  display: grid;
  grid-template-columns: minmax(120px, auto) 1fr;
  gap: var(--space-3);
}
dt { color: var(--color-text-muted); font-weight: 650; }
dd { margin: 0; overflow-wrap: anywhere; font-weight: 600; }
.mono { font-family: ui-monospace, monospace; }
.muted-note { color: var(--color-text-muted); }

.checkin-list { display: grid; gap: var(--space-3); }
.checkin-entry {
  padding: var(--space-4);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-background);
}

.status-pill {
  display: inline-block;
  padding: 0.25rem 0.75rem;
  border-radius: 999px;
  font-size: 0.85rem;
  font-weight: 700;
  background: rgba(79, 70, 229, 0.08);
  color: var(--color-primary);
}
.status-valid, .checkin-done { background: #dcfce7; color: #166534; }
.status-used { background: #dbeafe; color: #1e40af; }
.status-void { background: #fee2e2; color: #991b1b; }
.checkin-pending { background: #f1f5f9; color: #475569; }

@media (max-width: 720px) {
  .hero-card { grid-template-columns: 1fr; }
  dl > div { grid-template-columns: 1fr; gap: var(--space-1); }
}
</style>
