<script setup>
import BaseDialog from './BaseDialog.vue'

const props = defineProps({
  title: { type: String, required: true },
  message: { type: String, required: true },
  confirmLabel: { type: String, default: 'Xác nhận' },
  cancelLabel: { type: String, default: 'Quay lại' },
  loadingLabel: { type: String, default: 'Đang xử lý…' },
  variant: {
    type: String,
    default: 'default',
    validator: (value) => ['default', 'warning', 'danger'].includes(value),
  },
  loading: { type: Boolean, default: false },
  error: { type: String, default: '' },
  showCancel: { type: Boolean, default: true },
  closeOnOverlay: { type: Boolean, default: true },
})
const emit = defineEmits(['confirm', 'cancel'])

function cancel() {
  if (!props.loading) emit('cancel')
}
</script>

<template>
  <BaseDialog
    :title="title"
    :description="message"
    :closable="!loading"
    :close-on-overlay="closeOnOverlay && !loading"
    @close="cancel"
  >
    <p v-if="error" class="dialog-error" role="alert">{{ error }}</p>
    <div class="dialog-actions">
      <button
        v-if="showCancel"
        type="button"
        class="button-secondary"
        :disabled="loading"
        data-autofocus
        @click="cancel"
      >
        {{ cancelLabel }}
      </button>
      <button
        type="button"
        :class="`button-${variant}`"
        :disabled="loading"
        :aria-busy="loading"
        @click="emit('confirm')"
      >
        {{ loading ? loadingLabel : confirmLabel }}
      </button>
    </div>
  </BaseDialog>
</template>

<style scoped>
.dialog-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--space-3);
  margin-top: var(--space-6);
}
.dialog-error {
  margin-top: var(--space-4);
  color: var(--color-danger);
  font-weight: 650;
}
@media (max-width: 480px) {
  .dialog-actions { flex-direction: column-reverse; }
  .dialog-actions button { width: 100%; }
}
</style>
