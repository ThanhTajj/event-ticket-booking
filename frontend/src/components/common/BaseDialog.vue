<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue'

const props = defineProps({
  title: { type: String, required: true },
  description: { type: String, default: '' },
  closable: { type: Boolean, default: true },
  closeOnOverlay: { type: Boolean, default: true },
})
const emit = defineEmits(['close'])
const panel = ref(null)
const titleId = `${useId()}-title`
const descriptionId = `${useId()}-description`
let previouslyFocused = null

function focusableElements() {
  return [...(panel.value?.querySelectorAll(
    'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
  ) || [])]
}

function focusDialog() {
  const elements = focusableElements()
  ;(elements.find((element) => element.hasAttribute('data-autofocus')) || elements[0] || panel.value)?.focus()
}

function close() {
  if (props.closable) emit('close')
}

function handleKeydown(event) {
  if (event.key === 'Escape') {
    event.preventDefault()
    close()
    return
  }
  if (event.key !== 'Tab') return

  const elements = focusableElements()
  if (!elements.length) {
    event.preventDefault()
    panel.value?.focus()
    return
  }

  const first = elements[0]
  const last = elements[elements.length - 1]
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault()
    first.focus()
  }
}

function handleOverlayClick() {
  if (props.closeOnOverlay) close()
}

onMounted(async () => {
  previouslyFocused = document.activeElement
  document.addEventListener('keydown', handleKeydown)
  await nextTick()
  focusDialog()
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', handleKeydown)
  if (previouslyFocused?.isConnected !== false && typeof previouslyFocused?.focus === 'function') {
    previouslyFocused.focus()
  }
})
</script>

<template>
  <div class="dialog-backdrop" @mousedown.self="handleOverlayClick">
    <section
      ref="panel"
      class="dialog-panel"
      role="dialog"
      aria-modal="true"
      :aria-labelledby="titleId"
      :aria-describedby="description ? descriptionId : undefined"
      tabindex="-1"
    >
      <header class="dialog-header">
        <h2 :id="titleId">{{ title }}</h2>
      </header>
      <div v-if="description" :id="descriptionId" class="dialog-content">{{ description }}</div>
      <slot />
    </section>
  </div>
</template>

<style scoped>
.dialog-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1000;
  display: grid;
  place-items: center;
  padding: var(--space-4);
  background: rgba(15, 23, 42, 0.6);
  animation: dialog-fade-in 160ms ease-out;
}
.dialog-panel {
  width: min(100%, 520px);
  max-height: calc(100dvh - 2 * var(--space-4));
  overflow: auto;
  padding: var(--space-6);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
  box-shadow: 0 24px 60px rgba(15, 23, 42, 0.24);
  animation: dialog-enter 180ms ease-out;
}
.dialog-header h2 {
  margin: 0;
  font-size: 1.25rem;
}
.dialog-content {
  margin-top: var(--space-3);
  color: var(--color-text-muted);
  line-height: 1.6;
  white-space: pre-wrap;
}
@keyframes dialog-fade-in {
  from { opacity: 0; }
}
@keyframes dialog-enter {
  from { opacity: 0; transform: translateY(10px) scale(0.985); }
}
@media (max-width: 480px) {
  .dialog-panel { padding: var(--space-4); }
}
@media (prefers-reduced-motion: reduce) {
  .dialog-backdrop, .dialog-panel { animation: none; }
}
</style>
