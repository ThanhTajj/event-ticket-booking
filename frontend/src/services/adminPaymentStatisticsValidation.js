import { parsePagination } from './pagination'
import {
  DEFAULT_CLIENT_TIMEZONE,
  normalizeIanaTimezone,
  resolveClientTimezone,
} from './timezone'

export { resolveClientTimezone }

export const STATISTICS_PERIOD_OPTIONS = [
  { value: 'day', label: 'Theo ngày' },
  { value: 'week', label: 'Theo tuần' },
  { value: 'month', label: 'Theo tháng' },
  { value: 'year', label: 'Theo năm' },
]

export const PAYMENT_TRANSACTION_STATUS_OPTIONS = [
  { value: 'PENDING', label: 'Đang chờ xử lý' },
  { value: 'SUCCEEDED', label: 'Thành công' },
  { value: 'FAILED', label: 'Thất bại' },
  { value: 'REFUND_PENDING', label: 'Chờ hoàn tiền' },
  { value: 'REFUNDED', label: 'Đã hoàn tiền' },
]

export const MAX_DAYS_BY_PERIOD = {
  day: 366,
  week: 735,
  month: 1830,
  year: 7305,
}

const VALID_PERIODS = new Set(STATISTICS_PERIOD_OPTIONS.map((item) => item.value))
const VALID_TRANSACTION_STATUSES = new Set(PAYMENT_TRANSACTION_STATUS_OPTIONS.map((item) => item.value))

export function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
}

export function isNonNegativeInteger(value) {
  return Number.isSafeInteger(value) && value >= 0
}

export function isPositiveInteger(value) {
  return Number.isSafeInteger(value) && value > 0
}

export function isText(value) {
  return typeof value === 'string' && value.trim().length > 0
}

export function isMoneyString(value) {
  return typeof value === 'string' && /^-?\d+\.\d{2}$/.test(value)
}

export function isDateString(value) {
  return typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value.trim())
}

export function isNullableDate(value) {
  return (
    value === null ||
    (typeof value === 'string' && value.length > 0 && !Number.isNaN(Date.parse(value)))
  )
}

