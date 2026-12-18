import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createServer } from 'vite'
import * as vue from 'vue'
import { matchedRouteKey, routeLocationKey } from 'vue-router'

let vite, api, timezoneHelper, validation, service, StatsView, renderer

function domNode(type, text = '') {
  const listeners = {}
  return {
    type,
    tagName: type.toUpperCase(),
    text,
    children: [],
    props: {},
    style: {},
    listeners,
    parent: null,
    get options() { return this.children.filter((child) => child.type === 'option') },
    addEventListener(event, handler) {
      listeners[event] = listeners[event] || []
      listeners[event].push(handler)
    },
    removeEventListener(event, handler) {
      if (!listeners[event]) return
      listeners[event] = listeners[event].filter((item) => item !== handler)
    },
    trigger(event, payload = {}) {
      for (const handler of listeners[event] || []) {
        handler(payload)
      }
      const propName = `on${event[0].toUpperCase()}${event.slice(1)}`
      if (typeof this.props[propName] === 'function') {
        this.props[propName](payload)
      }
    },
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

function findElements(node, predicate, out = []) {
  if (predicate(node)) out.push(node)
  for (const child of node.children || []) {
    findElements(child, predicate, out)
  }
  return out
}

function statsFixture(overrides = {}) {
  return {
    filters: {
      from: '2026-12-01',
      to: '2026-12-18',
      period: 'day',
      event_id: null,
      timezone: 'Asia/Ho_Chi_Minh',
      page: 1,
      per_page: 15,
      transaction_keyword: null,
      transaction_status: null,
      transactions_page: 1,
      transactions_per_page: 15,
    },
    overview: {
      total_revenue: '1200000.00',
      successful_payments: 3,
      pending_payments: 2,
      active_pending_payments: 1,
      expired_pending_payments: 1,
      cancelled_pending_payments: 0,
      failed_payments: 1,
      refunded_amount: '150000.00',
      average_payment: '400000.00',
    },
    revenue_series: [
      {
        bucket: '2026-12-18',
        label: '18/12/2026',
        total_revenue: '1200000.00',
        successful_payments: 3,
      },
    ],
    status_breakdown: [
      { status: 'PENDING', count: 2, total_amount: '300000.00', percentage: 28.57 },
      { status: 'SUCCEEDED', count: 3, total_amount: '1200000.00', percentage: 42.86 },
      { status: 'FAILED', count: 1, total_amount: '100000.00', percentage: 14.29 },
      { status: 'REFUND_PENDING', count: 0, total_amount: '0.00', percentage: 0 },
      { status: 'REFUNDED', count: 1, total_amount: '150000.00', percentage: 14.29 },
    ],
    by_event: [
      {
        event_id: 9,
        event_name: 'Liveshow Mùa Đông',
        successful_payments: 3,
        total_revenue: '1200000.00',
        average_payment: '400000.00',
      },
    ],
    by_event_pagination: {
      current_page: 1,
      per_page: 15,
      total: 1,
      last_page: 1,
      from: 1,
      to: 1,
    },
    transactions: [
      {
        id: 101,
        transaction_code: 'ETB20261218REVIEW',
        provider_transaction_id: 'SP-998877',
        provider: 'sepay',
        amount: '400000.00',
        status: 'SUCCEEDED',
        created_at: '2026-12-18T02:00:00.000000Z',
        paid_at: '2026-12-18T02:05:00.000000Z',
        booking: {
          id: 55,
          code: 'BK-REVIEW-55',
          status: 'PAYMENT_REVIEW',
        },
        customer: {
          id: 12,
          name: 'Nguyễn Văn A',
          email: 'nguyenvana@example.test',
        },
        event: {
          id: 9,
          name: 'Liveshow Mùa Đông',
        },
      },
      {
        id: 102,
        transaction_code: 'ETB20261218PENDING',
        provider_transaction_id: null,
        provider: 'sepay',
        amount: '150000.00',
        status: 'PENDING',
        created_at: '2026-12-18T03:00:00.000000Z',
        paid_at: null,
        booking: {
          id: 56,
          code: 'BK-PENDING-56',
          status: 'PENDING_PAYMENT',
        },
        customer: {
          id: 13,
          name: 'Trần Thị B',
          email: 'tranthib@example.test',
        },
        event: {
          id: 9,
          name: 'Liveshow Mùa Đông',
        },
      },
    ],
    transactions_pagination: {
      current_page: 1,
      per_page: 15,
      total: 2,
      last_page: 1,
      from: 1,
      to: 2,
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
      name: 'payment-stats-component-test',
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
          id: 'payment-stats-component-test',
          inlineTemplate: true,
        }).content
      },
    }],
  })
  globalThis.Document = class Document {}
  globalThis.ShadowRoot = class ShadowRoot {}
  globalThis.document = Object.assign(new globalThis.Document(), { activeElement: null })
  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  timezoneHelper = await vite.ssrLoadModule('/src/services/timezone.js')
  validation = await vite.ssrLoadModule('/src/services/adminPaymentStatisticsValidation.js')
  service = await vite.ssrLoadModule('/src/services/adminPaymentStatisticsService.js')
  StatsView = (await vite.ssrLoadModule('/src/views/AdminPaymentStatisticsView.vue.component-test.js')).default
  renderer = createMemoryRenderer()
})

