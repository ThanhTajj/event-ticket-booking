<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'
import { fetchTickets, ticketError } from '../services/ticketService'
import { formatStatus } from '../services/display'
import { formatBookingDate } from '../services/bookingService'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import EmptyState from '../components/common/EmptyState.vue'
import TicketCard from '../components/tickets/TicketCard.vue'
import PaginationControls from '../components/common/PaginationControls.js'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const tickets = ref([])
const pagination = ref(null)
const page = ref(Math.max(1, parseInt(route?.query?.page, 10) || 1))
const loading = ref(false)
const errorMessage = ref('')
let controller

async function load() {
  controller?.abort()
  const current = new AbortController()
  controller = current
  loading.value = true
  errorMessage.value = ''
  tickets.value = []

  try {
    const data = await fetchTickets(page.value, current.signal)
    if (controller !== current) return
    if (page.value > data.pagination.last_page) {
      page.value = Math.max(1, data.pagination.last_page)
      syncUrl()
      return load()
    }
    tickets.value = data.tickets
    pagination.value = data.pagination
  } catch (error) {
    if (controller !== current || error.code === 'ERR_CANCELED') return
    tickets.value = []
    pagination.value = null
    errorMessage.value = ticketError(error)
  } finally {
    if (controller === current) loading.value = false
  }
}

function goToPage(next) {
  if (loading.value || !pagination.value || next < 1 || next > pagination.value.last_page) return
  page.value = next
  syncUrl()
  load()
}

function syncUrl() {
  if (!router) return
  const query = { ...route.query }
  if (page.value > 1) query.page = String(page.value)
  else delete query.page
  router.replace({ query })
}

watch(() => auth.user?.id, (userId) => {
  tickets.value = []
  pagination.value = null
  page.value = Math.max(1, parseInt(route?.query?.page, 10) || 1)
  errorMessage.value = ''
  if (userId == null) {
    controller?.abort()
    loading.value = false
    return
  }
  load()
}, { immediate: true })

if (router) onBeforeRouteUpdate((to) => {
  const nextPage = Math.max(1, parseInt(to.query.page, 10) || 1)
  if (nextPage === page.value || auth.user?.id == null) return
  page.value = nextPage
  load()
})

onBeforeUnmount(() => {
  controller?.abort()
  controller = null
})
</script>

<template>
  <section class="tickets-page" aria-labelledby="tickets-title">
    <h1 id="tickets-title">Vé của tôi</h1>
    <LoadingState v-if="loading" message="Đang tải vé…" />
    <ErrorState
      v-else-if="errorMessage"
      title="Không thể tải vé"
      :message="errorMessage"
      @retry="load"
    />
    <EmptyState
      v-else-if="!tickets.length"
      title="Bạn chưa có vé nào"
      description="Các vé đã được phát hành sau khi đơn đặt vé được xác nhận sẽ xuất hiện tại đây."
    />
    <template v-else>
      <div class="ticket-list">
        <section v-for="ticket in tickets" :key="ticket.id" class="ticket-entry">
          <div class="ticket-heading">
            <div>
              <h2>{{ ticket.event.name }}</h2>
              <p>{{ ticket.ticket_type.name }} · {{ ticket.event.location }}</p>
              <p>{{ formatBookingDate(ticket.event.start_at) }}</p>
            </div>
            <RouterLink
              class="button-secondary"
              :to="{ name: 'ticket-detail', params: { id: ticket.id } }"
            >
              Xem chi tiết
            </RouterLink>
          </div>
          <p class="booking-reference">
            Đơn {{ ticket.booking.code }} · {{ formatStatus(ticket.booking.status) }}
          </p>
          <TicketCard :ticket="ticket" />
        </section>
      </div>
      <PaginationControls
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        :from="pagination.from"
        :to="pagination.to"
        :loading="loading"
        noun="vé"
        @change="goToPage"
      />
    </template>
  </section>
</template>

<style scoped>
.tickets-page { display: grid; gap: var(--space-4); }
.ticket-list { display: grid; gap: var(--space-6); }
.ticket-entry { display: grid; gap: var(--space-3); padding: var(--space-5); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); padding: 20px}
.ticket-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: var(--space-4); }
.ticket-heading > div { display: grid; gap: var(--space-1); }
.ticket-heading p, .booking-reference { color: var(--color-text-muted); }
.booking-reference { font-size: 0.9rem; }

@media (max-width: 640px) {
  .ticket-heading { flex-direction: column; }
  .ticket-heading .button-secondary { width: 100%; text-align: center; }
}
</style>
