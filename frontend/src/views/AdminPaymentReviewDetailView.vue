<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute } from 'vue-router'
import EmptyState from '../components/common/EmptyState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import LoadingState from '../components/common/LoadingState.vue'
import { confirmDialog } from '../composables/useDialog'
import { useToast } from '../composables/useToast'
import {
  adminPaymentReviewError,
  completeManualRefund,
  confirmPaymentReview,
  fetchPaymentReview,
  formatEligibilityReason,
  rejectPaymentReview,
} from '../services/adminPaymentReviewService'
import {
  validateManualRefundInput,
  validateRejectReason,
} from '../services/adminPaymentReviewValidation'
import { formatBookingDate } from '../services/bookingService'
import { formatStatus, formatStatusReason } from '../services/display'
import { formatVnd } from '../services/paymentService'

const busy = inject('adminBusy', ref(false))
const auth = inject('adminAuth', null)
const route = useRoute()
const toast = useToast()

const review = ref(null)
const loading = ref(false)
const actionBusy = ref(false)
const errorMessage = ref('')
const actionError = ref('')
const notFound = ref(false)

const rejectReason = ref('')
const rejectFormError = ref('')

const refundConfirmed = ref(false)
const refundReference = ref('')
const refundNote = ref('')
const refundFormError = ref('')

let controller = null

const isInReview = computed(() => review.value?.status === 'PAYMENT_REVIEW')
const canConfirm = computed(() => Boolean(review.value?.confirmation_eligibility?.can_confirm))
const hasRefundPending = computed(() => Boolean(
  review.value?.status === 'CANCELLED' &&
  review.value?.payments?.some((p) => p.status === 'REFUND_PENDING')
))
const refundPayment = computed(() =>
  review.value?.payments?.find((p) => p.status === 'REFUND_PENDING' || p.status === 'REFUNDED') ||
  review.value?.payment ||
  null
)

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

async function load() {
  controller?.abort()
  const currentController = new AbortController()
  controller = currentController

  loading.value = true
  busy.value = true
  errorMessage.value = ''
  actionError.value = ''
  notFound.value = false

  try {
    const result = await fetchPaymentReview(route.params.id, currentController.signal)
    if (controller === currentController) {
      review.value = result
    }
  } catch (error) {
    if (controller !== currentController || error.code === 'ERR_CANCELED') return
    review.value = null
    if (error.apiStatus === 404) {
      notFound.value = true
    } else {
      errorMessage.value = adminPaymentReviewError(error)
    }
  } finally {
    if (controller === currentController) {
      loading.value = false
      busy.value = false
    }
  }
}

async function handleConfirm() {
  if (!review.value || actionBusy.value || !canConfirm.value) return
  actionError.value = ''

  await confirmDialog({
    title: 'Xác nhận đơn đặt vé & phát hành vé',
    message: `Hệ thống sẽ xác nhận đơn ${review.value.code}, trừ tồn kho còn lại và cấp vé ngay cho khách hàng ${review.value.customer.name}. Thao tác này không thể hoàn tác.`,
    confirmLabel: 'Xác nhận cấp vé',
    cancelLabel: 'Quay lại',
    onConfirm: async () => {
      actionBusy.value = true
      busy.value = true
      try {
        const updated = await confirmPaymentReview(review.value.id)
        review.value = updated
        toast.success(`Đã xác nhận đơn ${updated.code} và phát hành vé thành công.`)
      } catch (error) {
        const msg = adminPaymentReviewError(error)
        actionError.value = msg
        throw new Error(msg)
      } finally {
        actionBusy.value = false
        busy.value = false
      }
    },
  })
}

async function handleReject() {
  if (!review.value || actionBusy.value) return
  actionError.value = ''
  const validation = validateRejectReason(rejectReason.value)
  if (!validation.valid) {
    rejectFormError.value = validation.error
    return
  }
  rejectFormError.value = ''

  await confirmDialog({
    title: 'Từ chối xác nhận đơn đặt vé',
    message: `Đơn ${review.value.code} sẽ chuyển sang trạng thái Đã hủy và giao dịch thanh toán sẽ chuyển sang Chờ hoàn tiền thủ công. Bạn có chắc chắn tiếp tục?`,
    confirmLabel: 'Từ chối & chuyển hoàn tiền',
    cancelLabel: 'Quay lại',
    variant: 'danger',
    onConfirm: async () => {
      actionBusy.value = true
      busy.value = true
      try {
        const updated = await rejectPaymentReview(review.value.id, validation.value)
        review.value = updated
        rejectReason.value = ''
        toast.success(`Đã từ chối đơn ${updated.code} và chuyển sang trạng thái chờ hoàn tiền thủ công.`)
      } catch (error) {
        const msg = adminPaymentReviewError(error)
        actionError.value = msg
        throw new Error(msg)
      } finally {
        actionBusy.value = false
        busy.value = false
      }
    },
  })
}