after(async () => {
  if (vite) await vite.close()
  delete globalThis.document
  delete globalThis.Document
  delete globalThis.ShadowRoot
})

test('payment statistics filter validation checks date order, period limits, and timezone', () => {
  const valid = validation.validateStatisticsFilters({
    from: '2026-12-01',
    to: '2026-12-18',
    period: 'month',
    event_id: '9',
    timezone: 'Asia/Ho_Chi_Minh',
    page: 2,
    per_page: 15,
  })
  assert.equal(valid.valid, true)
  assert.deepEqual(valid.params, {
    period: 'month',
    timezone: 'Asia/Ho_Chi_Minh',
    page: 2,
    per_page: 15,
    from: '2026-12-01',
    to: '2026-12-18',
    event_id: 9,
  })

  const badOrder = validation.validateStatisticsFilters({
    from: '2026-12-18',
    to: '2026-12-01',
    period: 'day',
  })
  assert.equal(badOrder.valid, false)

  const tooLongDay = validation.validateStatisticsFilters({
    from: '2024-01-01',
    to: '2026-12-31',
    period: 'day',
  })
  assert.equal(tooLongDay.valid, false)

  const range = validation.defaultDateRange('Asia/Ho_Chi_Minh')
  assert.match(range.from, /^\d{4}-\d{2}-\d{2}$/)
  assert.match(range.to, /^\d{4}-\d{2}-\d{2}$/)
  assert.ok(range.from <= range.to)

  assert.equal(timezoneHelper.normalizeIanaTimezone('Asia/Ho_Chi_Minh'), 'Asia/Ho_Chi_Minh')
  assert.equal(timezoneHelper.normalizeIanaTimezone('Asia/Saigon'), 'Asia/Ho_Chi_Minh')
  assert.equal(timezoneHelper.normalizeIanaTimezone('UTC'), 'UTC')
  assert.equal(timezoneHelper.normalizeIanaTimezone('+07:00'), 'Asia/Ho_Chi_Minh')
  assert.equal(timezoneHelper.normalizeIanaTimezone('Invalid/Zone'), 'Asia/Ho_Chi_Minh')
  assert.equal(timezoneHelper.normalizeIanaTimezone(''), 'Asia/Ho_Chi_Minh')
  assert.equal(timezoneHelper.isValidIanaTimezone('+07:00'), false)
  assert.equal(timezoneHelper.isValidIanaTimezone('Asia/Ho_Chi_Minh'), true)

  const normalizedFromOffset = validation.validateStatisticsFilters({
    from: '2026-12-01',
    to: '2026-12-18',
    timezone: '+07:00',
  })
  assert.equal(normalizedFromOffset.valid, true)
  assert.equal(normalizedFromOffset.params.timezone, 'Asia/Ho_Chi_Minh')

  const utcFilter = validation.validateStatisticsFilters({
    from: '2026-12-01',
    to: '2026-12-18',
    timezone: 'UTC',
  })
  assert.equal(utcFilter.valid, true)
  assert.equal(utcFilter.params.timezone, 'UTC')

  const txFilterValid = validation.validateStatisticsFilters({
    from: '2026-12-01',
    to: '2026-12-18',
    transaction_keyword: '  ETB123  ',
    transaction_status: 'SUCCEEDED',
    transactions_page: 2,
    transactions_per_page: 15,
  })
  assert.equal(txFilterValid.valid, true)
  assert.equal(txFilterValid.params.transaction_keyword, 'ETB123')
  assert.equal(txFilterValid.params.transaction_status, 'SUCCEEDED')
  assert.equal(txFilterValid.params.transactions_page, 2)
  assert.equal(txFilterValid.params.transactions_per_page, 15)

  const txFilterInvalidStatus = validation.validateStatisticsFilters({
    from: '2026-12-01',
    to: '2026-12-18',
    transaction_status: 'UNKNOWN',
    transactions_page: 0,
  })
  assert.equal(txFilterInvalidStatus.valid, false)
  assert.ok(txFilterInvalidStatus.errors.transaction_status)
  assert.ok(txFilterInvalidStatus.errors.transactions_page)
})

