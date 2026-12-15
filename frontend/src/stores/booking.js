import { defineStore } from 'pinia'
import { ref } from 'vue'
import { bookingCreationRejected, cancelBooking, createBooking } from '../services/bookingService'

const ATTEMPT_KEY_PREFIX = 'event-booking-attempt:'

function accountKey(userId) {
  if ((typeof userId !== 'number' && typeof userId !== 'string') ||
      (typeof userId === 'number' && (!Number.isSafeInteger(userId) || userId < 1)) ||
      !String(userId).trim()) {
    throw new Error('Không thể xác định tài khoản để khôi phục yêu cầu đặt vé.')
  }
  return String(userId)
}

function storage() {
  if (typeof sessionStorage === 'undefined') {
    throw new Error('Không thể lưu yêu cầu đặt vé trong phiên trình duyệt này.')
  }
  return sessionStorage
}

function attemptStorageKey(userId) {
  return `${ATTEMPT_KEY_PREFIX}${encodeURIComponent(userId)}`
}

function validPayload(payload) {
  return payload && Number.isSafeInteger(payload.event_id) && payload.event_id > 0 &&
    Array.isArray(payload.items) && payload.items.length > 0 &&
    payload.items.every((item) => Number.isSafeInteger(item.ticket_type_id) && item.ticket_type_id > 0 &&
      Number.isSafeInteger(item.quantity) && item.quantity > 0)
}

function validateAttempt(value, ownerId) {
  if (!value || value.userId !== ownerId || typeof value.key !== 'string' || !value.key ||
      !validPayload(value.payload) || !['pending', 'processing'].includes(value.status) ||
      typeof value.slug !== 'string' || !value.slug || !value.snapshot ||
      typeof value.snapshot.eventName !== 'string' || !Array.isArray(value.snapshot.items) ||
      value.snapshot.items.length !== value.payload.items.length) {
    throw new Error('Yêu cầu đặt vé đã lưu không hợp lệ. Không thể tự động tạo yêu cầu thay thế.')
  }

  const snapshotItems = value.snapshot.items
  for (let index = 0; index < value.payload.items.length; index++) {
    const requestItem = value.payload.items[index]
    const snapshotItem = snapshotItems[index]
    if (!snapshotItem || snapshotItem.ticket_type_id !== requestItem.ticket_type_id ||
        snapshotItem.quantity !== requestItem.quantity ||
        typeof snapshotItem.ticket_type_name !== 'string' ||
        typeof snapshotItem.unit_price !== 'string' ||
        !/^\d+(?:\.\d{1,2})?$/.test(snapshotItem.unit_price)) {
      throw new Error('Ảnh chụp lựa chọn của yêu cầu đặt vé không hợp lệ.')
    }
    if (index > 0 && value.payload.items[index - 1].ticket_type_id >= requestItem.ticket_type_id) {
      throw new Error('Danh sách vé của yêu cầu đã lưu không hợp lệ.')
    }
  }
  value.payload.items.forEach(Object.freeze)
  Object.freeze(value.payload.items)
  Object.freeze(value.payload)
  snapshotItems.forEach(Object.freeze)
  Object.freeze(snapshotItems)
  Object.freeze(value.snapshot)
  return value
}

