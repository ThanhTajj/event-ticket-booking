import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createServer } from 'vite'
import * as vue from 'vue'
import { matchedRouteKey } from 'vue-router'

let vite, api, View, renderer

function node(type, text = '') {
  return {
    type, tagName: type.toUpperCase(), text, children: [], props: {}, style: {}, parent: null,
    addEventListener() {}, removeEventListener() {},
    getRootNode: () => globalThis.document,
  }
}

before(async () => {
  vite = await createServer({
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'silent',
    optimizeDeps: { noDiscovery: true, include: [] },
    plugins: [{
      name: 'check-in-history-component-test',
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
          .replace(':to="{ name: \'admin-check-in\' }"', 'href="/admin/check-in" data-route="admin-check-in"')
          .replaceAll('<RouterLink', '<a')
          .replaceAll('</RouterLink>', '</a>')
        return compileScript(parse(source, { filename: path }).descriptor, {
          id: 'check-in-history-component-test',
          inlineTemplate: true,
        }).content
      },
    }],
  })

  globalThis.document = { activeElement: null }
  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  View = (await vite.ssrLoadModule(
    '/src/views/AdminCheckInHistoryView.vue.component-test.js'
  )).default

  renderer = vue.createRenderer({
    createElement: (type) => node(type),
    createText: (text) => node('#text', text),
    createComment: (text) => node('#comment', text),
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
})

after(async () => {
  if (vite) await vite.close()
  delete globalThis.document
})

function mount() {
  const root = node('root')
  const app = renderer.createApp(View)
  const busy = vue.ref(false)
  const record = { leaveGuards: new Set() }
  app.provide(matchedRouteKey, vue.shallowRef(record))
  app.provide('adminBusy', busy)
  app.provide('adminAuth', { isAuthenticated: true })
  app.component('RouterLink', {
    props: ['to'],
    render() {
      return vue.h('a', { 'data-route': this.to?.name }, this.$slots.default?.())
    },
  })
  app.mount(root)
  return { root, app, busy }
}

function find(root, predicate) {
  if (predicate(root)) return root
  for (const child of root.children) {
    const result = find(child, predicate)
    if (result) return result
  }
}

function text(root) {
  return [root.text, ...root.children.map(text)].join(' ')
}

function button(root, label) {
  return find(root, (item) => item.tagName === 'BUTTON' && text(item).includes(label))
}

async function settled() {
  await new Promise((resolvePromise) => setImmediate(resolvePromise))
  await vue.nextTick()
}

function checkIn(overrides = {}) {
  return {
    id: 21,
    checked_in_at: '2026-12-16T08:30:00.000Z',
    checked_in_by: { id: 2, name: 'Nguyễn Quản Trị' },
    ticket: {
      id: 12,
      ticket_code: 'TK-HISTORY-123',
      status: 'USED',
      issued_at: '2026-12-15T08:00:00.000Z',
      booking: { code: 'BK-123', status: 'CONFIRMED' },
      ticket_type: { id: 4, name: 'Vé VIP' },
      event: {
        id: 3,
        name: 'Sự kiện âm nhạc',
        slug: 'su-kien-am-nhac',
        location: 'Hà Nội',
        start_at: '2026-12-20T10:00:00.000Z',
        end_at: '2026-12-20T12:00:00.000Z',
      },
    },
    ...overrides,
  }
}

function response(config, checkIns = [], pagination = {}) {
  return {
    config,
    status: 200,
    headers: {},
    data: {
      data: {
        check_ins: checkIns,
        pagination: {
          current_page: 1,
          last_page: 1,
          per_page: 15,
          total: checkIns.length,
          ...pagination,
        },
      },
    },
  }
}

test('loads exact history endpoint and displays only safe resource fields', async () => {
  const requests = []
  const item = checkIn({
    checked_in_by: { id: 2, name: 'Nguyễn Quản Trị', email: 'secret@example.test' },
    ticket: {
      ...checkIn().ticket,
      user: { email: 'buyer@example.test' },
      payment: { transaction_code: 'SECRET' },
    },
  })
  api.defaults.adapter = async (config) => {
    requests.push(config)
    return response(config, [item], { total: 1 })
  }

  const { root, app } = mount()
  await settled()

  assert.equal(requests.length, 1)
  assert.equal(requests[0].method, 'get')
  assert.equal(requests[0].url, '/admin/check-ins')
  assert.equal(requests[0].requiresAuth, true)
  assert.deepEqual(requests[0].params, { page: 1, per_page: 15 })
  assert.match(text(root), /TK-HISTORY-123/)
  assert.match(text(root), /Sự kiện âm nhạc/)
  assert.match(text(root), /Vé VIP/)
  assert.match(text(root), /Nguyễn Quản Trị/)
  assert.match(text(root), /BK-123/)
  assert.match(text(root), /Đã sử dụng/)
  assert.doesNotMatch(text(root), /secret@example\.test|buyer@example\.test|SECRET/)

  const scannerLink = find(root, (itemNode) => itemNode.props['data-route'] === 'admin-check-in')
  assert.match(text(scannerLink), /Mở trang check-in/)
  app.unmount()
})

test('shows loading and then empty state', async () => {
  let finish
  api.defaults.adapter = (config) => new Promise((resolveResponse) => {
    finish = () => resolveResponse(response(config))
  })
  const { root, app, busy } = mount()
  await settled()
  assert.match(text(root), /Đang tải trang lịch sử 1/)
  assert.equal(busy.value, true)
  finish()
  await settled()
  assert.match(text(root), /Chưa có lịch sử check-in/)
  assert.equal(busy.value, false)
  app.unmount()
})

test('shows request errors and retries the same page', async () => {
  let attempts = 0
  api.defaults.adapter = async (config) => {
    attempts++
    if (attempts === 1) {
      const error = new Error('Forbidden')
      error.config = config
      error.response = { status: 403, data: {} }
      throw error
    }
    return response(config, [checkIn()])
  }
  const { root, app } = mount()
  await settled()
  assert.match(text(root), /Không thể tải lịch sử check-in/)
  assert.match(text(root), /không có quyền/)
  await button(root, 'Thử lại').props.onClick()
  await settled()
  assert.equal(attempts, 2)
  assert.match(text(root), /TK-HISTORY-123/)
  app.unmount()
})

test('paginates on the server and shows the loading state between pages', async () => {
  const requests = []
  let finishSecond
  api.defaults.adapter = async (config) => {
    requests.push(config)
    if (config.params.page === 2) {
      return new Promise((resolveResponse) => {
        finishSecond = () => resolveResponse(response(config, [checkIn({ id: 22 })], {
          current_page: 2, last_page: 3, total: 35,
        }))
      })
    }
    return response(config, [checkIn()], {
      current_page: 1, last_page: 3, total: 35,
    })
  }
  const { root, app } = mount()
  await settled()
  assert.match(text(root), /Trang 1 \/ 3/)
  button(root, 'Tiếp theo').props.onClick()
  await settled()
  assert.match(text(root), /Đang tải trang lịch sử 2/)
  assert.deepEqual(requests.at(-1).params, { page: 2, per_page: 15 })
  assert.deepEqual(Object.keys(requests.at(-1).params).sort(), ['page', 'per_page'])
  finishSecond()
  await settled()
  assert.match(text(root), /Trang 2 \/ 3/)
  assert.match(text(root), /Hiển thị 16–30 trên tổng số 35 lượt check-in/)
  app.unmount()
})

test('invalid history responses use the explicit error state', async () => {
  api.defaults.adapter = async (config) => ({
    config,
    status: 200,
    headers: {},
    data: { data: { check_ins: [], pagination: { current_page: 1 } } },
  })
  const { root, app } = mount()
  await settled()
  assert.match(text(root), /Phản hồi lịch sử check-in không hợp lệ/)
  assert.match(text(root), /Thử lại/)
  app.unmount()
})
