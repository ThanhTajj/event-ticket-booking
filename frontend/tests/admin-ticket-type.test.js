import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createServer } from 'vite'
import * as vue from 'vue'

let vite, api, Manager
let createTicketType, deleteTicketType, listTicketTypes, ticketTypeActionError, updateTicketType
let ticketTypeFormValues, ticketTypePayload, ticketTypeValidationErrors, validateTicketType
let renderer

const event = {
  id: 8, name: 'Sự kiện', slug: 'su-kien', description: null, location: 'Hà Nội', image_path: null,
  start_at: '2027-01-02T03:00:00.000Z', end_at: '2027-01-02T05:00:00.000Z',
  sale_start_at: '2027-01-01T03:00:00.000Z', sale_end_at: '2027-01-01T05:00:00.000Z', status: 'DRAFT',
}
const ticketType = {
  id: 21,
  event_id: 8,
  name: 'Vé thường',
  description: 'Cửa chung',
  price: '150000.00',
  total_quantity: 10,
  reserved_quantity: 2,
  sold_quantity: 1,
  available_quantity: 7,
  status: 'ACTIVE',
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
      name: 'ticket-manager-component-test',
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
          "import { confirmDialog } from '../../composables/useDialog'",
          "const confirmDialog = (options) => Promise.resolve(options.onConfirm?.()).then(() => true)",
        )
        return compileScript(parse(source, { filename: path }).descriptor, {
          id: 'ticket-manager-component-test', inlineTemplate: true,
        }).content
      },
    }],
  })
  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  const service = await vite.ssrLoadModule('/src/services/adminTicketTypeService.js')
  ;({ createTicketType, deleteTicketType, listTicketTypes, ticketTypeActionError, updateTicketType } = service)
  const validation = await vite.ssrLoadModule('/src/services/adminTicketTypeValidation.js')
  ;({ ticketTypeFormValues, ticketTypePayload, ticketTypeValidationErrors, validateTicketType } = validation)
  Manager = (
    await vite.ssrLoadModule('/src/components/events/AdminTicketTypeManager.vue.component-test.js')
  ).default
  globalThis.Document = class Document {}
  globalThis.ShadowRoot = class ShadowRoot {}
  globalThis.document = { activeElement: null }
  renderer = vue.createRenderer({
    createElement: (type) => node(type),
    createText: (text) => node('#text', text),
    createComment: (text) => node('#comment', text),
    setText: (element, text) => { element.text = text },
    setElementText: (element, text) => { element.text = text; element.children = [] },
    patchProp: (element, key, oldValue, value) => { element.props[key] = value; element[key] = value },
    insert: (element, parent, anchor) => {
      if (element.parent) element.parent.children.splice(element.parent.children.indexOf(element), 1)
      const index = anchor ? parent.children.indexOf(anchor) : -1
      element.parent = parent
      parent.children.splice(index < 0 ? parent.children.length : index, 0, element)
    },
    remove: (element) => {
      const index = element.parent?.children.indexOf(element) ?? -1
      if (index >= 0) element.parent.children.splice(index, 1)
      element.parent = null
    },
    parentNode: (element) => element.parent,
    nextSibling: (element) => {
      const siblings = element.parent?.children || []
      return siblings[siblings.indexOf(element) + 1] || null
    },
  })
})

after(async () => {
  if (vite) await vite.close()
  delete globalThis.document
  delete globalThis.Document
  delete globalThis.ShadowRoot
})

