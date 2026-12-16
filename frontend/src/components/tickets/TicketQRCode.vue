<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { createTicketQrDataUrl, ticketQrPayload } from '../../services/ticketQr'

const props = defineProps({
  ticket: { type: Object, required: true },
})

const dataUrl = ref('')
const loading = ref(false)
const payload = computed(() => ticketQrPayload(props.ticket))
let generation = 0

watch(payload, async (value) => {
  const currentGeneration = ++generation
  dataUrl.value = ''
  loading.value = false

  if (value === null) return

  loading.value = true
  try {
    const result = await createTicketQrDataUrl(props.ticket)
    if (currentGeneration !== generation) return
    dataUrl.value = result || ''
  } catch {
    if (currentGeneration === generation) {
      dataUrl.value = ''
    }
  } finally {
    if (currentGeneration === generation) loading.value = false
  }
}, { immediate: true })

onBeforeUnmount(() => {
  generation++
})
</script>

<template>
  <figure class="ticket-qr" :data-qr-payload="payload || undefined">
    <div class="qr-frame">
      <span v-if="loading" class="qr-message" role="status">Đang tạo mã QR…</span>
      <img
        v-else-if="dataUrl"
        :src="dataUrl"
        :alt="`Mã QR của vé ${payload}`"
        width="320"
        height="320"
      >
      <span v-else class="qr-message error" role="alert">
        {{ payload === null ? 'Mã vé không hợp lệ để tạo QR.' : 'Không thể tạo mã QR cho vé này.' }}
      </span>
    </div>
    <!-- <a
      v-if="dataUrl"
      class="button-secondary"
      :href="dataUrl"
      :download="`ticket-${ticket.id}-qr.png`"
    >
      Tải QR PNG
    </a> -->
  </figure>
</template>

<style scoped>
.ticket-qr {
  display: grid;
  justify-items: center;
  gap: var(--space-3);
  margin: 0;
}

.qr-frame {
  display: grid;
  place-items: center;
  width: min(100%, 264px);
  aspect-ratio: 1;
  padding: var(--space-3);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: #ffffff;
}

.qr-frame img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.qr-message {
  padding: var(--space-3);
  color: var(--color-text-muted);
  text-align: center;
}

.qr-message.error {
  color: var(--color-danger);
}

.ticket-qr .button-secondary {
  text-align: center;
}
</style>