async function handleCompleteRefund() {
  if (!review.value || actionBusy.value) return
  actionError.value = ''

  const validation = validateManualRefundInput({
    confirmed: refundConfirmed.value,
    refund_reference: refundReference.value,
    refund_note: refundNote.value,
  })
  if (!validation.valid) {
    refundFormError.value = validation.error
    return
  }
  refundFormError.value = ''

  await confirmDialog({
    title: 'Xác nhận đã hoàn tiền thủ công',
    message: `Chỉ xác nhận khi bạn đã thực sự chuyển khoản hoàn tiền ${formatVnd(refundPayment.value?.amount || review.value.total_amount)} cho khách hàng ${review.value.customer.name}. Giao dịch sẽ chuyển sang Đã hoàn tiền.`,
    confirmLabel: 'Ghi nhận đã hoàn tiền',
    cancelLabel: 'Quay lại',
    variant: 'warning',
    onConfirm: async () => {
      actionBusy.value = true
      busy.value = true
      try {
        const updated = await completeManualRefund(review.value.id, {
          confirmed: true,
          ...validation.payload,
        })
        review.value = updated
        refundConfirmed.value = false
        refundReference.value = ''
        refundNote.value = ''
        toast.success(`Đã ghi nhận hoàn tiền thủ công cho đơn ${updated.code}.`)
      } catch (error) {
        const msg = adminPaymentReviewError(error)
        actionError.value = msg
        throw new Error(msg)
      } finally {
        actionBusy.value = false
        busy.value = false
      }
    },
  })
}

watch(
  () => [route.params.id, auth?.user?.id],
  ([id, userId]) => {
    review.value = null
    errorMessage.value = ''
    actionError.value = ''
    notFound.value = false
    if ((typeof id === 'string' || typeof id === 'number') && userId != null) {
      load()
    }
  },
  { immediate: true }
)

onBeforeRouteLeave(() => {
  if ((busy.value || actionBusy.value) && auth?.isAuthenticated) return false
})

onBeforeUnmount(() => {
  controller?.abort()
  controller = null
  busy.value = false
})
</script>

