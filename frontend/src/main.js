import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router from './router'
import { useAuthStore } from './stores/auth'
import './assets/styles/main.css'

const app = createApp(App)

const pinia = createPinia()
app.use(pinia)
const auth = useAuthStore(pinia)
auth.setInvalidSessionHandler(() => {
  const route = router.currentRoute.value
  if (route.meta.requiresAuth || route.meta.requiresAdmin) {
    router.replace({ name: 'login', query: { redirect: route.fullPath } })
  }
})
app.use(router)
app.mount('#app')
