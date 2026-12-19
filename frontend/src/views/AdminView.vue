<script setup>
import { inject, onMounted, ref } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import AdminEventForm from '../components/events/AdminEventForm.vue'
import AdminTicketTypeManager from '../components/events/AdminTicketTypeManager.vue'
import PaginationControls from '../components/common/PaginationControls.js'
import { confirmDialog } from '../composables/useDialog'
import { cancelEvent, eventActionError, getEvent, listEvents, publishEvent } from '../services/adminEventService'
import { formatStatus, requestError } from '../services/display'

const events = ref([])
const route = useRoute()
const router = useRouter()
const busy = inject('adminBusy')
const auth = inject('adminAuth')
const loading = ref(false)
const detailId = ref(null)
const keywordInput = ref(typeof route?.query?.keyword === 'string' ? route.query.keyword : '')
const statusInput = ref(typeof route?.query?.status === 'string' ? route.query.status : '')
const filters = ref({ keyword: keywordInput.value.trim(), status: statusInput.value })
const requestedPage = ref(Math.max(1, parseInt(route?.query?.page, 10) || 1))
const pagination = ref({ current_page: 1, last_page: 1, per_page: 15, total: 0, from: null, to: null })
const editing = ref(null)
const formOpen = ref(false)
const formBusy = ref(false)
const actionId = ref(null)
const expandedId = ref(null)
const ticketBusy = ref(false)
const message = ref('')
const errorMessage = ref('')
const dateFormat = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'medium', timeStyle: 'short' })

async function load(page = requestedPage.value) {
  requestedPage.value = page
  syncUrl()
  loading.value = true
  errorMessage.value = ''
  events.value = []
  expandedId.value = null
  try {
    let result = await listEvents({ ...filters.value, page, perPage: 15 })
    if (page > result.pagination.last_page) {
      requestedPage.value = result.pagination.last_page
      syncUrl()
      result = await listEvents({ ...filters.value, page: requestedPage.value, perPage: 15 })
    }
    events.value = result.events.map((event) => ({ event, uncertain: false }))
    pagination.value = result.pagination
  } catch (error) {
    events.value = []
    errorMessage.value = requestError(error)
  } finally {
    loading.value = false
  }
}

function search() {
  if (loading.value || formOpen.value || actionId.value !== null || detailId.value !== null || ticketBusy.value) return
  filters.value = { keyword: keywordInput.value.trim(), status: statusInput.value }
  return load(1)
}

async function openEvent(entry, edit = false) {
  if (detailId.value !== null || loading.value || actionId.value !== null || formOpen.value || ticketBusy.value) return
  if (!edit && expandedId.value === entry.event.id) {
    expandedId.value = null
    return
  }
  detailId.value = entry.event.id
  errorMessage.value = ''
  try {
    entry.event = await getEvent(entry.event.id)
    entry.uncertain = false
    if (edit) openForm(entry.event)
    else expandedId.value = entry.event.id
  } catch (error) {
    entry.uncertain = true
    errorMessage.value = error.apiStatus === 404
      ? 'Không tìm thấy sự kiện. Vui lòng tải lại danh sách.'
      : requestError(error)
  } finally {
    detailId.value = null
  }
}

function syncUrl() {
  if (!router) return
  const query = {}
  if (filters.value.keyword) query.keyword = filters.value.keyword
  if (filters.value.status) query.status = filters.value.status
  if (requestedPage.value > 1) query.page = String(requestedPage.value)
  router.replace({ query })
}

onMounted(() => load(requestedPage.value))

if (router) onBeforeRouteUpdate((to) => {
  const nextPage = Math.max(1, parseInt(to.query.page, 10) || 1)
  const keyword = typeof to.query.keyword === 'string' ? to.query.keyword : ''
  const status = typeof to.query.status === 'string' ? to.query.status : ''
  if (
    nextPage === requestedPage.value &&
    keyword === filters.value.keyword &&
    status === filters.value.status
  ) return

  keywordInput.value = keyword
  statusInput.value = status
  filters.value = { keyword, status }
  load(nextPage)
})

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

function setTicketBusy(value) {
  ticketBusy.value = value
  busy.value = value
}

