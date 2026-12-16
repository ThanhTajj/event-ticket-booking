import api from './api'
import { requestError } from './display'

const MAX_TICKET_CODE_LENGTH = 100

function invalidResponse(message = 'Phản hồi check-in không hợp lệ.') {
  const error = new Error(message)
  error.code = 'INVALID_CHECK_IN_RESPONSE'
  return error
}

function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function isText(value) {
  return typeof value === 'string' && value.trim().length > 0
}

function isDate(value) {
  return typeof value === 'string' && !Number.isNaN(Date.parse(value))
}

function isOperator(value) {
  return isRecord(value) &&
    Number.isSafeInteger(value.id) &&
    isText(value.name)
}

function isCheckIn(value) {
  return value === null || (
    isRecord(value) &&
    Number.isSafeInteger(value.id) &&
    isDate(value.checked_in_at) &&
    isOperator(value.checked_in_by)
  )
}

function isTicket(value) {
  return isRecord(value) &&
    Number.isSafeInteger(value.id) &&
    isText(value.ticket_code) &&
    isText(value.status) &&
    (value.issued_at === null || isDate(value.issued_at)) &&
    isRecord(value.booking) &&
    isText(value.booking.code) &&
    isText(value.booking.status) &&
    isRecord(value.ticket_type) &&
    Number.isSafeInteger(value.ticket_type.id) &&
    isText(value.ticket_type.name) &&
    isRecord(value.event) &&
    Number.isSafeInteger(value.event.id) &&
    isText(value.event.name) &&
    isText(value.event.location) &&
    isDate(value.event.start_at) &&
    isDate(value.event.end_at)
}

function isHistoryItem(value) {
  return isRecord(value) &&
    Number.isSafeInteger(value.id) &&
    isDate(value.checked_in_at) &&
    isOperator(value.checked_in_by) &&
    isTicket(value.ticket) &&
    isText(value.ticket.event.slug) &&
    value.ticket.check_in === undefined
}

function isPagination(value) {
  return isRecord(value) &&
    Number.isSafeInteger(value.current_page) &&
    value.current_page >= 1 &&
    Number.isSafeInteger(value.last_page) &&
    value.last_page >= 1 &&
    Number.isSafeInteger(value.per_page) &&
    value.per_page >= 1 &&
    Number.isSafeInteger(value.total) &&
    value.total >= 0
}

function validateCode(ticketCode) {
  if (typeof ticketCode !== 'string' || !ticketCode.trim()) {
    throw invalidResponse('Vui lòng nhập mã vé.')
  }

  const normalized = ticketCode.trim()
  if (normalized.length > MAX_TICKET_CODE_LENGTH) {
    throw invalidResponse(`Mã vé không được vượt quá ${MAX_TICKET_CODE_LENGTH} ký tự.`)
  }

  return normalized
}

export function canCheckInTicket(ticket) {
  return Boolean(
    isTicket(ticket) &&
    ticket.status === 'VALID' &&
    ticket.booking.status === 'CONFIRMED' &&
    ticket.check_in === null
  )
}

export async function lookupTicket(ticketCode) {
  const normalized = validateCode(ticketCode)
  const ticket = (await api.post('/admin/check-ins/lookup', {
    ticket_code: normalized,
  }, { requiresAuth: true })).data?.data?.ticket

  if (!isTicket(ticket) || !isCheckIn(ticket.check_in)) {
    throw invalidResponse()
  }

  return ticket
}

export async function checkInTicket(ticketCode) {
  const normalized = validateCode(ticketCode)
  const checkIn = (await api.post('/admin/check-ins', {
    ticket_code: normalized,
  }, { requiresAuth: true })).data?.data?.check_in

  if (
    !isRecord(checkIn) ||
    !Number.isSafeInteger(checkIn.id) ||
    !isDate(checkIn.checked_in_at) ||
    !isOperator(checkIn.checked_in_by) ||
    !isTicket(checkIn.ticket) ||
    checkIn.ticket.status !== 'USED'
  ) {
    throw invalidResponse()
  }

  return checkIn
}

export async function listCheckIns({ page = 1, perPage = 15 } = {}) {
  const response = await api.get('/admin/check-ins', {
    requiresAuth: true,
    params: { page, per_page: perPage },
  })
  const data = response.data?.data

  if (
    !Array.isArray(data?.check_ins) ||
    !data.check_ins.every(isHistoryItem) ||
    !isPagination(data.pagination)
  ) {
    throw invalidResponse('Phản hồi lịch sử check-in không hợp lệ.')
  }

  return {
    checkIns: data.check_ins,
    pagination: data.pagination,
  }
}

export function checkInError(error) {
  if (error.code === 'INVALID_CHECK_IN_RESPONSE') return error.message
  if (error.apiStatus === 404 || error.apiCode === 'TICKET_NOT_FOUND') {
    return 'Không tìm thấy vé. Vui lòng kiểm tra lại mã vé.'
  }
  if (error.apiCode === 'TICKET_ALREADY_USED') {
    return 'Vé này đã được check-in.'
  }
  if (error.apiCode === 'TICKET_NOT_VALID') {
    return 'Vé không đủ điều kiện để check-in.'
  }
  if (error.apiStatus === 422) return 'Mã vé không hợp lệ.'
  return requestError(error)
}
