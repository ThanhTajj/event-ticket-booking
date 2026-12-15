<script setup>
defineProps({
  message: { type: String, default: 'Đã xảy ra lỗi. Vui lòng thử lại.' },
  title: { type: String, default: 'Không thể tải sự kiện' },
})

defineEmits(['retry'])
</script>

<template>
  <div class="state-box" role="alert">
    <h2>{{ title }}</h2>
    <p>{{ message }}</p>
    <button type="button" @click="$emit('retry')">Thử lại</button>
  </div>
</template>

<style scoped>
.state-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-3);
  padding: var(--space-12) var(--space-4);
  text-align: center;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

h2 {
  color: var(--color-danger);
  font-size: 1.125rem;
}

p {
  color: var(--color-text-muted);
  overflow-wrap: anywhere;
}
</style>
