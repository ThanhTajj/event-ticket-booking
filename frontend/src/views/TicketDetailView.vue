<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { fetchTicket, ticketError } from '../services/ticketService'
import { formatBookingDate } from '../services/bookingService'
import { formatStatus } from '../services/display'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import EmptyState from '../components/common/EmptyState.vue'
import TicketCard from '../components/tickets/TicketCard.vue'

const route = useRoute()
const auth = useAuthStore()
const ticket = ref(null)
const loading = ref(false)
const errorMessage = ref('')
const notFound = ref(false)
let controller
let generation = 0

async function load() {
  controller?.abort()
  const current = new AbortController()
  controller = current
  loading.value = true
  errorMessage.value = ''
  notFound.value = false

  try {
    const result = await fetchTicket(route.params.id, current.signal)
    if (controller === current) ticket.value = result
  } catch (error) {
    if (controller !== current || error.code === 'ERR_CANCELED') return
    ticket.value = null
    if (error.apiStatus === 404) notFound.value = true
    else errorMessage.value = ticketError(error)
  } finally {
    if (controller === current) loading.value = false
  }
}

watch(() => [route.params.id, auth.user?.id], ([id, userId]) => {
  generation++
  ticket.value = null
  errorMessage.value = ''
  notFound.value = false
  if (typeof id === 'string' && userId != null) load()
}, { immediate: true })

onBeforeUnmount(() => {
  generation++
  controller?.abort()
  controller = null
})
</script>

<template>
  <section class="detail" aria-label="Chi tiết vé">
    <RouterLink :to="{ name: 'my-tickets' }">← Vé của tôi</RouterLink>
    <LoadingState v-if="loading" message="Đang tải chi tiết vé…" />
    <EmptyState
      v-else-if="notFound"
      title="Không tìm thấy vé"
      description="Vé không tồn tại hoặc không thuộc tài khoản hiện tại."
    />
    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải vé"
      :message="errorMessage"
      @retry="load"
    />
    <article v-else-if="ticket" class="ticket-detail">
      <div class="event-summary">
        <p class="eyebrow">Vé tham dự</p>
        <h1>{{ ticket.event.name }}</h1>
        <p>{{ ticket.ticket_type.name }} · {{ ticket.event.location }}</p>
        <p>{{ formatBookingDate(ticket.event.start_at) }}</p>
        <p>Đơn {{ ticket.booking.code }} · {{ formatStatus(ticket.booking.status) }}</p>
      </div>
      <TicketCard :ticket="ticket" />
    </article>
  </section>
</template>

<style scoped>
.detail { display: grid; gap: var(--space-4); }
.detail > a { color: var(--color-primary); }
.ticket-detail { display: grid; gap: var(--space-5); }
.event-summary { display: grid; gap: var(--space-2); padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); }
.event-summary p:not(.eyebrow) { color: var(--color-text-muted); }
</style>
