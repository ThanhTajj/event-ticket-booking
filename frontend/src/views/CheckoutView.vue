<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { bookingError, fetchBooking, formatBookingDate } from '../services/bookingService'
import {
  copyPaymentText,
  ensureBookingPayment,
  fetchPayment,
  formatVnd,
  paymentError,
  paymentExpired,
  safeQrUrl,
  shouldPollPayment,
  startPaymentPolling,
} from '../services/paymentService'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const booking = ref(null)
const payment = ref(null)
const loading = ref(false)
const errorMessage = ref('')
const pollingError = ref('')
const notFound = ref(false)
const qrFailed = ref(false)
const qrLoaded = ref(false)
const qrReloadKey = ref(0)
const copiedField = ref('')
const remainingSeconds = ref(null)
let loadController = null
let pollController = null
let countdownTimer = null
let poller = null
let copyTimer = null
let generation = 0

const qrUrl = computed(() => safeQrUrl(payment.value?.vietqr_url))
const qrUnavailable = computed(() => Boolean(payment.value) && (!qrUrl.value || qrFailed.value))
const isExpired = computed(() =>
  remainingSeconds.value === 0 || paymentExpired(payment.value, Date.now()),
)
const terminalBooking = computed(() => booking.value && booking.value.status !== 'PENDING_PAYMENT')
const countdown = computed(() => {
  if (remainingSeconds.value == null) return 'Đang xác định'
  const minutes = Math.floor(remainingSeconds.value / 60)
  const seconds = remainingSeconds.value % 60
  return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`
})

function stopPolling() {
  poller?.stop()
  poller = null
  pollController?.abort()
  pollController = null
}

function stopCountdown() {
  if (countdownTimer !== null) clearInterval(countdownTimer)
  countdownTimer = null
}

function updateCountdown() {
  const expiresAt = Date.parse(payment.value?.expires_at || '')
  if (Number.isNaN(expiresAt)) {
    remainingSeconds.value = null
    return
  }
  remainingSeconds.value = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000))
  if (remainingSeconds.value === 0) stopPolling()
}

function startCountdown() {
  stopCountdown()
  updateCountdown()
  countdownTimer = setInterval(updateCountdown, 1000)
}

function resetQr() {
  qrFailed.value = false
  qrLoaded.value = false
  qrReloadKey.value++
}

async function handlePaymentUpdate(nextPayment) {
  if (!payment.value || nextPayment.id !== payment.value.id) return
  payment.value = nextPayment
  updateCountdown()
  if (!shouldPollPayment(nextPayment)) {
    stopPolling()
    await router.replace({
      name: 'payment-result',
      params: { id: booking.value.code },
      query: { payment: nextPayment.id },
    })
    return
  }

  const latestBooking = await fetchBooking(booking.value.code, pollController?.signal)
  if (latestBooking.status !== 'PENDING_PAYMENT' ||
      Date.parse(latestBooking.expires_at) <= Date.now()) {
    booking.value = latestBooking
    stopPolling()
    await router.replace({
      name: 'payment-result',
      params: { id: booking.value.code },
      query: { payment: nextPayment.id },
    })
  } else {
    booking.value = latestBooking
  }
}

function beginPolling() {
  stopPolling()
  if (!payment.value || !shouldPollPayment(payment.value) || terminalBooking.value) return
  pollController = new AbortController()
  const controller = pollController
  poller = startPaymentPolling({
    paymentId: payment.value.id,
    fetcher: (paymentId) => fetchPayment(paymentId, controller.signal),
    onUpdate: handlePaymentUpdate,
    onError: (error) => {
      if (error.code === 'ERR_CANCELED') return
      pollingError.value = paymentError(error)
    },
  })
}

async function refreshPayment() {
  if (!payment.value || loading.value) return
  pollingError.value = ''
  stopPolling()
  const controller = new AbortController()
  pollController = controller
  try {
    const latest = await fetchPayment(payment.value.id, controller.signal)
    if (pollController !== controller) return
    await handlePaymentUpdate(latest)
    if (!terminalBooking.value && shouldPollPayment(latest)) beginPolling()
  } catch (error) {
    if (pollController !== controller || error.code === 'ERR_CANCELED') return
    pollingError.value = paymentError(error)
  }
}

async function load() {
  generation++
  const currentGeneration = generation
  loadController?.abort()
  stopPolling()
  stopCountdown()
  const controller = new AbortController()
  loadController = controller
  loading.value = true
  errorMessage.value = ''
  notFound.value = false
  payment.value = null
  booking.value = null

  try {
    const loadedBooking = await fetchBooking(route.params.id, controller.signal)
    if (generation !== currentGeneration) return
    booking.value = loadedBooking
    if (loadedBooking.status !== 'PENDING_PAYMENT' ||
        !loadedBooking.expires_at || Date.parse(loadedBooking.expires_at) <= Date.now()) {
      await router.replace({ name: 'payment-result', params: { id: loadedBooking.code } })
      return
    }

    const loadedPayment = await ensureBookingPayment(
      loadedBooking.code,
      controller.signal,
      auth.user?.id,
    )
    if (generation !== currentGeneration) return
    if (loadedPayment.booking_id !== loadedBooking.id) {
      throw new Error('Phản hồi thanh toán không khớp với đơn đặt vé.')
    }
    payment.value = loadedPayment
    resetQr()
    startCountdown()
    if (shouldPollPayment(loadedPayment)) beginPolling()
    else {
      await router.replace({
        name: 'payment-result',
        params: { id: loadedBooking.code },
        query: { payment: loadedPayment.id },
      })
    }
  } catch (error) {
    if (generation !== currentGeneration || error.code === 'ERR_CANCELED') return
    if (error.apiStatus === 404) notFound.value = true
    else if (error.apiCode === 'BOOKING_NOT_PAYABLE') {
      await router.replace({ name: 'payment-result', params: { id: route.params.id } })
    } else {
      errorMessage.value = error.message?.startsWith('Phản hồi thanh toán')
        ? error.message
        : error.apiCode
          ? paymentError(error)
          : bookingError(error)
    }
  } finally {
    if (generation === currentGeneration) loading.value = false
  }
}

async function copy(value, field) {
  try {
    await copyPaymentText(value)
    copiedField.value = field
    if (copyTimer !== null) clearTimeout(copyTimer)
    copyTimer = setTimeout(() => { copiedField.value = '' }, 1800)
  } catch {
    pollingError.value = 'Không thể sao chép tự động. Vui lòng chọn và sao chép thông tin thủ công.'
  }
}

watch(() => [route.params.id, auth.user?.id], ([id, userId]) => {
  if (typeof id === 'string' && userId != null) load()
}, { immediate: true })

onBeforeUnmount(() => {
  generation++
  loadController?.abort()
  stopPolling()
  stopCountdown()
  if (copyTimer !== null) clearTimeout(copyTimer)
})
</script>

<template>
  <section class="checkout" aria-label="Thanh toán đơn đặt vé">
    <RouterLink class="back-link" :to="{ name: 'booking-detail', params: { id: route.params.id } }">
      ← Chi tiết đơn đặt vé
    </RouterLink>

    <LoadingState v-if="loading" message="Đang khởi tạo thông tin thanh toán VietQR…" />
    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải thanh toán"
      :message="errorMessage"
      @retry="load"
    />
    <div v-else-if="notFound" class="state-card" role="alert">
      <h1>Không tìm thấy đơn thanh toán</h1>
      <p>Đơn đặt vé không tồn tại hoặc không thuộc tài khoản hiện tại.</p>
      <RouterLink class="button" :to="{ name: 'my-bookings' }">Về danh sách đơn đặt vé</RouterLink>
    </div>

    <template v-else-if="booking && payment">
      <header class="checkout-header">
        <div>
          <p class="eyebrow">Thanh toán VietQR</p>
          <h1>Hoàn tất thanh toán</h1>
          <p>{{ booking.event.name }} · Mã đơn {{ booking.code }}</p>
        </div>
        <div class="status-pill" role="status">
          <span class="status-dot" aria-hidden="true"></span>
          {{ isExpired ? 'Đã hết thời gian thanh toán' : 'Đang chờ thanh toán' }}
        </div>
      </header>

      <div class="checkout-grid">
        <section class="qr-card" aria-labelledby="qr-heading">
          <h2 id="qr-heading">Quét mã để thanh toán</h2>
          <div class="qr-frame" :class="{ 'qr-frame-error': qrUnavailable }">
            <div v-if="qrUrl && !qrLoaded && !qrFailed" class="qr-loading" role="status">
              Đang tải mã QR…
            </div>
            <img
              v-if="qrUrl"
              :key="`${payment.id}-${qrReloadKey}`"
              :src="qrUrl"
              alt="Mã VietQR thanh toán đơn đặt vé"
              :class="{ 'qr-image-loading': !qrLoaded }"
              @load="qrLoaded = true; qrFailed = false"
              @error="qrFailed = true; qrLoaded = false"
            />
            <div v-if="qrUnavailable" class="qr-error" role="alert">
              <strong>Không thể hiển thị mã QR</strong>
              <span>Bạn vẫn có thể chuyển khoản theo thông tin bên cạnh hoặc thử tải lại.</span>
            </div>
          </div>
          <button v-if="qrUnavailable" type="button" class="button-secondary" @click="resetQr">
            Thử tải lại mã QR
          </button>
          <p class="qr-instruction">
            Mở ứng dụng ngân hàng, chọn quét QR và kiểm tra số tiền cùng nội dung chuyển khoản trước khi xác nhận.
          </p>
        </section>

        <section class="payment-card" aria-labelledby="payment-heading">
          <div class="section-title-row">
            <div>
              <p class="eyebrow">Thông tin chuyển khoản</p>
              <h2 id="payment-heading">Ngân hàng nhận tiền</h2>
            </div>
            <p class="countdown" :class="{ expired: isExpired }" aria-live="polite">
              {{ countdown }}
            </p>
          </div>

          <dl class="payment-fields">
            <div>
              <dt>Ngân hàng</dt>
              <dd>{{ payment.bank.code }}</dd>
            </div>
            <div>
              <dt>Số tài khoản</dt>
              <dd>
                <span>{{ payment.bank.account_number }}</span>
                <button type="button" class="copy-button" @click="copy(payment.bank.account_number, 'account')">
                  {{ copiedField === 'account' ? 'Đã sao chép' : 'Sao chép' }}
                </button>
              </dd>
            </div>
            <div>
              <dt>Chủ tài khoản</dt>
              <dd>{{ payment.bank.account_name }}</dd>
            </div>
            <div class="amount-field">
              <dt>Số tiền</dt>
              <dd>
                <span>{{ formatVnd(payment.amount) }}</span>
                <button type="button" class="copy-button" @click="copy(payment.amount.split('.')[0], 'amount')">
                  {{ copiedField === 'amount' ? 'Đã sao chép' : 'Sao chép' }}
                </button>
              </dd>
            </div>
            <div class="content-field">
              <dt>Nội dung chuyển khoản</dt>
              <dd>
                <code>{{ payment.transfer_content }}</code>
                <button type="button" class="copy-button" @click="copy(payment.transfer_content, 'content')">
                  {{ copiedField === 'content' ? 'Đã sao chép' : 'Sao chép' }}
                </button>
              </dd>
            </div>
          </dl>

          <p class="deadline">Hết hạn lúc {{ formatBookingDate(payment.expires_at) }}</p>
          <div v-if="isExpired" class="notice notice-warning" role="alert">
            Đã hết thời gian thanh toán. Không tạo thêm thanh toán hoặc vé; hệ thống sẽ chỉ hiển thị giao dịch nếu backend xác nhận.
          </div>
          <div v-else class="notice">
            Sau khi chuyển khoản, trang sẽ tự kiểm tra trạng thái khoảng 4 giây một lần. Chỉ giao dịch webhook được backend xác minh mới được ghi nhận.
          </div>
          <div v-if="pollingError" class="notice notice-error" role="alert">
            <p>{{ pollingError }}</p>
            <button type="button" class="button-secondary" @click="refreshPayment">Thử tải lại trạng thái</button>
          </div>
          <RouterLink
            v-if="isExpired"
            class="button button-secondary"
            :to="{ name: 'payment-result', params: { id: booking.code }, query: { payment: payment.id } }"
          >
            Xem kết quả thanh toán
          </RouterLink>
        </section>
      </div>
    </template>
  </section>
</template>

<style scoped>
.checkout { display: grid; gap: var(--space-6); }
.back-link { justify-self: start; color: var(--color-primary); font-weight: 700; }
.checkout-header, .section-title-row { display: flex; align-items: flex-start; justify-content: space-between; gap: var(--space-4); }
.checkout-header h1 { margin: var(--space-1) 0; font-size: clamp(2rem, 5vw, 3rem); }
.checkout-header > div > p:last-child, .qr-instruction, .deadline { color: var(--color-text-muted); }
.status-pill { display: inline-flex; align-items: center; gap: var(--space-2); padding: var(--space-2) var(--space-3); border-radius: 999px; color: #92400e; background: #fef3c7; font-weight: 700; }
.status-dot { width: 8px; height: 8px; border-radius: 50%; background: #d97706; }
.checkout-grid { display: grid; grid-template-columns: minmax(280px, 0.85fr) minmax(0, 1.15fr); gap: var(--space-6); align-items: start; }
.qr-card, .payment-card, .state-card { padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); box-shadow: var(--shadow-sm); }
.qr-card, .payment-card { display: grid; gap: var(--space-4); }
.qr-frame { position: relative; min-height: 320px; display: grid; place-items: center; padding: var(--space-4); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: #ffffff; overflow: hidden; }
.qr-frame img { width: min(100%, 360px); aspect-ratio: 1; object-fit: contain; }
.qr-image-loading { opacity: 0; }
.qr-loading, .qr-error { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; padding: var(--space-6); text-align: center; }
.qr-error { flex-direction: column; gap: var(--space-2); color: var(--color-danger); }
.qr-frame-error { border-color: #fecaca; background: #fff7f7; }
.qr-instruction { font-size: 0.925rem; line-height: 1.6; }
.countdown { flex: 0 0 auto; min-width: 92px; padding: var(--space-2) var(--space-3); border-radius: var(--radius-sm); color: #92400e; background: #fef3c7; font-size: 1.25rem; font-variant-numeric: tabular-nums; font-weight: 800; text-align: center; }
.countdown.expired { color: #991b1b; background: #fee2e2; }
.payment-fields { display: grid; gap: var(--space-3); }
.payment-fields > div { padding-bottom: var(--space-3); border-bottom: 1px solid var(--color-border); }
.payment-fields dt { margin-bottom: var(--space-1); color: var(--color-text-muted); font-size: 0.875rem; font-weight: 700; }
.payment-fields dd { margin: 0; display: flex; align-items: center; justify-content: space-between; gap: var(--space-3); overflow-wrap: anywhere; }
.payment-fields code { font-size: 1rem; font-weight: 800; }
.amount-field dd > span { color: var(--color-primary); font-size: 1.35rem; font-weight: 800; }
.copy-button { min-height: 34px; flex: 0 0 auto; padding: var(--space-1) var(--space-3); color: var(--color-primary); background: rgba(79, 70, 229, 0.07); border-color: transparent; font-size: 0.875rem; }
.copy-button:hover { color: var(--color-primary-hover); background: rgba(79, 70, 229, 0.12); }
.notice { padding: var(--space-3); border-radius: var(--radius-sm); color: #1e40af; background: #eff6ff; line-height: 1.5; }
.notice-warning { color: #92400e; background: #fffbeb; }
.notice-error { display: grid; gap: var(--space-3); color: #991b1b; background: #fef2f2; }
.notice-error button { justify-self: start; }
.state-card { display: grid; gap: var(--space-3); }
@media (max-width: 768px) {
  .checkout-grid { grid-template-columns: 1fr; }
  .checkout-header { flex-direction: column; }
  .qr-frame { min-height: 280px; }
}
@media (max-width: 480px) {
  .section-title-row, .payment-fields dd { align-items: flex-start; }
  .payment-fields dd { flex-direction: column; }
  .copy-button { width: 100%; }
}
</style>
