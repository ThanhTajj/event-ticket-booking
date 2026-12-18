<script setup>
import { computed } from 'vue'
import { formatStatus } from '../../services/display'
import { formatBookingDate } from '../../services/bookingService'
import { ticketQrPayload } from '../../services/ticketQr'
import TicketQRCode from './TicketQRCode.vue'

const props = defineProps({
  ticket: { type: Object, required: true },
})

const ticketTypeName = computed(() => {
  const t = props.ticket || {}
  return (
    t.ticket_type_name ||
    t.ticketTypeName ||
    t.ticket_type?.name ||
    t.type_name ||
    'Chưa xác định loại vé'
  )
})

const ticketCode = computed(() => ticketQrPayload(props.ticket) || 'Mã vé không khả dụng')
</script>

<template>
  <article class="ticket-card" :data-ticket-id="ticket.id">
    <div class="ticket-info">
      <p class="eyebrow">Vé #{{ ticket.id }}</p>

      <div class="ticket-type">
        {{ ticketTypeName }}
      </div>

      <p class="ticket-code">{{ ticketCode }}</p>

      <dl>
        <div>
          <dt>Trạng thái</dt>
          <dd>{{ formatStatus(ticket.status) }}</dd>
        </div>
        <div>
          <dt>Phát hành lúc</dt>
          <dd>{{ formatBookingDate(ticket.issued_at) }}</dd>
        </div>
      </dl>
    </div>

    <TicketQRCode :ticket="ticket" />
  </article>
</template>

<style scoped>
.ticket-card {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(220px, 280px);
  align-items: center;
  gap: var(--space-6);
  padding: var(--space-5);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-background);
  padding: 20px;
}

.ticket-info {
  display: grid;
  gap: var(--space-3);
  min-width: 0;
}

.ticket-type {
  font-weight: 700;
}

.ticket-code {
  font-family: ui-monospace, monospace;
  font-weight: 800;
  overflow-wrap: anywhere;
}

dl {
  display: grid;
  gap: var(--space-2);
  margin: 0;
}

dl > div {
  display: grid;
  grid-template-columns: minmax(90px, auto) 1fr;
  gap: var(--space-2);
}

dt {
  color: var(--color-text-muted);
}

dd {
  margin: 0;
  font-weight: 700;
}

@media (max-width: 640px) {
  .ticket-card {
    grid-template-columns: 1fr;
  }
}
</style>