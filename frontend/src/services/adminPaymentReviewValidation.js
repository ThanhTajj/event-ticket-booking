import {
  DEFAULT_CLIENT_TIMEZONE,
  normalizeIanaTimezone,
  resolveClientTimezone,
} from './timezone'

export { resolveClientTimezone }

export const REVIEW_BOOKING_STATUS_OPTIONS = [
  { value: 'PAYMENT_REVIEW', label: 'Chờ kiểm tra thanh toán' },
  { value: 'CONFIRMED', label: 'Đã xác nhận' },
  { value: 'CANCELLED', label: 'Đã hủy' },
]

export const REVIEW_PAYMENT_STATUS_OPTIONS = [
  { value: 'SUCCEEDED', label: 'Thành công' },
  { value: 'REFUND_PENDING', label: 'Chờ hoàn tiền' },
  { value: 'REFUNDED', label: 'Đã hoàn tiền' },
  { value: 'PENDING', label: 'Đang chờ xử lý' },
  { value: 'FAILED', label: 'Thất bại' },
]

const VALID_BOOKING_STATUSES = new Set(REVIEW_BOOKING_STATUS_OPTIONS.map((item) => item.value))
const VALID_PAYMENT_STATUSES = new Set(REVIEW_PAYMENT_STATUS_OPTIONS.map((item) => item.value))

export function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
}

export function isPositiveInteger(value) {
  return Number.isSafeInteger(value) && value > 0
}

export function isNonNegativeInteger(value) {
  return Number.isSafeInteger(value) && value >= 0
}

export function isText(value) {
  return typeof value === 'string' && value.trim().length > 0
}

export function isNullableText(value) {
  return value === null || typeof value === 'string'
}

export function isNullableDate(value) {
  return (
    value === null ||
    (typeof value === 'string' && value.length > 0 && !Number.isNaN(Date.parse(value)))
  )
}

export function isMoneyString(value) {
  return typeof value === 'string' && /^-?\d+\.\d{2}$/.test(value)
}

function parseOptionalPositiveInt(value) {
  if (value === undefined || value === null || value === '') return null
  if (typeof value === 'number') return isPositiveInteger(value) ? value : Number.NaN
  if (typeof value === 'string' && /^\d+$/.test(value.trim())) {
    const parsed = Number.parseInt(value.trim(), 10)
    return isPositiveInteger(parsed) ? parsed : Number.NaN
  }
  return Number.NaN
}

function isDateString(value) {
  return typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value.trim())
}

export function validatePaymentReviewFilters(raw = {}) {
  const errors = {}
  const keyword = typeof raw.keyword === 'string' ? raw.keyword.trim() : ''
  if (keyword.length > 255) {
    errors.keyword = 'Từ khóa tìm kiếm không được vượt quá 255 ký tự.'
  }

  const eventId = parseOptionalPositiveInt(raw.event_id)
  if (Number.isNaN(eventId)) {
    errors.event_id = 'Sự kiện lọc không hợp lệ.'
  }

  const paymentStatus = typeof raw.payment_status === 'string' ? raw.payment_status.trim() : ''
  if (paymentStatus && !VALID_PAYMENT_STATUSES.has(paymentStatus)) {
    errors.payment_status = 'Trạng thái thanh toán lọc không hợp lệ.'
  }

  const bookingStatus = typeof raw.booking_status === 'string' ? raw.booking_status.trim() : ''
  if (bookingStatus && !VALID_BOOKING_STATUSES.has(bookingStatus)) {
    errors.booking_status = 'Trạng thái đơn đặt vé lọc không hợp lệ.'
  }

  const from = typeof raw.from === 'string' ? raw.from.trim() : ''
  if (from && !isDateString(from)) {
    errors.from = 'Ngày bắt đầu không hợp lệ.'
  }

  const to = typeof raw.to === 'string' ? raw.to.trim() : ''
  if (to && !isDateString(to)) {
    errors.to = 'Ngày kết thúc không hợp lệ.'
  }

  if (from && to && isDateString(from) && isDateString(to) && from > to) {
    errors.to = 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.'
  }

  const timezone = typeof raw.timezone === 'string' && raw.timezone.trim()
    ? normalizeIanaTimezone(raw.timezone, DEFAULT_CLIENT_TIMEZONE)
    : resolveClientTimezone()

  const page = raw.page === undefined ? 1 : parseOptionalPositiveInt(raw.page)
  if (!isPositiveInteger(page)) {
    errors.page = 'Số trang không hợp lệ.'
  }

  const perPage = raw.per_page === undefined ? 15 : parseOptionalPositiveInt(raw.per_page)
  if (!isPositiveInteger(perPage) || perPage > 100) {
    errors.per_page = 'Số bản ghi mỗi trang không hợp lệ.'
  }

  const params = {
    page: isPositiveInteger(page) ? page : 1,
    per_page: isPositiveInteger(perPage) && perPage <= 100 ? perPage : 15,
  }
  if (keyword) params.keyword = keyword
  if (eventId !== null && !Number.isNaN(eventId)) params.event_id = eventId
  if (paymentStatus) params.payment_status = paymentStatus
  if (bookingStatus) params.booking_status = bookingStatus
  if (from && isDateString(from)) params.from = from
  if (to && isDateString(to)) params.to = to
  params.timezone = timezone

  return {
    valid: Object.keys(errors).length === 0,
    errors,
    params,
  }
}

