const statuses = {
  DRAFT: 'Bản nháp',
  PUBLISHED: 'Đã xuất bản',
  CANCELLED: 'Đã hủy',
  PENDING_PAYMENT: 'Chờ thanh toán',
  CONFIRMED: 'Đã xác nhận',
  EXPIRED: 'Đã hết hạn',
  PAYMENT_REVIEW: 'Chờ kiểm tra thanh toán',
  PENDING: 'Đang chờ xử lý',
  SUCCEEDED: 'Thành công',
  FAILED: 'Thất bại',
  REFUND_PENDING: 'Chờ hoàn tiền',
  REFUNDED: 'Đã hoàn tiền',
  ACTIVE: 'Đang hoạt động',
  INACTIVE: 'Ngừng hoạt động',
  VALID: 'Còn hiệu lực',
  USED: 'Đã sử dụng',
  VOID: 'Đã vô hiệu hóa',
  CHECKED_IN: 'Đã check-in',
  NOT_CHECKED_IN: 'Chưa check-in',
}

const errorCodes = {
  EVENT_NOT_STARTED: 'Sự kiện chưa bắt đầu.',
  EVENT_ENDED: 'Sự kiện đã kết thúc.',
}

export function formatStatus(status) {
  return statuses[status] || `Trạng thái không xác định (${status})`
}

export function formatStatusReason(reason) {
  const reasons = {
    'Booking created.': 'Đơn đặt vé đã được tạo.',
    'Booking cancelled by owner.': 'Chủ đơn đã hủy đặt vé.',
    'Booking expired after the payment deadline.': 'Đơn đặt vé đã hết hạn thanh toán.',
    'SePay payment confirmed.': 'Thanh toán SePay đã được xác nhận.',
    'Payment received after the booking could be confirmed.': 'Nhận được thanh toán sau khi đơn hết hạn hoặc đã hủy.',
    'Admin confirmed late payment and issued tickets.': 'Quản trị viên đã xác nhận thanh toán trễ và phát hành vé.',
    'Manual refund completed.': 'Đã hoàn tất hoàn tiền thủ công.',
  }
  if (typeof reason === 'string' && reason.startsWith('Manual refund completed (Ref: ')) {
    const ref = reason.slice('Manual refund completed (Ref: '.length).replace(/\)\.?$/, '')
    return `Đã hoàn tất hoàn tiền thủ công (Mã tham chiếu: ${ref}).`
  }
  return reasons[reason] || reason
}

export function validationErrors(errors) {
  const labels = {
    name: 'Họ tên',
    email: 'Email',
    password: 'Mật khẩu',
    password_confirmation: 'Xác nhận mật khẩu',
  }
  return Object.fromEntries(Object.keys(errors || {}).map((field) => [
    field,
    [field === 'email' && errors[field].some((message) => /already been taken/i.test(message))
      ? 'Email này đã được sử dụng.'
      : `${labels[field] || 'Thông tin này'} không hợp lệ. Vui lòng kiểm tra lại.`],
  ]))
}

export function requestError(error) {
  if (!error) return 'Đã xảy ra lỗi. Vui lòng thử lại sau.'

  const payload = error.apiData ?? error.response?.data ?? error.data ?? error
  const code = payload?.code ?? error.code
  const serverMessage = typeof payload?.message === 'string' ? payload.message.trim() : ''

  if (code && errorCodes[code]) {
    return errorCodes[code]
  }

  const status = error.apiStatus ?? error.response?.status
  if (status === 401) return 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.'
  if (status === 403) return 'Bạn không có quyền thực hiện thao tác này.'
  if (status === 422) return serverMessage || 'Thông tin không hợp lệ. Vui lòng kiểm tra lại.'

  if (serverMessage) return serverMessage

  if (!status && error.isAxiosError) {
    return 'Không thể kết nối đến máy chủ. Vui lòng thử lại.'
  }

  return 'Đã xảy ra lỗi. Vui lòng thử lại sau.'
}