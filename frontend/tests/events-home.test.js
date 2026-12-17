import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { after, before, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createPinia } from 'pinia'
import { createServer } from 'vite'
import * as vue from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

let vite
let api
let EventListView
let AppHeader
let renderer

function node(type, text = '') {
  return {
    type,
    tagName: type.toUpperCase(),
    text,
    children: [],
    props: {},
    style: {},
    parent: null,
    addEventListener() {},
    removeEventListener() {},
    getRootNode: () => globalThis.document,
  }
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

function mount(component, router) {
  const root = node('root')
  const app = renderer.createApp(component)
  app.use(createPinia())
  app.use(router)
  app.mount(root)
  return { root, app }
}

async function click(element) {
  const event = {
    button: 0,
    defaultPrevented: false,
    altKey: false,
    ctrlKey: false,
    metaKey: false,
    shiftKey: false,
    preventDefault() {
      this.defaultPrevented = true
    },
  }
  const handlers = Array.isArray(element.props.onClick)
    ? element.props.onClick
    : [element.props.onClick]
  for (const handler of handlers) await handler?.(event)
  await settled()
}

before(async () => {
  globalThis.Document = class Document {}
  globalThis.ShadowRoot = class ShadowRoot {}
  globalThis.document = { activeElement: null }
  globalThis.location = { href: 'http://localhost/' }
  globalThis.window = {
    innerWidth: 1024,
    location: globalThis.location,
    addEventListener() {},
    removeEventListener() {},
    scrollTo() {},
  }
  globalThis.sessionStorage = { getItem() { return null }, removeItem() {}, setItem() {} }

  vite = await createServer({
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'silent',
    optimizeDeps: { noDiscovery: true, include: [] },
    plugins: [{
      name: 'events-component-test',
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
          .replaceAll(/from '([^']+\.vue)'/g, "from '$1.component-test.js'")
        return compileScript(parse(source, { filename: path }).descriptor, {
          id: 'events-component-test',
          inlineTemplate: true,
        }).content
      },
    }],
  })

  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  EventListView = (
    await vite.ssrLoadModule('/src/views/EventListView.vue.component-test.js')
  ).default
  AppHeader = (
    await vite.ssrLoadModule('/src/components/layout/AppHeader.vue.component-test.js')
  ).default

  renderer = vue.createRenderer({
    createElement: (type) => node(type),
    createText: (content) => node('#text', content),
    createComment: (content) => node('#comment', content),
    setText: (element, content) => { element.text = content },
    setElementText: (element, content) => {
      element.text = content
      element.children = []
    },
    patchProp: (element, key, oldValue, value) => {
      element.props[key] = value
      element[key] = value
    },
    insert: (element, parent, anchor) => {
      if (element.parent) {
        element.parent.children.splice(element.parent.children.indexOf(element), 1)
      }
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
  delete globalThis.window
  delete globalThis.location
  delete globalThis.sessionStorage
})

test('home renders events and keeps search and pagination in the root URL', async () => {
  const requests = []
  api.defaults.adapter = async (config) => {
    requests.push(config)
    return {
      config,
      status: 200,
      headers: {},
      data: {
        data: {
          events: [{
            id: 1,
            name: 'Đêm nhạc Hà Nội',
            slug: 'dem-nhac-ha-noi',
            location: 'Hà Nội',
            start_at: '2027-01-02T10:00:00.000Z',
            end_at: '2027-01-02T12:00:00.000Z',
          }],
          pagination: {
            current_page: Number(config.params.page),
            last_page: 3,
            per_page: 9,
            total: 25,
          },
        },
      },
    }
  }

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: EventListView },
      { path: '/events/:slug', name: 'event-detail', component: {} },
    ],
  })
  await router.push('/?keyword=nhac&page=2')
  const { root, app } = mount(EventListView, router)
  await settled()

  assert.match(text(root), /Khám phá sự kiện/)
  assert.match(text(root), /Đêm nhạc Hà Nội/)
  assert.match(text(root), /Hiển thị 10–18 trên tổng số 25 sự kiện/)
  assert.equal(button(root, 'Trước').props.disabled, false)
  assert.equal(button(root, 'Tiếp theo').props.disabled, false)
  assert.equal(requests[0].url, '/events')
  assert.deepEqual(requests[0].params, { page: 2, keyword: 'nhac', per_page: 9 })

  const search = find(root, (item) => item.props.id === 'event-search')
  search.props['onUpdate:modelValue']('hanoi')
  find(root, (item) => item.type === 'form').props.onSubmit({ preventDefault() {} })
  await settled()

  assert.equal(router.currentRoute.value.fullPath, '/?keyword=hanoi')
  assert.deepEqual(requests.at(-1).params, { page: 1, keyword: 'hanoi', per_page: 9 })
  assert.equal(button(root, 'Trước').props.disabled, true)

  await button(root, 'Tiếp theo').props.onClick()
  await settled()

  assert.equal(router.currentRoute.value.fullPath, '/?keyword=hanoi&page=2')
  assert.deepEqual(requests.at(-1).params, { page: 2, keyword: 'hanoi', per_page: 9 })

  await button(root, 'Tiếp theo').props.onClick()
  await settled()
  assert.equal(router.currentRoute.value.fullPath, '/?keyword=hanoi&page=3')
  assert.equal(button(root, 'Tiếp theo').props.disabled, true)
  app.unmount()
})

test('the header logo navigates to the home page and the Events menu uses root', async () => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: {} }, { path: '/other', component: {} }],
  })
  await router.push('/other')
  const { root, app } = mount(AppHeader, router)
  await settled()

  const eventLinks = []
  function collect(item) {
    if (item.tagName === 'A' && text(item).trim() === 'Sự kiện') eventLinks.push(item)
    item.children.forEach(collect)
  }
  collect(root)
  assert.ok(eventLinks.length >= 1)
  assert.ok(eventLinks.every((link) => link.props.href === '/'))

  const logo = find(root, (item) => item.props['aria-label'] === 'Trang chủ Event Booking')
  await click(logo)
  assert.equal(router.currentRoute.value.fullPath, '/')
  app.unmount()
})
