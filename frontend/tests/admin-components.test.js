import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createServer } from 'vite'
import * as vue from 'vue'
import { matchedRouteKey } from 'vue-router'

let vite, api, Form, View, renderer
const objectUrls = []

const draft = {
  id: 8, name: 'Sự kiện', slug: 'su-kien', description: null, location: 'Hà Nội', image_path: null,
  start_at: '2027-01-02T03:00:00.000Z', end_at: '2027-01-02T05:00:00.000Z',
  sale_start_at: '2027-01-01T03:00:00.000Z', sale_end_at: '2027-01-01T05:00:00.000Z', status: 'DRAFT',
}

function node(type, text = '') {
  return {
    type, tagName: type.toUpperCase(), text, children: [], props: {}, style: {}, parent: null,
    get options() { return this.children.filter((child) => child.type === 'option') },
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
        const source = readFileSync(path, 'utf8')
          .replace(
            "import { confirmDialog } from '../composables/useDialog'",
            "const confirmDialog = (options) => Promise.resolve(options.onConfirm?.()).then(() => true)",
          )
          .replace(
            "from '../components/events/AdminEventForm.vue'",
            "from '../components/events/AdminEventForm.vue.component-test.js'",
          )
          .replace(
            "from '../components/events/AdminTicketTypeManager.vue'",
            "from '../components/events/AdminTicketTypeManager.vue.component-test.js'",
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
  URL.createObjectURL = () => {
    const url = `blob:test-${objectUrls.length + 1}`
    objectUrls.push(url)
    return url
  }
  URL.revokeObjectURL = () => {}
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

function listResponse(config, events = [], pagination = {}) {
  return {
    config, status: 200, headers: {},
    data: { data: { events, pagination: { current_page: 1, last_page: 1, per_page: 15, total: events.length, ...pagination } } },
  }
}

async function settled() {
  await new Promise((resolveTick) => setImmediate(resolveTick))
  await vue.nextTick()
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
  assert.equal(request.method, 'post')
  assert.equal(request.url, '/admin/events/8')
  assert.equal(request.data.get('name'), 'Tên mới')
  assert.equal(request.data.get('_method'), 'PATCH')
  assert.equal(request.data.has('image'), false)
  assert.equal(saved.name, 'Tên mới')
  app.unmount()
})

test('image picker previews, replaces and clears selected images', async () => {
  const { root, app } = mount(Form)
  const input = find(root, (item) => item.props.id === 'event-image')
  const first = { name: 'poster.png', type: 'image/png', size: 1536 }
  input.props.onChange({ target: { files: [first], value: '' } })
  await vue.nextTick()
  assert.match(text(root), /poster\.png/)
  assert.match(text(root), /1\.5 KB/)
  assert.match(find(root, (item) => item.tagName === 'IMG').props.src, /blob:test/)

  const second = { name: 'poster-2.webp', type: 'image/webp', size: 2048 }
  input.props.onChange({ target: { files: [second], value: '' } })
  await vue.nextTick()
  assert.doesNotMatch(text(root), /poster\.png 1\.5 KB/)
  assert.match(text(root), /poster-2\.webp/)

  await button(root, 'Xóa ảnh đã chọn').props.onClick()
  await vue.nextTick()
  assert.doesNotMatch(text(root), /poster-2\.webp/)
  assert.equal(find(root, (item) => item.tagName === 'IMG'), undefined)
  app.unmount()
})

test('image picker localizes invalid files and submits current-image removal', async () => {
  let request
  api.defaults.adapter = async (config) => {
    request = config
    return response(config, { ...draft, image_path: null, image_url: null })
  }
  const event = { ...draft, image_path: 'events/uploads/existing.png', image_url: 'http://localhost/storage/events/uploads/existing.png' }
  const { root, app } = mount(Form, { event })
  const input = find(root, (item) => item.props.id === 'event-image')
  input.props.onChange({ target: { files: [{ name: 'poster.gif', type: 'image/gif', size: 100 }], value: 'poster.gif' } })
  await vue.nextTick()
  assert.match(text(root), /Chỉ chấp nhận ảnh JPG/)
  await button(root, 'Xóa ảnh hiện tại').props.onClick()
  await vue.nextTick()
  await submit(root)
  assert.equal(request.data.get('remove_image'), '1')
  assert.equal(request.data.has('image'), false)
  app.unmount()
})

test('list loads on mount and reload, filters, paginates and fetches fresh details for editing', async () => {
  const requests = []
  api.defaults.adapter = async (config) => {
    requests.push(config)
    if (config.url === '/admin/events/8') return response(config, { ...draft, name: 'Tên mới từ máy chủ' })
    return listResponse(config, [draft], { current_page: config.params.page, last_page: 2, total: 16 })
  }
  const { root, app } = mount(View, {}, { adminBusy: vue.ref(false), adminAuth: { isAuthenticated: true } })
  await settled()
  assert.match(text(root), /Sự kiện/)
  assert.match(text(root), /Trang 1 \/ 2/)
  await button(root, 'Tiếp theo').props.onClick()
  await settled()
  assert.equal(requests.at(-1).params.page, 2)
  find(root, (item) => item.props.id === 'admin-event-search').props['onUpdate:modelValue'](' Hà Nội ')
  find(root, (item) => item.props.id === 'admin-event-status').props['onUpdate:modelValue']('DRAFT')
  await find(root, (item) => item.props.role === 'search').props.onSubmit({ preventDefault() {} })
  await settled()
  assert.deepEqual(requests.at(-1).params, { keyword: 'Hà Nội', status: 'DRAFT', page: 1, per_page: 15 })
  await button(root, 'Chỉnh sửa').props.onClick()
  await settled()
  assert.equal(requests.at(-1).url, '/admin/events/8')
  assert.equal(find(root, (item) => item.props.id === 'event-name').value, 'Tên mới từ máy chủ')
  app.unmount()
  const again = mount(View, {}, { adminBusy: vue.ref(false), adminAuth: { isAuthenticated: true } })
  await settled()
  assert.equal(requests.at(-1).url, '/admin/events')
  assert.match(text(again.root), /Sự kiện/)
  again.app.unmount()
})

test('list reports loading, empty and request errors with retry', async () => {
  let finish
  api.defaults.adapter = (config) => new Promise((resolveResponse) => { finish = () => resolveResponse(listResponse(config)) })
  const { root, app } = mount(View, {}, { adminBusy: vue.ref(false), adminAuth: { isAuthenticated: true } })
  await settled()
  assert.match(text(root), /Đang tải danh sách/)
  finish()
  await settled()
  assert.match(text(root), /Không có sự kiện phù hợp/)
  api.defaults.adapter = async (config) => {
    const error = new Error('Forbidden')
    error.config = config
    error.response = { status: 403, data: {} }
    throw error
  }
  await find(root, (item) => item.props.role === 'search').props.onSubmit({ preventDefault() {} })
  await settled()
  assert.match(text(root), /không có quyền/)
  api.defaults.adapter = async (config) => listResponse(config, [draft])
  await button(root, 'Thử lại').props.onClick()
  await settled()
  assert.match(text(root), /Bản nháp/)
  app.unmount()
})

test('creating an event refreshes the server list', async () => {
  const requests = []
  let created = false
  api.defaults.adapter = async (config) => {
    requests.push(config)
    if (config.method === 'post') {
      created = true
      return response(config)
    }
    return listResponse(config, created ? [draft] : [])
  }
  const { root, app } = mount(View, {}, { adminBusy: vue.ref(false), adminAuth: { isAuthenticated: true } })
  await settled()
  await button(root, 'Tạo sự kiện').props.onClick()
  await vue.nextTick()
  for (const [field, value] of Object.entries({
    name: 'Sự kiện', slug: 'su-kien', location: 'Hà Nội',
    start_at: '2027-01-02T10:00', end_at: '2027-01-02T12:00',
    sale_start_at: '2027-01-01T10:00', sale_end_at: '2027-01-01T12:00',
  })) fill(root, field, value)
  await find(root, (item) => item.type === 'form' && item.props.role !== 'search').props.onSubmit({ preventDefault() {} })
  await settled()
  assert.deepEqual(requests.map(({ method, url }) => [method, url]), [
    ['get', '/admin/events'], ['post', '/admin/events'], ['get', '/admin/events'],
  ])
  assert.match(text(root), /Đã tạo sự kiện bản nháp/)
  assert.match(text(root), /Bản nháp/)
  app.unmount()
})

test('a removed last page is reloaded at the new last page after a transition', async () => {
  let cancelled = false
  const pages = []
  api.defaults.adapter = async (config) => {
    if (config.method === 'post') {
      cancelled = true
      return response(config, { ...draft, status: 'CANCELLED' })
    }
    pages.push(config.params.page)
    if (cancelled) return listResponse(config, [], { current_page: config.params.page, last_page: 1, total: 0 })
    return listResponse(config, [draft], { current_page: config.params.page, last_page: 2, total: 16 })
  }
  const { root, app } = mount(View, {}, { adminBusy: vue.ref(false), adminAuth: { isAuthenticated: true } })
  await settled()
  await button(root, 'Tiếp theo').props.onClick()
  await settled()
  await button(root, 'Hủy sự kiện').props.onClick()
  await settled()
  assert.deepEqual(pages, [1, 2, 2, 1])
  assert.match(text(root), /Không có sự kiện phù hợp/)
  app.unmount()
})

test('list transitions refresh server data and display booking conflicts', async () => {
  let current = { ...draft }
  api.defaults.adapter = async (config) => {
    if (config.method === 'get') return listResponse(config, [current])
    if (config.url.endsWith('/publish')) current = { ...current, status: 'PUBLISHED' }
    else {
      const error = new Error('Conflict')
      error.config = config
      error.response = { status: 409, data: { code: 'EVENT_HAS_BOOKINGS' } }
      throw error
    }
    return response(config, current)
  }
  const busy = vue.ref(false)
  const { root, app } = mount(View, {}, { adminBusy: busy, adminAuth: { isAuthenticated: true } })
  await settled()
  assert.match(text(root), /Bản nháp/)
  await button(root, 'Xuất bản').props.onClick()
  await vue.nextTick()
  assert.match(text(root), /Đã xuất bản sự kiện/)
  assert.equal(button(root, 'Xuất bản'), undefined)
  await button(root, 'Hủy sự kiện').props.onClick()
  await vue.nextTick()
  assert.match(text(root), /Không thể hủy sự kiện đã có đơn đặt vé/)
  api.defaults.adapter = async (config) => {
    if (config.method === 'get') return listResponse(config, [current])
    current = { ...current, status: 'CANCELLED' }
    return response(config, current)
  }
  await button(root, 'Hủy sự kiện').props.onClick()
  await vue.nextTick()
  assert.match(text(root), /Đã hủy sự kiện/)
  assert.equal(button(root, 'Hủy sự kiện'), undefined)
  app.unmount()
})

test('pending transitions cannot be duplicated and uncertain status disables further actions', async () => {
  const busy = vue.ref(false)
  let count = 0
  let fail
  api.defaults.adapter = async (config) => {
    if (config.url === '/admin/events/8') return response(config)
    if (config.method === 'get') return listResponse(config, [draft])
    count++
    return new Promise((resolveResponse, rejectResponse) => {
      fail = () => {
        const error = new Error('Network error')
        error.config = config
        rejectResponse(error)
      }
    })
  }
  const { root, app } = mount(View, {}, { adminBusy: busy, adminAuth: { isAuthenticated: true } })
  await settled()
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
  await button(root, 'Xem chi tiết').props.onClick()
  await settled()
  assert.equal(button(root, 'Chỉnh sửa').props.disabled, false)
  app.unmount()
})

test('a pending operation blocks navigation but not an expired session redirect', () => {
  api.defaults.adapter = async (config) => listResponse(config)
  const busy = vue.ref(true)
  const auth = vue.reactive({ isAuthenticated: true })
  const { app, record } = mount(View, {}, {
    adminBusy: busy, adminAuth: auth,
  })
  const guard = [...record.leaveGuards][0]
  assert.equal(guard(), false)
  auth.isAuthenticated = false
  assert.equal(guard(), undefined)
  app.unmount()
})