function openForm(event = null) {
  if (ticketBusy.value || actionId.value !== null) return
  editing.value = event
  formOpen.value = true
  message.value = ''
  errorMessage.value = ''
}

function save() {
  formOpen.value = false
  message.value = editing.value ? 'Đã cập nhật sự kiện.' : 'Đã tạo sự kiện bản nháp.'
  load()
}

function markUncertain(id) {
  const entry = events.value.find((item) => item.event.id === id)
  if (entry) entry.uncertain = true
}

async function transition(entry, action) {
  if (actionId.value !== null || formBusy.value || ticketBusy.value || entry.uncertain || loading.value || detailId.value !== null) return
  if (action === 'publish' && entry.event.status !== 'DRAFT') return
  if (action === 'cancel' && !['DRAFT', 'PUBLISHED'].includes(entry.event.status)) return
  const label = action === 'publish' ? 'xuất bản' : 'hủy'
  return confirmDialog({
    title: action === 'cancel' ? 'Xác nhận hủy sự kiện?' : 'Xác nhận xuất bản sự kiện?',
    message: action === 'cancel'
      ? `Bạn có chắc chắn muốn ${label} sự kiện "${entry.event.name}"? Thao tác này có thể ảnh hưởng đến việc đặt vé và không thể hoàn tác.`
      : `Bạn có chắc chắn muốn ${label} sự kiện "${entry.event.name}"? Sự kiện sẽ hiển thị để khách hàng đặt vé.`,
    confirmLabel: action === 'cancel' ? 'Xác nhận hủy' : 'Xuất bản sự kiện',
    cancelLabel: action === 'cancel' ? 'Quay lại' : 'Hủy',
    variant: action === 'cancel' ? 'danger' : 'default',
    loadingLabel: action === 'cancel' ? 'Đang hủy…' : 'Đang xuất bản…',
    onConfirm: async () => {
      actionId.value = entry.event.id
      busy.value = true
      message.value = ''
      errorMessage.value = ''
      try {
        entry.event = action === 'publish'
          ? await publishEvent(entry.event.id)
          : await cancelEvent(entry.event.id)
        message.value = action === 'publish' ? 'Đã xuất bản sự kiện.' : 'Đã hủy sự kiện.'
        await load()
      } catch (error) {
        if (!error.apiStatus || error.apiStatus >= 500 || error.apiCode === 'EVENT_STATUS_CONFLICT' || error.apiStatus === 404) {
          entry.uncertain = true
        }
        errorMessage.value = eventActionError(error) || (
          entry.uncertain
            ? 'Không thể xác nhận trạng thái sự kiện. Vui lòng xem lại chi tiết hoặc tải lại danh sách.'
            : requestError(error)
        )
      } finally {
        actionId.value = null
        busy.value = false
      }
    }
  })
}
</script>

