import axios from 'axios'

let accessToken = null
let authenticationFailureHandler = null

const api = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || '/api/v1',
  timeout: 15000,
  headers: {
    Accept: 'application/json',
  },
})

export function setApiAccessToken(token) {
  accessToken = typeof token === 'string' && token.trim() ? token : null
}

export function clearApiAccessToken() {
  accessToken = null
}

export function setAuthenticationFailureHandler(handler) {
  authenticationFailureHandler = handler
}

api.interceptors.request.use(
  (config) => {
    if (accessToken && config.auth !== false) {
      config.headers.Authorization = `Bearer ${accessToken}`
    }

    return config
  },
)

api.interceptors.response.use(
  (response) => response,
  (error) => {
    const responseData = error.response?.data

    error.apiStatus = error.response?.status ?? null
    error.apiCode = responseData?.code ?? null
    error.apiMessage = responseData?.message ?? error.message
    error.apiData = responseData?.data ?? null
    error.apiErrors = responseData?.errors ?? null

    if (
      error.apiStatus === 401 &&
      error.config?.requiresAuth &&
      accessToken &&
      error.config.headers?.Authorization === `Bearer ${accessToken}`
    ) {
      authenticationFailureHandler?.()
    }

    return Promise.reject(error)
  },
)

export default api
