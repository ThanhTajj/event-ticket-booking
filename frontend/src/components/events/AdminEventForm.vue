<script setup>
import { reactive, ref } from 'vue'
import { createEvent, updateEvent } from '../../services/adminEventService'
import { eventFormValues, eventPayload, eventValidationErrors, validateEvent } from '../../services/adminEventValidation'
import { requestError } from '../../services/display'

const props = defineProps({ event: { type: Object, default: null } })
const emit = defineEmits(['saved', 'uncertain', 'close', 'busy'])
const form = reactive(props.event ? eventFormValues(props.event) : {
  name: '', slug: '', description: '', location: '', image_path: '',
  start_at: '', end_at: '', sale_start_at: '', sale_end_at: '',
})
const fields = [
  { name: 'name', label: 'Tên sự kiện', maxlength: 255, required: true },
  { name: 'slug', label: 'Slug', maxlength: 255, required: true },
  { name: 'description', label: 'Mô tả', textarea: true },
  { name: 'location', label: 'Địa điểm', maxlength: 255, required: true },
  { name: 'image_path', label: 'Đường dẫn ảnh tương đối trong kho lưu trữ', maxlength: 1024 },
  { name: 'start_at', label: 'Thời gian bắt đầu', type: 'datetime-local', required: true },
  { name: 'end_at', label: 'Thời gian kết thúc', type: 'datetime-local', required: true },
  { name: 'sale_start_at', label: 'Thời gian mở bán', type: 'datetime-local', required: true },
  { name: 'sale_end_at', label: 'Thời gian kết thúc bán', type: 'datetime-local', required: true },
]
const loading = ref(false)
const message = ref('')
const errors = ref({})
const uncertain = ref(false)

async function submit() {
  if (loading.value || uncertain.value) return
  message.value = ''
  errors.value = validateEvent(form)
  if (Object.keys(errors.value).length) return
  loading.value = true
  emit('busy', true)
  try {
    const payload = eventPayload(form, props.event)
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
      <div class="form-actions">
        <button type="submit" :disabled="loading || uncertain">{{ loading ? 'Đang lưu…' : (event ? 'Lưu thay đổi' : 'Tạo sự kiện') }}</button>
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
</style>
