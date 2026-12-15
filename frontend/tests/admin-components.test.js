import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createServer } from 'vite'
import * as vue from 'vue'
import { matchedRouteKey } from 'vue-router'

let vite, api, Form, View, renderer

const draft = {
  id: 8, name: 'Sự kiện', slug: 'su-kien', description: null, location: 'Hà Nội', image_path: null,
  start_at: '2027-01-02T03:00:00.000Z', end_at: '2027-01-02T05:00:00.000Z',
  sale_start_at: '2027-01-01T03:00:00.000Z', sale_end_at: '2027-01-01T05:00:00.000Z', status: 'DRAFT',
}

function node(type, text = '') {
  return {
    type, tagName: type.toUpperCase(), text, children: [], props: {}, parent: null,
    addEventListener() {}, removeEventListener() {}, getRootNode: () => globalThis.document,
  }
}

before(async () => {
  vite = await createServer({
    server: { middlewareMode: true }, appType: 'custom', logLevel: 'silent',
    optimizeDeps: { noDiscovery: true, include: [] },
    plugins: [{
      name: 'test-client-components',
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
        const source = readFileSync(path, 'utf8').replace(
          "from '../components/events/AdminEventForm.vue'",
          "from '../components/events/AdminEventForm.vue.component-test.js'",
        )
        return compileScript(parse(source, { filename: path }).descriptor, {
          id: 'component-test', inlineTemplate: true,
        }).content
      },
    }],
  })
  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  Form = (await vite.ssrLoadModule('/src/components/events/AdminEventForm.vue.component-test.js')).default
  View = (await vite.ssrLoadModule('/src/views/AdminView.vue.component-test.js')).default
  globalThis.Document = class Document {}
  globalThis.ShadowRoot = class ShadowRoot {}
  globalThis.document = { activeElement: null }
  globalThis.window = { confirm: () => true }
  renderer = vue.createRenderer({
    createElement: (type) => node(type),
    createText: (text) => node('#text', text),
    createComment: (text) => node('#comment', text),
    setText: (el, text) => { el.text = text },
    setElementText: (el, text) => { el.text = text; el.children = [] },
    patchProp: (el, key, oldValue, value) => { el.props[key] = value; el[key] = value },
    insert: (el, parent, anchor) => {
      if (el.parent) {
        const oldIndex = el.parent.children.indexOf(el)
        if (oldIndex >= 0) el.parent.children.splice(oldIndex, 1)
      }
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
  delete globalThis.window
  delete globalThis.Document
  delete globalThis.ShadowRoot
})

function mount(component, props = {}, provide = {}) {
  const root = node('root')
  const app = renderer.createApp(component, props)
  const record = { leaveGuards: new Set() }
  app.provide(matchedRouteKey, vue.shallowRef(record))
  for (const [key, value] of Object.entries(provide)) app.provide(key, value)
  app.mount(root)
  return { root, app, record }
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

function fill(root, field, value) {
  find(root, (item) => item.props.id === `event-${field}`).props['onUpdate:modelValue'](value)
}

function submit(root) {
  return find(root, (item) => item.type === 'form').props.onSubmit({ preventDefault() {} })
}

function response(config, event = draft) {
  return { config, status: 200, headers: {}, data: { data: { event } } }
}

test('form validates, shows Laravel field errors and prevents duplicate creates', async () => {
  let count = 0
  let finish
  const saved = []
  api.defaults.adapter = async (config) => {
    count++
    if (count === 1) {
      const error = new Error('Invalid')
      error.config = config
      error.response = { status: 422, data: { errors: { slug: ['The slug has already been taken.'] } } }
      throw error
    }
    return new Promise((resolveResponse) => { finish = () => resolveResponse(response(config)) })
  }
  const { root, app } = mount(Form, { onSaved: (event) => saved.push(event) })
  await submit(root)
  await vue.nextTick()
  assert.match(text(root), /Vui lòng nhập tên sự kiện/)
  for (const [field, value] of Object.entries({
    name: 'Sự kiện', slug: 'su-kien', location: 'Hà Nội',
    start_at: '2027-01-02T10:00', end_at: '2027-01-02T12:00',
    sale_start_at: '2027-01-01T10:00', sale_end_at: '2027-01-01T12:00',
  })) fill(root, field, value)
  await submit(root)
  await vue.nextTick()
  assert.match(text(root), /Slug này đã được sử dụng/)
  const pending = submit(root)
  await vue.nextTick()
  await submit(root)
  assert.equal(button(root, 'Đang lưu').props.disabled, true)
  await new Promise((resolveTick) => setImmediate(resolveTick))
  assert.equal(count, 2)
  finish()
  await pending
  assert.equal(saved[0].status, 'DRAFT')
  app.unmount()
})

test('edit submits updated fields to the API', async () => {
  let request
  let saved
  api.defaults.adapter = async (config) => {
    request = config
    return response(config, { ...draft, name: 'Tên mới' })
  }
  const { root, app } = mount(Form, { event: draft, onSaved: (event) => { saved = event } })
  fill(root, 'name', 'Tên mới')
  await submit(root)
  assert.equal(request.method, 'patch')
  assert.equal(request.url, '/admin/events/8')
  assert.equal(JSON.parse(request.data).name, 'Tên mới')
  assert.equal(saved.name, 'Tên mới')
  app.unmount()
})

test('session list shows empty state, transitions, booking error and cancelled state', async () => {
  const entries = vue.ref([])
  const busy = vue.ref(false)
  const { root, app } = mount(View, {}, { adminSessionEvents: entries, adminBusy: busy, adminAuth: { isAuthenticated: true } })
  assert.match(text(root), /Chưa có sự kiện nào được tạo trong phiên này/)
  entries.value.push({ event: { ...draft }, uncertain: false })
  await vue.nextTick()
  assert.match(text(root), /Bản nháp/)
  api.defaults.adapter = async (config) => response(config, { ...draft, status: 'PUBLISHED' })
  await button(root, 'Xuất bản').props.onClick()
  await vue.nextTick()
  assert.match(text(root), /Đã xuất bản sự kiện/)
  assert.equal(button(root, 'Xuất bản'), undefined)
  api.defaults.adapter = async (config) => {
    const error = new Error('Conflict')
    error.config = config
    error.response = { status: 409, data: { code: 'EVENT_HAS_BOOKINGS' } }
    throw error
  }
  await button(root, 'Hủy sự kiện').props.onClick()
  await vue.nextTick()
  assert.match(text(root), /Không thể hủy sự kiện đã có đơn đặt vé/)
  api.defaults.adapter = async (config) => response(config, { ...draft, status: 'CANCELLED' })
  await button(root, 'Hủy sự kiện').props.onClick()
  await vue.nextTick()
  assert.match(text(root), /Đã hủy sự kiện/)
  assert.equal(button(root, 'Hủy sự kiện'), undefined)
  app.unmount()
})

test('pending transitions cannot be duplicated and uncertain status disables further actions', async () => {
  const entries = vue.ref([{ event: { ...draft }, uncertain: false }])
  const busy = vue.ref(false)
  let count = 0
  let fail
  api.defaults.adapter = async (config) => {
    count++
    return new Promise((resolveResponse, rejectResponse) => {
      fail = () => {
        const error = new Error('Network error')
        error.config = config
        rejectResponse(error)
      }
    })
  }
  const { root, app } = mount(View, {}, { adminSessionEvents: entries, adminBusy: busy, adminAuth: { isAuthenticated: true } })
  const pending = button(root, 'Xuất bản').props.onClick()
  await vue.nextTick()
  assert.equal(busy.value, true)
  assert.equal(button(root, 'Đang xử lý').props.disabled, true)
  await button(root, 'Hủy sự kiện').props.onClick()
  await new Promise((resolveTick) => setImmediate(resolveTick))
  assert.equal(count, 1)
  fail()
  await pending
  await vue.nextTick()
  assert.equal(busy.value, false)
  assert.match(text(root), /Không thể xác nhận trạng thái sự kiện/)
  assert.equal(button(root, 'Xuất bản').props.disabled, true)
  assert.equal(button(root, 'Chỉnh sửa').props.disabled, true)
  app.unmount()
})

test('a pending operation blocks navigation but not an expired session redirect', () => {
  const busy = vue.ref(true)
  const auth = vue.reactive({ isAuthenticated: true })
  const { app, record } = mount(View, {}, {
    adminSessionEvents: vue.ref([]), adminBusy: busy, adminAuth: auth,
  })
  const guard = [...record.leaveGuards][0]
  assert.equal(guard(), false)
  auth.isAuthenticated = false
  assert.equal(guard(), undefined)
  app.unmount()
})
