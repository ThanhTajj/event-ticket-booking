import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createServer } from 'vite'
import * as vue from 'vue'
import { matchedRouteKey, routeLocationKey } from 'vue-router'

let vite, api, timezoneHelper, validation, service, ListView, DetailView, renderer

function domNode(type, text = '') {
  return {
    type,
    tagName: type.toUpperCase(),
    text,
    children: [],
    props: {},
    style: {},
    parent: null,
    get options() { return this.children.filter((child) => child.type === 'option') },
    addEventListener() {},
    removeEventListener() {},
    getRootNode: () => globalThis.document,
  }
}

function collectText(node) {
  if (node.type === '#text') return node.text
  return [node.text || '', ...node.children.map(collectText)].join(' ')
}

function createMemoryRenderer() {
  return vue.createRenderer({
    createElement: (type) => domNode(type),
    createText: (text) => domNode('#text', text),
    createComment: (text) => domNode('#comment', text),
    setText: (el, text) => { el.text = text },
    setElementText: (el, text) => { el.text = text; el.children = [] },
    patchProp: (el, key, oldValue, value) => { el.props[key] = value; el[key] = value },
    insert: (el, parent, anchor) => {
      if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1)
      el.parent = parent
      const index = anchor ? parent.children.indexOf(anchor) : -1
      parent.children.splice(index < 0 ? parent.children.length : index, 0, el)
    },
    remove: (el) => {
      const index = el.parent?.children.indexOf(el) ?? -1
      if (index >= 0) el.parent.children.splice(index, 1)
      el.parent = null
    },
    parentNode: (el) => el.parent,
    nextSibling: (el) => {
      const siblings = el.parent?.children || []
      return siblings[siblings.indexOf(el) + 1] || null
    },
  })
}

async function settled() {
  for (let i = 0; i < 6; i++) {
    await Promise.resolve()
    await vue.nextTick()
  }
}

function reviewSummaryFixture(overrides = {}) {
  return {
    id: 10,
    code: 'BK-REVIEW-001',
    status: 'PAYMENT_REVIEW',
    total_amount: '200000.00',
    expires_at: '2026-12-18T05:00:00.000Z',
    created_at: '2026-12-18T04:45:00.000Z',
    event: {
      id: 5,
      name: 'Đêm Nhạc Mùa Đông',
      slug: 'dem-nhac-mua-dong',
      location: 'Hà Nội',
      start_at: '2027-01-05T12:00:00.000Z',
      end_at: '2027-01-05T15:00:00.000Z',
      status: 'PUBLISHED',
    },
    customer: {
      id: 22,
      name: 'Nguyễn Văn An',
      email: 'an@example.test',
    },
    ticket_items: [
      {
        id: 101,
        ticket_type_id: 7,
        ticket_type_name: 'Vé VIP',
        quantity: 2,
        unit_price_snapshot: '100000.00',
        subtotal: '200000.00',
      },
    ],
    payment: {
      id: 44,
      payment_code: 'ETB123456',
      provider: 'sepay',
      status: 'SUCCEEDED',
      amount: '200000.00',
      amount_received: '200000.00',
      transfer_content: 'ETB123456',
      transaction_reference: 'FT123456',
      provider_transaction_id: '90001',
      provider_reference_code: 'FT123456',
      paid_at: '2026-12-18T05:05:00.000Z',
      expires_at: '2026-12-18T05:00:00.000Z',
      created_at: '2026-12-18T04:46:00.000Z',
    },
    paid_at: '2026-12-18T05:05:00.000Z',
    review_reason: 'Payment received after the booking could be confirmed.',
    reviewed_at: '2026-12-18T05:05:00.000Z',
    ...overrides,
  }
}

