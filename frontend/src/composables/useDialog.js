import { readonly, shallowRef } from 'vue'

const activeDialog = shallowRef(null)
let dialogId = 0

function closeDialog(result) {
  const dialog = activeDialog.value
  if (!dialog || dialog.loading) return false

  activeDialog.value = null
  dialog.resolve(result)
  return true
}

function openDialog(options) {
  if (activeDialog.value) return Promise.resolve(false)

  const id = ++dialogId
  return new Promise((resolve) => {
    activeDialog.value = {
      id,
      type: options.type || 'confirm',
      title: options.title || 'Xác nhận thao tác',
      message: options.message || '',
      confirmLabel: options.confirmLabel || 'Xác nhận',
      cancelLabel: options.cancelLabel || 'Hủy',
      variant: options.variant || 'default',
      loadingLabel: options.loadingLabel || 'Đang xử lý…',
      closeOnOverlay: options.closeOnOverlay !== false,
      onConfirm: options.onConfirm,
      loading: false,
      error: '',
      resolve,
    }
  })
}

async function confirmActiveDialog() {
  const dialog = activeDialog.value
  if (!dialog || dialog.loading) return false

  dialog.loading = true
  dialog.error = ''
  activeDialog.value = { ...dialog }

  try {
    await dialog.onConfirm?.()
  } catch (error) {
    if (activeDialog.value?.id !== dialog.id) return false
    activeDialog.value = {
      ...dialog,
      loading: false,
      error: error?.message || 'Không thể hoàn tất thao tác. Vui lòng thử lại.',
    }
    return false
  }

  if (activeDialog.value?.id !== dialog.id) return false
  activeDialog.value = null
  dialog.resolve(true)
  return true
}

function cancelActiveDialog() {
  return closeDialog(false)
}

export function confirmDialog(options) {
  return openDialog({ ...options, type: 'confirm' })
}

export function alertDialog(options) {
  return openDialog({
    ...options,
    type: 'alert',
    variant: options.variant || 'warning',
    confirmLabel: options.confirmLabel || 'Đã hiểu',
  })
}

export function useDialog() {
  return {
    activeDialog: readonly(activeDialog),
    confirm: confirmDialog,
    alert: alertDialog,
    confirmActive: confirmActiveDialog,
    cancelActive: cancelActiveDialog,
  }
}

export { activeDialog, confirmActiveDialog, cancelActiveDialog }
