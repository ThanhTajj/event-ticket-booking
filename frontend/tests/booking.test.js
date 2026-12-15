import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { createServer } from 'vite'
import { createRenderer, nextTick } from 'vue'

let vite, api, createPinia, setActivePinia, useBookingStore, service, display, setApiAccessToken, setAuthenticationFailureHandler
const requests = []
const stored = new Map()

globalThis.sessionStorage = {
  getItem(key) {
    return stored.get(key) ?? null
  },
  setItem(key, value) {
    stored.set(key, String(value))
  },
  removeItem(key) {
    stored.delete(key)
  },
}

before(async () => {
  vite = await createServer({ server: { host: '127.0.0.1', port: 0 }, appType: 'custom', logLevel: 'silent' })
  await vite.listen()
  const pinia = await vite.ssrLoadModule('pinia')
  const apiModule = await vite.ssrLoadModule('/src/services/api.js')
  service = await vite.ssrLoadModule('/src/services/bookingService.js')
  display = await vite.ssrLoadModule('/src/services/display.js')
  ;({ createPinia, setActivePinia } = pinia)
  ;({ default: api, setApiAccessToken, setAuthenticationFailureHandler } = apiModule)
  ;({ useBookingStore } = await vite.ssrLoadModule('/src/stores/booking.js'))
})

after(async () => { if (vite) await vite.close() })

function adapter(handler) {
  requests.length = 0
  api.defaults.adapter = async (config) => {
    requests.push({
      url: config.url, method: config.method, data: config.data,
      key: config.headers.get('Idempotency-Key'),
      authorization: config.headers.get('Authorization'), params: config.params,
    })
    const result = await handler(config)
    if (result.network) {
      const error = new Error('Network Error')
      error.isAxiosError = true
      error.config = config
      throw error
    }
    if (result.timeout) {
      const error = new Error('timeout')
      error.code = 'ECONNABORTED'
      error.isAxiosError = true
      error.config = config
      throw error
    }
    const response = { data: result.data, status: result.status || 200, headers: {}, config }
    if (response.status >= 400) {
      const error = new Error('Request failed')
      error.config = config
      error.response = response
      throw error
    }
    return response
  }
}

function store(clearStorage = true) {
  if (clearStorage) stored.clear()
  setActivePinia(createPinia())
  setApiAccessToken('booking-test-token')
  return useBookingStore()
}

const items = [{ ticket_type_id: 3, quantity: 2 }]
const snapshot = {
  eventName: 'Sự kiện thử nghiệm',
  items: [{ ticket_type_id: 3, quantity: 2, ticket_type_name: 'Vé thường', unit_price: '10.00' }],
}

function createResponse(code = 'BK-TEST') {
  return {
    data: { data: { booking: {
      code, status: 'PENDING_PAYMENT', total_amount: '20.00', expires_at: '2026-12-14T08:00:00Z',
      booking_items: [{
        ticket_type_id: 3, ticket_type_name: 'Vé thường', quantity: 2,
        unit_price_snapshot: '10.00', subtotal: '20.00',
      }],
    } } },
  }
}

function detailBooking(code = 'BK-TEST', status = 'PENDING_PAYMENT') {
  return {
    id: 21,
    code,
    status,
    total_amount: '20.00',
    expires_at: '2026-12-14T08:00:00Z',
    created_at: '2026-12-14T07:45:00Z',
    event: {
      id: 2, name: 'Sự kiện thử nghiệm', slug: 'event', location: 'Hà Nội',
      start_at: null, end_at: null,
    },
    booking_items: [{
      id: 31, ticket_type_id: 3, ticket_type_name: 'Vé thường', quantity: 2,
      unit_price_snapshot: '10.00', subtotal: '20.00',
    }],
    payments: [],
    status_history: [],
    tickets: [],
  }
}

function detailResponse(code, status) {
  return { data: { data: { booking: detailBooking(code, status) } } }
}

function listResponse() {
  const booking = detailBooking()
  return {
    data: { data: {
      bookings: [{
        id: booking.id, code: booking.code, status: booking.status,
        total_amount: booking.total_amount, expires_at: booking.expires_at,
        created_at: booking.created_at, event: booking.event,
        booking_items: booking.booking_items.map(({ id, ...item }) => item),
      }],
      pagination: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    } },
  }
}