function reviewDetailFixture(overrides = {}) {
  return {
    ...reviewSummaryFixture(),
    confirmed_at: null,
    cancelled_at: null,
    booking_items: [
      {
        id: 101,
        ticket_type_id: 7,
        ticket_type_name: 'Vé VIP',
        quantity: 2,
        unit_price_snapshot: '100000.00',
        subtotal: '200000.00',
        is_sufficient: true,
        ticket_type: {
          id: 7,
          name: 'Vé VIP',
          status: 'ACTIVE',
          price: '100000.00',
          total_quantity: 50,
          reserved_quantity: 2,
          sold_quantity: 10,
          available_quantity: 38,
        },
      },
    ],
    payments: [reviewSummaryFixture().payment],
    status_history: [],
    webhook_events: [],
    tickets: [],
    inventory_check: {
      all_sufficient: true,
      items: [
        {
          booking_item_id: 101,
          ticket_type_id: 7,
          ticket_type_name: 'Vé VIP',
          required_quantity: 2,
          available_quantity: 38,
          is_sufficient: true,
        },
      ],
    },
    confirmation_eligibility: {
      can_confirm: true,
      reasons: [],
    },
    ...overrides,
  }
}

before(async () => {
  vite = await createServer({
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'silent',
    optimizeDeps: { noDiscovery: true, include: [] },
    plugins: [{
      name: 'payment-review-component-test',
      enforce: 'pre',
      resolveId(id, importer) {
        if (!id.endsWith('.vue.component-test.js')) return
        if (id.startsWith('/src/')) return resolve(process.cwd(), `.${id}`)
        if (id.startsWith('.')) return resolve(dirname(importer), id)
        return id
      },
      load(id) {
        if (!id.endsWith('.vue.component-test.js')) return
        const path = id.slice(0, -'.component-test.js'.length)
        const source = readFileSync(path, 'utf8')
          .replaceAll('<RouterLink', '<a')
          .replaceAll('</RouterLink>', '</a>')
          .replace(
            "import EmptyState from '../components/common/EmptyState.vue'",
            "import EmptyState from '../components/common/EmptyState.vue.component-test.js'",
          )
          .replace(
            "import ErrorState from '../components/common/ErrorState.vue'",
            "import ErrorState from '../components/common/ErrorState.vue.component-test.js'",
          )
          .replace(
            "import LoadingState from '../components/common/LoadingState.vue'",
            "import LoadingState from '../components/common/LoadingState.vue.component-test.js'",
          )
        return compileScript(parse(source, { filename: path }).descriptor, {
          id: 'payment-review-component-test',
          inlineTemplate: true,
        }).content
      },
    }],
  })
  globalThis.document = { activeElement: null }
  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  timezoneHelper = await vite.ssrLoadModule('/src/services/timezone.js')
  validation = await vite.ssrLoadModule('/src/services/adminPaymentReviewValidation.js')
  service = await vite.ssrLoadModule('/src/services/adminPaymentReviewService.js')
  ListView = (await vite.ssrLoadModule('/src/views/AdminPaymentReviewsView.vue.component-test.js')).default
  DetailView = (await vite.ssrLoadModule('/src/views/AdminPaymentReviewDetailView.vue.component-test.js')).default
  renderer = createMemoryRenderer()
})

after(async () => {
  if (vite) await vite.close()
  delete globalThis.document
})

