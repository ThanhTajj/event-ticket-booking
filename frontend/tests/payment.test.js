import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { createServer } from 'vite'

let vite, api, service
const requests = []

before(async () => {
  vite = await createServer({
    server: { host: '127.0.0.1', port: 0 },
    appType: 'custom',
    logLevel: 'silent',
  })
  await vite.listen()
  ;({ default: api } = await vite.ssrLoadModule('/src/services/api.js'))
  service = await vite.ssrLoadModule('/src/services/paymentService.js')
})

after(async () => { if (vite) await vite.close() })

function adapter(handler) {
  requests.length = 0
  api.defaults.adapter = async (config) => {
    requests.push({
      url: config.url,
      method: config.method,
      authorization: config.headers.get('Authorization'),
    })
    const result = await handler(config)
    if (result.network) {
      const error = new Error('Network Error')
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

function payment(overrides = {}) {
  return {
    id: 41,
    booking_id: 21,
    payment_code: 'ETB0123456789ABCDEF0123456789ABCDEF',
    provider: 'sepay',
    amount: '250000.00',
    status: 'PENDING',
    transfer_content: 'ETB0123456789ABCDEF0123456789ABCDEF',
    expires_at: new Date(Date.now() + 300000).toISOString(),
    paid_at: null,
    created_at: new Date().toISOString(),
    bank: {
      code: 'Vietcombank',
      account_number: '000123456789',
      account_name: 'EVENT TICKET BOOKING',
    },
    vietqr_url: 'https://vietqr.app/img?acc=000123456789&bank=Vietcombank&amount=250000',
    ...overrides,
  }
}

function paymentResponse(value = payment()) {
  return { data: { data: { payment: value } } }
}

function booking(overrides = {}) {
  return {
    id: 21,
    code: 'BK-CHECKOUT',
    status: 'PENDING_PAYMENT',
    total_amount: '250000.00',
    expires_at: new Date(Date.now() + 300000).toISOString(),
    created_at: new Date().toISOString(),
    event: {
      id: 2,
      name: 'Sự kiện kiểm thử',
      slug: 'su-kien',
      location: 'Hà Nội',
      start_at: null,
      end_at: null,
    },
    booking_items: [{
      id: 31,
      ticket_type_id: 3,
      ticket_type_name: 'Vé thường',
      quantity: 1,
      unit_price_snapshot: '250000.00',
      subtotal: '250000.00',
    }],
    payments: [],
    status_history: [],
    tickets: [],
    ...overrides,
  }
}

test('create payment validates and displays the backend QR data', async () => {
  adapter(() => paymentResponse())
  const result = await service.createPayment('BK-CHECKOUT')
  assert.equal(result.amount, '250000.00')
  assert.equal(result.transfer_content, result.payment_code)
  assert.equal(result.vietqr_url, payment().vietqr_url)
  assert.equal(requests[0].url, '/bookings/BK-CHECKOUT/payment')
  assert.equal(requests[0].method, 'post')
})

test('payment creation failure and malformed response are explicit', async () => {
  adapter(() => ({ status: 503, data: { code: 'PAYMENT_UNAVAILABLE' } }))
  await assert.rejects(service.createPayment('BK-CHECKOUT'), (error) =>
    error.apiCode === 'PAYMENT_UNAVAILABLE' && /chưa khả dụng/.test(service.paymentError(error)))

  adapter(() => ({ data: { data: { payment: { id: 41 } } } }))
  await assert.rejects(service.createPayment('BK-CHECKOUT'), (error) =>
    error.code === 'INVALID_PAYMENT_RESPONSE')
})

test('payment initialization stays loading until create payment resolves', async () => {
  let release
  let resolved = false
  adapter((config) => {
    if (config.method === 'get') return { status: 404, data: { message: 'Not found' } }
    return new Promise((resolve) => {
      release = () => resolve(paymentResponse())
    })
  })
  const pending = service.ensureBookingPayment('BK-LOADING', undefined, 7)
    .finally(() => { resolved = true })
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(resolved, false)
  assert.equal(requests.at(-1).method, 'post')
  release()
  await pending
  assert.equal(resolved, true)
})

test('invalid QR URLs are not rendered as image sources', () => {
  assert.equal(service.safeQrUrl('javascript:alert(1)'), null)
  assert.equal(service.safeQrUrl('http://vietqr.app/img?acc=000123456789'), null)
  assert.equal(service.safeQrUrl('https://attacker.example/img?acc=000123456789'), null)
  assert.equal(service.safeQrUrl('not a url'), null)
  assert.match(service.safeQrUrl(payment().vietqr_url), /^https:\/\//)
})

test('account and exact transfer content are copied without modification', async () => {
  const copied = []
  const clipboard = { writeText: async (value) => { copied.push(value) } }
  await service.copyPaymentText(payment().bank.account_number, clipboard)
  await service.copyPaymentText(payment().transfer_content, clipboard)
  assert.deepEqual(copied, [payment().bank.account_number, payment().transfer_content])
})

test('polling detects success, expiration, and payment review outcomes', () => {
  assert.equal(service.paymentOutcome(booking({ status: 'CONFIRMED' }), payment({ status: 'SUCCEEDED' })), 'success')
  assert.equal(service.paymentOutcome(booking({ status: 'EXPIRED' }), payment({ status: 'SUCCEEDED' })), 'review')
  assert.equal(service.paymentOutcome(booking({ status: 'PAYMENT_REVIEW' }), payment({ status: 'SUCCEEDED' })), 'review')
  assert.equal(
    service.paymentOutcome(booking(), payment({ expires_at: new Date(Date.now() - 1).toISOString() })),
    'expired',
  )
  assert.equal(
    service.paymentOutcome(booking({ expires_at: new Date(Date.now() - 1).toISOString() }), null),
    'expired',
  )
})

test('polling stops after terminal payment and never overlaps requests', async () => {
  const timers = []
  let fetches = 0
  let updates = 0
  const poller = service.startPaymentPolling({
    paymentId: 41,
    fetcher: async () => {
      fetches++
      return payment({ status: 'SUCCEEDED' })
    },
    onUpdate: () => { updates++ },
    intervalMs: 4000,
    schedule(callback) { timers.push(callback); return callback },
    cancel(timer) { timer.cancelled = true },
  })

  assert.equal(fetches, 0)
  await timers[0]()
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(fetches, 1)
  assert.equal(updates, 1)
  assert.equal(timers.length, 1)
  assert.equal(poller.isStopped(), true)
})

test('polling reports retryable network errors and cleanup cancels its timer', async () => {
  let timer
  let cancelled = false
  const error = new Error('network')
  const errors = []
  const poller = service.startPaymentPolling({
    paymentId: 41,
    fetcher: async () => { throw error },
    onUpdate: () => assert.fail('must not update'),
    onError: (value) => errors.push(value),
    schedule(callback) { timer = callback; return callback },
    cancel() { cancelled = true },
  })
  await timer()
  assert.deepEqual(errors, [error])
  assert.equal(poller.isStopped(), true)

  const pendingPoller = service.startPaymentPolling({
    paymentId: 41,
    fetcher: async () => payment(),
    onUpdate() {},
    schedule(callback) { timer = callback; return callback },
    cancel() { cancelled = true },
  })
  pendingPoller.stop()
  assert.equal(cancelled, true)
})

test('reload uses an existing payment and concurrent initialization creates at most once', async () => {
  let getCount = 0
  let postCount = 0
  adapter(async (config) => {
    if (config.method === 'get') {
      getCount++
      return paymentResponse()
    }
    postCount++
    return paymentResponse()
  })
  const [first, second] = await Promise.all([
    service.ensureBookingPayment('BK-CHECKOUT', undefined, 7),
    service.ensureBookingPayment('BK-CHECKOUT', undefined, 7),
  ])
  assert.equal(first.id, second.id)
  assert.equal(getCount, 1)
  assert.equal(postCount, 0)

  adapter(async (config) => {
    if (config.method === 'get') {
      getCount++
      return { status: 404, data: { message: 'Not found' } }
    }
    postCount++
    return new Promise((resolve) => setImmediate(() => resolve(paymentResponse())))
  })
  await Promise.all([
    service.ensureBookingPayment('BK-NEW', undefined, 7),
    service.ensureBookingPayment('BK-NEW', undefined, 7),
  ])
  assert.equal(postCount, 1)
})

test('another user receives not found without payment data', async () => {
  adapter(() => ({ status: 404, data: { message: 'Not Found' } }))
  await assert.rejects(service.fetchPayment(41), (error) => error.apiStatus === 404)
  assert.equal(requests[0].url, '/payments/41')
})
