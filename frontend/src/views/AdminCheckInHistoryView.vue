<script setup>
import { inject, onMounted, ref } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'
import { checkInError, listCheckIns } from '../services/checkInService'
import { formatStatus, requestError } from '../services/display'
import PaginationControls from '../components/common/PaginationControls.js'

const busy = inject('adminBusy', ref(false))
const auth = inject('adminAuth', null)
const route = useRoute()
const router = useRouter()
const checkIns = ref([])
const loading = ref(false)
const errorMessage = ref('')
const requestedPage = ref(Math.max(1, parseInt(route?.query?.page, 10) || 1))
const pagination = ref({ current_page: 1, last_page: 1, per_page: 15, total: 0, from: null, to: null })
const dateFormat = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'medium', timeStyle: 'short' })

function formatDate(value) {
  if (!value) return 'Không có'
  return dateFormat.format(new Date(value))
}

async function load(page = requestedPage.value) {
  if (loading.value) return

  requestedPage.value = Math.max(1, page)
  syncUrl()
  loading.value = true
  busy.value = true
  errorMessage.value = ''
  try {
    let result = await listCheckIns({ page: requestedPage.value, perPage: 15 })
    if (requestedPage.value > result.pagination.last_page) {
      requestedPage.value = result.pagination.last_page
      syncUrl()
      result = await listCheckIns({ page: requestedPage.value, perPage: 15 })
    }
    checkIns.value = result.checkIns
    pagination.value = result.pagination
  } catch (error) {
    checkIns.value = []
    errorMessage.value = error.code === 'INVALID_CHECK_IN_RESPONSE'
      ? checkInError(error)
      : requestError(error)
  } finally {
    loading.value = false
    busy.value = false
  }
}

function syncUrl() {
  if (!router) return
  const query = { ...route.query }
  if (requestedPage.value > 1) query.page = String(requestedPage.value)
  else delete query.page
  router.replace({ query })
}

onMounted(() => load(requestedPage.value))

onBeforeRouteLeave(() => {
  if (busy.value && auth?.isAuthenticated) return false
})

if (router) onBeforeRouteUpdate((to) => {
  const nextPage = Math.max(1, parseInt(to.query.page, 10) || 1)
  if (nextPage !== requestedPage.value) load(nextPage)
})
</script>

<template>
  <section class="admin-page" aria-labelledby="check-in-history-title">
    <div class="page-heading">
      <div>
        <p class="eyebrow">Quản trị</p>
        <h1 id="check-in-history-title">Lịch sử check-in</h1>
        <p>Theo dõi các lượt check-in theo thứ tự từ mới nhất đến cũ nhất.</p>
      </div>
      <RouterLink :to="{ name: 'admin-check-in' }" class="button button-secondary">
        Mở trang check-in
      </RouterLink>
    </div>

    <div v-if="loading" class="state-box" role="status" aria-live="polite">
      <span class="spinner" aria-hidden="true"></span>
      Đang tải trang lịch sử {{ requestedPage }}…
    </div>

    <div v-else-if="errorMessage" class="state-box error-state" role="alert">
      <h2>Không thể tải lịch sử check-in</h2>
      <p>{{ errorMessage }}</p>
      <button type="button" @click="load(requestedPage)">Thử lại</button>
    </div>

    <div v-else-if="!checkIns.length" class="state-box" role="status">
      <h2>Chưa có lịch sử check-in</h2>
      <p>Các lượt check-in thành công sẽ được hiển thị tại đây.</p>
    </div>

    <template v-else>
      <div class="table-summary">
        <strong>{{ pagination.total }} lượt check-in</strong>
        <span>Trang {{ pagination.current_page }} / {{ pagination.last_page }}</span>
      </div>
      <div class="history-table-wrapper">
        <table>
          <thead>
            <tr>
              <th scope="col">Mã vé</th>
              <th scope="col">Sự kiện</th>
              <th scope="col">Loại vé</th>
              <th scope="col">Thời gian check-in</th>
              <th scope="col">Người thực hiện</th>
              <th scope="col">Thông tin bổ sung</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="checkIn in checkIns" :key="checkIn.id">
              <td data-label="Mã vé"><strong>{{ checkIn.ticket.ticket_code }}</strong></td>
              <td data-label="Sự kiện">
                <strong>{{ checkIn.ticket.event.name }}</strong>
                <small>{{ checkIn.ticket.event.location }}</small>
              </td>
              <td data-label="Loại vé">{{ checkIn.ticket.ticket_type.name }}</td>
              <td data-label="Thời gian check-in">
                <time :datetime="checkIn.checked_in_at">{{ formatDate(checkIn.checked_in_at) }}</time>
              </td>
              <td data-label="Người thực hiện">{{ checkIn.checked_in_by.name }}</td>
              <td data-label="Thông tin bổ sung">
                <details>
                  <summary>Xem chi tiết</summary>
                  <dl>
                    <div><dt>Mã đơn</dt><dd>{{ checkIn.ticket.booking.code }}</dd></div>
                    <div><dt>Trạng thái đơn</dt><dd>{{ formatStatus(checkIn.ticket.booking.status) }}</dd></div>
                    <div><dt>Trạng thái vé</dt><dd>{{ formatStatus(checkIn.ticket.status) }}</dd></div>
                    <div><dt>Phát hành</dt><dd>{{ formatDate(checkIn.ticket.issued_at) }}</dd></div>
                    <div><dt>Slug sự kiện</dt><dd>{{ checkIn.ticket.event.slug }}</dd></div>
                    <div><dt>Bắt đầu sự kiện</dt><dd>{{ formatDate(checkIn.ticket.event.start_at) }}</dd></div>
                    <div><dt>Kết thúc sự kiện</dt><dd>{{ formatDate(checkIn.ticket.event.end_at) }}</dd></div>
                  </dl>
                </details>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <PaginationControls
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        :from="pagination.from"
        :to="pagination.to"
        :loading="loading"
        noun="lượt check-in"
        @change="load"
      />
    </template>
  </section>