test('payment review filter, reject reason, and manual refund validation rules', () => {
  const validFilters = validation.validatePaymentReviewFilters({
    keyword: ' BK-1 ',
    event_id: '5',
    booking_status: 'PAYMENT_REVIEW',
    payment_status: 'SUCCEEDED',
    from: '2026-12-01',
    to: '2026-12-18',
    timezone: 'Asia/Ho_Chi_Minh',
    page: 2,
    per_page: 15,
  })
  assert.equal(validFilters.valid, true)
  assert.deepEqual(validFilters.params, {
    page: 2,
    per_page: 15,
    keyword: 'BK-1',
    event_id: 5,
    payment_status: 'SUCCEEDED',
    booking_status: 'PAYMENT_REVIEW',
    from: '2026-12-01',
    to: '2026-12-18',
    timezone: 'Asia/Ho_Chi_Minh',
  })

  const invalidRange = validation.validatePaymentReviewFilters({
    from: '2026-12-18',
    to: '2026-12-01',
  })
  assert.equal(invalidRange.valid, false)

  assert.equal(validation.validateRejectReason('   ').valid, false)
  assert.equal(validation.validateRejectReason('Hết vé tồn kho').valid, true)

  assert.equal(validation.validateManualRefundInput({ confirmed: false }).valid, false)
  assert.equal(validation.validateManualRefundInput({
    confirmed: true,
    refund_reference: ' FT-999 ',
    refund_note: ' Đã hoàn khoản ',
  }).valid, true)

  assert.equal(
    validation.validatePaymentReviewFilters({ timezone: 'Asia/Saigon' }).params.timezone,
    'Asia/Ho_Chi_Minh'
  )
  assert.equal(
    validation.validatePaymentReviewFilters({ timezone: 'UTC' }).params.timezone,
    'UTC'
  )
  assert.equal(
    validation.validatePaymentReviewFilters({ timezone: '+07:00' }).params.timezone,
    'Asia/Ho_Chi_Minh'
  )
  assert.equal(
    validation.validatePaymentReviewFilters({ timezone: 'Invalid/Timezone' }).params.timezone,
    'Asia/Ho_Chi_Minh'
  )
  assert.equal(
    validation.validatePaymentReviewFilters({}).params.timezone,
    timezoneHelper.resolveClientTimezone()
  )
})

test('payment review service calls admin endpoints and validates responses', async () => {
  const requests = []
  api.defaults.adapter = async (config) => {
    requests.push(config)
    if (config.url === '/admin/payment-reviews' && config.method === 'get') {
      return {
        status: 200,
        data: {
          success: true,
          data: {
            payment_reviews: [reviewSummaryFixture()],
            pagination: { current_page: 1, last_page: 1, per_page: 15, total: 1, from: 1, to: 1 },
          },
        },
        headers: {},
        config,
      }
    }
    if (config.url === '/admin/payment-reviews/10' && config.method === 'get') {
      return {
        status: 200,
        data: { success: true, data: { payment_review: reviewDetailFixture() } },
        headers: {},
        config,
      }
    }
    if (config.url === '/admin/payment-reviews/10/confirm' && config.method === 'post') {
      return {
        status: 200,
        data: {
          success: true,
          data: { payment_review: reviewDetailFixture({ status: 'CONFIRMED' }) },
        },
        headers: {},
        config,
      }
    }
    if (config.url === '/admin/payment-reviews/10/reject' && config.method === 'post') {
      return {
        status: 200,
        data: {
          success: true,
          data: { payment_review: reviewDetailFixture({ status: 'CANCELLED' }) },
        },
        headers: {},
        config,
      }
    }
    if (config.url === '/admin/payment-reviews/10/complete-refund' && config.method === 'post') {
      return {
        status: 200,
        data: {
          success: true,
          data: { payment_review: reviewDetailFixture({ status: 'CANCELLED' }) },
        },
        headers: {},
        config,
      }
    }
    throw new Error(`Unexpected request: ${config.method} ${config.url}`)
  }

  const listResult = await service.listPaymentReviews({ payment_status: 'SUCCEEDED' })
  assert.equal(listResult.paymentReviews.length, 1)
  assert.equal(listResult.pagination.total, 1)

  const detail = await service.fetchPaymentReview(10)
  assert.equal(detail.id, 10)
  assert.equal(detail.confirmation_eligibility.can_confirm, true)

  const confirmed = await service.confirmPaymentReview(10)
  assert.equal(confirmed.status, 'CONFIRMED')

  const rejected = await service.rejectPaymentReview(10, 'Không đủ vé')
  assert.equal(rejected.status, 'CANCELLED')

  const refunded = await service.completeManualRefund(10, {
    confirmed: true,
    refund_reference: 'FT-1',
    refund_note: 'Done',
  })
  assert.equal(refunded.status, 'CANCELLED')
  assert.equal(requests.length, 5)
})

