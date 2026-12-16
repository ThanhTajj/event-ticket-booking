<script setup>
import AppLayout from './layouts/AppLayout.vue'
import AppDialogHost from './components/common/AppDialogHost.vue'
import AppToast from './components/common/AppToast.vue'
import { useRoute } from 'vue-router'

const route = useRoute()
</script>

<template>
  <RouterView v-if="route.meta.adminLayout" />
  <AppLayout v-else>
    <RouterView />
  </AppLayout>
  <AppDialogHost />
  <AppToast />
</template>
