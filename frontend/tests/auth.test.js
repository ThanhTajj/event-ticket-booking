import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { createServer } from 'vite'

const storage = new Map()
const requests = []
let vite
let api
let createPinia
let setActivePinia
let useAuthStore
let fetchEvents

globalThis.sessionStorage = {
  getItem(key) {
    return storage.get(key) ?? null
  },
  setItem(key, value) {
    storage.set(key, String(value))
  },
  removeItem(key) {
    storage.delete(key)
  },
}

before(async () => {
  vite = await createServer({
    server: { host: '127.0.0.1', port: 0 },
    appType: 'custom',
    logLevel: 'silent',
  })
  await vite.listen()

  const pinia = await vite.ssrLoadModule('pinia')
  const authModule = await vite.ssrLoadModule('/src/stores/auth.js')
  const apiModule = await vite.ssrLoadModule('/src/services/api.js')
  const eventModule = await vite.ssrLoadModule('/src/services/eventService.js')

  createPinia = pinia.createPinia
  setActivePinia = pinia.setActivePinia
  useAuthStore = authModule.useAuthStore
  api = apiModule.default
  fetchEvents = eventModule.fetchEvents
})

after(async () => {
  if (vite) await vite.close()
})

function installAdapter(handler) {
  requests.length = 0
  api.defaults.adapter = async (config) => {
    requests.push({
      url: config.url,
      method: config.method,
      authorization: config.headers.get('Authorization'),
    })

    const result = await handler(config)
    if (result.networkError) {
      const error = new Error(result.networkError)
      error.config = config
      throw error
    }

    const response = {
      data: result.data ?? {},
      status: result.status ?? 200,
      statusText: '',
      headers: {},
      config,
      request: {},
    }
    if (response.status >= 400) {
      const error = new Error(`Request failed with status code ${response.status}`)
      error.config = config
      error.response = response
      throw error
    }
    return response
  }
}

function makeStore() {
  storage.clear()
  setActivePinia(createPinia())
  return useAuthStore()
}

function loginResponse() {
  return {
    data: {
      success: true,
      data: {
        token: 'test-token',
        token_type: 'Bearer',
        user: { id: 1, name: 'Login User', role: 'admin' },
      },
    },
  }
}

function profileResponse(role = 'admin') {
  return {
    data: {
      success: true,
      data: {
        user: { id: 1, name: 'Verified User', email: 'user@example.test', role },
      },
    },
  }
}

function successfulAuthHandler(config) {
  if (config.url === '/auth/login') return loginResponse()
  if (config.url === '/me') return profileResponse()
  return { data: { success: true, data: {} } }
}

async function assertLocallyLoggedOut(auth) {
  assert.equal(auth.token, null)
  assert.equal(auth.user, null)
  assert.equal(auth.isAuthenticated, false)
  assert.equal(auth.isAdmin, false)
  assert.equal(storage.has('event-booking-token'), false)

  await api.get('/auth-test-token-check')
  assert.equal(requests.at(-1).authorization, undefined)
}

test('login uses the authenticated /me profile instead of the login role', async () => {
  const auth = makeStore()
  installAdapter((config) => {
    if (config.url === '/auth/login') return loginResponse()
    if (config.url === '/me') return profileResponse('user')
    return { data: {} }
  })

  await auth.login({ email: 'user@example.test', password: 'password' })

  assert.equal(auth.isAuthenticated, true)
  assert.equal(auth.isAdmin, false)
  assert.equal(auth.user.role, 'user')
  assert.equal(requests.filter(({ url }) => url === '/me').length, 1)
  assert.equal(requests[0].authorization, undefined)

  await auth.register({ name: 'New User', email: 'new@example.test', password: 'password' })
  assert.equal(requests.at(-1).url, '/auth/register')
  assert.equal(requests.at(-1).authorization, undefined)
})

test('login does not authenticate when /me is forbidden or returns an unknown role', async (t) => {
  for (const profile of [
    { status: 403, data: { message: 'Forbidden.' } },
    profileResponse('moderator'),
  ]) {
    await t.test(profile.status === 403 ? '403 profile' : 'unknown role', async () => {
      const auth = makeStore()
      installAdapter((config) => {
        if (config.url === '/auth/login') return loginResponse()
        if (config.url === '/me') return profile
        return { data: {} }
      })

      await assert.rejects(auth.login({ email: 'user@example.test', password: 'password' }))
      await assertLocallyLoggedOut(auth)
    })
  }
})

