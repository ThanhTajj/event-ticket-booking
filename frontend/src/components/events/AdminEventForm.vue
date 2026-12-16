<script setup>
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import { createEvent, updateEvent } from '../../services/adminEventService'
import { eventFormData, eventFormValues, eventValidationErrors, validateEvent } from '../../services/adminEventValidation'
import { requestError } from '../../services/display'
import { resolveEventImageUrl } from '../../services/eventService'

const props = defineProps({ event: { type: Object, default: null } })
const emit = defineEmits(['saved', 'uncertain', 'close', 'busy'])
const form = reactive(props.event ? eventFormValues(props.event) : {
  name: '', slug: '', description: '', location: '',
  start_at: '', end_at: '', sale_start_at: '', sale_end_at: '',
})
const fields = [
  { name: 'name', label: 'Tên sự kiện', maxlength: 255, required: true },
  { name: 'slug', label: 'Slug', maxlength: 255, required: true },
  { name: 'description', label: 'Mô tả', textarea: true },
  { name: 'location', label: 'Địa điểm', maxlength: 255, required: true },
  { name: 'sale_start_at', label: 'Thời gian mở bán', type: 'datetime-local', required: true },
  { name: 'sale_end_at', label: 'Thời gian kết thúc bán', type: 'datetime-local', required: true },
  { name: 'start_at', label: 'Thời gian bắt đầu', type: 'datetime-local', required: true },
  { name: 'end_at', label: 'Thời gian kết thúc', type: 'datetime-local', required: true },
]
const loading = ref(false)
const message = ref('')
const errors = ref({})
const uncertain = ref(false)
const fileInput = ref(null)
const selectedImage = ref(null)
const selectedPreview = ref('')
const removeCurrentImage = ref(false)
const currentImageUrl = computed(() => {
  if (!props.event || removeCurrentImage.value) return null
  return resolveEventImageUrl(props.event.image_path, props.event.image_url)
})
const previewUrl = computed(() => selectedPreview.value || currentImageUrl.value)

function releasePreview() {
  if (selectedPreview.value) URL.revokeObjectURL(selectedPreview.value)
  selectedPreview.value = ''
}

function chooseImage(event) {
  const image = event.target.files?.[0] || null
  if (!image) return

  const validation = validateEvent(form, image)
  errors.value.image = validation.image
  if (validation.image) {
    event.target.value = ''
    return
  }

  releasePreview()
  selectedImage.value = image
  selectedPreview.value = URL.createObjectURL(image)
  removeCurrentImage.value = false
  delete errors.value.image
}

function clearSelectedImage() {
  releasePreview()
  selectedImage.value = null
  if (fileInput.value) fileInput.value.value = ''
  delete errors.value.image
}

function removeImage() {
  clearSelectedImage()
  removeCurrentImage.value = true
}

function restoreImage() {
  removeCurrentImage.value = false
}

