<script setup>
defineProps({
  title: {
    type: String,
    required: true,
  },
  description: {
    type: String,
    default: '',
  },
})
</script>

<template>
  <section class="placeholder-view" aria-labelledby="placeholder-title">
    <p class="eyebrow">Sắp ra mắt</p>
    <h1 id="placeholder-title">{{ title }}</h1>
    <p v-if="description">{{ description }}</p>
  </section>
</template>
