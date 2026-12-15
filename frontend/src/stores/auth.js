import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import * as authService from '../services/authService'
import { clearApiAccessToken, setApiAccessToken, setAuthenticationFailureHandler } from '../services/api'

const TOKEN_KEY = 'event-booking-token'

export const useAuthStore = defineStore('auth', () => {
  const user = ref(null)
  const token = ref(null)
  const isInitializing = ref(false)
  const isAuthenticated = computed(() => Boolean(token.value && user.value))
  const isAdmin = computed(() => isAuthenticated.value && user.value.role === 'admin')
  let initialization
  let onInvalidSession

  function clearAuth() {
    sessionStorage.removeItem(TOKEN_KEY)
    token.value = null
    user.value = null
    clearApiAccessToken()
  }

  setAuthenticationFailureHandler(() => {
    clearAuth()
    onInvalidSession?.()
  })

  function setInvalidSessionHandler(handler) {
    onInvalidSession = handler
  }

  async function login(credentials) {
    const response = await authService.login(credentials)
    const data = response.data
    if (typeof data?.token !== 'string' || !data.token.trim() || data.token_type !== 'Bearer') {
      throw new Error('Phản hồi đăng nhập không hợp lệ.')
    }

    clearAuth()
    sessionStorage.setItem(TOKEN_KEY, data.token)
    setApiAccessToken(data.token)

    initialization = null
    try {
      await initialize()
      if (!isAuthenticated.value) {
        const error = new Error('Không thể xác minh thông tin tài khoản.')
        error.apiStatus = 401
        throw error
      }
    } catch (error) {
      if (error.apiStatus !== 401) error.authVerificationError = true
      throw error
    }
  }

  async function register(credentials) {
    return authService.register(credentials)
  }

  async function fetchMe() {
    const response = await authService.getMe()
    const profile = response.data?.user
    if (
      !profile ||
      typeof profile !== 'object' ||
      !['admin', 'user'].includes(profile.role)
    ) {
      const error = new Error('Phản hồi thông tin tài khoản không hợp lệ.')
      error.apiCode = 'INVALID_PROFILE'
      throw error
    }
    user.value = profile
    return user.value
  }

  function initialize() {
    if (!initialization) {
      initialization = (async () => {
        isInitializing.value = true
        try {
          token.value = sessionStorage.getItem(TOKEN_KEY)
          setApiAccessToken(token.value)
          if (token.value) await fetchMe()
        } catch (error) {
          if (error.apiStatus === 401 || error.apiStatus === 403 || error.apiCode === 'INVALID_PROFILE') {
            clearAuth()
          } else {
            throw error
          }
        } finally {
          isInitializing.value = false
        }
      })().catch((error) => {
        initialization = null
        throw error
      })
    }
    return initialization
  }

  async function logout() {
    let serverRevoked = false
    try {
      await authService.logout()
      serverRevoked = true
    } catch {
      serverRevoked = false
    } finally {
      clearAuth()
    }
    return serverRevoked
  }

  return {
    user, token, isAuthenticated, isAdmin, isInitializing,
    login, register, fetchMe, logout, clearAuth, initialize, setInvalidSessionHandler,
  }
})
