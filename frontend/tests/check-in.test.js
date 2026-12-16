import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { after, before, beforeEach, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createServer } from 'vite'
import * as vue from 'vue'
import { matchedRouteKey } from 'vue-router'

let vite, api, Scanner, View, renderer
const mediaStreams = []
const mockScanner = {
  cameraAvailable: true,
  permissionError: null,
  latest: null,
}

class MockQrScanner {
  static async hasCamera() {
    if (mockScanner.permissionError) throw mockScanner.permissionError
    return mockScanner.cameraAvailable
  }

  static async listCameras() {
    return [
      { id: 'front', label: 'Front camera' },
      { id: 'rear', label: 'Back camera' },
    ]
  }

  constructor(video, onDecode) {
    this.video = video
    this.onDecode = onDecode
    this.stream = null
    mockScanner.latest = this
  }

  async start() {
    const track = { stopped: false, stop() { this.stopped = true } }
    this.stream = { track, active: true, getTracks: () => [track] }
    mediaStreams.push(this.stream)
  }

  async stop() {
    if (this.stream) {
      this.stream.getTracks().forEach((track) => track.stop())
      this.stream.active = false
      this.stream = null
    }
  }

  async setCamera(id) {
    this.camera = id
  }

  destroy() {
    this.destroyed = true
  }
}

function node(type, text = '') {
  return {
    type, tagName: type.toUpperCase(), text, children: [], props: {}, style: {}, parent: null,
    addEventListener() {}, removeEventListener() {}, focus() { this.focused = true },
    getRootNode: () => globalThis.document,
  }
}