test('payment review error formatter localizes conflict codes in Vietnamese', () => {
  const err = new Error('Conflict')
  err.apiStatus = 409
  err.apiCode = 'INSUFFICIENT_INVENTORY'
  assert.match(service.adminPaymentReviewError(err), /tồn kho/i)

  err.apiCode = 'PAYMENT_ALREADY_REFUNDED'
  assert.match(service.adminPaymentReviewError(err), /hoàn tiền/)

  const err422 = new Error('Validation failed')
  err422.apiStatus = 422
  err422.apiErrors = { timezone: ['Múi giờ không hợp lệ.'] }
  assert.equal(service.adminPaymentReviewError(err422), 'Múi giờ không hợp lệ.')
})

test('payment review list and detail views render real data in Vietnamese', async () => {
  let capturedReviewParams = null
  api.defaults.adapter = async (config) => {
    if (config.url === '/admin/events') {
      return {
        status: 200,
        data: {
          success: true,
          data: {
            events: [],
            pagination: { current_page: 1, last_page: 1, per_page: 100, total: 0, from: null, to: null },
          },
        },
        headers: {},
        config,
      }
    }
    if (config.url === '/admin/payment-reviews') {
      capturedReviewParams = config.params
      return {
        status: 200,
        data: {
          success: true,
          data: {
            payment_reviews: [reviewSummaryFixture()],
            pagination: { current_page: 1, last_page: 1, per_page: 15, total: 1, from: 1, to: 1 },
          },
        },
        headers: {},
        config,
      }
    }
    if (config.url === '/admin/payment-reviews/10') {
      return {
        status: 200,
        data: {
          success: true,
          data: {
            payment_review: reviewDetailFixture({
              status: 'CANCELLED',
              payments: [reviewSummaryFixture().payment = {
                ...reviewSummaryFixture().payment,
                status: 'REFUND_PENDING',
                refund_reason: 'Hết vé tồn kho',
              }],
              confirmation_eligibility: {
                can_confirm: false,
                reasons: ['INSUFFICIENT_INVENTORY'],
              },
            }),
          },
        },
        headers: {},
        config,
      }
    }
    throw new Error(`Unexpected request: ${config.url}`)
  }

  const listRoot = domNode('root')
  const listApp = renderer.createApp(ListView)
  listApp.provide(routeLocationKey, vue.reactive({ query: {} }))
  listApp.provide(matchedRouteKey, vue.shallowRef({ leaveGuards: new Set() }))
  listApp.provide('adminBusy', vue.ref(false))
  listApp.provide('adminAuth', { isAuthenticated: true, user: { id: 1, role: 'admin' } })
  listApp.mount(listRoot)
  await settled()

  const listText = collectText(listRoot)
  assert.match(listText, /Kiểm tra thanh toán/)
  assert.match(listText, /BK-REVIEW-001/)
  assert.match(listText, /Nguyễn Văn An/)
  assert.ok(capturedReviewParams?.timezone)
  assert.equal(timezoneHelper.isValidIanaTimezone(capturedReviewParams.timezone), true)
  assert.notEqual(capturedReviewParams.timezone, 'Asia/Saigon')
  listApp.unmount()

  const detailRoot = domNode('root')
  const detailApp = renderer.createApp(DetailView)
  detailApp.provide(routeLocationKey, vue.reactive({ params: { id: '10' }, query: {} }))
  detailApp.provide(matchedRouteKey, vue.shallowRef({ leaveGuards: new Set() }))
  detailApp.provide('adminBusy', vue.ref(false))
  detailApp.provide('adminAuth', { isAuthenticated: true, user: { id: 1, role: 'admin' } })
  detailApp.mount(detailRoot)
  await settled()

  const detailText = collectText(detailRoot)
  assert.match(detailText, /Ghi nhận hoàn tiền thủ công/)
  assert.match(detailText, /Tồn kho vé còn lại không đủ/)
  detailApp.unmount()
})