export function formatDateInTimezone(date, timezone = resolveClientTimezone()) {
  const safeTimezone = normalizeIanaTimezone(timezone, DEFAULT_CLIENT_TIMEZONE)
  try {
    return new Intl.DateTimeFormat('en-CA', {
      timeZone: safeTimezone,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).format(date)
  } catch {
    return new Intl.DateTimeFormat('en-CA', {
      timeZone: 'UTC',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).format(date)
  }
}

export function shiftIsoDate(isoDate, deltaDays) {
  if (!isDateString(isoDate)) return isoDate
  const [y, m, d] = isoDate.split('-').map(Number)
  const utc = new Date(Date.UTC(y, m - 1, d + deltaDays))
  const yyyy = utc.getUTCFullYear()
  const mm = String(utc.getUTCMonth() + 1).padStart(2, '0')
  const dd = String(utc.getUTCDate()).padStart(2, '0')
  return `${yyyy}-${mm}-${dd}`
}

export function defaultDateRange(timezone = resolveClientTimezone()) {
  const to = formatDateInTimezone(new Date(), timezone)
  const from = shiftIsoDate(to, -29)
  return { from, to }
}

function diffDaysInclusive(from, to) {
  const [fy, fm, fd] = from.split('-').map(Number)
  const [ty, tm, td] = to.split('-').map(Number)
  const fromMs = Date.UTC(fy, fm - 1, fd)
  const toMs = Date.UTC(ty, tm - 1, td)
  return Math.floor((toMs - fromMs) / 86400000) + 1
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

export function validateStatisticsFilters(raw = {}) {
  const errors = {}
  const timezone = typeof raw.timezone === 'string' && raw.timezone.trim()
    ? normalizeIanaTimezone(raw.timezone, DEFAULT_CLIENT_TIMEZONE)
    : resolveClientTimezone()

  const period = typeof raw.period === 'string' && raw.period.trim()
    ? raw.period.trim()
    : 'day'
  if (!VALID_PERIODS.has(period)) {
    errors.period = 'Kỳ thống kê không hợp lệ.'
  }

  const from = typeof raw.from === 'string' ? raw.from.trim() : ''
  const to = typeof raw.to === 'string' ? raw.to.trim() : ''

  if (from && !isDateString(from)) {
    errors.from = 'Ngày bắt đầu không hợp lệ.'
  }
  if (to && !isDateString(to)) {
    errors.to = 'Ngày kết thúc không hợp lệ.'
  }

  if (from && to && isDateString(from) && isDateString(to)) {
    if (from > to) {
      errors.from = 'Ngày bắt đầu không được lớn hơn ngày kết thúc.'
    } else if (VALID_PERIODS.has(period)) {
      const spanDays = diffDaysInclusive(from, to)
      const maxDays = MAX_DAYS_BY_PERIOD[period] || 366
      if (spanDays > maxDays) {
        errors.to = `Khoảng thời gian tối đa cho kỳ thống kê này là ${maxDays} ngày.`
      }
    }
  }

  const eventId = parseOptionalPositiveInt(raw.event_id)
  if (Number.isNaN(eventId)) {
    errors.event_id = 'Sự kiện lọc không hợp lệ.'
  }

  const page = raw.page === undefined ? 1 : parseOptionalPositiveInt(raw.page)
  if (!isPositiveInteger(page)) {
    errors.page = 'Số trang không hợp lệ.'
  }

  const perPage = raw.per_page === undefined ? 15 : parseOptionalPositiveInt(raw.per_page)
  if (!isPositiveInteger(perPage) || perPage > 100) {
    errors.per_page = 'Số bản ghi mỗi trang không hợp lệ.'
  }

  const transactionKeyword = typeof raw.transaction_keyword === 'string'
    ? raw.transaction_keyword.trim()
    : ''
  if (transactionKeyword.length > 255) {
    errors.transaction_keyword = 'Từ khóa tìm kiếm giao dịch không được vượt quá 255 ký tự.'
  }

  const transactionStatus = typeof raw.transaction_status === 'string'
    ? raw.transaction_status.trim()
    : ''
  if (transactionStatus && !VALID_TRANSACTION_STATUSES.has(transactionStatus)) {
    errors.transaction_status = 'Trạng thái giao dịch lọc không hợp lệ.'
  }

  const transactionsPage = raw.transactions_page === undefined
    ? 1
    : parseOptionalPositiveInt(raw.transactions_page)
  if (!isPositiveInteger(transactionsPage)) {
    errors.transactions_page = 'Số trang danh sách giao dịch không hợp lệ.'
  }

  const transactionsPerPage = raw.transactions_per_page === undefined
    ? 15
    : parseOptionalPositiveInt(raw.transactions_per_page)
  if (!isPositiveInteger(transactionsPerPage) || transactionsPerPage > 100) {
    errors.transactions_per_page = 'Số giao dịch mỗi trang không hợp lệ.'
  }

  const params = {
    period: VALID_PERIODS.has(period) ? period : 'day',
    timezone,
    page: isPositiveInteger(page) ? page : 1,
    per_page: isPositiveInteger(perPage) && perPage <= 100 ? perPage : 15,
  }
  if (from && isDateString(from)) params.from = from
  if (to && isDateString(to)) params.to = to
  if (eventId !== null && !Number.isNaN(eventId)) params.event_id = eventId
  if (transactionKeyword) params.transaction_keyword = transactionKeyword
  if (transactionStatus) params.transaction_status = transactionStatus
  if (raw.transactions_page !== undefined) {
    params.transactions_page = isPositiveInteger(transactionsPage) ? transactionsPage : 1
  }
  if (raw.transactions_per_page !== undefined) {
    params.transactions_per_page = isPositiveInteger(transactionsPerPage) && transactionsPerPage <= 100
      ? transactionsPerPage
      : 15
  }

  return {
    valid: Object.keys(errors).length === 0,
    errors,
    params,
  }
}

export function isPaymentStatisticsResponse(data) {
  if (!isRecord(data)) return false
  if (!isRecord(data.filters) || !isRecord(data.overview)) return false

  const ov = data.overview
  const overviewValid =
    isMoneyString(ov.total_revenue) &&
    isNonNegativeInteger(ov.successful_payments) &&
    isNonNegativeInteger(ov.pending_payments) &&
    isNonNegativeInteger(ov.active_pending_payments) &&
    isNonNegativeInteger(ov.expired_pending_payments) &&
    isNonNegativeInteger(ov.cancelled_pending_payments) &&
    isNonNegativeInteger(ov.failed_payments) &&
    isMoneyString(ov.refunded_amount) &&
    isMoneyString(ov.average_payment)

  if (!overviewValid) return false

  if (
    !Array.isArray(data.revenue_series) ||
    data.revenue_series.some((pt) =>
      !isRecord(pt) ||
      !isText(pt.bucket) ||
      !isText(pt.label) ||
      !isMoneyString(pt.total_revenue) ||
      !isNonNegativeInteger(pt.successful_payments))
  ) {
    return false
  }

  if (
    !Array.isArray(data.status_breakdown) ||
    data.status_breakdown.some((row) =>
      !isRecord(row) ||
      !isText(row.status) ||
      !isNonNegativeInteger(row.count) ||
      !isMoneyString(row.total_amount) ||
      typeof row.percentage !== 'number')
  ) {
    return false
  }

  if (
    !Array.isArray(data.by_event) ||
    data.by_event.some((ev) =>
      !isRecord(ev) ||
      !isPositiveInteger(ev.event_id) ||
      !isText(ev.event_name) ||
      !isNonNegativeInteger(ev.successful_payments) ||
      !isMoneyString(ev.total_revenue) ||
      !isMoneyString(ev.average_payment))
  ) {
    return false
  }

  if (data.by_event_pagination !== undefined && !parsePagination(data.by_event_pagination)) {
    return false
  }

  if (
    !Array.isArray(data.transactions) ||
    data.transactions.some((tx) =>
      !isRecord(tx) ||
      !isPositiveInteger(tx.id) ||
      !isText(tx.transaction_code) ||
      (tx.provider_transaction_id !== null && typeof tx.provider_transaction_id !== 'string') ||
      !isText(tx.provider) ||
      !isMoneyString(tx.amount) ||
      !isText(tx.status) ||
      !isNullableDate(tx.created_at) ||
      !isNullableDate(tx.paid_at) ||
      !isRecord(tx.booking) ||
      !isPositiveInteger(tx.booking.id) ||
      !isText(tx.booking.code) ||
      !isText(tx.booking.status) ||
      !isRecord(tx.customer) ||
      !isPositiveInteger(tx.customer.id) ||
      !isText(tx.customer.name) ||
      !isText(tx.customer.email) ||
      !isRecord(tx.event) ||
      !isPositiveInteger(tx.event.id) ||
      !isText(tx.event.name))
  ) {
    return false
  }

  if (data.transactions_pagination !== undefined && !parsePagination(data.transactions_pagination)) {
    return false
  }

  return true
}