test('create timeout, reload, and retry preserves the exact key and payload snapshot', async () => {
  const firstStore = store()
  adapter(() => ({ network: true }))
  await assert.rejects(firstStore.submit(2, items, 7, 'event', snapshot))
  const firstRequest = requests[0]
  assert.equal(firstStore.attempt.status, 'pending')

  const requestsBeforeReload = requests.length
  const restoredStore = store(false)
  restoredStore.setAccount(7)
  assert.equal(requests.length, requestsBeforeReload)
  assert.equal(restoredStore.attempt.key, firstRequest.key)
  assert.deepEqual(restoredStore.attempt.payload, { event_id: 2, items })
  assert.deepEqual(restoredStore.attempt.snapshot, snapshot)
  assert.equal(JSON.stringify([...stored.values()]).includes('booking-test-token'), false)

  adapter(() => createResponse())
  await restoredStore.submit(
    2,
    [{ ticket_type_id: 3, quantity: 9 }],
    7,
    'event',
    { eventName: 'Thay đổi', items: [{ ticket_type_id: 3, quantity: 9, ticket_type_name: 'Khác', unit_price: '1.00' }] },
  )
  assert.equal(requests[0].key, firstRequest.key)
  assert.deepEqual(JSON.parse(requests[0].data), JSON.parse(firstRequest.data))
  assert.deepEqual(restoredStore.attempt, null)
  assert.equal(stored.size, 0)
})

test('retry ignores edits to the current selection and keeps the original display snapshot', async () => {
  const booking = store()
  adapter(() => ({ network: true }))
  await assert.rejects(booking.submit(2, items, 7, 'event', snapshot))
  const original = JSON.parse(JSON.stringify(booking.attempt))

  booking.saveSelection(7, 'event', { 3: 9 })
  assert.equal(booking.selections['7'].event[3], 9)
  assert.equal(booking.attempt.snapshot.items[0].quantity, 2)

  adapter(() => createResponse())
  await booking.submit(2, [{ ticket_type_id: 4, quantity: 7 }], 7, 'event', {
    eventName: 'Tên mới', items: [{ ticket_type_id: 4, quantity: 7, ticket_type_name: 'Vé mới', unit_price: '99.00' }],
  })
  assert.deepEqual(JSON.parse(requests[0].data), original.payload)
  assert.deepEqual(original.snapshot.items.map(({ quantity }) => quantity), [2])
})

test('guests and invalid quantities cannot submit', async () => {
  const booking = store()
  adapter(() => createResponse())
  for (const [user, quantity] of [[null, 1], [1, 0], [1, -1], [1, 1.5], [1, NaN]]) {
    await assert.rejects(booking.submit(2, [{ ticket_type_id: 3, quantity }], user, 'event', snapshot))
  }
  assert.equal(requests.length, 0)
})

test('concurrent creation is blocked and an unresolved attempt cannot be replaced', async () => {
  const booking = store()
  let release
  adapter(() => new Promise((resolve) => { release = resolve }))
  const first = booking.submit(2, items, 7, 'event', snapshot)
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(booking.creating, true)
  assert.equal(await booking.submit(2, items, 7, 'event', snapshot), null)
  release({ network: true })
  await assert.rejects(first)
  assert.equal(requests.length, 1)
  assert.equal(booking.attempt.payload.items[0].quantity, 2)
})

test('validation and ticket availability errors release the attempt for a new key', async () => {
  for (const result of [
    { status: 422, data: { message: 'Invalid request.' } },
    { status: 409, data: { code: 'TICKET_TYPE_UNAVAILABLE' } },
  ]) {
    const booking = store()
    adapter(() => result)
    await assert.rejects(booking.submit(2, items, 7, 'event', snapshot))
    const rejectedKey = requests[0].key
    assert.equal(booking.attempt.status, 'failed')
    assert.equal(stored.size, 0)

    adapter(() => createResponse())
    await booking.submit(2, [{ ticket_type_id: 3, quantity: 1 }], 7, 'event', {
      eventName: snapshot.eventName,
      items: [{ ticket_type_id: 3, quantity: 1, ticket_type_name: 'Vé thường', unit_price: '10.00' }],
    })
    assert.notEqual(requests[0].key, rejectedKey)
    assert.equal(JSON.parse(requests[0].data).items[0].quantity, 1)
  }
})

test('network timeout, 5xx, and processing responses retain the same attempt', async () => {
  for (const result of [
    { network: true },
    { timeout: true },
    { status: 503, data: { message: 'Unavailable' } },
    { status: 409, data: { code: 'IDEMPOTENCY_REQUEST_PROCESSING' } },
  ]) {
    const booking = store()
    adapter(() => result)
    await assert.rejects(booking.submit(2, items, 7, 'event', snapshot))
    const key = requests[0].key
    const payload = requests[0].data

    const restored = store(false)
    restored.setAccount(7)
    assert.equal(restored.attempt.key, key)
    adapter(() => createResponse())
    await restored.submit(2, [{ ticket_type_id: 3, quantity: 8 }], 7, 'event', snapshot)
    assert.equal(requests[0].key, key)
    assert.equal(requests[0].data, payload)
  }
})

