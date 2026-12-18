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
  globalThis.document = { activeElement: null }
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
  assert.ok(capturedStatsParams?.timezone)
  assert.equal(timezoneHelper.isValidIanaTimezone(capturedStatsParams.timezone), true)
  assert.notEqual(capturedStatsParams.timezone, 'Asia/Saigon')
  app.unmount()
})
