<script setup>
import { inject, nextTick, onBeforeUnmount, ref } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import QrCameraScanner from '../components/check-in/QrCameraScanner.vue'
import LoadingState from '../components/common/LoadingState.vue'
import { canCheckInTicket, checkInError, checkInTicket, lookupTicket } from '../services/checkInService'
import { formatStatus } from '../services/display'
import { confirmDialog } from '../composables/useDialog'

const busy = inject('adminBusy')
const auth = inject('adminAuth')
const scanner = ref(null)
const manualInput = ref(null)
const ticketCode = ref('')
const ticket = ref(null)
const resultMessage = ref('')
const errorMessage = ref('')
const inputError = ref('')
const scannerStatus = ref('')
const lookupBusy = ref(false)
const checkInBusy = ref(false)
const completed = ref(false)
const scannedCode = ref('')
const dateFormat = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'medium', timeStyle: 'short' })

function normalizedCode(value) {
  return typeof value === 'string' ? value.trim() : ''
}

function validateInput() {
  const code = normalizedCode(ticketCode.value)
  if (!code) return 'Vui lòng nhập mã vé.'
  if (code.length > 100) return 'Mã vé không được vượt quá 100 ký tự.'
  return ''
}

async function lookup(fromScanner = false) {
  if (lookupBusy.value || checkInBusy.value) return
  inputError.value = validateInput()
  if (inputError.value) {
    errorMessage.value = ''
    return
  }

  const code = normalizedCode(ticketCode.value)
  if (fromScanner && scannedCode.value === code) return
  if (fromScanner) scannedCode.value = code

  lookupBusy.value = true
  busy.value = true
  ticket.value = null
  completed.value = false
  resultMessage.value = ''
  errorMessage.value = ''
  try {
    ticket.value = await lookupTicket(code)
    ticketCode.value = ticket.value.ticket_code
    if (ticket.value.check_in || ticket.value.status === 'USED') {
      completed.value = true
      resultMessage.value = 'Vé này đã được check-in.'
    } else if (!canCheckInTicket(ticket.value)) {
      completed.value = true
      errorMessage.value = 'Vé không đủ điều kiện để check-in.'
    }
  } catch (error) {
    errorMessage.value = checkInError(error)
  } finally {
    lookupBusy.value = false
    busy.value = false
  }
}

async function scanDecoded(code) {
  if (lookupBusy.value || checkInBusy.value) return
  ticketCode.value = normalizedCode(code)
  await lookup(true)
}

async function confirmCheckIn() {
  if (checkInBusy.value || lookupBusy.value || completed.value || !canCheckInTicket(ticket.value)) return
  return confirmDialog({
    title: 'Xác nhận check-in?',
    message: `Xác nhận check-in cho mã vé ${ticket.value.ticket_code}? Vé sẽ được đánh dấu là đã sử dụng.`,
    confirmLabel: 'Xác nhận check-in',
    cancelLabel: 'Quay lại',
    variant: 'warning',
    loadingLabel: 'Đang check-in…',
    onConfirm: async () => {
      checkInBusy.value = true
      busy.value = true
      errorMessage.value = ''
      resultMessage.value = ''
      try {
        const checkIn = await checkInTicket(ticket.value.ticket_code)
        ticket.value = {
          ...checkIn.ticket,
          check_in: {
            id: checkIn.id,
            checked_in_at: checkIn.checked_in_at,
            checked_in_by: checkIn.checked_in_by,
          },
        }
        completed.value = true
        resultMessage.value = 'Check-in thành công.'
      } catch (error) {
        errorMessage.value = checkInError(error)
        if (error.apiStatus === 409) completed.value = true
      } finally {
        checkInBusy.value = false
        busy.value = false
      }
    },
  })
}

async function nextTicket() {
  if (lookupBusy.value || checkInBusy.value) return
  ticketCode.value = ''
  ticket.value = null
  completed.value = false
  scannedCode.value = ''
  inputError.value = ''
  errorMessage.value = ''
  resultMessage.value = ''
  scanner.value?.reset()
  await nextTick()
  manualInput.value?.focus()
}

onBeforeRouteLeave(() => {
  if (busy.value && auth?.isAuthenticated) return false
})

onBeforeUnmount(() => {
  busy.value = false
})
</script>

