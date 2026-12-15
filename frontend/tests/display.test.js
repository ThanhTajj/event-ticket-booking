import assert from 'node:assert/strict'
import { test } from 'node:test'
import { formatStatus, formatStatusReason, requestError, validationErrors } from '../src/services/display.js'

test('status labels are localized without changing unknown backend values', () => {
  assert.equal(formatStatus('PENDING_PAYMENT'), 'Chờ thanh toán')
  assert.equal(formatStatus('CONFIRMED'), 'Đã xác nhận')
  assert.equal(formatStatus('VALID'), 'Còn hiệu lực')
  assert.equal(formatStatus('NEW_STATUS'), 'Trạng thái không xác định (NEW_STATUS)')
  assert.equal(formatStatusReason('Booking cancelled by owner.'), 'Chủ đơn đã hủy đặt vé.')
  assert.equal(formatStatusReason('Lý do khác'), 'Lý do khác')
})

test('backend validation and connection errors are displayed in Vietnamese', () => {
  assert.deepEqual(validationErrors({
    email: ['The email has already been taken.'],
    password: ['The password field is required.'],
  }), {
    email: ['Email này đã được sử dụng.'],
    password: ['Mật khẩu không hợp lệ. Vui lòng kiểm tra lại.'],
  })
  assert.match(requestError({ isAxiosError: true }), /Không thể kết nối/)
  assert.match(requestError({ apiStatus: 403 }), /không có quyền/)
})
