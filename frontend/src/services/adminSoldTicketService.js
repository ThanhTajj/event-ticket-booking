import api from './api'
import { parsePagination } from './pagination'
import { requestError } from './display'
import {
  isAdminSoldTicketDetail,
  isAdminSoldTicketSummary,
  validateSoldTicketFilters,
} from './adminSoldTicketValidation'

function invalidResponse(message) {
  const error = new Error(message)
  error.code = 'INVALID_ADMIN_TICKET_RESPONSE'
  return error
}

export async function listSoldTickets(filters = {}, signal) {
  const validation = validateSoldTicketFilters(filters)
  if (!validation.valid) {
    const firstMessage = Object.values(validation.errors)[0] || 'Bộ lọc vé không hợp lệ.'
    throw invalidResponse(firstMessage)
  }

  const response = await api.get('/admin/tickets', {
    requiresAuth: true,
    params: validation.params,
    signal,
  })

  const data = response.data?.data
  const pagination = parsePagination(data?.pagination)

  if (
    !Array.isArray(data?.tickets) ||
    data.tickets.some((ticket) => !isAdminSoldTicketSummary(ticket)) ||
    !pagination
  ) {
    throw invalidResponse('Phản hồi danh sách vé đã bán không hợp lệ.')
  }

  return {
    tickets: data.tickets,
    pagination,
  }
}

export async function fetchSoldTicket(identifier, signal) {
  const normalized = typeof identifier === 'number'
    ? String(identifier)
    : (typeof identifier === 'string' ? identifier.trim() : '')

  if (!/^[1-9]\d*$/.test(normalized)) {
    const error = new Error('Mã định danh vé không hợp lệ.')
    error.apiStatus = 404
    throw error
  }

  const response = await api.get(`/admin/tickets/${encodeURIComponent(normalized)}`, {
    requiresAuth: true,
    signal,
  })

  const ticket = response.data?.data?.ticket
  if (!isAdminSoldTicketDetail(ticket)) {
    throw invalidResponse('Phản hồi chi tiết vé đã bán không hợp lệ.')
  }

  return ticket
}

export function adminSoldTicketError(error) {
  if (error?.code === 'INVALID_ADMIN_TICKET_RESPONSE') {
    return error.message || 'Phản hồi dữ liệu vé không hợp lệ.'
  }
  if (error?.apiStatus === 404) {
    return 'Không tìm thấy vé đã bán hoặc vé chưa được phát hành.'
  }
  if (!error?.apiStatus && error?.isAxiosError) {
    return 'Không thể kết nối đến máy chủ. Vui lòng thử lại.'
  }
  if (error?.apiStatus >= 500) {
    return 'Máy chủ hiện không khả dụng. Vui lòng thử lại sau.'
  }
  return requestError(error)
}
