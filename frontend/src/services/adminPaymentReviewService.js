import api from './api'
import { requestError } from './display'
import { parsePagination } from './pagination'
import {
  isAdminPaymentReviewDetail,
  isAdminPaymentReviewSummary,
  validateManualRefundInput,
  validatePaymentReviewFilters,
  validateRejectReason,
} from './adminPaymentReviewValidation'

const ERROR_MESSAGES = {
  BOOKING_NOT_IN_PAYMENT_REVIEW: 'Đơn đặt vé không còn ở trạng thái chờ kiểm tra thanh toán.',
  BOOKING_ALREADY_CONFIRMED: 'Đơn đặt vé này đã được xác nhận hoặc đã phát hành vé trước đó.',
  PAYMENT_NOT_SUCCEEDED: 'Không có giao dịch thanh toán thành công hợp lệ cho đơn đặt vé này.',
  PAYMENT_AMOUNT_MISMATCH: 'Số tiền thanh toán thực nhận không khớp với tổng tiền đơn đặt vé.',
  EVENT_NOT_ELIGIBLE: 'Sự kiện đã kết thúc hoặc không còn ở trạng thái xuất bản.',
  BOOKING_ITEMS_MISSING: 'Đơn đặt vé không có hạng vé nào để phát hành.',
  TICKET_TYPE_UNAVAILABLE: 'Một hoặc nhiều loại vé của đơn không còn hoạt động.',
  INSUFFICIENT_INVENTORY: 'Số lượng vé tồn kho còn lại không đủ để xác nhận đơn đặt vé.',
  BOOKING_NOT_CANCELLED_FOR_REFUND: 'Chỉ có thể ghi nhận hoàn tiền cho đơn đặt vé đã bị hủy để hoàn tiền.',
  PAYMENT_ALREADY_REFUNDED: 'Giao dịch thanh toán này đã được ghi nhận hoàn tiền trước đó.',
  PAYMENT_NOT_REFUND_PENDING: 'Không tìm thấy giao dịch đang chờ hoàn tiền thủ công.',
}

const ELIGIBILITY_REASON_LABELS = {
  BOOKING_NOT_IN_PAYMENT_REVIEW: 'Đơn đặt vé không ở trạng thái chờ kiểm tra thanh toán.',
  BOOKING_ALREADY_CONFIRMED: 'Đơn đặt vé đã được xác nhận hoặc đã cấp vé.',
  PAYMENT_NOT_SUCCEEDED: 'Chưa có giao dịch thanh toán trạng thái Thành công (SUCCEEDED).',
  PAYMENT_AMOUNT_MISMATCH: 'Số tiền thanh toán không khớp với tổng tiền đơn đặt vé.',
  EVENT_NOT_ELIGIBLE: 'Sự kiện không còn mở hoặc đã kết thúc.',
  BOOKING_ITEMS_MISSING: 'Đơn đặt vé thiếu thông tin chi tiết loại vé.',
  TICKET_TYPE_UNAVAILABLE: 'Loại vé đã ngừng hoạt động hoặc không thuộc sự kiện.',
  INSUFFICIENT_INVENTORY: 'Tồn kho vé còn lại không đủ để đáp ứng đơn đặt vé.',
}

function invalidResponse(message) {
  const error = new Error(message)
  error.code = 'INVALID_ADMIN_PAYMENT_REVIEW_RESPONSE'
  return error
}

export function formatEligibilityReason(code) {
  return ELIGIBILITY_REASON_LABELS[code] || code
}

export async function listPaymentReviews(filters = {}, signal) {
  const validation = validatePaymentReviewFilters(filters)
  if (!validation.valid) {
    const firstMessage = Object.values(validation.errors)[0] || 'Bộ lọc kiểm tra thanh toán không hợp lệ.'
    throw invalidResponse(firstMessage)
  }

  const response = await api.get('/admin/payment-reviews', {
    requiresAuth: true,
    params: validation.params,
    signal,
  })

  const data = response.data?.data
  const pagination = parsePagination(data?.pagination)

  if (
    !Array.isArray(data?.payment_reviews) ||
    data.payment_reviews.some((item) => !isAdminPaymentReviewSummary(item)) ||
    !pagination
  ) {
    throw invalidResponse('Phản hồi danh sách kiểm tra thanh toán không hợp lệ.')
  }

  return {
    paymentReviews: data.payment_reviews,
    pagination,
  }
}

