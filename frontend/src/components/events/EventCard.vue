<script setup>
import { computed, ref, watch } from 'vue'
import { resolveEventImageUrl } from '../../services/eventService'

const props = defineProps({
  event: { type: Object, required: true },
})

const imageFailed = ref(false)
const imageUrl = computed(() => resolveEventImageUrl(props.event.image_path, props.event.image_url))

watch(imageUrl, () => {
  imageFailed.value = false
})

const dateTimeFormat = new Intl.DateTimeFormat('vi-VN', {
  dateStyle: 'medium',
  timeStyle: 'short',
})

function format(value) {
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '' : dateTimeFormat.format(date)
}

const startLabel = computed(() => format(props.event.start_at))
const endLabel = computed(() => format(props.event.end_at))
</script>

<template>
  <article class="event-card">
    <div class="event-media">
      <img
        v-if="imageUrl && !imageFailed"
        :src="imageUrl"
        :alt="event.name"
        loading="lazy"
        @error="imageFailed = true"
      />
      <span v-else class="event-media-fallback" aria-hidden="true">
        {{ event.name?.charAt(0)?.toUpperCase() }}
      </span>
    </div>

    <div class="event-body">
      <h2 class="event-title">{{ event.name }}</h2>
      <p class="event-meta">{{ event.location }}</p>
      <p class="event-meta">
        <time :datetime="event.start_at">{{ startLabel }}</time>
        <template v-if="endLabel">
          – <time :datetime="event.end_at">{{ endLabel }}</time>
        </template>
      </p>
      <RouterLink
        class="button event-link"
        :to="{ name: 'event-detail', params: { slug: event.slug } }"
        :aria-label="`Xem chi tiết ${event.name}`"
      >
        Xem chi tiết
      </RouterLink>
    </div>
  </article>
</template>

<style scoped>
.event-card {
  display: flex;
  flex-direction: column;
  min-width: 0;
  overflow: hidden;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
  box-shadow: var(--shadow-sm);
  transition: transform 0.15s ease, box-shadow 0.15s ease;
}

.event-card:hover,
.event-card:focus-within {
  transform: translateY(-2px);
  box-shadow: 0 8px 20px rgba(15, 23, 42, 0.12);
}

.event-media {
  position: relative;
  width: 100%;
  aspect-ratio: 16 / 9;
  overflow: hidden;
  flex-shrink: 0;
  background: rgba(79, 70, 229, 0.08);
}

.event-media img {
  position: absolute;
  inset: 0;
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: center;
}

.event-media-fallback {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  color: var(--color-primary);
  font-size: 2.5rem;
  font-weight: 800;
}

.event-body {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  padding: var(--space-4);
}

.event-title {
  font-size: 1.125rem;
  line-height: 1.3;
  overflow-wrap: anywhere;
}

.event-meta {
  color: var(--color-text-muted);
  font-size: 0.9rem;
  overflow-wrap: anywhere;
}

.event-link {
  margin-top: auto;
  align-self: flex-start;
}

@media (prefers-reduced-motion: reduce) {
  .event-card {
    transition: none;
  }
}
</style>