<template>
  <section class="admin-page" aria-labelledby="admin-check-in-title">
    <div class="page-heading">
      <div>
        <p class="eyebrow">Quản trị</p>
        <h1 id="admin-check-in-title">Check-in vé</h1>
        <RouterLink :to="{ name: 'admin-check-in-history' }">Xem lịch sử check-in</RouterLink>
      </div>
      <p>Quét hoặc nhập mã để xác thực thông tin trước khi xác nhận check-in.</p>
    </div>

    <div class="check-in-grid">
      <QrCameraScanner
        ref="scanner"
        @decoded="scanDecoded"
        @status="scannerStatus = $event"
      />

      <section class="manual-panel" aria-labelledby="manual-check-in-title">
        <h2 id="manual-check-in-title">Nhập mã vé thủ công</h2>
        <form @submit.prevent="lookup(false)">
          <label for="check-in-ticket-code">Mã vé</label>
          <input
            id="check-in-ticket-code"
            ref="manualInput"
            v-model="ticketCode"
            type="text"
            maxlength="100"
            autocomplete="off"
            spellcheck="false"
            :disabled="lookupBusy || checkInBusy"
            :aria-invalid="Boolean(inputError)"
            aria-describedby="ticket-code-help"
            placeholder="Ví dụ: TK-ABC123"
          >
          <small id="ticket-code-help">Mã vé được dùng đúng một lần cho thao tác xác thực.</small>
          <p v-if="inputError" class="auth-error" role="alert">{{ inputError }}</p>
          <button type="submit" :disabled="lookupBusy || checkInBusy">
            {{ lookupBusy ? 'Đang xác thực…' : 'Xác thực mã vé' }}
          </button>
        </form>
      </section>
    </div>

    <p v-if="scannerStatus" class="scanner-status" role="status">{{ scannerStatus }}</p>
    <LoadingState v-if="lookupBusy" message="Đang xác thực mã vé…" />
    <p v-if="resultMessage" class="result-box success" role="status">{{ resultMessage }}</p>
    <p v-if="errorMessage" class="result-box error" role="alert">{{ errorMessage }}</p>

    <section v-if="ticket && !lookupBusy" class="ticket-result" aria-labelledby="ticket-result-title">
      <div class="result-heading">
        <div>
          <p class="eyebrow">Kết quả xác thực</p>
          <h2 id="ticket-result-title">{{ ticket.event.name }}</h2>
        </div>
        <span class="status-pill">{{ formatStatus(ticket.status) }}</span>
      </div>

      <dl>
        <div><dt>Mã vé</dt><dd>{{ ticket.ticket_code }}</dd></div>
        <div><dt>Loại vé</dt><dd>{{ ticket.ticket_type.name }}</dd></div>
        <div><dt>Địa điểm</dt><dd>{{ ticket.event.location }}</dd></div>
        <div><dt>Bắt đầu</dt><dd>{{ dateFormat.format(new Date(ticket.event.start_at)) }}</dd></div>
        <div><dt>Kết thúc</dt><dd>{{ dateFormat.format(new Date(ticket.event.end_at)) }}</dd></div>
        <div><dt>Trạng thái vé</dt><dd>{{ formatStatus(ticket.status) }}</dd></div>
        <div>
          <dt>Trạng thái check-in</dt>
          <dd v-if="ticket.check_in">Đã check-in lúc {{ dateFormat.format(new Date(ticket.check_in.checked_in_at)) }}</dd>
          <dd v-else>Chưa check-in</dd>
        </div>
      </dl>

      <p v-if="canCheckInTicket(ticket) && !completed" class="eligibility">
        Thông tin vé hợp lệ và chưa được check-in. Hệ thống sẽ kiểm tra lần cuối trước khi ghi nhận.
      </p>
      <div class="result-actions">
        <button
          v-if="canCheckInTicket(ticket) && !completed"
          type="button"
          :disabled="checkInBusy"
          @click="confirmCheckIn"
        >
          {{ checkInBusy ? 'Đang check-in…' : 'Xác nhận check-in' }}
        </button>
        <button v-else type="button" @click="nextTicket">Xử lý vé tiếp theo</button>
        <button
          v-if="canCheckInTicket(ticket) && !completed"
          type="button"
          class="button-secondary"
          :disabled="checkInBusy"
          @click="nextTicket"
        >
          Hủy và chọn vé khác
        </button>
      </div>
    </section>

    <section v-else-if="!lookupBusy && !errorMessage" class="empty-result" role="status">
      <h2>Chưa có vé được xác thực</h2>
      <p>Bắt đầu camera hoặc nhập mã vé thủ công để tiếp tục.</p>
    </section>
  </section>
</template>

<style scoped>
.admin-page { display: grid; gap: var(--space-5); max-width: 1120px; }
.page-heading { display: flex; flex-wrap: wrap; justify-content: space-between; gap: var(--space-4); }
.page-heading > p { max-width: 560px; color: var(--color-text-muted); }
.check-in-grid { display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(280px, 0.75fr); gap: var(--space-4); align-items: start; }
.manual-panel, .ticket-result, .empty-result { padding: var(--space-6); border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); }
.manual-panel form { display: grid; gap: var(--space-3); margin-top: var(--space-4); }
.manual-panel label { font-weight: 650; }
.manual-panel small, .scanner-status { color: var(--color-text-muted); }
.result-box { padding: var(--space-4); border-radius: var(--radius-sm); font-weight: 650; }
.result-box.success { color: #166534; background: #dcfce7; }
.result-box.error { color: #991b1b; background: #fee2e2; }
.ticket-result { display: grid; gap: var(--space-4); }
.result-heading, .result-actions { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); }
.result-heading { justify-content: space-between; }
.status-pill { padding: var(--space-2) var(--space-3); border-radius: 999px; color: var(--color-primary); background: rgba(79, 70, 229, 0.08); font-weight: 700; }
dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: var(--space-4); }
dt { margin-bottom: var(--space-1); color: var(--color-text-muted); font-weight: 650; }
dd { margin: 0; overflow-wrap: anywhere; }
.eligibility { color: #166534; }
.empty-result { color: var(--color-text-muted); text-align: center; }
.empty-result h2 { color: var(--color-text); }
@media (max-width: 840px) {
  .check-in-grid { grid-template-columns: 1fr; }
}
@media (max-width: 640px) {
  .manual-panel, .ticket-result, .empty-result { padding: var(--space-4); }
  .result-actions button { width: 100%; }
}
</style>