export function validateRejectReason(reason) {
  const clean = typeof reason === 'string' ? reason.trim() : ''
  if (!clean) {
    return { valid: false, error: 'Vui lòng nhập lý do từ chối xác nhận đơn đặt vé.', value: '' }
  }
  if (clean.length > 500) {
    return { valid: false, error: 'Lý do từ chối không được vượt quá 500 ký tự.', value: clean }
  }
  return { valid: true, error: '', value: clean }
}

export function validateManualRefundInput({ confirmed, refund_reference, refund_note } = {}) {
  if (confirmed !== true) {
    return {
      valid: false,
      error: 'Bạn phải xác nhận đã thực sự hoàn tiền thủ công cho khách hàng trước khi ghi nhận.',
      payload: null,
    }
  }

  const ref = typeof refund_reference === 'string' ? refund_reference.trim() : ''
  if (ref.length > 150) {
    return {
      valid: false,
      error: 'Mã tham chiếu hoàn tiền không được vượt quá 150 ký tự.',
      payload: null,
    }
  }

  const note = typeof refund_note === 'string' ? refund_note.trim() : ''
  if (note.length > 500) {
    return {
      valid: false,
      error: 'Ghi chú hoàn tiền không được vượt quá 500 ký tự.',
      payload: null,
    }
  }

  return {
    valid: true,
    error: '',
    payload: {
      refund_reference: ref || null,
      refund_note: note || null,
    },
  }
}

function isSummaryPayment(payment) {
  return (
    payment === null ||
    (
      isRecord(payment) &&
      isPositiveInteger(payment.id) &&
      isText(payment.payment_code) &&
      isText(payment.provider) &&
      isText(payment.status) &&
      isMoneyString(payment.amount) &&
      (payment.amount_received === null || isMoneyString(payment.amount_received)) &&
      isNullableDate(payment.paid_at) &&
      isNullableDate(payment.created_at)
    )
  )
}

export function isAdminPaymentReviewSummary(item) {
  return (
    isRecord(item) &&
    isPositiveInteger(item.id) &&
    isText(item.code) &&
    isText(item.status) &&
    isMoneyString(item.total_amount) &&
    isNullableDate(item.expires_at) &&
    isNullableDate(item.created_at) &&
    isRecord(item.event) &&
    isPositiveInteger(item.event.id) &&
    isText(item.event.name) &&
    isRecord(item.customer) &&
    isPositiveInteger(item.customer.id) &&
    isText(item.customer.name) &&
    isText(item.customer.email) &&
    Array.isArray(item.ticket_items) &&
    isSummaryPayment(item.payment) &&
    isNullableDate(item.paid_at)
  )
}

export function isAdminPaymentReviewDetail(item) {
  return (
    isAdminPaymentReviewSummary(item) &&
    isNullableDate(item.confirmed_at) &&
    isNullableDate(item.cancelled_at) &&
    Array.isArray(item.booking_items) &&
    Array.isArray(item.payments) &&
    Array.isArray(item.status_history) &&
    Array.isArray(item.webhook_events) &&
    Array.isArray(item.tickets) &&
    isRecord(item.inventory_check) &&
    typeof item.inventory_check.all_sufficient === 'boolean' &&
    Array.isArray(item.inventory_check.items) &&
    isRecord(item.confirmation_eligibility) &&
    typeof item.confirmation_eligibility.can_confirm === 'boolean' &&
    Array.isArray(item.confirmation_eligibility.reasons)
  )
}