function formatBytes(bytes) {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

onBeforeUnmount(releasePreview)

async function submit() {
  if (loading.value || uncertain.value) return
  message.value = ''
  errors.value = validateEvent(form, selectedImage.value)
  if (Object.keys(errors.value).length) return
  loading.value = true
  emit('busy', true)
  try {
    const payload = eventFormData(form, props.event, selectedImage.value, removeCurrentImage.value)
    const event = props.event ? await updateEvent(props.event.id, payload) : await createEvent(payload)
    emit('saved', event)
  } catch (error) {
    errors.value = eventValidationErrors(error.apiErrors)
    if (!error.apiStatus || error.apiStatus >= 500 || (props.event && error.apiStatus === 404)) {
      uncertain.value = true
      message.value = 'Không thể xác nhận kết quả. Vui lòng liên hệ quản trị viên để kiểm tra trước khi thực hiện lại.'
      if (props.event) emit('uncertain', props.event.id)
    } else {
      message.value = requestError(error)
    }
  } finally {
    loading.value = false
    emit('busy', false)
  }
}
</script>

<template>
  <section class="editor" :aria-labelledby="event ? 'edit-event-title' : 'create-event-title'">
    <h2 :id="event ? 'edit-event-title' : 'create-event-title'">{{ event ? 'Chỉnh sửa sự kiện' : 'Tạo sự kiện mới' }}</h2>
    <p>Thời gian sử dụng múi giờ trên thiết bị của bạn. Sự kiện mới được tạo ở trạng thái bản nháp.</p>
    <p v-if="message" class="auth-error" role="alert">{{ message }}</p>
    <form class="auth-form" novalidate @submit.prevent="submit">
      <div v-for="field in fields" :key="field.name" class="auth-field">
        <label :for="`event-${field.name}`">{{ field.label }}<span v-if="field.required"> *</span></label>
        <textarea v-if="field.textarea" :id="`event-${field.name}`" v-model="form[field.name]"
          :aria-invalid="Boolean(errors[field.name])"
          :aria-describedby="errors[field.name] ? `event-${field.name}-error` : undefined" />
        <input v-else :id="`event-${field.name}`" v-model="form[field.name]"
          :type="field.type || 'text'" :step="field.type === 'datetime-local' ? '0.001' : undefined"
          :maxlength="field.maxlength" :required="field.required" :aria-invalid="Boolean(errors[field.name])"
          :aria-describedby="errors[field.name] ? `event-${field.name}-error` : undefined">
        <p v-if="errors[field.name]" :id="`event-${field.name}-error`" class="auth-error">{{ errors[field.name] }}</p>
      </div>
      <div class="auth-field image-field">
        <label for="event-image">Ảnh sự kiện</label>
        <input id="event-image" ref="fileInput" class="file-input" type="file"
          accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" :disabled="loading"
          :aria-invalid="Boolean(errors.image)" :aria-describedby="errors.image ? 'event-image-error' : undefined"
          @change="chooseImage">
        <label class="file-picker" for="event-image">
          {{ selectedImage ? 'Chọn ảnh khác' : 'Chọn ảnh từ thiết bị' }}
        </label>
        <p class="field-help">JPG, JPEG, PNG hoặc WEBP, tối đa 5 MB.</p>
        <div v-if="previewUrl" class="image-preview">
          <img :src="previewUrl" :alt="selectedImage ? `Xem trước ${selectedImage.name}` : `Ảnh hiện tại của ${event?.name || 'sự kiện'}`">
          <div class="image-meta">
            <strong>{{ selectedImage ? selectedImage.name : 'Ảnh hiện tại' }}</strong>
            <span v-if="selectedImage">{{ formatBytes(selectedImage.size) }}</span>
          </div>
        </div>
        <p v-if="removeCurrentImage" class="field-help">Ảnh hiện tại sẽ bị xóa khi lưu.</p>
        <div class="image-actions">
          <button v-if="selectedImage" type="button" class="button-secondary" :disabled="loading" @click="clearSelectedImage">Xóa ảnh đã chọn</button>
          <button v-else-if="currentImageUrl" type="button" class="button-secondary" :disabled="loading" @click="removeImage">Xóa ảnh hiện tại</button>
          <button v-else-if="removeCurrentImage && event?.image_path" type="button" class="button-secondary" :disabled="loading" @click="restoreImage">Giữ lại ảnh hiện tại</button>
        </div>
        <p v-if="errors.image" id="event-image-error" class="auth-error">{{ errors.image }}</p>
      </div>
      <div class="form-actions">
        <button type="submit" :disabled="loading || uncertain">{{ loading ? (selectedImage ? 'Đang tải ảnh…' : 'Đang lưu…') : (event ? 'Lưu thay đổi' : 'Tạo sự kiện') }}</button>
        <button type="button" class="button-secondary" :disabled="loading" @click="emit('close')">Đóng</button>
      </div>
    </form>
  </section>
</template>

<style scoped>
.editor { padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); }
.editor > p { margin-top: var(--space-3); }
.form-actions { display: flex; flex-wrap: wrap; gap: var(--space-3); }
textarea { min-height: 100px; }
.file-input { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.file-picker { display: inline-flex; width: fit-content; padding: var(--space-3) var(--space-4); border-radius: var(--radius-sm); background: var(--color-primary); color: white; cursor: pointer; }
.field-help { color: var(--color-text-muted); font-size: 0.875rem; }
.image-preview { display: grid; gap: var(--space-3); max-width: 420px; padding: var(--space-3); border: 1px solid var(--color-border); border-radius: var(--radius-sm); }
.image-preview img { width: 100%; max-height: 260px; object-fit: cover; border-radius: var(--radius-sm); }
.image-meta { display: flex; flex-wrap: wrap; justify-content: space-between; gap: var(--space-2); overflow-wrap: anywhere; }
.image-actions { display: flex; flex-wrap: wrap; gap: var(--space-3); }
.file-input:focus + .file-picker { outline: 2px solid var(--color-primary); outline-offset: 2px; }
.file-input:disabled + .file-picker { cursor: not-allowed; opacity: 0.65; }
@media (max-width: 600px) {
  .editor { padding: var(--space-4); }
  .file-picker, .image-preview { width: 100%; }
}
</style>