<template>
  <section class="admin-page" aria-labelledby="admin-events-title">
    <div class="page-heading">
      <h1 id="admin-events-title">Quản lý sự kiện</h1>
      <button v-if="!formOpen" type="button" :disabled="actionId !== null || loading || detailId !== null || ticketBusy" @click="openForm()">Tạo sự kiện</button>
    </div>
    <form class="filters" role="search" @submit.prevent="search">
      <label for="admin-event-search">Tìm theo tên hoặc địa điểm</label>
      <input id="admin-event-search" v-model="keywordInput" type="search" maxlength="255">
      <label for="admin-event-status">Trạng thái</label>
      <select id="admin-event-status" v-model="statusInput">
        <option value="">Tất cả</option>
        <option value="DRAFT">Bản nháp</option>
        <option value="PUBLISHED">Đã xuất bản</option>
        <option value="CANCELLED">Đã hủy</option>
      </select>
      <button type="submit" :disabled="loading || formOpen || actionId !== null || detailId !== null || ticketBusy">Tìm kiếm</button>
    </form>
    <p v-if="message" class="auth-success" role="status">{{ message }}</p>
    <p v-if="errorMessage" class="auth-error" role="alert">{{ errorMessage }}</p>
    <p v-if="detailId !== null" role="status">Đang tải chi tiết sự kiện…</p>
    <button v-if="errorMessage && events.length && !formOpen && actionId === null" type="button" class="button-secondary" @click="load()">Tải lại danh sách</button>
    <AdminEventForm v-if="formOpen" :key="editing?.id || 'new'" :event="editing"
      @saved="save" @uncertain="markUncertain" @busy="setFormBusy" @close="formOpen = false" />
    <div v-if="loading" role="status">Đang tải danh sách sự kiện…</div>
    <div v-else-if="errorMessage && !events.length" class="event-card">
      <button type="button" @click="load()">Thử lại</button>
    </div>
    <div v-else-if="!events.length" class="event-card" role="status">Không có sự kiện phù hợp.</div>
    <div v-for="entry in events" v-show="!loading" :key="entry.event.id" class="event-card">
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
          <div>
            <dt>Ảnh sự kiện</dt>
            <dd>
              <img
                v-if="entry.event.image_url"
                :src="entry.event.image_url"
                alt="Ảnh sự kiện"
                class="event-image-preview"
                @error="(event) => {
                  console.error('Không tải được ảnh:', event.target.src)
                  event.target.style.display = 'none'
                }"
              />
              <span v-else>Không có ảnh</span>
            </dd>
          </div>
          <div><dt>Mở bán</dt><dd>{{ dateFormat.format(new Date(entry.event.sale_start_at)) }}</dd></div>
          <div><dt>Kết thúc bán</dt><dd>{{ dateFormat.format(new Date(entry.event.sale_end_at)) }}</dd></div>
        </template>
      </dl>
      <AdminTicketTypeManager v-if="expandedId === entry.event.id && !formOpen"
        :event="entry.event" @busy="setTicketBusy" />
      <p v-if="entry.uncertain" class="auth-error" role="alert">
        Dữ liệu có thể đã thay đổi. Vui lòng xem lại chi tiết hoặc tải lại danh sách.
      </p>
      <div class="event-actions">
        <button type="button" class="button-secondary" :disabled="formOpen || actionId !== null || detailId !== null || ticketBusy" @click="openEvent(entry)">
          {{ expandedId === entry.event.id ? 'Ẩn chi tiết' : 'Xem chi tiết' }}
        </button>
        <button type="button" class="button-secondary" :disabled="entry.uncertain || formOpen || actionId !== null || detailId !== null || ticketBusy" @click="openEvent(entry, true)">Chỉnh sửa</button>
        <button v-if="entry.event.status === 'DRAFT'" type="button" :disabled="entry.uncertain || formOpen || actionId !== null || detailId !== null || ticketBusy" @click="transition(entry, 'publish')">
          {{ actionId === entry.event.id ? 'Đang xử lý…' : 'Xuất bản' }}
        </button>
        <button v-if="['DRAFT', 'PUBLISHED'].includes(entry.event.status)" type="button" class="button-secondary"
          :disabled="entry.uncertain || formOpen || actionId !== null || detailId !== null || ticketBusy" @click="transition(entry, 'cancel')">Hủy sự kiện</button>
      </div>
    </div>
    <PaginationControls
      v-if="!loading && !errorMessage && pagination.total"
      :current-page="pagination.current_page"
      :last-page="pagination.last_page"
      :total="pagination.total"
      :from="pagination.from"
      :to="pagination.to"
      :loading="loading || formOpen || actionId !== null || detailId !== null || ticketBusy"
      noun="sự kiện"
      @change="load"
    />
  </section>
</template>

<style scoped>
.admin-page { max-width: 900px; display: grid; gap: var(--space-4); }
.page-heading, .event-actions { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); }
.page-heading { justify-content: space-between; }
.event-card { padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); overflow-wrap: anywhere; }
.filters { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); }
dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: var(--space-3); margin: var(--space-4) 0; }
dt { font-weight: 700; }
dd { margin: 0; white-space: pre-wrap; }
.event-actions { margin-top: var(--space-4); }
.event-image-preview {
  display: block;
  width: 180px;
  max-height: 120px;
  object-fit: cover;
  border-radius: 8px;
}
</style>
