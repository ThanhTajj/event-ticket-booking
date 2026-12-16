import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { readFile, readdir } from 'node:fs/promises'
import { dirname, resolve } from 'node:path'
import { after, before, beforeEach, test } from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createServer } from 'vite'
import * as vue from 'vue'

let vite
let renderer
let AppDialogHost
let AppToast
let dialog
let toast

const documentListeners = new Map()

function node(type, text = '') {
  return {
    type,
    tagName: type.toUpperCase(),
    text,
    children: [],
    props: {},
    style: {},
    parent: null,
    isConnected: true,
    focused: false,
    addEventListener() {},
    removeEventListener() {},
    focus() {
      this.focused = true
      globalThis.document.activeElement = this
    },
    hasAttribute(name) {
      return Object.hasOwn(this.props, name)
    },
    querySelectorAll(selector) {
      const matches = []
      const visit = (item) => {
        for (const child of item.children || []) {
          const selectable = (
            child.tagName === 'BUTTON' && child.props.disabled !== true
          ) || child.props.href !== undefined || child.props.tabindex === 0
          if (selectable && selector.includes('button')) matches.push(child)
          visit(child)
        }
      }
      visit(this)
      return matches
    },
    getRootNode: () => globalThis.document,
  }
}

before(async () => {
  globalThis.Document = class Document {}
  globalThis.ShadowRoot = class ShadowRoot {}
  globalThis.document = {
    activeElement: node('button'),
    addEventListener(name, listener) {
      const listeners = documentListeners.get(name) || new Set()
      listeners.add(listener)
      documentListeners.set(name, listeners)
    },
    removeEventListener(name, listener) {
      documentListeners.get(name)?.delete(listener)
    },
  }

  vite = await createServer({
    server: { middlewareMode: true },
    appType: 'custom',
    logLevel: 'silent',
    optimizeDeps: { noDiscovery: true, include: [] },
    plugins: [{
      name: 'dialog-component-test',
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
          .replaceAll("from './ConfirmDialog.vue'", "from './ConfirmDialog.vue.component-test.js'")
          .replaceAll("from './BaseDialog.vue'", "from './BaseDialog.vue.component-test.js'")
        return compileScript(parse(source, { filename: path }).descriptor, {
          id: 'dialog-component-test',
          inlineTemplate: true,
        }).content
      },
    }],
  })

  dialog = await vite.ssrLoadModule('/src/composables/useDialog.js')
  toast = await vite.ssrLoadModule('/src/composables/useToast.js')
  AppDialogHost = (
    await vite.ssrLoadModule('/src/components/common/AppDialogHost.vue.component-test.js')
  ).default
  AppToast = (
    await vite.ssrLoadModule('/src/components/common/AppToast.vue.component-test.js')
  ).default

  renderer = vue.createRenderer({
    createElement: (type) => node(type),
    createText: (text) => node('#text', text),
    createComment: (text) => node('#comment', text),
    setText: (element, text) => { element.text = text },
    setElementText: (element, text) => {
      element.text = text
      element.children = []
    },
    patchProp: (element, key, oldValue, value) => {
      element.props[key] = value
      element[key] = value
    },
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
      element.isConnected = false
    },
    parentNode: (element) => element.parent,
    nextSibling: (element) => {
      const siblings = element.parent?.children || []
      return siblings[siblings.indexOf(element) + 1] || null
    },
  })
})

after(async () => {
  toast.clearToasts()
  if (dialog.activeDialog.value) dialog.cancelActiveDialog()
  if (vite) await vite.close()
  delete globalThis.Document
  delete globalThis.ShadowRoot
  delete globalThis.document
})

beforeEach(async () => {
  toast.clearToasts()
  if (dialog.activeDialog.value?.loading === false) dialog.cancelActiveDialog()
  await vue.nextTick()
  documentListeners.clear()
})