test('payment statistics service requests backend and validates response payload', async () => {
  const requests = []
  api.defaults.adapter = async (config) => {
    requests.push(config)
    return {
      status: 200,
      data: { success: true, data: statsFixture() },
      headers: {},
      config,
    }
  }

  const data = await service.fetchPaymentStatistics({
    from: '2026-12-01',
    to: '2026-12-18',
    period: 'day',
    timezone: 'Asia/Ho_Chi_Minh',
    page: 1,
    per_page: 15,
  })

  assert.equal(requests.length, 1)
  assert.equal(requests[0].url, '/admin/payment-statistics')
  assert.equal(requests[0].requiresAuth, true)
  assert.equal(data.overview.total_revenue, '1200000.00')
  assert.equal(data.by_event.length, 1)
  assert.equal(data.by_event_pagination.total, 1)
  assert.equal(data.transactions.length, 2)
  assert.equal(data.transactions[0].booking.status, 'PAYMENT_REVIEW')
  assert.equal(data.transactions_pagination.total, 2)

  api.defaults.adapter = async (config) => ({
    status: 200,
    data: { success: true, data: { overview: null } },
    headers: {},
    config,
  })
  await assert.rejects(
    () => service.fetchPaymentStatistics({ from: '2026-12-01', to: '2026-12-18' }),
    /không hợp lệ/
  )
})

test('payment statistics dashboard view renders KPIs, chart, status breakdown, and event rows', async () => {
  let capturedStatsParams = null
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
    if (config.url === '/admin/payment-statistics') {
      capturedStatsParams = config.params
      return {
        status: 200,
        data: { success: true, data: statsFixture() },
        headers: {},
        config,
      }
    }
    throw new Error(`Unexpected request: ${config.url}`)
  }

  const root = domNode('root')
  const app = renderer.createApp(StatsView)
  app.provide(routeLocationKey, vue.reactive({ query: {} }))
  app.provide(matchedRouteKey, vue.shallowRef({ leaveGuards: new Set() }))
  app.provide('adminBusy', vue.ref(false))
  app.provide('adminAuth', { isAuthenticated: true, user: { id: 1, role: 'admin' } })
  app.mount(root)
  await settled()

  const renderedText = collectText(root)
  assert.match(renderedText, /Thống kê thanh toán/)
  assert.match(renderedText, /Tổng số tiền thanh toán thành công/)
  assert.match(renderedText, /Giao dịch chờ còn hiệu lực/)
  assert.match(renderedText, /Giao dịch chờ đã hết hiệu lực/)
  assert.match(renderedText, /Giao dịch chờ thuộc booking đã hủy/)
  assert.doesNotMatch(renderedText, /Số giao dịch đang chờ/)
  assert.match(renderedText, /1\.200\.000/)
  assert.match(renderedText, /Liveshow Mùa Đông/)
  assert.match(renderedText, /Biểu đồ doanh thu/)
  assert.match(renderedText, /Danh sách giao dịch thanh toán/)
  assert.match(renderedText, /ETB20261218REVIEW/)
  assert.match(renderedText, /SP-998877/)
  assert.match(renderedText, /BK-REVIEW-55/)
  assert.match(renderedText, /Chờ kiểm tra thanh toán/)
  assert.match(renderedText, /Nguyễn Văn A/)
  assert.match(renderedText, /nguyenvana@example\.test/)
  assert.match(renderedText, /sepay/)
  assert.match(renderedText, /400\.000/)
  assert.ok(capturedStatsParams?.timezone)
  assert.equal(timezoneHelper.isValidIanaTimezone(capturedStatsParams.timezone), true)
  assert.notEqual(capturedStatsParams.timezone, 'Asia/Saigon')
  app.unmount()
})