<template>
  <section class="admin-detail" aria-label="Chi tiết kiểm tra thanh toán">
    <div class="back-bar">
      <RouterLink :to="{ name: 'admin-payment-reviews' }" class="back-link">
        ← Quay lại danh sách kiểm tra thanh toán
      </RouterLink>
    </div>

    <LoadingState v-if="loading" message="Đang tải chi tiết đơn kiểm tra thanh toán…" />

    <EmptyState
      v-else-if="notFound"
      title="Không tìm thấy đơn kiểm tra thanh toán"
      description="Đơn đặt vé không tồn tại hoặc không thuộc diện kiểm tra thanh toán / hoàn tiền."
    >
      <RouterLink :to="{ name: 'admin-payment-reviews' }" class="button button-secondary">
        Quay lại danh sách
      </RouterLink>
    </EmptyState>

    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải chi tiết đơn"
      :message="errorMessage"
      @retry="load"
    />

    <article v-else-if="review" class="detail-content">
      <header class="hero-card">
        <div class="hero-meta">
          <p class="eyebrow">Kiểm tra thanh toán #{{ review.id }}</p>
          <h1 class="mono">{{ review.code }}</h1>
          <p class="subtitle">{{ review.event.name }} · {{ review.customer.name }}</p>
          <div class="badge-row">
            <span class="status-pill" :class="bookingStatusClass(review.status)">
              Đơn: {{ formatStatus(review.status) }}
            </span>
            <span
              v-if="review.payment"
              class="status-pill"
              :class="paymentStatusClass(review.payment.status)"
            >
              Thanh toán: {{ formatStatus(review.payment.status) }}
            </span>
          </div>
        </div>
        <dl class="hero-summary">
          <div>
            <dt>Tổng tiền đơn</dt>
            <dd class="money">{{ formatVnd(review.total_amount) }}</dd>
          </div>
          <div>
            <dt>Thanh toán lúc</dt>
            <dd>{{ formatBookingDate(review.paid_at) }}</dd>
          </div>
          <div>
            <dt>Hạn thanh toán</dt>
            <dd>{{ formatBookingDate(review.expires_at) }}</dd>
          </div>
          <div v-if="review.confirmed_at">
            <dt>Xác nhận lúc</dt>
            <dd>{{ formatBookingDate(review.confirmed_at) }}</dd>
          </div>
          <div v-if="review.cancelled_at">
            <dt>Đã hủy lúc</dt>
            <dd>{{ formatBookingDate(review.cancelled_at) }}</dd>
          </div>
        </dl>
      </header>

      <p v-if="actionError" class="action-alert" role="alert">{{ actionError }}</p>

      <section class="info-card" aria-labelledby="eligibility-title">
        <div class="card-header-row">
          <h2 id="eligibility-title">Kiểm tra điều kiện xác nhận &amp; tồn kho</h2>
          <span
            class="status-pill"
            :class="canConfirm ? 'status-confirmed' : 'status-cancelled'"
          >
            {{ canConfirm ? 'Đủ điều kiện xác nhận' : 'Không thể xác nhận' }}
          </span>
        </div>

        <ul v-if="review.confirmation_eligibility.reasons.length" class="reason-list">
          <li
            v-for="reasonCode in review.confirmation_eligibility.reasons"
            :key="reasonCode"
          >
            {{ formatEligibilityReason(reasonCode) }}
          </li>
        </ul>
        <p v-else class="muted-note">
          Giao dịch thanh toán hợp lệ, khớp số tiền và sự kiện còn đủ tồn kho để xác nhận cấp vé.
        </p>

        <div class="items-table-wrapper">
          <table>
            <thead>
              <tr>
                <th scope="col">Loại vé</th>
                <th scope="col">Số lượng đặt</th>
                <th scope="col">Còn khả dụng</th>
                <th scope="col">Tổng / Giữ / Đã bán</th>
                <th scope="col">Đơn giá</th>
                <th scope="col">Thành tiền</th>
                <th scope="col">Tình trạng</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in review.booking_items" :key="item.id">
                <td>{{ item.ticket_type_name }}</td>
                <td>{{ item.quantity }}</td>
                <td>{{ item.ticket_type ? item.ticket_type.available_quantity : 0 }}</td>
                <td>
                  <template v-if="item.ticket_type">
                    {{ item.ticket_type.total_quantity }} /
                    {{ item.ticket_type.reserved_quantity }} /
                    {{ item.ticket_type.sold_quantity }}
                  </template>
                  <template v-else>—</template>
                </td>
                <td>{{ formatVnd(item.unit_price_snapshot) }}</td>
                <td>{{ formatVnd(item.subtotal) }}</td>
                <td>
                  <span
                    class="status-pill"
                    :class="item.is_sufficient ? 'status-confirmed' : 'status-cancelled'"
                  >
                    {{ item.is_sufficient ? 'Đủ vé' : 'Không đủ' }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section v-if="isInReview" class="actions-grid" aria-label="Thao tác xử lý đơn">
        <div class="info-card">
          <h2>Xác nhận đơn &amp; phát hành vé</h2>
          <p class="muted-note">
            Chỉ xác nhận khi giao dịch thanh toán có trạng thái Thành công, khớp số tiền và tất cả loại vé đều đủ tồn kho.
          </p>
          <div>
            <button
              type="button"
              :disabled="!canConfirm || actionBusy"
              @click="handleConfirm"
            >
              {{ actionBusy ? 'Đang xử lý…' : 'Xác nhận đơn & cấp vé' }}
            </button>
          </div>
          <p v-if="!canConfirm" class="warn-note">
            Hiện không đủ điều kiện xác nhận. Vui lòng từ chối xác nhận và xử lý hoàn tiền thủ công cho khách hàng.
          </p>
        </div>

        <form class="info-card" @submit.prevent="handleReject">
          <h2>Từ chối xác nhận &amp; hoàn tiền thủ công</h2>
          <p class="muted-note">
            Đơn sẽ chuyển sang Đã hủy và giao dịch thanh toán sẽ chuyển sang Chờ hoàn tiền thủ công (chưa đánh dấu đã hoàn tiền).
          </p>
          <div class="field">
            <label for="reject-reason-input">Lý do từ chối <span aria-hidden="true">*</span></label>
            <textarea
              id="reject-reason-input"
              v-model="rejectReason"
              rows="3"
              maxlength="500"
              placeholder="Ví dụ: Sự kiện đã hết vé tại thời điểm nhận thanh toán trễ"
            ></textarea>
          </div>
          <p v-if="rejectFormError" class="field-error" role="alert">{{ rejectFormError }}</p>
          <div>
            <button type="submit" class="button-danger" :disabled="actionBusy">
              {{ actionBusy ? 'Đang xử lý…' : 'Từ chối & chuyển chờ hoàn tiền' }}
            </button>
          </div>
        </form>
      </section>

      <section v-if="hasRefundPending" class="info-card refund-panel" aria-labelledby="manual-refund-title">
        <h2 id="manual-refund-title">Ghi nhận hoàn tiền thủ công</h2>
        <p class="warn-note">
          Hệ thống chưa tích hợp cổng hoàn tiền tự động. Chỉ xác nhận hoàn tất sau khi kế toán/quản trị viên đã thực sự chuyển khoản hoàn tiền cho khách hàng.
        </p>

        <dl class="refund-meta" v-if="refundPayment">
          <div>
            <dt>Số tiền cần hoàn</dt>
            <dd>{{ formatVnd(refundPayment.amount) }}</dd>
          </div>
          <div>
            <dt>Lý do từ chối</dt>
            <dd>{{ refundPayment.refund_reason || '—' }}</dd>
          </div>
          <div>
            <dt>Người yêu cầu hoàn tiền</dt>
            <dd>
              {{ refundPayment.refund_requested_by?.name || '—' }}
              ({{ formatBookingDate(refundPayment.refund_requested_at) }})
            </dd>
          </div>
        </dl>

        <form class="refund-form" @submit.prevent="handleCompleteRefund">
          <div class="field">
            <label for="refund-ref-input">Mã giao dịch / tham chiếu hoàn tiền</label>
            <input
              id="refund-ref-input"
              v-model="refundReference"
              type="text"
              maxlength="150"
              placeholder="Ví dụ: FT20261218999999"
            >
          </div>

          <div class="field">
            <label for="refund-note-input">Ghi chú hoàn tiền</label>
            <textarea
              id="refund-note-input"
              v-model="refundNote"
              rows="2"
              maxlength="500"
              placeholder="Ví dụ: Đã chuyển khoản hoàn 100% qua Vietcombank cho khách hàng"
            ></textarea>
          </div>

          <label class="confirm-checkbox">
            <input v-model="refundConfirmed" type="checkbox">
            <span>Tôi xác nhận đã thực sự hoàn tiền thủ công ngoài hệ thống cho khách hàng.</span>
          </label>

          <p v-if="refundFormError" class="field-error" role="alert">{{ refundFormError }}</p>

          <div>
            <button
              type="submit"
              class="button-warning"
              :disabled="!refundConfirmed || actionBusy"
            >
              {{ actionBusy ? 'Đang ghi nhận…' : 'Xác nhận đã hoàn tiền thủ công' }}
            </button>
          </div>
        </form>
      </section>

      <div class="info-grid">
        <section class="info-card" aria-labelledby="customer-event-title">
          <h2 id="customer-event-title">Khách hàng &amp; Sự kiện</h2>
          <dl>
            <div><dt>Khách hàng</dt><dd>{{ review.customer.name }}</dd></div>
            <div><dt>Email</dt><dd>{{ review.customer.email }}</dd></div>
            <div><dt>Sự kiện</dt><dd>{{ review.event.name }}</dd></div>
            <div><dt>Địa điểm</dt><dd>{{ review.event.location }}</dd></div>
            <div><dt>Bắt đầu</dt><dd>{{ formatBookingDate(review.event.start_at) }}</dd></div>
            <div><dt>Kết thúc</dt><dd>{{ formatBookingDate(review.event.end_at) }}</dd></div>
          </dl>
        </section>

        <section class="info-card" aria-labelledby="payment-detail-title">
          <h2 id="payment-detail-title">Thông tin giao dịch thanh toán</h2>
          <template v-if="review.payment">
            <dl>
              <div><dt>Mã thanh toán</dt><dd class="mono">{{ review.payment.payment_code }}</dd></div>
              <div><dt>Cổng / Ngân hàng</dt><dd>{{ review.payment.provider }} · {{ review.payment.bank_code || '—' }}</dd></div>
              <div><dt>Số tiền</dt><dd>{{ formatVnd(review.payment.amount) }}</dd></div>
              <div>
                <dt>Thực nhận</dt>
                <dd>{{ review.payment.amount_received ? formatVnd(review.payment.amount_received) : '—' }}</dd>
              </div>
              <div><dt>Mã tham chiếu ngân hàng</dt><dd class="mono">{{ review.payment.transaction_reference || '—' }}</dd></div>
              <div><dt>Nội dung chuyển khoản</dt><dd class="mono">{{ review.payment.transaction_content || review.payment.transfer_content || '—' }}</dd></div>
              <div><dt>Thời điểm thanh toán</dt><dd>{{ formatBookingDate(review.payment.paid_at) }}</dd></div>
            </dl>

            <template v-if="review.payment.refund_requested_at || review.payment.refunded_at">
              <h3>Thông tin hoàn tiền thủ công</h3>
              <dl>
                <div><dt>Lý do từ chối</dt><dd>{{ review.payment.refund_reason || '—' }}</dd></div>
                <div>
                  <dt>Người chuyển hoàn tiền</dt>
                  <dd>{{ review.payment.refund_requested_by?.name || '—' }} · {{ formatBookingDate(review.payment.refund_requested_at) }}</dd>
                </div>
                <div>
                  <dt>Người xác nhận hoàn</dt>
                  <dd>{{ review.payment.refunded_by?.name || '—' }} · {{ formatBookingDate(review.payment.refunded_at) }}</dd>
                </div>
                <div><dt>Mã tham chiếu hoàn</dt><dd class="mono">{{ review.payment.refund_reference || '—' }}</dd></div>
                <div><dt>Ghi chú hoàn</dt><dd>{{ review.payment.refund_note || '—' }}</dd></div>
              </dl>
            </template>
          </template>
          <p v-else class="muted-note">Không tìm thấy bản ghi thanh toán.</p>
        </section>
      </div>

      <section v-if="review.tickets.length" class="info-card" aria-labelledby="issued-tickets-title">
        <h2 id="issued-tickets-title">Vé đã phát hành ({{ review.tickets.length }})</h2>
        <div class="items-table-wrapper">
          <table>
            <thead>
              <tr>
                <th scope="col">ID</th>
                <th scope="col">Mã vé</th>
                <th scope="col">Trạng thái</th>
                <th scope="col">Thời điểm phát hành</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="ticket in review.tickets" :key="ticket.id">
                <td>#{{ ticket.id }}</td>
                <td class="mono">{{ ticket.ticket_code }}</td>
                <td>{{ formatStatus(ticket.status) }}</td>
                <td>{{ formatBookingDate(ticket.issued_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <div class="info-grid">
        <section class="info-card" aria-labelledby="audit-trail-title">
          <h2 id="audit-trail-title">Lịch sử xử lý (Audit trail)</h2>
          <ol v-if="review.status_history.length" class="history-list">
            <li v-for="entry in review.status_history" :key="entry.id" class="history-entry">
              <div class="history-header">
                <strong>
                  {{ entry.from_status ? formatStatus(entry.from_status) : 'Khởi tạo' }}
                  → {{ formatStatus(entry.to_status) }}
                </strong>
                <time>{{ formatBookingDate(entry.created_at) }}</time>
              </div>
              <p v-if="entry.reason">{{ formatStatusReason(entry.reason) }}</p>
              <small v-if="entry.actor">Thực hiện bởi: {{ entry.actor.name }}</small>
              <small v-else>Thực hiện bởi: Hệ thống</small>
            </li>
          </ol>
          <p v-else class="muted-note">Chưa có lịch sử trạng thái.</p>
        </section>

        <section class="info-card" aria-labelledby="webhook-events-title">
          <h2 id="webhook-events-title">Nhật ký Webhook SePay</h2>
          <ol v-if="review.webhook_events.length" class="history-list">
            <li v-for="ev in review.webhook_events" :key="ev.id" class="history-entry">
              <div class="history-header">
                <strong class="mono">{{ ev.provider_event_id }} · {{ ev.processing_outcome || ev.processing_status }}</strong>
                <time>{{ formatBookingDate(ev.processed_at || ev.created_at) }}</time>
              </div>
              <p v-if="ev.processing_message">{{ ev.processing_message }}</p>
            </li>
          </ol>
          <p v-else class="muted-note">Không có sự kiện webhook gắn với giao dịch này.</p>
        </section>
      </div>
    </article>
  </section>
</template>

<style scoped>
.admin-detail { display: grid; gap: var(--space-5); max-width: 1180px; }
.back-link { color: var(--color-primary); font-weight: 650; }
.detail-content { display: grid; gap: var(--space-5); }

.hero-card {
  display: grid;
  grid-template-columns: minmax(0, 1.3fr) minmax(240px, 1fr);
  gap: var(--space-5);
  padding: var(--space-6);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}
.hero-meta { display: grid; gap: var(--space-2); align-content: start; }
.hero-meta h1 { font-size: clamp(1.25rem, 2.5vw, 1.7rem); overflow-wrap: anywhere; }
.subtitle { color: var(--color-text-muted); font-weight: 600; }
.badge-row { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-top: var(--space-1); }
.money { font-size: 1.15rem; color: var(--color-primary); font-weight: 800; }

.action-alert {
  padding: var(--space-4);
  border: 1px solid #fecaca;
  border-radius: var(--radius-md);
  background: #fff7f7;
  color: var(--color-danger);
  font-weight: 650;
}

.info-grid, .actions-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
  gap: var(--space-5);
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
.info-card h2 { font-size: 1.1rem; }
.info-card h3 { font-size: 1rem; margin-top: var(--space-3); padding-top: var(--space-3); border-top: 1px solid var(--color-border); }
.card-header-row { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: var(--space-3); }

.reason-list { margin: 0; padding-left: 1.25rem; color: var(--color-danger); font-weight: 600; display: grid; gap: var(--space-1); }
.muted-note { color: var(--color-text-muted); }
.warn-note { color: #92400e; background: #fffbeb; padding: var(--space-3); border-radius: var(--radius-sm); border: 1px solid #fde68a; font-weight: 600; }

.items-table-wrapper { overflow-x: auto; border: 1px solid var(--color-border); border-radius: var(--radius-sm); }
table { width: 100%; border-collapse: collapse; }
th, td { padding: var(--space-3); border-bottom: 1px solid var(--color-border); text-align: left; font-size: 0.92rem; }
th { background: rgba(79, 70, 229, 0.04); color: var(--color-text-muted); }
tr:last-child td { border-bottom: 0; }

.field { display: grid; gap: var(--space-2); }
.field label { font-weight: 650; }
.field-error { color: var(--color-danger); font-weight: 650; }

.refund-panel { border-color: #fde68a; }
.refund-form { display: grid; gap: var(--space-4); }
.confirm-checkbox { display: flex; align-items: flex-start; gap: var(--space-2); font-weight: 650; cursor: pointer; }
.confirm-checkbox input { width: auto; min-height: auto; margin-top: 0.25rem; }

dl { display: grid; gap: var(--space-2); margin: 0; }
dl > div { display: grid; grid-template-columns: minmax(140px, auto) 1fr; gap: var(--space-3); }
dt { color: var(--color-text-muted); font-weight: 650; }
dd { margin: 0; overflow-wrap: anywhere; font-weight: 600; }
.mono { font-family: ui-monospace, monospace; }

.history-list { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); }
.history-entry {
  display: grid;
  gap: var(--space-1);
  padding: var(--space-3);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-background);
}
.history-header { display: flex; flex-wrap: wrap; justify-content: space-between; gap: var(--space-2); }
.history-header time, .history-entry small { color: var(--color-text-muted); font-size: 0.85rem; }

.status-pill {
  display: inline-block;
  padding: 0.25rem 0.65rem;
  border-radius: 999px;
  font-size: 0.8rem;
  font-weight: 700;
  background: #f1f5f9;
  color: #475569;
}
.status-review { background: #fef3c7; color: #92400e; }
.status-confirmed { background: #dcfce7; color: #166534; }
.status-cancelled { background: #fee2e2; color: #991b1b; }
.status-refunded { background: #dbeafe; color: #1e40af; }

@media (max-width: 768px) {
  .hero-card { grid-template-columns: 1fr; }
  dl > div { grid-template-columns: 1fr; gap: var(--space-1); }
}
</style>
