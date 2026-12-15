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
}

export function formatStatus(status) {
  return statuses[status] || `Trạng thái không xác định (${status})`
}

export function formatStatusReason(reason) {
  const reasons = {
    'Booking created.': 'Đơn đặt vé đã được tạo.',
    'Booking cancelled by owner.': 'Chủ đơn đã hủy đặt vé.',
    'Booking expired after the payment deadline.': 'Đơn đặt vé đã hết hạn thanh toán.',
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
  if (error.apiStatus === 401) return 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.'
  if (error.apiStatus === 403) return 'Bạn không có quyền thực hiện thao tác này.'
  if (error.apiStatus === 422) return 'Thông tin không hợp lệ. Vui lòng kiểm tra lại.'
  if (!error.apiStatus && error.isAxiosError) return 'Không thể kết nối đến máy chủ. Vui lòng thử lại.'
  return 'Đã xảy ra lỗi. Vui lòng thử lại sau.'
}
