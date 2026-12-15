import { defineStore } from 'pinia'
import { ref } from 'vue'

export const useUiStore = defineStore('ui', () => {
  const isLoading = ref(false)
  const error = ref(null)

  function setLoading(value) {
    isLoading.value = value
  }

  function setError(value) {
    error.value = value
  }

  function clearError() {
    error.value = null
  }

  return {
    isLoading,
    error,
    setLoading,
    setError,
    clearError,
  }
})
