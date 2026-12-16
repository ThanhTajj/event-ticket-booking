<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import {
  createTicketType,
  deleteTicketType,
  listTicketTypes,
  ticketTypeActionError,
  updateTicketType,
} from '../../services/adminTicketTypeService'
import {
  ticketTypeFormValues,
  ticketTypePayload,
  ticketTypeValidationErrors,
  validateTicketType,
} from '../../services/adminTicketTypeValidation'
import { formatStatus, requestError } from '../../services/display'

const props = defineProps({ event: { type: Object, required: true } })
const emit = defineEmits(['busy', 'changed'])
const ticketTypes = ref([])
const loading = ref(false)
const actionId = ref(null)
const formBusy = ref(false)
const formOpen = ref(false)
const editing = ref(null)
const form = reactive(ticketTypeFormValues())
const errors = ref({})
const message = ref('')
const errorMessage = ref('')
const currency = new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' })
const dateFormat = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'medium', timeStyle: 'short' })
const busy = computed(() => loading.value || formBusy.value || actionId.value !== null)
const minimumQuantity = computed(() => editing.value
  ? editing.value.reserved_quantity + editing.value.sold_quantity
  : 1)

function setBusy(value) {
  emit('busy', value)
}

async function load() {
  if (busy.value) return
  loading.value = true
  setBusy(true)
  errorMessage.value = ''
  try {
    ticketTypes.value = await listTicketTypes(props.event.id)
  } catch (error) {
    errorMessage.value = requestError(error)
  } finally {
    loading.value = false
    setBusy(false)
  }
}

function openForm(ticketType = null) {
  if (busy.value) return
  editing.value = ticketType
  Object.assign(form, ticketTypeFormValues(ticketType))
  errors.value = {}
  message.value = ''
  errorMessage.value = ''
  formOpen.value = true
}

function closeForm() {
  if (formBusy.value) return
  formOpen.value = false
  editing.value = null
  errors.value = {}
}

async function submit() {
  if (formBusy.value) return
  message.value = ''
  errorMessage.value = ''
  errors.value = validateTicketType(form, editing.value)
  if (Object.keys(errors.value).length) return

  formBusy.value = true
  setBusy(true)
  try {
    const payload = ticketTypePayload(form, editing.value)
    const saved = editing.value
      ? await updateTicketType(editing.value.id, payload, props.event.id)
      : await createTicketType(props.event.id, payload)
    if (editing.value) {
      ticketTypes.value = ticketTypes.value.map((item) => item.id === saved.id ? saved : item)
    } else {
      ticketTypes.value = [...ticketTypes.value, saved].sort((a, b) => a.id - b.id)
    }
    message.value = editing.value ? 'Đã cập nhật loại vé.' : 'Đã tạo loại vé.'
    emit('changed')
    formOpen.value = false
    editing.value = null
    errors.value = {}
  } catch (error) {
    errors.value = ticketTypeValidationErrors(error.apiErrors)
    errorMessage.value = requestError(error)
  } finally {
    formBusy.value = false
    setBusy(false)
  }
}

async function toggleStatus(ticketType) {
  if (busy.value || formOpen.value) return
  actionId.value = ticketType.id
  setBusy(true)
  message.value = ''
  errorMessage.value = ''
  try {
    const status = ticketType.status === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE'
    const updated = await updateTicketType(ticketType.id, { status }, props.event.id)
    ticketTypes.value = ticketTypes.value.map((item) => item.id === updated.id ? updated : item)
    message.value = status === 'ACTIVE' ? 'Đã bật bán loại vé.' : 'Đã tắt bán loại vé.'
    emit('changed')
  } catch (error) {
    errorMessage.value = requestError(error)
  } finally {
    actionId.value = null
    setBusy(false)
  }
}

async function remove(ticketType) {
  if (busy.value || formOpen.value) return
  if (!window.confirm(`Bạn có chắc chắn muốn xóa loại vé "${ticketType.name}"?`)) return
  actionId.value = ticketType.id
  setBusy(true)
  message.value = ''
  errorMessage.value = ''
  try {
    await deleteTicketType(ticketType.id)
    ticketTypes.value = ticketTypes.value.filter((item) => item.id !== ticketType.id)
    message.value = 'Đã xóa loại vé.'
    emit('changed')
  } catch (error) {
    errorMessage.value = ticketTypeActionError(error) || requestError(error)
  } finally {
    actionId.value = null
    setBusy(false)
  }
}

