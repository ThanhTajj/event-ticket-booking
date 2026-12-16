export function ticketTypeFormValues(ticketType = null) {
  const localDate = (value) => {
    if (!value) return ''
    const date = new Date(value)
    const pad = (number, width = 2) => String(number).padStart(width, '0')
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}` +
      `T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}.` +
      `${pad(date.getMilliseconds(), 3)}`
  }

  return {
    name: ticketType?.name || '',
    description: ticketType?.description || '',
    price: ticketType?.price || '',
    total_quantity: ticketType ? String(ticketType.total_quantity) : '',
    sale_start_at: localDate(ticketType?.sale_start_at),
    sale_end_at: localDate(ticketType?.sale_end_at),
    status: ticketType?.status || 'ACTIVE',
  }
}

export function validateTicketType(form, existing = null) {
  const errors = {}
  if (!form.name.trim()) errors.name = 'Vui lòng nhập tên loại vé.'
  if (form.name.trim().length > 255) errors.name = 'Tên loại vé không được vượt quá 255 ký tự.'

  const price = Number(form.price)
  if (form.price === '' || !Number.isFinite(price) || price < 0) {
    errors.price = 'Giá vé phải là số lớn hơn hoặc bằng 0.'
  } else if (!/^\d+(?:\.\d{1,2})?$/.test(String(form.price))) {
    errors.price = 'Giá vé chỉ được có tối đa 2 chữ số thập phân.'
  }

  const totalQuantity = Number(form.total_quantity)
  const committedQuantity = existing
    ? existing.reserved_quantity + existing.sold_quantity
    : 0
  if (!Number.isInteger(totalQuantity) || totalQuantity < 1) {
    errors.total_quantity = 'Tổng số lượng phải là số nguyên lớn hơn 0.'
  } else if (totalQuantity < committedQuantity) {
    errors.total_quantity = `Tổng số lượng không được thấp hơn ${committedQuantity} vé đã giữ và đã bán.`
  }

  for (const field of ['sale_start_at', 'sale_end_at']) {
    if (form[field] && !Number.isFinite(Date.parse(form[field]))) {
      errors[field] = 'Thời gian không hợp lệ.'
    }
  }
  if (!errors.sale_start_at && !errors.sale_end_at && form.sale_start_at && form.sale_end_at &&
      Date.parse(form.sale_end_at) <= Date.parse(form.sale_start_at)) {
    errors.sale_end_at = 'Thời gian kết thúc bán phải sau thời gian bắt đầu bán.'
  }
  if (!['ACTIVE', 'INACTIVE'].includes(form.status)) {
    errors.status = 'Trạng thái không hợp lệ.'
  }
  return errors
}

export function ticketTypePayload(form, original = null) {
  const originalValues = original ? ticketTypeFormValues(original) : null
  const dateValue = (field) => {
    if (!form[field]) return null
    if (originalValues && form[field] === originalValues[field]) return original[field]
    return new Date(form[field]).toISOString()
  }

  return {
    name: form.name.trim(),
    description: form.description.trim() || null,
    price: Number(form.price),
    total_quantity: Number(form.total_quantity),
    sale_start_at: dateValue('sale_start_at'),
    sale_end_at: dateValue('sale_end_at'),
    status: form.status,
  }
}

export function ticketTypeValidationErrors(errors) {
  return Object.fromEntries(Object.keys(errors || {}).map((field) => [
    field,
    field === 'total_quantity' && errors[field].some((message) => /reserved|sold|less than/i.test(message))
      ? 'Tổng số lượng không được thấp hơn số vé đã giữ và đã bán.'
      : 'Thông tin này không hợp lệ. Vui lòng kiểm tra lại.',
  ]))
}
