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

test('the event list is the home page and the legacy URL redirects to it', async () => {
  await router.push('/')
  assert.equal(router.currentRoute.value.name, 'home')
  assert.equal(router.currentRoute.value.path, '/')
  assert.equal(router.currentRoute.value.redirectedFrom, undefined)

  await router.push('/events?keyword=music&page=2')
  assert.equal(router.currentRoute.value.name, 'home')
  assert.equal(router.currentRoute.value.fullPath, '/?keyword=music&page=2')
  assert.equal(router.currentRoute.value.redirectedFrom?.path, '/events')

  const homeRoute = router.getRoutes().find((route) => route.name === 'home')
  const legacyRoute = router.getRoutes().find((route) => route.name === 'events-legacy')
  assert.equal(homeRoute?.components.default != null, true)
  assert.equal(typeof legacyRoute?.redirect, 'function')
})

test('admin routes redirect guests and deny non-admin users', async () => {
  for (const path of ['/admin', '/admin/events', '/admin/payment-reviews', '/admin/payment-reviews/1', '/admin/payment-statistics', '/admin/check-in', '/admin/check-in/history', '/my-tickets', '/my-tickets/1']) {
    await router.push(path)
    assert.equal(router.currentRoute.value.name, 'login')
    assert.equal(router.currentRoute.value.query.redirect, path)
  }
  auth.token = 'test-token'
  auth.user = { id: 2, role: 'user' }
  await router.push('/admin/events')
  assert.equal(router.currentRoute.value.name, 'forbidden')
  await router.push('/admin/payment-reviews')
  assert.equal(router.currentRoute.value.name, 'forbidden')
  await router.push('/admin/payment-reviews/1')
  assert.equal(router.currentRoute.value.name, 'forbidden')
  await router.push('/admin/payment-statistics')
  assert.equal(router.currentRoute.value.name, 'forbidden')
  await router.push('/admin/check-in')
  assert.equal(router.currentRoute.value.name, 'forbidden')
  await router.push('/admin/check-in/history')
  assert.equal(router.currentRoute.value.name, 'forbidden')
  await router.push('/admin')
  assert.equal(router.currentRoute.value.name, 'forbidden')
})

test('authenticated users can access ticket list and detail routes', async () => {
  auth.token = 'test-token'
  auth.user = { id: 2, role: 'user' }

  await router.push('/my-tickets')
  assert.equal(router.currentRoute.value.name, 'my-tickets')
  assert.equal(router.currentRoute.value.meta.requiresAuth, true)

  await router.push('/my-tickets/4')
  assert.equal(router.currentRoute.value.name, 'ticket-detail')
  assert.equal(router.currentRoute.value.meta.requiresAuth, true)
})

test('verified admins can access the dashboard, events, scanner and check-in history', async () => {
  auth.user = { id: 1, role: 'admin' }
  await router.push('/admin')
  assert.equal(router.currentRoute.value.name, 'admin')
  await router.push('/admin/events')
  assert.equal(router.currentRoute.value.name, 'admin-events')
  assert.equal(router.currentRoute.value.meta.requiresAdmin, true)
  await router.push('/admin/payment-reviews')
  assert.equal(router.currentRoute.value.name, 'admin-payment-reviews')
  assert.equal(router.currentRoute.value.meta.requiresAdmin, true)
  await router.push('/admin/payment-reviews/12')
  assert.equal(router.currentRoute.value.name, 'admin-payment-review-detail')
  assert.equal(router.currentRoute.value.meta.requiresAdmin, true)
  await router.push('/admin/payment-statistics')
  assert.equal(router.currentRoute.value.name, 'admin-payment-statistics')
  assert.equal(router.currentRoute.value.meta.requiresAdmin, true)
  await router.push('/admin/check-in')
  assert.equal(router.currentRoute.value.name, 'admin-check-in')
  assert.equal(router.currentRoute.value.meta.requiresAdmin, true)
  await router.push('/admin/check-in/history')
  assert.equal(router.currentRoute.value.name, 'admin-check-in-history')
  assert.equal(router.currentRoute.value.meta.requiresAdmin, true)
})
