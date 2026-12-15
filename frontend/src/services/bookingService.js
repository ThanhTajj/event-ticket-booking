import api from './api'
import { requestError } from './display'

function invalidResponse(message) {
  const error = new Error(message)
  error.code = 'INVALID_BOOKING_RESPONSE'
  return error
}

function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function isPositiveInteger(value) {
  return Number.isSafeInteger(value) && value > 0
}

function isNonNegativeInteger(value) {
  return Number.isSafeInteger(value) && value >= 0
}

function isText(value) {
  return typeof value === 'string' && value.trim().length > 0
}

function isBookingCode(value) {
  return isText(value) && value === value.trim()
}

function isMoney(value) {
  return typeof value === 'string' && /^\d+\.\d{2}$/.test(value)
}

function isNullableDate(value) {
  return value === null || (typeof value === 'string' && value.length > 0 && !Number.isNaN(Date.parse(value)))
}

function isEvent(event) {
  return isRecord(event) && isPositiveInteger(event.id) && isText(event.name) &&
    isText(event.slug) && isText(event.location) &&
    isNullableDate(event.start_at) && isNullableDate(event.end_at)
}

function isSummaryItem(item) {
  return isRecord(item) && isPositiveInteger(item.ticket_type_id) && isText(item.ticket_type_name) &&
    isPositiveInteger(item.quantity) && isMoney(item.unit_price_snapshot) && isMoney(item.subtotal)
}

function isDetailItem(item) {
  return isRecord(item) && isPositiveInteger(item.id) && isSummaryItem(item)
}

function isSummaryBooking(booking) {
  return isRecord(booking) && isPositiveInteger(booking.id) && isBookingCode(booking.code) &&
    isText(booking.status) && isMoney(booking.total_amount) && isNullableDate(booking.expires_at) &&
    isNullableDate(booking.created_at) && isEvent(booking.event) &&
    Array.isArray(booking.booking_items) && booking.booking_items.every(isSummaryItem)
}

function isCreateBooking(booking) {
  return isRecord(booking) && isBookingCode(booking.code) && isText(booking.status) &&
    isMoney(booking.total_amount) && isNullableDate(booking.expires_at) &&
    Array.isArray(booking.booking_items) && booking.booking_items.length > 0 &&
    booking.booking_items.every(isSummaryItem)
}

function isDetailBooking(booking) {
  return isSummaryBooking(booking) &&
    booking.booking_items.every(isDetailItem) &&
    Array.isArray(booking.payments) && booking.payments.every((payment) =>
      isRecord(payment) && isPositiveInteger(payment.id) && isText(payment.provider) &&
      isMoney(payment.amount) && isText(payment.status) && isNullableDate(payment.paid_at) &&
      isNullableDate(payment.created_at)) &&
    Array.isArray(booking.status_history) && booking.status_history.every((entry) =>
      isRecord(entry) && (entry.from_status === null || isText(entry.from_status)) &&
      isText(entry.to_status) && (entry.reason === null || isText(entry.reason)) &&
      isNullableDate(entry.created_at)) &&
    Array.isArray(booking.tickets) && booking.tickets.every((ticket) =>
      isRecord(ticket) && isPositiveInteger(ticket.id) && isPositiveInteger(ticket.booking_item_id) &&
      (ticket.ticket_code === null || isText(ticket.ticket_code)) && isText(ticket.status) &&
      isNullableDate(ticket.issued_at))
}

function bookingFrom(response) {
  const booking = response.data?.data?.booking
  if (!isRecord(booking)) throw invalidResponse('Phản hồi đơn đặt vé không hợp lệ.')
  return booking
}

export async function createBooking(payload, key) {
  const booking = bookingFrom(await api.post('/bookings', payload, {
    requiresAuth: true,
    headers: { 'Idempotency-Key': key },
  }))
  if (!isCreateBooking(booking)) {
    throw invalidResponse('Phản hồi tạo đơn đặt vé không đầy đủ. Kết quả yêu cầu chưa được xác nhận.')
  }
  return booking
}