test('account changes isolate attempts and restore the matching user attempt', async () => {
  const booking = store()
  adapter(() => ({ network: true }))
  await assert.rejects(booking.submit(2, items, 7, 'event', snapshot))
  const firstKey = booking.attempt.key
  booking.saveSelection(7, 'event', { 3: 2 })
  booking.setAccount(8)
  assert.equal(booking.attempt, null)
  assert.equal(booking.selections['8']?.event, undefined)
  await assert.rejects(booking.submit(2, items, 8, 'event', snapshot))
  assert.notEqual(booking.attempt.key, firstKey)

  booking.setAccount(7)
  assert.equal(booking.attempt.key, firstKey)
  assert.deepEqual(booking.selections['7'].event, { 3: 2 })
})

test('create, list, detail, and cancellation validate the backend resource shapes', async () => {
  store()
  adapter((config) => {
    if (config.method === 'get' && config.url === '/bookings') return listResponse()
    if (config.url.endsWith('/cancel')) return { status: 409, data: { code: 'BOOKING_NOT_CANCELLABLE' } }
    return detailResponse()
  })

  const list = await service.fetchBookings(1)
  assert.equal(list.bookings[0].code, 'BK-TEST')
  assert.equal(list.pagination.per_page, 15)
  assert.equal((await service.fetchBooking('BK-TEST')).code, 'BK-TEST')
  await assert.rejects(service.cancelBooking('BK-TEST'), (error) => error.apiCode === 'BOOKING_NOT_CANCELLABLE')
  assert.ok(requests.every((request) => request.authorization === 'Bearer booking-test-token'))

  adapter(() => createResponse())
  assert.equal((await service.createBooking({ event_id: 2, items }, 'key')).code, 'BK-TEST')
  adapter(() => ({ data: { data: { booking: { code: 'BK-TEST' } } } }))
  await assert.rejects(service.createBooking({ event_id: 2, items }, 'key'), (error) => error.code === 'INVALID_BOOKING_RESPONSE')
})

test('detail missing status and list missing pagination are rejected', async () => {
  store()
  adapter(() => {
    const detail = detailBooking()
    delete detail.status
    return { data: { data: { booking: detail } } }
  })
  await assert.rejects(service.fetchBooking('BK-TEST'), (error) => error.code === 'INVALID_BOOKING_RESPONSE')

  adapter(() => {
    const result = listResponse()
    delete result.data.data.pagination
    return result
  })
  await assert.rejects(service.fetchBookings(1), (error) => error.code === 'INVALID_BOOKING_RESPONSE')

  adapter(() => {
    const result = listResponse()
    result.data.data.bookings = []
    result.data.data.pagination.current_page = 2
    result.data.data.pagination.last_page = 1
    return result
  })
  assert.equal((await service.fetchBookings(2)).pagination.current_page, 2)

  adapter(() => ({ data: { data: { booking: { ...detailBooking(), status: undefined } } } }))
  await assert.rejects(service.cancelBooking('BK-TEST'), (error) => error.code === 'INVALID_BOOKING_RESPONSE')
})

test('malformed create response keeps the original attempt available for safe retry', async () => {
  const booking = store()
  adapter(() => ({ status: 201, data: { data: { booking: { code: 'BK-TEST' } } } }))
  await assert.rejects(booking.submit(2, items, 7, 'event', snapshot), (error) => error.code === 'INVALID_BOOKING_RESPONSE')
  const key = booking.attempt.key
  assert.equal(booking.attempt.status, 'pending')

  adapter(() => createResponse())
  await booking.submit(2, [{ ticket_type_id: 3, quantity: 1 }], 7, 'event', snapshot)
  assert.equal(requests[0].key, key)
  assert.equal(JSON.parse(requests[0].data).items[0].quantity, 2)
})

test('cancellation locks are per booking and remain active across route changes', async () => {
  const booking = store()
  const release = {}
  adapter((config) => new Promise((resolve) => {
    const code = config.url.split('/')[2]
    release[code] = () => resolve(detailResponse(code, 'CANCELLED'))
  }))

  const cancelA = booking.cancel('A')
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(booking.isCancelling('A'), true)
  assert.equal(await booking.cancel('A'), null)

  const cancelB = booking.cancel('B')
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(booking.isCancelling('B'), true)
  assert.equal(requests.length, 2)
  release.A()
  await cancelA
  assert.equal(booking.isCancelling('A'), false)
  assert.equal(booking.isCancelling('B'), true)
  release.B()
  await cancelB
  assert.equal(booking.isCancelling('B'), false)
})

