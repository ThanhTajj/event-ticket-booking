<script setup>
import { onBeforeUnmount, ref } from 'vue'
import QrScanner from 'qr-scanner'

const emit = defineEmits(['decoded', 'status'])
const video = ref(null)
const active = ref(false)
const starting = ref(false)
const switching = ref(false)
const cameras = ref([])
const selectedCamera = ref('')
const errorMessage = ref('')
let scanner = null
let paused = false
let handledCode = null

function cameraError(error) {
  if (['NotAllowedError', 'PermissionDeniedError'].includes(error?.name)) {
    return 'Bạn đã từ chối quyền camera. Hãy cấp quyền trong cài đặt trình duyệt rồi thử lại.'
  }
  if (['NotFoundError', 'DevicesNotFoundError'].includes(error?.name)) {
    return 'Không tìm thấy camera trên thiết bị này.'
  }
  if (['NotReadableError', 'TrackStartError'].includes(error?.name)) {
    return 'Camera đang được ứng dụng khác sử dụng hoặc không thể khởi động.'
  }
  return 'Không thể khởi động camera. Vui lòng thử lại.'
}

async function handleDecode(result) {
  const code = typeof result === 'string' ? result : result?.data
  if (!active.value || paused || typeof code !== 'string' || !code.trim() || code === handledCode) return

  paused = true
  handledCode = code
  await stop()
  emit('decoded', code)
}

function ensureScanner() {
  if (!scanner) {
    scanner = new QrScanner(video.value, handleDecode, {
      preferredCamera: 'environment',
      maxScansPerSecond: 8,
      highlightScanRegion: true,
      highlightCodeOutline: true,
      returnDetailedScanResult: true,
    })
  }
}

async function start() {
  if (starting.value || active.value) return

  starting.value = true
  paused = false
  handledCode = null
  errorMessage.value = ''
  emit('status', 'Đang yêu cầu quyền camera…')

  try {
    const available = await QrScanner.hasCamera()
    if (!available) throw Object.assign(new Error('No camera'), { name: 'NotFoundError' })

    ensureScanner()
    if (selectedCamera.value) await scanner.setCamera(selectedCamera.value)
    await scanner.start()
    active.value = true
    emit('status', 'Đang quét mã QR…')

    const devices = await QrScanner.listCameras(true)
    cameras.value = devices
    if (!selectedCamera.value) {
      const rearCamera = devices.find((camera) => /back|rear|environment/i.test(`${camera.label} ${camera.id}`))
      selectedCamera.value = rearCamera?.id || devices[0]?.id || ''
    }
  } catch (error) {
    await stop()
    errorMessage.value = cameraError(error)
    emit('status', '')
  } finally {
    starting.value = false
  }
}

async function stop() {
  if (scanner) await scanner.stop()
  active.value = false
  emit('status', '')
}

async function selectCamera(event) {
  selectedCamera.value = event.target.value
  if (!active.value || !selectedCamera.value) return
  switching.value = true
  errorMessage.value = ''
  try {
    await scanner.setCamera(selectedCamera.value)
  } catch (error) {
    errorMessage.value = cameraError(error)
    await stop()
  } finally {
    switching.value = false
  }
}

function reset() {
  paused = false
  handledCode = null
  errorMessage.value = ''
}

onBeforeUnmount(async () => {
  paused = true
  if (scanner) {
    await scanner.stop()
    scanner.destroy()
    scanner = null
  }
})

defineExpose({ start, stop, reset })
</script>

<template>
  <section class="camera-scanner" aria-labelledby="camera-scanner-title">
    <div class="scanner-heading">
      <div>
        <h2 id="camera-scanner-title">Quét mã QR bằng camera</h2>
        <p>Camera chỉ được bật sau khi bạn bấm bắt đầu và sẽ tắt sau mỗi lần đọc mã.</p>
      </div>
      <div class="scanner-actions">
        <button v-if="!active" type="button" :disabled="starting || switching" @click="start">
          {{ starting ? 'Đang bật camera…' : 'Bắt đầu quét' }}
        </button>
        <button v-else type="button" class="button-secondary" @click="stop">Dừng camera</button>
      </div>
    </div>

    <div class="scanner-frame" :class="{ active }">
      <video ref="video" playsinline muted aria-label="Hình ảnh camera quét mã QR"></video>
      <div v-if="!active" class="camera-placeholder" aria-hidden="true">
        <strong>Camera đang tắt</strong>
        <span>Đặt mã QR trước camera sau khi bắt đầu.</span>
      </div>
    </div>

    <label v-if="cameras.length > 1" class="camera-select" for="check-in-camera">
      <span>Thiết bị camera</span>
      <select id="check-in-camera" :value="selectedCamera" :disabled="switching" @change="selectCamera">
        <option v-for="camera in cameras" :key="camera.id" :value="camera.id">
          {{ camera.label || 'Camera không tên' }}
        </option>
      </select>
    </label>

    <p v-if="errorMessage" class="auth-error" role="alert">{{ errorMessage }}</p>
  </section>
</template>

<style scoped>
.camera-scanner { display: grid; gap: var(--space-4); padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); }
.scanner-heading, .scanner-actions { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center; }
.scanner-heading { justify-content: space-between; }
.scanner-heading p { margin-top: var(--space-1); color: var(--color-text-muted); }
.scanner-frame { position: relative; display: grid; min-height: 280px; overflow: hidden; border-radius: var(--radius-sm); background: #0f172a; }
.scanner-frame video { width: 100%; min-height: 280px; max-height: 420px; object-fit: cover; }
.camera-placeholder { position: absolute; inset: 0; display: grid; place-content: center; gap: var(--space-2); padding: var(--space-6); color: #e2e8f0; text-align: center; }
.camera-select { display: grid; gap: var(--space-2); font-weight: 650; }
@media (max-width: 640px) {
  .camera-scanner { padding: var(--space-4); }
  .scanner-heading, .scanner-actions { align-items: stretch; }
  .scanner-actions, .scanner-actions button { width: 100%; }
  .scanner-frame, .scanner-frame video { min-height: 240px; }
}
</style>
