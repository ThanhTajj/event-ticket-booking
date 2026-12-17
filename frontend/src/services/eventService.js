import api from './api'
import { parsePagination } from './pagination'

export async function fetchEvents({ keyword = '', page = 1, perPage } = {}, signal) {
  const params = { page }
  const trimmed = keyword.trim()

  if (trimmed) params.keyword = trimmed
  if (perPage) params.per_page = perPage

  const response = await api.get('/events', { params, signal, auth: false })
  const data = response.data?.data ?? {}
  const pagination = parsePagination(data.pagination)

  if (!Array.isArray(data.events) || !pagination) {
    throw new Error('Phản hồi danh sách sự kiện không hợp lệ. Vui lòng thử lại.')
  }

  return {
    events: data.events,
    pagination: {
      currentPage: pagination.current_page,
      lastPage: pagination.last_page,
      perPage: pagination.per_page,
      total: pagination.total,
      from: pagination.from,
      to: pagination.to,
    },
  }
}

export async function fetchEvent(slug, signal) {
  const response = await api.get(`/events/${encodeURIComponent(slug)}`, { signal, auth: false })
  const event = response.data?.data?.event

  if (!event || !Array.isArray(event.ticket_types)) {
    throw new Error('Phản hồi sự kiện không hợp lệ. Vui lòng thử lại.')
  }

  return event
}

export function resolveEventImageUrl(imagePath, imageUrl = null) {
  if (imageUrl) return imageUrl
  if (/^[a-z][a-z\d+.-]*:\/\//i.test(imagePath || '')) return imagePath

  const base = import.meta.env.VITE_EVENT_IMAGE_BASE_URL

  if (!imagePath || !base) return null

  return `${base.replace(/\/+$/, '')}/${imagePath.replace(/^\/+/, '')}`
}