test('booking errors are translated and distinguish rejection from uncertainty', () => {
  assert.equal(service.bookingCreationRejected({ apiStatus: 422 }), true)
  assert.equal(service.bookingCreationRejected({ apiStatus: 409, apiCode: 'TICKET_TYPE_UNAVAILABLE' }), true)
  assert.equal(service.bookingCreationRejected({ apiStatus: 409, apiCode: 'IDEMPOTENCY_KEY_REUSED' }), true)
  assert.equal(service.bookingCreationRejected({ apiCode: 'IDEMPOTENCY_REQUEST_PROCESSING' }), false)
  assert.equal(service.bookingCreationRejected({ apiStatus: 503 }), false)
  assert.equal(service.bookingCreationRejected({ apiStatus: 503, apiCode: 'TICKET_TYPE_UNAVAILABLE' }), false)
  assert.equal(service.bookingCreationRejected({ isAxiosError: true }), false)

  for (const [code, pattern] of [
    ['TICKET_TYPE_UNAVAILABLE', /không còn khả dụng/],
    ['IDEMPOTENCY_KEY_REUSED', /đã từ chối/],
    ['IDEMPOTENCY_REQUEST_PROCESSING', /đang được xử lý/],
    ['BOOKING_NOT_CANCELLABLE', /không thể hủy/],
  ]) assert.match(service.bookingError({ apiCode: code }), pattern)
  assert.match(service.bookingError({ apiStatus: 422 }), /không hợp lệ/)
  assert.match(service.bookingError({ apiStatus: 401 }), /đăng nhập lại/)
  assert.match(service.bookingError({ isAxiosError: true }), /Không thể kết nối/)
  assert.match(service.bookingError({ apiStatus: 503 }), /Kết quả yêu cầu có thể chưa được xác định/)
})

test('expired status is Vietnamese and only pending bookings can be cancelled', () => {
  assert.equal(display.formatStatus('EXPIRED'), 'Đã hết hạn')
  assert.equal(display.formatStatusReason('Booking expired after the payment deadline.'), 'Đơn đặt vé đã hết hạn thanh toán.')
  assert.equal(service.canCancelBookingStatus('PENDING_PAYMENT'), true)
  assert.equal(service.canCancelBookingStatus('EXPIRED'), false)
  assert.equal(service.canCancelBookingStatus('CONFIRMED'), false)
  assert.equal(service.canCancelBookingStatus('CANCELLED'), false)
})

test('expired booking component hides cancellation and displays Vietnamese expiration notice', async () => {
  const pinia = createPinia()
  setActivePinia(pinia)
  const bookingModule = await vite.ssrLoadModule('/src/views/BookingDetailView.vue')
  const authModule = await vite.ssrLoadModule('/src/stores/auth.js')
  const vueRouter = await vite.ssrLoadModule('vue-router')
  const router = vueRouter.createRouter({
    history: vueRouter.createMemoryHistory(),
    routes: [{ path: '/my-bookings/:id', name: 'booking-detail', component: bookingModule.default }],
  })
  await router.push('/my-bookings/BK-EXPIRED')
  await router.isReady()

  const auth = authModule.useAuthStore()
  auth.user = { id: 7, name: 'Test User', role: 'user' }
  auth.token = 'booking-test-token'

  adapter(() => detailResponse('BK-EXPIRED', 'EXPIRED'))

  const renderer = createRenderer({
    patchProp() {},
    insert(child, parent) { parent.children.push(child); child.parent = parent },
    remove(child) { const index = child.parent?.children.indexOf(child) ?? -1; if (index >= 0) child.parent.children.splice(index, 1) },
    createElement(type) { return { type, props: {}, children: [], parent: null } },
    createText(text) { return { type: '#text', text, parent: null } },
    createComment(text) { return { type: '#comment', text, parent: null } },
    setText(node, text) { node.text = text },
    setElementText(node, text) { node.children = [{ type: '#text', text, parent: node }] },
    parentNode(node) { return node.parent },
    nextSibling(node) { const siblings = node.parent?.children || []; return siblings[siblings.indexOf(node) + 1] || null },
  })
  const root = { type: 'root', props: {}, children: [], parent: null }
  const app = renderer.createApp(bookingModule.default)
  app.use(pinia)
  app.use(router)
  app.mount(root)

  await new Promise((resolve) => setTimeout(resolve, 10))
  await nextTick()

  function textContent(node) {
    if (node.type === '#text') return node.text || ''
    return (node.children || []).map(textContent).join('')
  }

  const text = textContent(root)
  assert.match(text, /Đã hết hạn/)
  assert.match(text, /Đơn đặt vé đã hết hạn thanh toán/)
  assert.doesNotMatch(text, /Hủy đặt vé/)
  app.unmount()
})

test('protected booking 401 invokes the existing authentication failure handler', async () => {
  store()
  let failures = 0
  setAuthenticationFailureHandler(() => { failures++ })
  adapter(() => ({ status: 401, data: { message: 'Unauthenticated.' } }))
  await assert.rejects(service.fetchBookings(1), (error) => error.apiStatus === 401)
  assert.equal(failures, 1)
  setAuthenticationFailureHandler(null)
})
