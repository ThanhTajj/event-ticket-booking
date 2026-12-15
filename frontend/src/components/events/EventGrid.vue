<script setup>
import EventCard from './EventCard.vue'

defineProps({
  events: { type: Array, required: true },
})
</script>

<template>
  <ul class="event-grid">
    <li v-for="event in events" :key="event.id">
      <EventCard :event="event" />
    </li>
  </ul>
</template>

<style scoped>
.event-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-6);
  margin: 0;
  padding: 0;
  list-style: none;
}

.event-grid > li {
  display: flex;
  min-width: 0;
}

.event-grid > li > * {
  width: 100%;
}

@media (max-width: 1024px) {
  .event-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .event-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
