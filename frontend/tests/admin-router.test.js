import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { createPinia, setActivePinia } from 'pinia'
import { createServer } from 'vite'

let vite, router, auth

before(async () => {
  vite = await createServer({
    server: { middlewareMode: true }, appType: 'custom', logLevel: 'silent',
    optimizeDeps: { noDiscovery: true, include: [] },
  })
  const location = { protocol: 'http:', host: 'localhost', origin: 'http://localhost', pathname: '/', search: '', hash: '' }
  const history = {
    state: null,
    replaceState(state) { this.state = state },
    pushState(state) { this.state = state },
    go() {},
  }
  globalThis.window = { location, history, addEventListener() {}, removeEventListener() {}, scrollTo() {} }
  globalThis.history = history
  globalThis.location = location
  globalThis.document = { title: '', documentElement: { style: {} }, querySelector() { return null } }
  globalThis.sessionStorage = { getItem() { return null }, removeItem() {}, setItem() {} }
  router = (await vite.ssrLoadModule('/src/router/index.js')).default
  const { useAuthStore } = await vite.ssrLoadModule('/src/stores/auth.js')
  setActivePinia(createPinia())
  auth = useAuthStore()
  auth.initialize = async () => {}
})

after(async () => {
  if (vite) await vite.close()
  delete globalThis.window
  delete globalThis.history
  delete globalThis.location
  delete globalThis.document
  delete globalThis.sessionStorage
})

test('admin routes redirect guests and deny non-admin users', async () => {
  for (const path of ['/admin', '/admin/events']) {
    await router.push(path)
    assert.equal(router.currentRoute.value.name, 'login')
    assert.equal(router.currentRoute.value.query.redirect, path)
  }
  auth.token = 'test-token'
  auth.user = { id: 2, role: 'user' }
  await router.push('/admin/events')
  assert.equal(router.currentRoute.value.name, 'forbidden')
  await router.push('/admin')
  assert.equal(router.currentRoute.value.name, 'forbidden')
})

test('verified admins can access the dashboard and events page', async () => {
  auth.user = { id: 1, role: 'admin' }
  await router.push('/admin')
  assert.equal(router.currentRoute.value.name, 'admin')
  await router.push('/admin/events')
  assert.equal(router.currentRoute.value.name, 'admin-events')
  assert.equal(router.currentRoute.value.meta.requiresAdmin, true)
})