test('payment statistics transactions table supports search, status filter, and independent pagination', async () => {
  const statsRequests = []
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
    if (config.url === '/admin/payment-statistics') {
      statsRequests.push(config.params)
      const currentEventPage = config.params.page || 1
      const currentTxPage = config.params.transactions_page || 1
      return {
        status: 200,
        data: {
          success: true,
          data: statsFixture({
            by_event_pagination: {
              current_page: currentEventPage,
              per_page: 15,
              total: 20,
              last_page: 2,
              from: currentEventPage === 1 ? 1 : 16,
              to: currentEventPage === 1 ? 15 : 20,
            },
            transactions_pagination: {
              current_page: currentTxPage,
              per_page: 15,
              total: 32,
              last_page: 3,
              from: (currentTxPage - 1) * 15 + 1,
              to: Math.min(32, currentTxPage * 15),
            },
          }),
        },
        headers: {},
        config,
      }
    }
    throw new Error(`Unexpected request: ${config.url}`)
  }

  const root = domNode('root')
  const app = renderer.createApp(StatsView)
  app.provide(routeLocationKey, vue.reactive({ query: {} }))
  app.provide(matchedRouteKey, vue.shallowRef({ leaveGuards: new Set() }))
  app.provide('adminBusy', vue.ref(false))
  app.provide('adminAuth', { isAuthenticated: true, user: { id: 1, role: 'admin' } })
  app.mount(root)
  await settled()

  assert.equal(statsRequests.length, 1)
  assert.equal(statsRequests[0].page, 1)
  assert.equal(statsRequests[0].transactions_page, 1)
  assert.equal(statsRequests[0].transactions_per_page, 15)

  // Two independent PaginationControls sections exist: [0] for by_event, [1] for transactions
  const paginationBlocks = findElements(
    root,
    (node) => typeof node.props?.class === 'string' && node.props.class.includes('pagination-controls')
  )
  assert.equal(paginationBlocks.length, 2)

  // Click page 2 on transactions pagination -> only transactions_page changes to 2, page stays 1
  const txPage2Btn = findElements(
    paginationBlocks[1],
    (node) => node.type === 'button' && collectText(node).trim() === '2'
  )[0]
  assert.ok(txPage2Btn)
  await txPage2Btn.props.onClick()
  await settled()

  assert.equal(statsRequests.length, 2)
  assert.equal(statsRequests[1].page, 1)
  assert.equal(statsRequests[1].transactions_page, 2)

  // Click page 2 on by_event pagination -> page becomes 2 while transactions_page stays 2
  const updatedPaginationBlocks = findElements(
    root,
    (node) => typeof node.props?.class === 'string' && node.props.class.includes('pagination-controls')
  )
  const eventPage2Btn = findElements(
    updatedPaginationBlocks[0],
    (node) => node.type === 'button' && collectText(node).trim() === '2'
  )[0]
  assert.ok(eventPage2Btn)
  await eventPage2Btn.props.onClick()
  await settled()

  assert.equal(statsRequests.length, 3)
  assert.equal(statsRequests[2].page, 2)
  assert.equal(statsRequests[2].transactions_page, 2)

  // Apply transaction search and status filter -> resets transactions_page to 1 while keeping by_event page 2
  const txSearchInput = findElements(root, (node) => node.props?.id === 'tx-keyword')[0]
  const txStatusSelect = findElements(root, (node) => node.props?.id === 'tx-status')[0]
  const txForm = findElements(
    root,
    (node) => node.type === 'form' && typeof node.props?.class === 'string' && node.props.class.includes('tx-filter-bar')
  )[0]
  assert.ok(txSearchInput && txStatusSelect && txForm)

  if (typeof txSearchInput.props['onUpdate:modelValue'] === 'function') {
    txSearchInput.props['onUpdate:modelValue']('SP-998877')
  } else {
    txSearchInput.value = 'SP-998877'
    txSearchInput.trigger('input', { target: txSearchInput })
  }
  if (typeof txStatusSelect.props['onUpdate:modelValue'] === 'function') {
    txStatusSelect.props['onUpdate:modelValue']('SUCCEEDED')
  } else {
    for (const option of txStatusSelect.options) {
      option.selected = option.value === 'SUCCEEDED'
    }
    txStatusSelect.value = 'SUCCEEDED'
    txStatusSelect.trigger('change', { target: txStatusSelect })
  }
  await txForm.props.onSubmit({ preventDefault() {} })
  await settled()

  assert.equal(statsRequests.length, 4)
  assert.equal(statsRequests[3].page, 2)
  assert.equal(statsRequests[3].transactions_page, 1)
  assert.equal(statsRequests[3].transaction_keyword, 'SP-998877')
  assert.equal(statsRequests[3].transaction_status, 'SUCCEEDED')

  app.unmount()
})
