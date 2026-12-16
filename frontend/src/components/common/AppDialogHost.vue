<script setup>
import ConfirmDialog from './ConfirmDialog.vue'
import { useDialog } from '../../composables/useDialog'

const dialog = useDialog()
</script>

<template>
  <ConfirmDialog
    v-if="dialog.activeDialog.value"
    :title="dialog.activeDialog.value.title"
    :message="dialog.activeDialog.value.message"
    :confirm-label="dialog.activeDialog.value.confirmLabel"
    :cancel-label="dialog.activeDialog.value.cancelLabel"
    :loading-label="dialog.activeDialog.value.loadingLabel"
    :variant="dialog.activeDialog.value.variant"
    :loading="dialog.activeDialog.value.loading"
    :error="dialog.activeDialog.value.error"
    :show-cancel="dialog.activeDialog.value.type === 'confirm'"
    :close-on-overlay="dialog.activeDialog.value.closeOnOverlay"
    @confirm="dialog.confirmActive"
    @cancel="dialog.cancelActive"
  />
</template>