function displayDate(value) {
  return value ? dateFormat.format(new Date(value)) : 'Theo thời gian bán của sự kiện'
}

onMounted(load)
</script>

<template>
  <section class="ticket-manager" aria-labelledby="ticket-types-title">
    <div class="section-heading">
      <div>
        <h3 id="ticket-types-title">Loại vé của sự kiện</h3>
        <p>Quản lý giá, thời gian bán và tồn kho cho sự kiện này.</p>
      </div>
      <button v-if="!formOpen" type="button" :disabled="busy" @click="openForm()">Tạo loại vé</button>
    </div>
    <p v-if="message" class="auth-success" role="status">{{ message }}</p>
    <p v-if="errorMessage" class="auth-error" role="alert">{{ errorMessage }}</p>
    <form v-if="formOpen" class="ticket-form auth-form" novalidate @submit.prevent="submit">
      <h4>{{ editing ? 'Chỉnh sửa loại vé' : 'Tạo loại vé mới' }}</h4>
      <div class="auth-field">
        <label for="ticket-name">Tên loại vé *</label>
        <input id="ticket-name" v-model="form.name" maxlength="255" required
          :aria-invalid="Boolean(errors.name)" :aria-describedby="errors.name ? 'ticket-name-error' : undefined">
        <p v-if="errors.name" id="ticket-name-error" class="auth-error">{{ errors.name }}</p>
      </div>
      <div class="auth-field">
        <label for="ticket-description">Mô tả</label>
        <textarea id="ticket-description" v-model="form.description"
          :aria-invalid="Boolean(errors.description)" />
      </div>
      <div class="ticket-fields">
        <div class="auth-field">
          <label for="ticket-price">Giá vé (VND) *</label>
          <input id="ticket-price" v-model="form.price" type="number" min="0" step="0.01" inputmode="decimal" required
            :aria-invalid="Boolean(errors.price)" :aria-describedby="errors.price ? 'ticket-price-error' : undefined">
          <p v-if="errors.price" id="ticket-price-error" class="auth-error">{{ errors.price }}</p>
        </div>
        <div class="auth-field">
          <label for="ticket-quantity">Tổng số lượng *</label>
          <input id="ticket-quantity" v-model="form.total_quantity" type="number" :min="minimumQuantity"
            step="1" inputmode="numeric" required :aria-invalid="Boolean(errors.total_quantity)"
            :aria-describedby="errors.total_quantity ? 'ticket-quantity-error' : undefined">
          <p v-if="errors.total_quantity" id="ticket-quantity-error" class="auth-error">{{ errors.total_quantity }}</p>
          <p v-if="editing" class="field-hint">Tối thiểu hiện tại: {{ minimumQuantity }} vé đã giữ và đã bán.</p>
        </div>
        <div class="auth-field">
          <label for="ticket-status">Trạng thái</label>
          <select id="ticket-status" v-model="form.status" :aria-invalid="Boolean(errors.status)">
            <option value="ACTIVE">Đang bán</option>
            <option value="INACTIVE">Ngừng bán</option>
          </select>
        </div>
        <div class="auth-field">
          <label for="ticket-sale-start">Bắt đầu bán</label>
          <input id="ticket-sale-start" v-model="form.sale_start_at" type="datetime-local" step="0.001"
            :aria-invalid="Boolean(errors.sale_start_at)">
          <p v-if="errors.sale_start_at" class="auth-error">{{ errors.sale_start_at }}</p>
        </div>
        <div class="auth-field">
          <label for="ticket-sale-end">Kết thúc bán</label>
          <input id="ticket-sale-end" v-model="form.sale_end_at" type="datetime-local" step="0.001"
            :aria-invalid="Boolean(errors.sale_end_at)">
          <p v-if="errors.sale_end_at" class="auth-error">{{ errors.sale_end_at }}</p>
        </div>
      </div>
      <p class="field-hint">Để trống thời gian bán sẽ dùng thời gian mở bán của sự kiện.</p>
      <div class="form-actions">
        <button type="submit" :disabled="formBusy">{{ formBusy ? 'Đang lưu…' : 'Lưu loại vé' }}</button>
        <button type="button" class="button-secondary" :disabled="formBusy" @click="closeForm">Đóng</button>
      </div>
    </form>
    <p v-if="loading" role="status">Đang tải danh sách loại vé…</p>
    <div v-else-if="errorMessage && !ticketTypes.length && !formOpen" class="empty-state">
      <p>Không thể tải danh sách loại vé.</p>
      <button type="button" class="button-secondary" @click="load">Thử lại</button>
    </div>
    <p v-else-if="!ticketTypes.length && !formOpen" class="empty-state" role="status">
      Sự kiện chưa có loại vé.
    </p>
    <div v-else class="ticket-list">
      <article v-for="ticketType in ticketTypes" :key="ticketType.id" class="ticket-card">
        <div class="ticket-heading">
          <div>
            <h4>{{ ticketType.name }}</h4>
            <p class="ticket-status">{{ formatStatus(ticketType.status) }}</p>
          </div>
          <strong>{{ currency.format(Number(ticketType.price)) }}</strong>
        </div>
        <p>{{ ticketType.description || 'Không có mô tả.' }}</p>
        <dl class="inventory">
          <div><dt>Tổng số lượng</dt><dd>{{ ticketType.total_quantity }}</dd></div>
          <div><dt>Đang được giữ</dt><dd>{{ ticketType.reserved_quantity }}</dd></div>
          <div><dt>Đã bán</dt><dd>{{ ticketType.sold_quantity }}</dd></div>
          <div><dt>Còn khả dụng</dt><dd>{{ ticketType.available_quantity }}</dd></div>
          <div><dt>Bắt đầu bán</dt><dd>{{ displayDate(ticketType.sale_start_at) }}</dd></div>
          <div><dt>Kết thúc bán</dt><dd>{{ displayDate(ticketType.sale_end_at) }}</dd></div>
        </dl>
        <p class="field-hint">
          Còn khả dụng = tổng số lượng - đang giữ - đã bán. Số liệu tồn kho được Backend cung cấp.
        </p>
        <div class="ticket-actions">
          <button type="button" class="button-secondary" :disabled="busy || formOpen" @click="openForm(ticketType)">Chỉnh sửa</button>
          <button type="button" class="button-secondary" :disabled="busy || formOpen" @click="toggleStatus(ticketType)">
            {{ ticketType.status === 'ACTIVE' ? 'Tắt bán' : 'Bật bán' }}
          </button>
          <button type="button" class="button-secondary" :disabled="busy || formOpen" @click="remove(ticketType)">Xóa</button>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped>
