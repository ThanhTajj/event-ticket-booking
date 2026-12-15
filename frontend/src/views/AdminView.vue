<script setup>
import { inject, ref } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import AdminEventForm from '../components/events/AdminEventForm.vue'
import { cancelEvent, eventActionError, publishEvent } from '../services/adminEventService'
import { formatStatus, requestError } from '../services/display'

const events = inject('adminSessionEvents')
const busy = inject('adminBusy')
const auth = inject('adminAuth')
const editing = ref(null)
const formOpen = ref(false)
const formBusy = ref(false)
const actionId = ref(null)
const expandedId = ref(null)
const message = ref('')
const errorMessage = ref('')
const dateFormat = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'medium', timeStyle: 'short' })

onBeforeRouteLeave(() => {
  if (busy.value && auth.isAuthenticated) {
    errorMessage.value = 'Vui lòng đợi thao tác hiện tại hoàn tất trước khi rời trang.'
    return false
  }
})

function setFormBusy(value) {
  formBusy.value = value
  busy.value = value
}

function openForm(event = null) {
  editing.value = event
  formOpen.value = true
  message.value = ''
  errorMessage.value = ''
}

function save(event) {
  const index = events.value.findIndex((item) => item.event.id === event.id)
  const entry = { event, uncertain: false }
  if (index === -1) events.value.unshift(entry)
  else events.value.splice(index, 1, entry)
  formOpen.value = false
  expandedId.value = event.id
  message.value = editing.value ? 'Đã cập nhật sự kiện.' : 'Đã tạo sự kiện bản nháp.'
}

function markUncertain(id) {
  const entry = events.value.find((item) => item.event.id === id)
  if (entry) entry.uncertain = true
}

async function transition(entry, action) {
  if (actionId.value !== null || formBusy.value || entry.uncertain) return
  if (action === 'publish' && entry.event.status !== 'DRAFT') return
  if (action === 'cancel' && !['DRAFT', 'PUBLISHED'].includes(entry.event.status)) return
  const label = action === 'publish' ? 'xuất bản' : 'hủy'
  if (!window.confirm(`Bạn có chắc chắn muốn ${label} sự kiện "${entry.event.name}"?`)) return
  actionId.value = entry.event.id
  busy.value = true
  message.value = ''
  errorMessage.value = ''
  try {
    entry.event = action === 'publish'
      ? await publishEvent(entry.event.id)
      : await cancelEvent(entry.event.id)
    message.value = action === 'publish' ? 'Đã xuất bản sự kiện.' : 'Đã hủy sự kiện.'
  } catch (error) {
    if (!error.apiStatus || error.apiStatus >= 500 || error.apiCode === 'EVENT_STATUS_CONFLICT' || error.apiStatus === 404) {
      entry.uncertain = true
    }
    errorMessage.value = eventActionError(error) || (
      entry.uncertain
        ? 'Không thể xác nhận trạng thái sự kiện. Vui lòng liên hệ quản trị viên để kiểm tra.'
        : requestError(error)
    )
  } finally {
    actionId.value = null
    busy.value = false
  }
}
</script>

<template>
  <section class="admin-page" aria-labelledby="admin-events-title">
    <div class="page-heading">
      <h1 id="admin-events-title">Quản lý sự kiện</h1>
      <button v-if="!formOpen" type="button" :disabled="actionId !== null" @click="openForm()">Tạo sự kiện</button>
    </div>
    <p class="notice">
      API chưa cung cấp danh sách hoặc chi tiết sự kiện cho quản trị viên. Chỉ các sự kiện tạo trong phiên quản trị hiện tại
      được hiển thị bên dưới; danh sách này không đầy đủ và sẽ mất khi tải lại hoặc rời trang quản trị.
    </p>
    <p v-if="message" class="auth-success" role="status">{{ message }}</p>
    <p v-if="errorMessage" class="auth-error" role="alert">{{ errorMessage }}</p>
    <AdminEventForm v-if="formOpen" :key="editing?.id || 'new'" :event="editing"
      @saved="save" @uncertain="markUncertain" @busy="setFormBusy" @close="formOpen = false" />
    <div v-if="!events.length" class="event-card" role="status">Chưa có sự kiện nào được tạo trong phiên này.</div>
    <div v-for="entry in events" :key="entry.event.id" class="event-card">
      <h2>{{ entry.event.name }}</h2>
      <dl>
        <div><dt>Mã sự kiện</dt><dd>{{ entry.event.id }}</dd></div>
        <div><dt>Slug</dt><dd>{{ entry.event.slug }}</dd></div>
        <div><dt>Địa điểm</dt><dd>{{ entry.event.location }}</dd></div>
        <div><dt>Bắt đầu</dt><dd>{{ dateFormat.format(new Date(entry.event.start_at)) }}</dd></div>
        <div><dt>Kết thúc</dt><dd>{{ dateFormat.format(new Date(entry.event.end_at)) }}</dd></div>
        <div><dt>Trạng thái</dt><dd>{{ formatStatus(entry.event.status) }}</dd></div>
        <template v-if="expandedId === entry.event.id">
          <div><dt>Mô tả</dt><dd>{{ entry.event.description || 'Không có' }}</dd></div>
          <div><dt>Đường dẫn ảnh</dt><dd>{{ entry.event.image_path || 'Không có' }}</dd></div>
          <div><dt>Mở bán</dt><dd>{{ dateFormat.format(new Date(entry.event.sale_start_at)) }}</dd></div>
          <div><dt>Kết thúc bán</dt><dd>{{ dateFormat.format(new Date(entry.event.sale_end_at)) }}</dd></div>
        </template>
      </dl>
      <p v-if="entry.uncertain" class="auth-error" role="alert">
        Dữ liệu có thể đã thay đổi. Chưa thể xác minh lại vì thiếu API chi tiết quản trị.
      </p>
      <div class="event-actions">
        <button type="button" class="button-secondary" @click="expandedId = expandedId === entry.event.id ? null : entry.event.id">
          {{ expandedId === entry.event.id ? 'Ẩn chi tiết' : 'Xem chi tiết' }}
        </button>
        <button type="button" class="button-secondary" :disabled="entry.uncertain || formOpen || actionId !== null" @click="openForm(entry.event)">Chỉnh sửa</button>
        <button v-if="entry.event.status === 'DRAFT'" type="button" :disabled="entry.uncertain || formOpen || actionId !== null" @click="transition(entry, 'publish')">
          {{ actionId === entry.event.id ? 'Đang xử lý…' : 'Xuất bản' }}
        </button>
        <button v-if="['DRAFT', 'PUBLISHED'].includes(entry.event.status)" type="button" class="button-secondary"
          :disabled="entry.uncertain || formOpen || actionId !== null" @click="transition(entry, 'cancel')">Hủy sự kiện</button>
      </div>
    </div>
  </section>
</template>

<style scoped>
.admin-page { max-width: 900px; display: grid; gap: var(--space-4); }
.page-heading, .event-actions { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); }
.page-heading { justify-content: space-between; }
.notice, .event-card { padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); overflow-wrap: anywhere; }
.notice { border-left: 4px solid var(--color-primary); }
dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: var(--space-3); margin: var(--space-4) 0; }
dt { font-weight: 700; }
dd { margin: 0; white-space: pre-wrap; }
.event-actions { margin-top: var(--space-4); }
</style>
