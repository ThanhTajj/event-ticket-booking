import api from './api'
import { requestError } from './display'

const POLLING_STATUSES = new Set(['PENDING'])
const paymentRequests = new Map()

function invalidResponse(message) {
  const error = new Error(message)
  error.code = 'INVALID_PAYMENT_RESPONSE'
  return error
}

function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function isPositiveInteger(value) {
  return Number.isSafeInteger(value) && value > 0
}

function isText(value) {
  return typeof value === 'string' && value.trim().length > 0
}

function isMoney(value) {
  return typeof value === 'string' && /^\d+\.\d{2}$/.test(value)
}

function isNullableDate(value) {
  return value === null || (typeof value === 'string' && !Number.isNaN(Date.parse(value)))
}

function isPayment(payment) {
  return isRecord(payment) &&
    isPositiveInteger(payment.id) &&
    isPositiveInteger(payment.booking_id) &&
    isText(payment.payment_code) &&
    isText(payment.provider) &&
    isMoney(payment.amount) &&
    isText(payment.status) &&
    isText(payment.transfer_content) &&
    isNullableDate(payment.expires_at) &&
    isNullableDate(payment.paid_at) &&
    isNullableDate(payment.created_at) &&
    isRecord(payment.bank) &&
    isText(payment.bank.code) &&
    isText(payment.bank.account_number) &&
    isText(payment.bank.account_name) &&
    (payment.vietqr_url === null || isText(payment.vietqr_url))
}

function paymentFrom(response) {
  const payment = response.data?.data?.payment
  if (!isPayment(payment)) throw invalidResponse('Phản hồi thanh toán không hợp lệ.')
  return payment
}

export async function createPayment(bookingIdentifier, signal) {
  return paymentFrom(await api.post(
    `/bookings/${encodeURIComponent(bookingIdentifier)}/payment`,
    null,
    { requiresAuth: true, signal },
  ))
}

export async function fetchBookingPayment(bookingIdentifier, signal) {
  return paymentFrom(await api.get(
    `/bookings/${encodeURIComponent(bookingIdentifier)}/payment`,
    { requiresAuth: true, signal },
  ))
}

export async function fetchPayment(paymentId, signal) {
  if (!isPositiveInteger(paymentId)) throw new Error('Mã thanh toán không hợp lệ.')
  return paymentFrom(await api.get(`/payments/${paymentId}`, { requiresAuth: true, signal }))
}

export function ensureBookingPayment(bookingIdentifier, signal, scopeKey = 'default') {
  const requestKey = `${String(scopeKey)}:${String(bookingIdentifier)}`
  if (paymentRequests.has(requestKey)) return paymentRequests.get(requestKey)

  const request = (async () => {
    try {
      return await fetchBookingPayment(bookingIdentifier, signal)
    } catch (error) {
      if (error.apiStatus !== 404) throw error
    }
    return createPayment(bookingIdentifier, signal)
  })()

  paymentRequests.set(requestKey, request)
  const clearRequest = () => {
    if (paymentRequests.get(requestKey) === request) paymentRequests.delete(requestKey)
  }
  request.then(clearRequest, clearRequest)
  return request
}

export function shouldPollPayment(payment) {
  return payment?.status === 'PENDING' &&
    (!payment.expires_at || Date.parse(payment.expires_at) > Date.now())
}

export function paymentExpired(payment, now = Date.now()) {
  if (!payment?.expires_at) return false
  const expiresAt = Date.parse(payment.expires_at)
  return !Number.isNaN(expiresAt) && expiresAt <= now
}

function bookingExpired(booking, now = Date.now()) {
  if (booking?.status !== 'PENDING_PAYMENT' || !booking.expires_at) return false
  const expiresAt = Date.parse(booking.expires_at)
  return !Number.isNaN(expiresAt) && expiresAt <= now
}

export function paymentOutcome(booking, payment) {
  if (booking?.status === 'CONFIRMED') return 'success'
  if (
    booking?.status === 'PAYMENT_REVIEW' ||
    payment?.status === 'SUCCEEDED' ||
    ['REFUND_PENDING', 'REFUNDED'].includes(payment?.status)
  ) return 'review'
  if (booking?.status === 'EXPIRED' || paymentExpired(payment) || bookingExpired(booking)) return 'expired'
  if (booking?.status === 'CANCELLED') return 'cancelled'
  if (payment?.status === 'FAILED') return 'failed'
  return 'waiting'
}

export function startPaymentPolling({
  paymentId,
  fetcher = fetchPayment,
  onUpdate,
  onError,
  intervalMs = 4000,
  schedule = setTimeout,
  cancel = clearTimeout,
}) {
  let stopped = false
  let running = false
  let timer = null
  let status = 'PENDING'

  function plan() {
    if (stopped || running || timer !== null || !POLLING_STATUSES.has(status)) return
    timer = schedule(run, intervalMs)
  }

  async function run() {
    timer = null
    if (stopped || running || !POLLING_STATUSES.has(status)) return
    running = true
    try {
      const next = await fetcher(paymentId)
      if (stopped) return
      status = next.status
      await onUpdate(next)
      if (!POLLING_STATUSES.has(status) || paymentExpired(next)) stop()
    } catch (error) {
      if (!stopped) {
        stop()
        onError?.(error)
      }
    } finally {
      running = false
      plan()
    }
  }

  function stop() {
    stopped = true
    if (timer !== null) cancel(timer)
    timer = null
  }

  plan()
  return { stop, isStopped: () => stopped }
}

export function safeQrUrl(value) {
  if (typeof value !== 'string') return null
  try {
    const url = new URL(value)
    return url.protocol === 'https:' &&
      url.hostname.toLowerCase() === 'vietqr.app' &&
      !url.username &&
      !url.password
      ? url.href
      : null
  } catch {
    return null
  }
}

export function formatVnd(value) {
  const amount = Number(value)
  if (!Number.isFinite(amount)) return '—'
  return new Intl.NumberFormat('vi-VN', {
    style: 'currency',
    currency: 'VND',
    maximumFractionDigits: 0,
  }).format(amount)
}

export async function copyPaymentText(value, clipboard = globalThis.navigator?.clipboard) {
  if (!isText(value) || typeof clipboard?.writeText !== 'function') {
    throw new Error('Clipboard unavailable')
  }
  await clipboard.writeText(value)
}

export function paymentError(error) {
  const messages = {
    PAYMENT_BOOKING_NOT_FOUND: 'Không tìm thấy đơn đặt vé hoặc bạn không có quyền truy cập.',
    BOOKING_NOT_PAYABLE: 'Đơn đặt vé không còn trong thời gian thanh toán.',
    PAYMENT_AMOUNT_NOT_SUPPORTED: 'Số tiền đơn đặt vé không hỗ trợ thanh toán QR.',
    PAYMENT_UNAVAILABLE: 'Thanh toán VietQR hiện chưa khả dụng. Vui lòng thử lại sau.',
    PAYMENT_CONFIGURATION_INVALID: 'Cấu hình thanh toán hiện chưa khả dụng. Vui lòng liên hệ hỗ trợ.',
  }
  if (messages[error.apiCode]) return messages[error.apiCode]
  if (error.code === 'INVALID_PAYMENT_RESPONSE') {
    return 'Phản hồi thanh toán không hợp lệ. Vui lòng tải lại để xác minh trạng thái.'
  }
  return requestError(error)
}