before(async () => {
  vite = await createServer({
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'silent',
    ssr: { noExternal: ['qr-scanner'] },
    optimizeDeps: { noDiscovery: true, include: [] },
    plugins: [{
      name: 'check-in-component-test',
      enforce: 'pre',
      resolveId(id, importer) {
        if (id === 'qr-scanner') return '\0mock-qr-scanner'
        if (!id.endsWith('.vue.component-test.js')) return
        if (id.startsWith('/src/')) return resolve(process.cwd(), `.${id}`)
        if (id.startsWith('.')) return resolve(dirname(importer), id)
        return id
      },
      load(id) {
        if (id === '\0mock-qr-scanner') {
          return 'export default globalThis.__CHECK_IN_QR_SCANNER__'
        }
        if (!id.endsWith('.vue.component-test.js')) return
        const path = id.slice(0, -'.component-test.js'.length)
        const source = readFileSync(path, 'utf8')
          .replace(
            "import { confirmDialog } from '../composables/useDialog'",
            "const confirmDialog = (options) => Promise.resolve(options.onConfirm?.()).then(() => true)",
          )
          .replace(
            "import LoadingState from '../components/common/LoadingState.vue'",
            "const LoadingState = { render: () => 'Đang xác thực mã vé…' }",
          )
          .replace(
            "from '../components/check-in/QrCameraScanner.vue'",
            "from '../components/check-in/QrCameraScanner.vue.component-test.js'",
          )
          .replace(':to="{ name: \'admin-check-in-history\' }"', 'href="/admin/check-in/history" data-route="admin-check-in-history"')
          .replaceAll('<RouterLink', '<a')
          .replaceAll('</RouterLink>', '</a>')
        return compileScript(parse(source, { filename: path }).descriptor, {
          id: 'check-in-component-test',
          inlineTemplate: true,
        }).content
      },
    }],
  })

  globalThis.__CHECK_IN_QR_SCANNER__ = MockQrScanner
  globalThis.Document = class Document {}
  globalThis.ShadowRoot = class ShadowRoot {}
  globalThis.document = { activeElement: null }
  globalThis.location = { href: 'http://localhost/' }
  globalThis.window = { location: globalThis.location }

  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  Scanner = (await vite.ssrLoadModule(
    '/src/components/check-in/QrCameraScanner.vue.component-test.js'
  )).default
  View = (await vite.ssrLoadModule('/src/views/AdminCheckInView.vue.component-test.js')).default

  renderer = vue.createRenderer({
    createElement: (type) => node(type),
    createText: (text) => node('#text', text),
    createComment: (text) => node('#comment', text),
    setText: (el, text) => { el.text = text },
    setElementText: (el, text) => { el.text = text; el.children = [] },
    patchProp: (el, key, oldValue, value) => { el.props[key] = value; el[key] = value },
    insert: (el, parent, anchor) => {
      if (el.parent) {
        const index = el.parent.children.indexOf(el)
        if (index >= 0) el.parent.children.splice(index, 1)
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
  delete globalThis.__CHECK_IN_QR_SCANNER__
  delete globalThis.Document
  delete globalThis.ShadowRoot
  delete globalThis.document
  delete globalThis.window
  delete globalThis.location
})

beforeEach(() => {
  mockScanner.cameraAvailable = true
  mockScanner.permissionError = null
  mockScanner.latest = null
  mediaStreams.length = 0
})

function mount(component, provide = {}) {
  const root = node('root')
  const app = renderer.createApp(component)
  app.component('RouterLink', {
    props: ['to'],
    render() {
      return vue.h('a', { 'data-route': this.to?.name }, this.$slots.default?.())
    },
  })
  const record = { leaveGuards: new Set() }
  app.provide(matchedRouteKey, vue.shallowRef(record))
  app.provide('adminBusy', vue.ref(false))
  app.provide('adminAuth', { isAuthenticated: true })
  for (const [key, value] of Object.entries(provide)) app.provide(key, value)
  app.mount(root)
  return { root, app }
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

function fillCode(root, value) {
  const input = find(root, (item) => item.props.id === 'check-in-ticket-code')
  input.props['onUpdate:modelValue'](value)
}

function submit(root) {
  return find(root, (item) => item.tagName === 'FORM').props.onSubmit({
    preventDefault() {},
  })
}

async function settled() {
  await new Promise((resolvePromise) => setImmediate(resolvePromise))
  await vue.nextTick()
}

function ticket(overrides = {}) {
  return {
    id: 12,
    ticket_code: 'TK-VALID-123',
    status: 'VALID',
    issued_at: '2026-12-16T06:00:00.000Z',
    booking: { code: 'BK-123', status: 'CONFIRMED' },
    ticket_type: { id: 4, name: 'Vé thường' },
    event: {
      id: 3,
      name: 'Sự kiện thử nghiệm',
      slug: 'su-kien-thu-nghiem',
      location: 'Hà Nội',
      start_at: '2026-12-20T10:00:00.000Z',
      end_at: '2026-12-20T12:00:00.000Z',
    },
    check_in: null,
    ...overrides,
  }
}

function response(config, data, status = 200) {
  return { config, status, headers: {}, data }
}

function apiError(config, status, code, message = 'Request failed') {
  const error = new Error(message)
  error.config = config
  error.response = { status, data: { code, message } }
  return error
}

test('lookup validates and displays the backend ticket, including already checked-in tickets', async () => {
  const requests = []
  api.defaults.adapter = async (config) => {
    requests.push(config)
    return response(config, {
      data: { ticket: ticket({ check_in: {
        id: 9,
        checked_in_at: '2026-12-16T08:00:00.000Z',
        checked_in_by: { id: 1, name: 'Quản trị viên' },
      } }) },
    })
  }
  const { root, app } = mount(View)
  await submit(root)
  assert.match(text(root), /Vui lòng nhập mã vé/)
  fillCode(root, '  TK-VALID-123  ')
  await submit(root)
  await settled()
  assert.equal(requests.length, 1)
  assert.equal(requests[0].url, '/admin/check-ins/lookup')
  assert.deepEqual(JSON.parse(requests[0].data), { ticket_code: 'TK-VALID-123' })
  assert.match(text(root), /Sự kiện thử nghiệm/)
  assert.match(text(root), /Vé này đã được check-in/)
  assert.equal(button(root, 'Xác nhận check-in'), undefined)
  app.unmount()
})

test('lookup not found is reported without creating a check-in result', async () => {
  api.defaults.adapter = async (config) => {
    throw apiError(config, 404, 'TICKET_NOT_FOUND')
  }
  const { root, app } = mount(View)
  fillCode(root, 'TK-MISSING')
  await submit(root)
  await settled()
  assert.match(text(root), /Không tìm thấy vé/)
  assert.equal(find(root, (item) => item.props.class === 'ticket-result'), undefined)
  app.unmount()
})

test('successful check-in uses the backend result and double-click sends one request', async () => {
  let checkInRequests = 0
  let finish
  api.defaults.adapter = async (config) => {
    if (config.url.endsWith('/lookup')) return response(config, { data: { ticket: ticket() } })
    checkInRequests++
    return new Promise((resolvePromise) => {
      finish = () => resolvePromise(response(config, {
        data: { check_in: {
          id: 7,
          checked_in_at: '2026-12-16T09:00:00.000Z',
          checked_in_by: { id: 1, name: 'Quản trị viên' },
          ticket: ticket({ status: 'USED' }),
        } },
      }, 201))
    })
  }
  const { root, app } = mount(View)
  fillCode(root, 'TK-VALID-123')
  await submit(root)
  await settled()
  const confirm = button(root, 'Xác nhận check-in')
  const pending = confirm.props.onClick()
  confirm.props.onClick()
  await vue.nextTick()
  await new Promise((resolvePromise) => setImmediate(resolvePromise))
  assert.equal(checkInRequests, 1)
  finish()
  await pending
  await settled()
  assert.match(text(root), /Check-in thành công/)
  assert.match(text(root), /Đã sử dụng/)
  assert.equal(button(root, 'Xác nhận check-in'), undefined)
  app.unmount()
})

test('check-in 409 shows the conflict and cannot be sent again', async () => {
  let count = 0
  api.defaults.adapter = async (config) => {
    if (config.url.endsWith('/lookup')) return response(config, { data: { ticket: ticket() } })
    count++
    throw apiError(config, 409, 'TICKET_ALREADY_USED')
  }
  const { root, app } = mount(View)
  fillCode(root, 'TK-VALID-123')
  await submit(root)
  await settled()
  await button(root, 'Xác nhận check-in').props.onClick()
  await settled()
  assert.match(text(root), /Vé này đã được check-in/)
  assert.equal(button(root, 'Xác nhận check-in'), undefined)
  assert.equal(count, 1)
  app.unmount()
})

test('one QR scan emits only one lookup and stops the mocked camera stream', async () => {
  let lookupCount = 0
  api.defaults.adapter = async (config) => {
    lookupCount++
    return response(config, { data: { ticket: ticket() } })
  }
  const { root, app } = mount(View)
  await button(root, 'Bắt đầu quét').props.onClick()
  await settled()
  assert.equal(mediaStreams[0].active, true)
  await mockScanner.latest.onDecode({ data: 'TK-VALID-123' })
  await mockScanner.latest.onDecode({ data: 'TK-VALID-123' })
  await settled()
  assert.equal(lookupCount, 1)
  assert.equal(mediaStreams[0].active, false)
  assert.equal(mediaStreams[0].getTracks()[0].stopped, true)
  app.unmount()
})

test('camera permission denial is localized and unmount destroys a running scanner', async () => {
  mockScanner.permissionError = Object.assign(new Error('Denied'), { name: 'NotAllowedError' })
  const denied = mount(Scanner)
  await button(denied.root, 'Bắt đầu quét').props.onClick()
  await settled()
  assert.match(text(denied.root), /từ chối quyền camera/)
  denied.app.unmount()

  mockScanner.permissionError = null
  const allowed = mount(Scanner)
  await button(allowed.root, 'Bắt đầu quét').props.onClick()
  await settled()
  const current = mockScanner.latest
  assert.equal(mediaStreams[0].active, true)
  allowed.app.unmount()
  await settled()
  assert.equal(current.destroyed, true)
  assert.equal(mediaStreams[0].active, false)
})

test('finishing a ticket allows the next ticket to be entered', async () => {
  api.defaults.adapter = async (config) => response(config, {
    data: { ticket: ticket({ status: 'USED', check_in: {
      id: 2,
      checked_in_at: '2026-12-16T08:00:00.000Z',
      checked_in_by: { id: 1, name: 'Quản trị viên' },
    } }) },
  })
  const { root, app } = mount(View)
  fillCode(root, 'TK-VALID-123')
  await submit(root)
  await settled()
  await button(root, 'Xử lý vé tiếp theo').props.onClick()
  await settled()
  const input = find(root, (item) => item.props.id === 'check-in-ticket-code')
  assert.equal(input.value, '')
  assert.equal(input.focused, true)
  assert.match(text(root), /Chưa có vé được xác thực/)
  const historyLink = find(root, (item) => item.props['data-route'] === 'admin-check-in-history')
  assert.match(text(historyLink), /Xem lịch sử check-in/)
  app.unmount()
})
