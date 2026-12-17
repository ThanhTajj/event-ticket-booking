import api from './api'
import { parsePagination } from './pagination'

function validateTicketType(ticketType, expectedEventId, expectedId) {
  const quantityFields = [
    'total_quantity',
    'reserved_quantity',
    'sold_quantity',
    'available_quantity',
  ]
  if (!ticketType || !Number.isInteger(ticketType.id) || ticketType.id < 1 ||
      (expectedId != null && ticketType.id !== expectedId) ||
      !Number.isInteger(ticketType.event_id) ||
      (expectedEventId != null && ticketType.event_id !== expectedEventId) ||
      typeof ticketType.name !== 'string' ||
      !(ticketType.description === null || typeof ticketType.description === 'string') ||
      typeof ticketType.price !== 'string' || !Number.isFinite(Number(ticketType.price)) ||
      !quantityFields.every((field) => Number.isInteger(ticketType[field]) && ticketType[field] >= 0) ||
      ticketType.available_quantity !== (
        ticketType.total_quantity - ticketType.reserved_quantity - ticketType.sold_quantity
      ) ||
      !['ACTIVE', 'INACTIVE'].includes(ticketType.status)) {
    throw new Error('Phản hồi loại vé không hợp lệ.')
  }
  return ticketType
}

export async function listTicketTypes(eventId, { page = 1, perPage = 15 } = {}) {
  const response = await api.get(`/admin/events/${eventId}/ticket-types`, {
    requiresAuth: true,
    params: { page, per_page: perPage },
  })
  const data = response.data?.data
  const pagination = parsePagination(data?.pagination)
  if (!Array.isArray(data?.ticket_types) || !pagination) {
    throw new Error('Phản hồi danh sách loại vé không hợp lệ.')
  }
  return {
    ticketTypes: data.ticket_types.map((ticketType) => validateTicketType(ticketType, eventId)),
    pagination,
  }
}

export async function createTicketType(eventId, payload) {
  const response = await api.post(`/admin/events/${eventId}/ticket-types`, payload, { requiresAuth: true })
  return validateTicketType(response.data?.data?.ticket_type, eventId)
}

export async function updateTicketType(ticketTypeId, payload, eventId) {
  const response = await api.patch(`/admin/ticket-types/${ticketTypeId}`, payload, { requiresAuth: true })
  return validateTicketType(response.data?.data?.ticket_type, eventId, ticketTypeId)
}

export async function deleteTicketType(ticketTypeId) {
  const response = await api.delete(`/admin/ticket-types/${ticketTypeId}`, { requiresAuth: true })
  const deletedId = response.data?.data?.ticket_type_id
  if (!Number.isInteger(deletedId) || deletedId !== ticketTypeId) {
    throw new Error('Phản hồi xóa loại vé không hợp lệ.')
  }
  return deletedId
}

export function ticketTypeActionError(error) {
  if (error.apiCode === 'TICKET_TYPE_HAS_BOOKINGS') {
    return 'Không thể xóa loại vé đã phát sinh đơn đặt vé nhằm bảo toàn lịch sử giao dịch.'
  }
  return null
}