.ticket-manager { margin-top: var(--space-6); padding-top: var(--space-6); border-top: 1px solid var(--color-border); }
.section-heading, .ticket-heading, .ticket-actions, .form-actions { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); }
.section-heading, .ticket-heading { justify-content: space-between; }
.section-heading p, .field-hint { color: var(--color-text-muted); }
.ticket-form, .ticket-list, .inventory { display: grid; gap: var(--space-3); }
.ticket-form { margin-top: var(--space-4); padding: var(--space-4); border: 1px solid var(--color-border); border-radius: var(--radius-sm); }
.ticket-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--space-3); }
.ticket-card { padding: var(--space-4); border: 1px solid var(--color-border); border-radius: var(--radius-sm); background: var(--color-background); }
.ticket-card h4 { margin: 0; }
.ticket-status { color: var(--color-text-muted); }
.inventory { grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); margin-top: var(--space-4); }
.inventory dt { font-weight: 700; }
.inventory dd { margin: 0; }
.field-hint { margin: 0; font-size: 0.875rem; }
.empty-state { padding: var(--space-6); text-align: center; }
textarea { min-height: 90px; }
@media (max-width: 640px) {
  .ticket-fields { grid-template-columns: 1fr; }
  .section-heading > button, .ticket-actions button { width: 100%; }
}
</style>