export const useBookingStore = defineStore('booking', () => {
  const selections = ref({})
  const attempt = ref(null)
  const creating = ref(false)
  const cancelling = ref({})
  let currentUserId = null

  function readAttempt(ownerId) {
    const raw = storage().getItem(attemptStorageKey(ownerId))
    if (raw === null) return null
    let value
    try {
      value = JSON.parse(raw)
    } catch {
      throw new Error('Không thể đọc yêu cầu đặt vé đang chờ xác minh.')
    }
    return validateAttempt(value, ownerId)
  }

  function persistAttempt(value = attempt.value) {
    if (!value) return
    storage().setItem(attemptStorageKey(value.userId), JSON.stringify(value))
  }

  function setAccount(userId) {
    const nextUserId = userId == null ? null : accountKey(userId)
    if (nextUserId === currentUserId) return
    currentUserId = nextUserId
    attempt.value = null
    try {
      if (nextUserId) attempt.value = readAttempt(nextUserId)
    } catch (error) {
      currentUserId = null
      throw error
    }
  }

  function saveSelection(userId, slug, quantities) {
    if (userId == null) return
    const ownerId = accountKey(userId)
    if (!selections.value[ownerId]) selections.value[ownerId] = {}
    selections.value[ownerId][slug] = { ...quantities }
  }

  function isCancelling(identifier) {
    return Boolean(cancelling.value[String(identifier)])
  }

  async function cancel(identifier) {
    const key = String(identifier)
    if (isCancelling(key)) return null
    cancelling.value[key] = true
    try {
      return await cancelBooking(key)
    } finally {
      delete cancelling.value[key]
    }
  }

  async function submit(eventId, items, userId, slug, snapshot) {
    if (creating.value) return null
    if (!userId || !Number.isSafeInteger(eventId) || eventId < 1) {
      throw new Error('Vui lòng đăng nhập và chọn sự kiện hợp lệ trước khi tiếp tục.')
    }
    setAccount(userId)

    if (attempt.value?.status === 'failed') attempt.value = null
    const unresolved = attempt.value && ['pending', 'processing'].includes(attempt.value.status)
    if (unresolved && (attempt.value.userId !== currentUserId ||
        attempt.value.slug !== slug || attempt.value.payload.event_id !== eventId)) {
      throw new Error('Hãy xác minh yêu cầu đặt vé trước đó của sự kiện này trước khi gửi yêu cầu mới.')
    }

    if (!attempt.value) {
      if (!Array.isArray(items) || !items.length ||
          items.some((item) => !Number.isSafeInteger(item.ticket_type_id) || item.ticket_type_id < 1 ||
            !Number.isSafeInteger(item.quantity) || item.quantity < 1)) {
        throw new Error('Vui lòng chọn số lượng vé hợp lệ trước khi tiếp tục.')
      }

      const mergedItems = new Map()
      for (const item of items) {
        const quantity = (mergedItems.get(item.ticket_type_id) || 0) + item.quantity
        if (!Number.isSafeInteger(quantity)) throw new Error('Tổng số lượng vé đã chọn không hợp lệ.')
        mergedItems.set(item.ticket_type_id, quantity)
      }
      const payload = {
        event_id: eventId,
        items: [...mergedItems.entries()]
          .sort(([first], [second]) => first - second)
          .map(([ticket_type_id, quantity]) => ({ ticket_type_id, quantity })),
      }
      const snapshotItems = payload.items.map((item) => {
        const detail = snapshot?.items?.find((entry) => entry.ticket_type_id === item.ticket_type_id)
        if (!detail || detail.quantity !== item.quantity || typeof detail.ticket_type_name !== 'string' ||
            typeof detail.unit_price !== 'string') {
          throw new Error('Không thể lưu ảnh chụp lựa chọn vé. Vui lòng tải lại sự kiện.')
        }
        return { ...item, ticket_type_name: detail.ticket_type_name, unit_price: detail.unit_price }
      })
      payload.items.forEach(Object.freeze)
      Object.freeze(payload.items)
      Object.freeze(payload)
      snapshotItems.forEach(Object.freeze)
      Object.freeze(snapshotItems)
      const requestSnapshot = Object.freeze({
        eventName: typeof snapshot.eventName === 'string' ? snapshot.eventName : '',
        items: snapshotItems,
      })
      attempt.value = {
        userId: currentUserId,
        key: crypto.randomUUID(),
        payload,
        slug,
        snapshot: requestSnapshot,
        status: 'pending',
        createdAt: new Date().toISOString(),
      }
      persistAttempt()
    }

    creating.value = true
    const request = attempt.value
    try {
      const booking = await createBooking(request.payload, request.key)
      storage().removeItem(attemptStorageKey(request.userId))
      if (attempt.value?.userId === request.userId && attempt.value.key === request.key) attempt.value = null
      return currentUserId === request.userId ? booking : null
    } catch (error) {
      if (bookingCreationRejected(error)) {
        storage().removeItem(attemptStorageKey(request.userId))
        request.status = 'failed'
      } else if (error.apiCode === 'IDEMPOTENCY_REQUEST_PROCESSING') {
        request.status = 'processing'
        persistAttempt(request)
      }
      throw error
    } finally {
      creating.value = false
    }
  }

  return {
    selections, attempt, creating, cancelling,
    setAccount, saveSelection, isCancelling, cancel, submit,
  }
})