test('a temporary /me failure blocks auth and can be retried', async () => {
  const auth = makeStore()
  let profileAttempts = 0
  installAdapter((config) => {
    if (config.url === '/auth/login') return loginResponse()
    if (config.url === '/me' && profileAttempts++ === 0) {
      return { status: 503, data: { message: 'Unavailable.' } }
    }
    return profileResponse()
  })

  await assert.rejects(
    auth.login({ email: 'user@example.test', password: 'password' }),
    (error) => error.authVerificationError === true,
  )
  assert.equal(auth.isAuthenticated, false)
  assert.equal(auth.isAdmin, false)
  assert.equal(storage.get('event-booking-token'), 'test-token')

  await auth.initialize()
  assert.equal(auth.isAuthenticated, true)
  assert.equal(auth.isAdmin, true)
  assert.equal(profileAttempts, 2)
})

test('concurrent initialization shares one /me request', async () => {
  const auth = makeStore()
  storage.set('event-booking-token', 'test-token')
  let finishProfile
  installAdapter(() => new Promise((resolve) => {
    finishProfile = resolve
  }))

  const first = auth.initialize()
  const second = auth.initialize()
  await new Promise((resolve) => setImmediate(resolve))
  assert.equal(requests.filter(({ url }) => url === '/me').length, 1)

  finishProfile(profileResponse())
  await Promise.all([first, second])
  assert.equal(auth.isAdmin, true)
})

test('public event 401 neither sends nor clears the active bearer token', async () => {
  const auth = makeStore()
  installAdapter((config) => {
    if (config.url === '/auth/login') return loginResponse()
    if (config.url === '/me') return profileResponse()
    if (config.url === '/events') return { status: 401, data: { message: 'Unauthorized.' } }
    return { data: {} }
  })
  await auth.login({ email: 'user@example.test', password: 'password' })

  await assert.rejects(fetchEvents())

  assert.equal(requests.at(-1).authorization, undefined)
  assert.equal(auth.isAuthenticated, true)
  assert.equal(auth.isAdmin, true)
})

test('protected 401 clears the active session', async () => {
  const auth = makeStore()
  let profileAttempts = 0
  installAdapter((config) => {
    if (config.url === '/auth/login') return loginResponse()
    if (config.url === '/me' && profileAttempts++ === 0) return profileResponse()
    if (config.url === '/me') return { status: 401, data: { message: 'Unauthenticated.' } }
    return { data: {} }
  })
  await auth.login({ email: 'user@example.test', password: 'password' })

  await assert.rejects(auth.fetchMe())
  await assertLocallyLoggedOut(auth)
})

test('logout success clears local state and reports server revocation', async () => {
  const auth = makeStore()
  installAdapter(successfulAuthHandler)
  await auth.login({ email: 'user@example.test', password: 'password' })

  assert.equal(await auth.logout(), true)
  await assertLocallyLoggedOut(auth)
})

test('logout 500 clears local state and reports revocation as unconfirmed', async () => {
  const auth = makeStore()
  installAdapter(successfulAuthHandler)
  await auth.login({ email: 'user@example.test', password: 'password' })
  installAdapter((config) => {
    if (config.url === '/auth/logout') return { status: 500, data: { message: 'Server error.' } }
    return { data: {} }
  })

  assert.equal(await auth.logout(), false)
  await assertLocallyLoggedOut(auth)
})

test('logout network failure clears local state and reports revocation as unconfirmed', async () => {
  const auth = makeStore()
  installAdapter(successfulAuthHandler)
  await auth.login({ email: 'user@example.test', password: 'password' })
  installAdapter((config) => {
    if (config.url === '/auth/logout') return { networkError: 'Network Error' }
    return { data: {} }
  })

  assert.equal(await auth.logout(), false)
  await assertLocallyLoggedOut(auth)
})

test('Vite development fallback proxies /api to the backend', async () => {
  const port = vite.httpServer.address().port
  const response = await fetch(`http://127.0.0.1:${port}/api/v1/me`, {
    headers: { Accept: 'application/json' },
  })

  assert.equal(response.status, 401)
  assert.match(response.headers.get('content-type'), /application\/json/)
})
