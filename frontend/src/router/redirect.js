export function safeRedirect(value, router, { allowGuest = false } = {}) {
  if (typeof value !== 'string' || !value.startsWith('/') || value.startsWith('//')) return '/'
  const path = value.split(/[?#]/, 1)[0]
  if (/[\\\x00-\x1f\x7f]/.test(value) || /%(?:2f|5c|0[0-9a-f]|1[0-9a-f]|7f)/i.test(path)) return '/'
  const route = router.resolve(value)
  if (!route.matched.length || (!allowGuest && route.meta.guestOnly) || route.name === 'auth-unavailable') return '/'
  return route.fullPath
}
