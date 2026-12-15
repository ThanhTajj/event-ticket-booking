import assert from 'node:assert/strict'
import test from 'node:test'
import { safeRedirect } from '../src/router/redirect.js'

const router = {
  resolve(path) {
    const pathname = path.split(/[?#]/, 1)[0]
    return {
      fullPath: path,
      matched: ['/my-bookings', '/events', '/login', '/auth-unavailable'].includes(pathname) ? [{}] : [],
      meta: { guestOnly: pathname === '/login' },
      name: pathname === '/auth-unavailable' ? 'auth-unavailable' : undefined,
    }
  },
}

test('preserves a valid route and query', () => {
  assert.equal(safeRedirect('/my-bookings?tab=upcoming#tickets', router), '/my-bookings?tab=upcoming#tickets')
})

test('rejects external, ambiguous, unknown and guest-only redirects', () => {
  for (const value of [
    'https://example.test', '//example.test', '/\\example.test', '/%5cexample.test',
    '/%2fexample.test', '/\nexample.test', '/missing', '/login', '/auth-unavailable', ['/', '//example.test'],
  ]) {
    assert.equal(safeRedirect(value, router), '/')
  }
})

test('allows returning to a guest route when retrying initialization', () => {
  assert.equal(safeRedirect('/login', router, { allowGuest: true }), '/login')
  assert.equal(safeRedirect('//example.test', router, { allowGuest: true }), '/')
})
