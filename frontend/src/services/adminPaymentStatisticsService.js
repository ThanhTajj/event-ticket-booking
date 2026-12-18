import api from './api'
import { requestError } from './display'
import { parsePagination } from './pagination'
import {
  isPaymentStatisticsResponse,
  validateStatisticsFilters,
} from './adminPaymentStatisticsValidation'

function invalidResponse(message) {
  const error = new Error(message)
  error.code = 'INVALID_PAYMENT_STATISTICS_RESPONSE'
  return error
}

export async function fetchPaymentStatistics(filters = {}, signal) {
  const validation = validateStatisticsFilters(filters)
  if (!validation.valid) {
    const firstMessage = Object.values(validation.errors)[0] || 'Bộ lọc thống kê thanh toán không hợp lệ.'
    throw invalidResponse(firstMessage)
  }

  const response = await api.get('/admin/payment-statistics', {
    requiresAuth: true,
    params: validation.params,
    signal,
  })

  const data = response.data?.data
  if (!isPaymentStatisticsResponse(data)) {
    throw invalidResponse('Phản hồi dữ liệu thống kê thanh toán không hợp lệ.')
  }

  const pagination = data.by_event_pagination
    ? parsePagination(data.by_event_pagination)
    : {
        current_page: 1,
        last_page: 1,
        per_page: validation.params.per_page,
        total: data.by_event.length,
        from: data.by_event.length ? 1 : null,
        to: data.by_event.length ? data.by_event.length : null,
      }

  const transactions = Array.isArray(data.transactions) ? data.transactions : []
  const transactionsPagination = data.transactions_pagination
    ? parsePagination(data.transactions_pagination)
    : {
        current_page: 1,
        last_page: 1,
        per_page: validation.params.transactions_per_page || 15,
        total: transactions.length,
        from: transactions.length ? 1 : null,
        to: transactions.length ? transactions.length : null,
      }

  return {
    filters: data.filters,
    overview: data.overview,
    revenue_series: data.revenue_series,
    status_breakdown: data.status_breakdown,
    by_event: data.by_event,
    by_event_pagination: pagination,
    transactions,
    transactions_pagination: transactionsPagination,
  }
}

export function adminPaymentStatisticsError(error) {
  if (error?.code === 'INVALID_PAYMENT_STATISTICS_RESPONSE') {
    return error.message || 'Phản hồi dữ liệu thống kê thanh toán không hợp lệ.'
  }

  if (error?.apiStatus === 422 && error?.apiErrors) {
    const firstErrorList = Object.values(error.apiErrors)[0]
    if (Array.isArray(firstErrorList) && firstErrorList[0]) {
      return firstErrorList[0]
    }
  }

  if (!error?.apiStatus && error?.isAxiosError) {
    return 'Không thể kết nối đến máy chủ. Vui lòng thử lại.'
  }
  if (error?.apiStatus >= 500) {
    return 'Máy chủ hiện không khả dụng. Vui lòng thử lại sau.'
  }

  return requestError(error)
}