export async function fetchPaymentReview(identifier, signal) {
  const normalized = typeof identifier === 'number'
    ? String(identifier)
    : (typeof identifier === 'string' ? identifier.trim() : '')

  if (!normalized) {
    const error = new Error('Mã định danh đơn đặt vé không hợp lệ.')
    error.apiStatus = 404
    throw error
  }

  const response = await api.get(`/admin/payment-reviews/${encodeURIComponent(normalized)}`, {
    requiresAuth: true,
    signal,
  })

  const paymentReview = response.data?.data?.payment_review
  if (!isAdminPaymentReviewDetail(paymentReview)) {
    throw invalidResponse('Phản hồi chi tiết kiểm tra thanh toán không hợp lệ.')
  }

  return paymentReview
}

export async function confirmPaymentReview(identifier) {
  const response = await api.post(
    `/admin/payment-reviews/${encodeURIComponent(String(identifier).trim())}/confirm`,
    null,
    { requiresAuth: true },
  )

  const paymentReview = response.data?.data?.payment_review
  if (!isAdminPaymentReviewDetail(paymentReview)) {
    throw invalidResponse('Phản hồi xác nhận đơn đặt vé không hợp lệ.')
  }

  return paymentReview
}

export async function rejectPaymentReview(identifier, reason) {
  const validation = validateRejectReason(reason)
  if (!validation.valid) {
    throw invalidResponse(validation.error)
  }

  const response = await api.post(
    `/admin/payment-reviews/${encodeURIComponent(String(identifier).trim())}/reject`,
    { reason: validation.value },
    { requiresAuth: true },
  )

  const paymentReview = response.data?.data?.payment_review
  if (!isAdminPaymentReviewDetail(paymentReview)) {
    throw invalidResponse('Phản hồi từ chối đơn đặt vé không hợp lệ.')
  }

  return paymentReview
}

export async function completeManualRefund(identifier, input) {
  const validation = validateManualRefundInput(input)
  if (!validation.valid) {
    throw invalidResponse(validation.error)
  }

  const response = await api.post(
    `/admin/payment-reviews/${encodeURIComponent(String(identifier).trim())}/complete-refund`,
    validation.payload,
    { requiresAuth: true },
  )

  const paymentReview = response.data?.data?.payment_review
  if (!isAdminPaymentReviewDetail(paymentReview)) {
    throw invalidResponse('Phản hồi ghi nhận hoàn tiền thủ công không hợp lệ.')
  }

  return paymentReview
}

export function adminPaymentReviewError(error) {
  if (error?.code === 'INVALID_ADMIN_PAYMENT_REVIEW_RESPONSE') {
    return error.message || 'Phản hồi dữ liệu kiểm tra thanh toán không hợp lệ.'
  }

  const code = error?.apiCode || error?.response?.data?.code
  if (code && ERROR_MESSAGES[code]) {
    return ERROR_MESSAGES[code]
  }

  if (error?.apiStatus === 422 && error?.apiErrors) {
    const firstErrorList = Object.values(error.apiErrors)[0]
    if (Array.isArray(firstErrorList) && firstErrorList[0]) {
      return firstErrorList[0]
    }
  }

  if (error?.apiStatus === 404) {
    return 'Không tìm thấy đơn đặt vé thuộc diện kiểm tra thanh toán.'
  }
  if (!error?.apiStatus && error?.isAxiosError) {
    return 'Không thể kết nối đến máy chủ. Vui lòng thử lại.'
  }
  if (error?.apiStatus >= 500) {
    return 'Máy chủ hiện không khả dụng. Vui lòng thử lại sau.'
  }

  return requestError(error)
}
