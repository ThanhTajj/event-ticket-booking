import api from './api'
import { requestError } from './display'

function invalidResponse(message) {
  const error = new Error(message)
  error.code = 'INVALID_TICKET_RESPONSE'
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

function isNullableDate(value) {
  return value === null || (typeof value === 'string' && value.length > 0 && !Number.isNaN(Date.parse(value)))
}

function isTicket(ticket) {
  return isRecord(ticket) &&
    isPositiveInteger(ticket.id) &&
    isText(ticket.status) &&
    isNullableDate(ticket.issued_at) &&
    isRecord(ticket.booking) &&
    isText(ticket.booking.code) &&
    isText(ticket.booking.status) &&
    isRecord(ticket.ticket_type) &&
    isPositiveInteger(ticket.ticket_type.id) &&
    isText(ticket.ticket_type.name) &&
    isRecord(ticket.event) &&
    isPositiveInteger(ticket.event.id) &&
    isText(ticket.event.name) &&
    isText(ticket.event.slug) &&
    isText(ticket.event.location) &&
    isNullableDate(ticket.event.start_at) &&
    isNullableDate(ticket.event.end_at)
}

function ticketFrom(response) {
  const ticket = response.data?.data?.ticket
  if (!isTicket(ticket)) throw invalidResponse('Phản hồi vé không hợp lệ.')
  return ticket
}

export async function fetchTickets(page, signal) {
  const data = (await api.get('/tickets', {
    requiresAuth: true,
    params: { page },
    signal,
  })).data?.data
  const pagination = data?.pagination

  if (
    !Array.isArray(data?.tickets) ||
    data.tickets.some((ticket) => !isTicket(ticket)) ||
    !isRecord(pagination) ||
    !isPositiveInteger(pagination.current_page) ||
    !isPositiveInteger(pagination.last_page) ||
    !isPositiveInteger(pagination.per_page) ||
    !isNonNegativeInteger(pagination.total)
  ) {
    throw invalidResponse('Phản hồi danh sách vé không hợp lệ.')
  }

  return data
}

export async function fetchTicket(identifier, signal) {
  return ticketFrom(await api.get(`/tickets/${encodeURIComponent(identifier)}`, {
    requiresAuth: true,
    signal,
  }))
}

export function ticketError(error) {
  if (error.code === 'INVALID_TICKET_RESPONSE') {
    return error.message || 'Phản hồi vé không hợp lệ.'
  }
  if (error.apiStatus === 404) return 'Vé không tồn tại hoặc không thuộc tài khoản hiện tại.'
  if (!error.apiStatus && error.isAxiosError) return 'Không thể kết nối đến máy chủ.'
  if (error.apiStatus >= 500) return 'Máy chủ hiện không khả dụng. Vui lòng thử lại.'
  return requestError(error)
}
