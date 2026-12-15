import api from './api'

function returnedEvent(response, expectedId, expectedStatus) {
  const event = response.data?.data?.event
  if (!event || !Number.isInteger(event.id) ||
      (expectedId != null && event.id !== expectedId) ||
      (expectedStatus && event.status !== expectedStatus) ||
      !['DRAFT', 'PUBLISHED', 'CANCELLED'].includes(event.status) ||
      !['name', 'slug', 'location'].every((field) => typeof event[field] === 'string') ||
      !['description', 'image_path'].every((field) => event[field] === null || typeof event[field] === 'string') ||
      !['start_at', 'end_at', 'sale_start_at', 'sale_end_at']
        .every((field) => typeof event[field] === 'string' && Number.isFinite(Date.parse(event[field])))) {
    throw new Error('Phản hồi sự kiện không hợp lệ.')
  }
  return event
}

export async function createEvent(payload) {
  const response = await api.post('/admin/events', payload, { requiresAuth: true })
  return returnedEvent(response, null, 'DRAFT')
}

export async function updateEvent(id, payload) {
  return returnedEvent(await api.patch(`/admin/events/${id}`, payload, { requiresAuth: true }), id)
}

export async function publishEvent(id) {
  return returnedEvent(await api.post(`/admin/events/${id}/publish`, null, { requiresAuth: true }), id, 'PUBLISHED')
}

export async function cancelEvent(id) {
  return returnedEvent(await api.post(`/admin/events/${id}/cancel`, null, { requiresAuth: true }), id, 'CANCELLED')
}

export function eventActionError(error) {
  if (error.apiCode === 'EVENT_HAS_BOOKINGS') return 'Không thể hủy sự kiện đã có đơn đặt vé.'
  if (error.apiCode === 'EVENT_STATUS_CONFLICT') return 'Trạng thái sự kiện đã thay đổi. Không thể tiếp tục thao tác.'
  return null
}