function mount(component, props = {}) {
  const root = node('root')
  const app = renderer.createApp(component, props)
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

function fill(root, id, value) {
  find(root, (item) => item.props.id === id).props['onUpdate:modelValue'](value)
}

async function settled() {
  await new Promise((resolveTick) => setImmediate(resolveTick))
  await vue.nextTick()
}

test('ticket validation prevents quantity below reserved and sold and omits inventory fields', () => {
  const form = ticketTypeFormValues(ticketType)
  assert.ok(validateTicketType({ ...form, total_quantity: '2' }, ticketType).total_quantity)
  assert.deepEqual(validateTicketType(form, ticketType), {})
  const payload = ticketTypePayload(form, ticketType)
  assert.equal(payload.price, 150000)
  assert.equal('reserved_quantity' in payload, false)
  assert.equal('sold_quantity' in payload, false)
  assert.equal('available_quantity' in payload, false)
})

test('ticket validation localizes reserved/sold errors and omits sale times', () => {
  assert.match(ticketTypeValidationErrors({
    total_quantity: ['The total quantity cannot be less than the reserved and sold quantity.'],
  }).total_quantity, /đã giữ và đã bán/)
  const payload = ticketTypePayload(ticketTypeFormValues(ticketType))
  assert.equal('sale_start_at' in payload, false)
  assert.equal('sale_end_at' in payload, false)
})

test('admin ticket service calls protected CRUD endpoints and trusts validated inventory', async () => {
  const requests = []
  api.defaults.adapter = async (config) => {
    requests.push(config)
    if (config.method === 'delete') {
      return { config, status: 200, headers: {}, data: { data: { ticket_type_id: ticketType.id } } }
    }
    return {
      config, status: config.method === 'post' ? 201 : 200, headers: {},
      data: config.method === 'get'
        ? {
            data: {
              ticket_types: [ticketType],
              pagination: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
            },
          }
        : { data: { ticket_type: ticketType } },
    }
  }

  const list = await listTicketTypes(8, { page: 1, perPage: 15 })
  assert.deepEqual(list.ticketTypes, [ticketType])
  assert.equal(list.pagination.total, 1)
  assert.deepEqual(await createTicketType(8, { name: ticketType.name }), ticketType)
  assert.deepEqual(await updateTicketType(21, { status: 'INACTIVE' }, 8), ticketType)
  assert.equal(await deleteTicketType(21), 21)
  assert.deepEqual(requests.map(({ method, url, requiresAuth }) => [method, url, requiresAuth]), [
    ['get', '/admin/events/8/ticket-types', true],
    ['post', '/admin/events/8/ticket-types', true],
    ['patch', '/admin/ticket-types/21', true],
    ['delete', '/admin/ticket-types/21', true],
  ])
  assert.deepEqual(requests[0].params, { page: 1, per_page: 15 })
})

test('admin ticket service rejects inconsistent inventory and maps booking conflicts', async () => {
  api.defaults.adapter = async (config) => ({
    config, status: 200, headers: {},
    data: {
      data: {
        ticket_types: [{ ...ticketType, available_quantity: 99 }],
        pagination: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
      },
    },
  })
  await assert.rejects(listTicketTypes(8), /không hợp lệ/)
  assert.match(ticketTypeActionError({ apiCode: 'TICKET_TYPE_HAS_BOOKINGS' }), /lịch sử giao dịch/)
})

test('admin ticket UI loads inventory and creates, edits, toggles and deletes ticket types', async () => {
  const requests = []
  let current = { ...ticketType }
  api.defaults.adapter = async (config) => {
    requests.push(config)
    if (config.method === 'get') {
      return {
        config,
        status: 200,
        headers: {},
        data: {
          data: {
            ticket_types: [current],
            pagination: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
          },
        },
      }
    }
    if (config.method === 'delete') {
      const error = new Error('Conflict')
      error.config = config
      error.response = { status: 409, data: { code: 'TICKET_TYPE_HAS_BOOKINGS' } }
      throw error
    }
    const payload = JSON.parse(config.data)
    current = { ...current, ...payload }
    return {
      config, status: config.method === 'post' ? 201 : 200, headers: {},
      data: { data: { ticket_type: current } },
    }
  }
  const { root, app } = mount(Manager, { event })
  await settled()
  assert.match(text(root), /Đang được giữ\s*2/)
  assert.match(text(root), /Còn khả dụng\s*7/)

  await button(root, 'Chỉnh sửa').props.onClick()
  fill(root, 'ticket-quantity', '2')
  await find(root, (item) => item.tagName === 'FORM').props.onSubmit({ preventDefault() {} })
  await vue.nextTick()
  assert.match(text(root), /không được thấp hơn 3/)
  assert.equal(requests.filter(({ method }) => method === 'patch').length, 0)
  await button(root, 'Đóng').props.onClick()

  await button(root, 'Tắt bán').props.onClick()
  await settled()
  assert.match(text(root), /Đã tắt bán loại vé/)
  assert.match(text(root), /Bật bán/)

  await button(root, 'Xóa').props.onClick()
  await settled()
  assert.match(text(root), /bảo toàn lịch sử giao dịch/)

  await button(root, 'Tạo loại vé').props.onClick()
  fill(root, 'ticket-name', 'Vé VIP')
  fill(root, 'ticket-price', '250000')
  fill(root, 'ticket-quantity', '5')
  await find(root, (item) => item.tagName === 'FORM').props.onSubmit({ preventDefault() {} })
  await settled()
  const createRequest = requests.find(({ method }) => method === 'post')
  assert.equal(createRequest.url, '/admin/events/8/ticket-types')
  assert.deepEqual(JSON.parse(createRequest.data), {
    name: 'Vé VIP',
    description: null,
    price: 250000,
    total_quantity: 5,
    status: 'ACTIVE',
  })
  assert.equal(find(root, (item) => item.props.id === 'ticket-sale-start'), undefined)
  assert.equal(find(root, (item) => item.props.id === 'ticket-sale-end'), undefined)
  app.unmount()
})
