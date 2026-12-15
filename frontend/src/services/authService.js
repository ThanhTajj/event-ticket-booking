import api from './api'

export async function register({ name, email, password }) {
  const response = await api.post('/auth/register', { name, email, password }, { auth: false })
  return response.data
}

export async function login({ email, password }) {
  const response = await api.post('/auth/login', { email, password }, { auth: false })
  return response.data
}

export async function logout() {
  const response = await api.post('/auth/logout', null, { requiresAuth: true })
  return response.data
}

export async function getMe() {
  const response = await api.get('/me', { requiresAuth: true })
  return response.data
}
