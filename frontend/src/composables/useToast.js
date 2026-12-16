import { readonly, shallowRef } from 'vue'

const toasts = shallowRef([])
const timers = new Map()
let toastId = 0

const allowedTypes = new Set(['success', 'error', 'warning', 'info'])

export function dismissToast(id) {
  const timer = timers.get(id)
  if (timer !== undefined) clearTimeout(timer)
  timers.delete(id)
  toasts.value = toasts.value.filter((toast) => toast.id !== id)
}

export function clearToasts() {
  for (const timer of timers.values()) clearTimeout(timer)
  timers.clear()
  toasts.value = []
}

export function showToast(message, options = {}) {
  const text = String(message || '').trim()
  if (!text) return null

  const id = ++toastId
  const type = allowedTypes.has(options.type) ? options.type : 'info'
  const duration = options.duration ?? (type === 'error' ? 8000 : 5000)
  toasts.value = [...toasts.value, { id, message: text, type }]

  if (duration > 0) {
    timers.set(id, setTimeout(() => dismissToast(id), duration))
  }

  return id
}

export function useToast() {
  return {
    toasts: readonly(toasts),
    show: showToast,
    success: (message, options) => showToast(message, { ...options, type: 'success' }),
    error: (message, options) => showToast(message, { ...options, type: 'error' }),
    warning: (message, options) => showToast(message, { ...options, type: 'warning' }),
    info: (message, options) => showToast(message, { ...options, type: 'info' }),
    dismiss: dismissToast,
    clear: clearToasts,
  }
}

export { toasts }