function mount(component) {
  const root = node('root')
  const app = renderer.createApp(component)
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

async function settled() {
  await new Promise((resolvePromise) => setImmediate(resolvePromise))
  await vue.nextTick()
}

test('confirmation dialog opens, exposes dialog semantics and closes on cancel', async () => {
  const opener = node('button')
  globalThis.document.activeElement = opener
  const { root, app } = mount(AppDialogHost)
  const result = dialog.confirmDialog({
    title: 'Xác nhận hủy sự kiện?',
    message: 'Thao tác này không thể hoàn tác.',
    variant: 'danger',
    confirmLabel: 'Xác nhận hủy',
    cancelLabel: 'Quay lại',
  })
  await settled()

  const dialogNode = find(root, (item) => item.props.role === 'dialog')
  assert.equal(dialogNode.props['aria-modal'], 'true')
  assert.ok(dialogNode.props['aria-labelledby'])
  assert.match(text(root), /Xác nhận hủy sự kiện/)
  assert.equal(button(root, 'Xác nhận hủy').props.class, 'button-danger')
  assert.equal(button(root, 'Quay lại').focused, true)

  await button(root, 'Quay lại').props.onClick()
  await settled()
  assert.equal(await result, false)
  assert.equal(find(root, (item) => item.props.role === 'dialog'), undefined)
  assert.equal(opener.focused, true)
  app.unmount()
})

test('warning confirmation runs once, remains open while loading and blocks Escape', async () => {
  let release
  let requests = 0
  const { root, app } = mount(AppDialogHost)
  const result = dialog.confirmDialog({
    title: 'Xác nhận check-in?',
    message: 'Vé sẽ được đánh dấu là đã sử dụng.',
    variant: 'warning',
    confirmLabel: 'Xác nhận check-in',
    onConfirm: async () => {
      requests++
      await new Promise((resolvePromise) => { release = resolvePromise })
    },
  })
  await settled()
  assert.equal(button(root, 'Xác nhận check-in').props.class, 'button-warning')
  const pending = button(root, 'Xác nhận check-in').props.onClick()
  button(root, 'Xác nhận check-in').props.onClick()
  await settled()
  assert.equal(requests, 1)
  assert.equal(button(root, 'Đang xử lý').props.disabled, true)

  for (const listener of documentListeners.get('keydown') || []) {
    listener({ key: 'Escape', preventDefault() {} })
  }
  await settled()
  assert.ok(find(root, (item) => item.props.role === 'dialog'))

  release()
  await pending
  assert.equal(await result, true)
  assert.equal(find(root, (item) => item.props.role === 'dialog'), undefined)
  app.unmount()
})

test('Escape cancels when idle and alert dialog has only one action', async () => {
  const { root, app } = mount(AppDialogHost)
  const result = dialog.alertDialog({
    title: 'Cảnh báo đăng xuất',
    message: 'Mã truy cập có thể vẫn còn hiệu lực.',
  })
  await settled()
  assert.equal(button(root, 'Đã hiểu').props.class, 'button-warning')
  assert.equal(button(root, 'Hủy'), undefined)

  for (const listener of documentListeners.get('keydown') || []) {
    listener({ key: 'Escape', preventDefault() {} })
  }
  await settled()
  assert.equal(await result, false)
  assert.equal(find(root, (item) => item.props.role === 'dialog'), undefined)
  app.unmount()
})

test('toast supports success, error, multiple messages, manual and automatic close', async () => {
  const { root, app } = mount(AppToast)
  toast.showToast('Đã lưu sự kiện.', { type: 'success', duration: 0 })
  toast.showToast('Không thể kết nối.', { type: 'error', duration: 0 })
  toast.showToast('Tự đóng sau.', { type: 'info', duration: 15 })
  await settled()

  assert.ok(find(root, (item) => item.props.role === 'status'))
  assert.match(text(root), /Thành công.*Đã lưu sự kiện/s)
  assert.match(text(root), /Lỗi.*Không thể kết nối/s)
  assert.ok(find(root, (item) => item.props.role === 'alert'))
  assert.equal(toast.toasts.value.length, 3)

  find(
    root,
    (item) => item.tagName === 'BUTTON' && item.props['aria-label'] === 'Đóng thông báo: Đã lưu sự kiện.',
  ).props.onClick()
  await settled()
  assert.equal(toast.toasts.value.length, 2)
  await new Promise((resolvePromise) => setTimeout(resolvePromise, 25))
  await settled()
  assert.equal(toast.toasts.value.length, 1)
  assert.match(text(root), /Không thể kết nối/)
  app.unmount()
})

test('frontend production source contains no native browser dialogs', async () => {
  const roots = ['src']
  const files = []
  async function collect(path) {
    for (const entry of await readdir(new URL(`../${path}`, import.meta.url), { withFileTypes: true })) {
      const next = `${path}/${entry.name}`
      if (entry.isDirectory()) await collect(next)
      else if (/\.(?:js|ts|vue)$/.test(entry.name)) files.push(new URL(`../${next}`, import.meta.url))
    }
  }
  for (const path of roots) await collect(path)
  for (const file of files) {
    const source = await readFile(file, 'utf8')
    assert.doesNotMatch(source, /\b(?:window\s*\.\s*)?(?:alert|confirm|prompt)\s*\(/, file.pathname)
  }
})
