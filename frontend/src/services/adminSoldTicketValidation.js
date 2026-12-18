export const TICKET_STATUS_OPTIONS = [
  { value: 'VALID', label: 'Còn hiệu lực' },
  { value: 'USED', label: 'Đã sử dụng' },
  { value: 'VOID', label: 'Đã vô hiệu hóa' },
]

export const CHECK_IN_STATUS_OPTIONS = [
  { value: 'CHECKED_IN', label: 'Đã check-in' },
  { value: 'NOT_CHECKED_IN', label: 'Chưa check-in' },
]

const VALID_TICKET_STATUSES = new Set(TICKET_STATUS_OPTIONS.map((item) => item.value))
const VALID_CHECK_IN_STATUSES = new Set(CHECK_IN_STATUS_OPTIONS.map((item) => item.value))

export function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
}

export function isPositiveInteger(value) {
  return Number.isSafeInteger(value) && value > 0
}

export function isText(value) {
  return typeof value === 'string' && value.trim().length > 0
}

export function isNullableDate(value) {
  return (
    value === null ||
    (typeof value === 'string' && value.length > 0 && !Number.isNaN(Date.parse(value)))
  )
}

export function isMoneyString(value) {
  return typeof value === 'string' && /^\d+\.\d{2}$/.test(value)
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

export function validateSoldTicketFilters(raw = {}) {
  const errors = {}
  const keyword = typeof raw.keyword === 'string' ? raw.keyword.trim() : ''
  if (keyword.length > 255) {
    errors.keyword = 'Từ khóa tìm kiếm không được vượt quá 255 ký tự.'
  }

  const eventId = parseOptionalPositiveInt(raw.event_id)
  if (Number.isNaN(eventId)) {
    errors.event_id = 'Sự kiện lọc không hợp lệ.'
  }

  const ticketTypeId = parseOptionalPositiveInt(raw.ticket_type_id)
  if (Number.isNaN(ticketTypeId)) {
    errors.ticket_type_id = 'Loại vé lọc không hợp lệ.'
  }

  const status = typeof raw.status === 'string' ? raw.status.trim() : ''
  if (status && !VALID_TICKET_STATUSES.has(status)) {
    errors.status = 'Trạng thái vé lọc không hợp lệ.'
  }

  const checkInStatus = typeof raw.check_in_status === 'string' ? raw.check_in_status.trim() : ''
  if (checkInStatus && !VALID_CHECK_IN_STATUSES.has(checkInStatus)) {
    errors.check_in_status = 'Trạng thái check-in lọc không hợp lệ.'
  }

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
  if (ticketTypeId !== null && !Number.isNaN(ticketTypeId)) params.ticket_type_id = ticketTypeId
  if (status) params.status = status
  if (checkInStatus) params.check_in_status = checkInStatus

  return {
    valid: Object.keys(errors).length === 0,
    errors,
    params,
  }
}

function isCheckInRecord(checkIn) {
  return (
    isRecord(checkIn) &&
    isPositiveInteger(checkIn.id) &&
    isNullableDate(checkIn.checked_in_at) &&
    (checkIn.checked_in_by === null || (
      isRecord(checkIn.checked_in_by) &&
      isPositiveInteger(checkIn.checked_in_by.id) &&
      isText(checkIn.checked_in_by.name)
    ))
  )
}

export function isAdminSoldTicketSummary(ticket) {
  return (
    isRecord(ticket) &&
    isPositiveInteger(ticket.id) &&
    isText(ticket.ticket_code) &&
    isText(ticket.status) &&
    isNullableDate(ticket.issued_at) &&
    typeof ticket.is_checked_in === 'boolean' &&
    (ticket.check_in === null || isCheckInRecord(ticket.check_in)) &&
    isRecord(ticket.owner) &&
    isPositiveInteger(ticket.owner.id) &&
    isText(ticket.owner.name) &&
    isText(ticket.owner.email) &&
    isRecord(ticket.booking) &&
    isText(ticket.booking.code) &&
    isText(ticket.booking.status) &&
    isRecord(ticket.ticket_type) &&
    isPositiveInteger(ticket.ticket_type.id) &&
    isText(ticket.ticket_type.name) &&
    isMoneyString(ticket.ticket_type.price) &&
    isRecord(ticket.event) &&
    isPositiveInteger(ticket.event.id) &&
    isText(ticket.event.name) &&
    isText(ticket.event.slug) &&
    isText(ticket.event.location) &&
    isNullableDate(ticket.event.start_at) &&
    isNullableDate(ticket.event.end_at)
  )
}

function isPaymentSummary(payment) {
  return (
    payment === null ||
    (
      isRecord(payment) &&
      isPositiveInteger(payment.id) &&
      isText(payment.payment_code) &&
      isText(payment.provider) &&
      isMoneyString(payment.amount) &&
      isText(payment.status) &&
      isNullableDate(payment.paid_at) &&
      isNullableDate(payment.created_at)
    )
  )
}

export function isAdminSoldTicketDetail(ticket) {
  return (
    isAdminSoldTicketSummary(ticket) &&
    isText(ticket.qr_payload) &&
    isPositiveInteger(ticket.booking.id) &&
    isMoneyString(ticket.booking.total_amount) &&
    isNullableDate(ticket.booking.confirmed_at) &&
    isNullableDate(ticket.booking.created_at) &&
    isPaymentSummary(ticket.payment) &&
    Array.isArray(ticket.check_in_history) &&
    ticket.check_in_history.every(isCheckInRecord)
  )
}