</template>

<style scoped>
.admin-page { display: grid; gap: var(--space-5); max-width: 1180px; }
.page-heading { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: var(--space-4); }
.page-heading p:not(.eyebrow) { margin-top: var(--space-2); color: var(--color-text-muted); }
.state-box { padding: var(--space-8); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); text-align: center; }
.state-box h2 { margin-bottom: var(--space-2); }
.state-box p { color: var(--color-text-muted); }
.state-box button { margin-top: var(--space-4); }
.error-state { border-color: #fecaca; background: #fff7f7; }
.spinner { display: inline-block; width: 1rem; height: 1rem; margin-right: var(--space-2); border: 2px solid var(--color-border); border-top-color: var(--color-primary); border-radius: 50%; vertical-align: text-bottom; animation: spin 0.8s linear infinite; }
.table-summary { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-3); }
.table-summary { color: var(--color-text-muted); }
.history-table-wrapper { overflow-x: auto; border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); margin: 10px 0; }
table { width: 100%; border-collapse: collapse; }
th, td { padding: var(--space-4); border-bottom: 1px solid var(--color-border); text-align: left; vertical-align: top; }
th { color: var(--color-text-muted); background: rgba(79, 70, 229, 0.04); font-size: 0.875rem; }
tr:last-child td { border-bottom: 0; }
td strong, td small { display: block; }
td small { margin-top: var(--space-1); color: var(--color-text-muted); }
details { min-width: 180px; }
summary { color: var(--color-primary); cursor: pointer; font-weight: 650; }
dl { display: grid; gap: var(--space-2); margin-top: var(--space-3); }
dl div { display: grid; grid-template-columns: minmax(90px, auto) 1fr; gap: var(--space-2); }
dt { color: var(--color-text-muted); font-weight: 650; }
dd { margin: 0; overflow-wrap: anywhere; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (max-width: 820px) {
  .history-table-wrapper { overflow: visible; border: 0; background: transparent; }
  table, tbody, tr, td { display: block; width: 100%; }
  thead { display: none; }
  tbody { display: grid; gap: var(--space-4); }
  tr { padding: var(--space-4); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); }
  td { display: grid; grid-template-columns: minmax(120px, 0.7fr) minmax(0, 1.3fr); gap: var(--space-3); padding: var(--space-2) 0; border: 0; overflow-wrap: anywhere; }
  td::before { content: attr(data-label); color: var(--color-text-muted); font-weight: 650; }
  details { min-width: 0; }
}
@media (max-width: 520px) {
  .page-heading .button { width: 100%; }
  .table-summary { align-items: flex-start; flex-direction: column; }
  td { grid-template-columns: 1fr; gap: var(--space-1); }
  dl div { grid-template-columns: 1fr; gap: 0; }
}
@media (prefers-reduced-motion: reduce) {
  .spinner { animation: none; }
}
</style>
