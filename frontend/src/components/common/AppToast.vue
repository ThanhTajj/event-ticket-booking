<script setup>
import { useToast } from '../../composables/useToast'

const toast = useToast()
const labels = {
  success: 'Thành công',
  error: 'Lỗi',
  warning: 'Cảnh báo',
  info: 'Thông tin',
}
</script>

<template>
  <div class="toast-region" aria-label="Thông báo">
    <div
      v-for="item in toast.toasts.value"
      :key="item.id"
      class="toast-item"
      :class="`toast-${item.type}`"
      :role="item.type === 'error' ? 'alert' : 'status'"
      aria-atomic="true"
    >
      <div>
        <strong>{{ labels[item.type] }}</strong>
        <p>{{ item.message }}</p>
      </div>
      <button type="button" class="toast-close" :aria-label="`Đóng thông báo: ${item.message}`" @click="toast.dismiss(item.id)">
        ×
      </button>
    </div>
  </div>
</template>

<style scoped>
.toast-region {
  position: fixed;
  right: var(--space-4);
  bottom: var(--space-4);
  z-index: 1100;
  display: grid;
  gap: var(--space-3);
  width: min(400px, calc(100% - 2 * var(--space-4)));
  pointer-events: none;
}
.toast-item {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-3);
  padding: var(--space-4);
  border: 1px solid var(--color-border);
  border-left-width: 4px;
  border-radius: var(--radius-sm);
  color: var(--color-text);
  background: var(--color-surface);
  box-shadow: 0 12px 30px rgba(15, 23, 42, 0.18);
  pointer-events: auto;
  animation: toast-enter 160ms ease-out;
}
.toast-item p { margin: var(--space-1) 0 0; }
.toast-success { border-left-color: #16a34a; }
.toast-error { border-left-color: var(--color-danger); }
.toast-warning { border-left-color: #d97706; }
.toast-info { border-left-color: var(--color-primary); }
.toast-close {
  min-width: 36px;
  min-height: 36px;
  padding: 0;
  border-color: transparent;
  color: var(--color-text-muted);
  background: transparent;
  font-size: 1.5rem;
}
.toast-close:hover {
  color: var(--color-text);
  background: rgba(100, 116, 139, 0.1);
  border-color: transparent;
}
@keyframes toast-enter {
  from { opacity: 0; transform: translateY(8px); }
}
@media (max-width: 480px) {
  .toast-region { right: var(--space-2); bottom: var(--space-2); width: calc(100% - 2 * var(--space-2)); }
}
@media (prefers-reduced-motion: reduce) {
  .toast-item { animation: none; }
}
</style>