export async function fetchBookings(page, signal) {
  const response = await api.get('/bookings', { requiresAuth: true, params: { page }, signal })
  const data = response.data?.data
  const pagination = data?.pagination
  if (!Array.isArray(data?.bookings) || !isRecord(pagination) ||
      !isPositiveInteger(pagination.current_page) || !isPositiveInteger(pagination.last_page) ||
      !isPositiveInteger(pagination.per_page) || !isNonNegativeInteger(pagination.total) ||
      data.bookings.some((booking) => !isSummaryBooking(booking))) {
    throw invalidResponse('Phản hồi danh sách đơn đặt vé không hợp lệ.')
  }
  return data
}

export async function fetchBooking(identifier, signal) {
  const booking = bookingFrom(await api.get(`/bookings/${encodeURIComponent(identifier)}`, {
    requiresAuth: true, signal,
  }))
  if (!isDetailBooking(booking)) throw invalidResponse('Phản hồi chi tiết đơn đặt vé không hợp lệ.')
  return booking
}

export async function cancelBooking(identifier) {
  const booking = bookingFrom(await api.post(`/bookings/${encodeURIComponent(identifier)}/cancel`, null, {
    requiresAuth: true,
  }))
  if (!isDetailBooking(booking)) {
    throw invalidResponse('Phản hồi hủy đặt vé không đầy đủ. Hãy tải lại trạng thái đơn đặt vé.')
  }
  return booking
}

export function bookingCreationRejected(error) {
  if (error.apiCode === 'IDEMPOTENCY_REQUEST_PROCESSING') return false
  return error.apiStatus === 422 || (error.apiStatus === 409 && [
    'TICKET_TYPE_UNAVAILABLE',
    'INSUFFICIENT_TICKETS',
    'EVENT_NOT_ON_SALE',
    'IDEMPOTENCY_KEY_REUSED',
  ].includes(error.apiCode))
}

export function bookingError(error) {
  const messages = {
    TICKET_TYPE_UNAVAILABLE: 'Một hoặc nhiều loại vé không còn khả dụng. Vui lòng kiểm tra lại sự kiện.',
    INSUFFICIENT_TICKETS: 'Không đủ vé cho yêu cầu này. Vui lòng điều chỉnh số lượng.',
    EVENT_NOT_ON_SALE: 'Sự kiện này hiện không thể đặt vé.',
    IDEMPOTENCY_KEY_REUSED: 'Máy chủ đã từ chối yêu cầu này vì mã yêu cầu gắn với lựa chọn khác. Bạn có thể tạo yêu cầu mới.',
    IDEMPOTENCY_REQUEST_PROCESSING: 'Yêu cầu này vẫn đang được xử lý. Hãy thử lại cùng yêu cầu sau ít phút.',
    BOOKING_NOT_CANCELLABLE: 'Đơn đặt vé không thể hủy ở trạng thái hiện tại. Trạng thái mới nhất đã được tải lại.',
  }
  if (messages[error.apiCode]) return messages[error.apiCode]
  if (error.code === 'INVALID_BOOKING_RESPONSE') {
    return error.message || 'Phản hồi đơn đặt vé không hợp lệ. Kết quả có thể chưa được xác định.'
  }
  if (error.apiStatus === 422) return 'Thông tin đặt vé không hợp lệ. Vui lòng kiểm tra lại.'
  if (!error.apiStatus && error.isAxiosError) return 'Không thể kết nối đến máy chủ. Kết quả yêu cầu có thể chưa được xác định.'
  if (error.apiStatus >= 500) return 'Máy chủ hiện không khả dụng. Kết quả yêu cầu có thể chưa được xác định.'
  return requestError(error)
}

export function formatBookingDate(value) {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString('vi-VN')
}

export function canCancelBookingStatus(status) {
  return status === 'PENDING_PAYMENT'
}
