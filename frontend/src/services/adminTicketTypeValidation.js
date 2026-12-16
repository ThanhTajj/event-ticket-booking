export function ticketTypeFormValues(ticketType = null) {
  return {
    name: ticketType?.name || '',
    description: ticketType?.description || '',
    price: ticketType?.price || '',
    total_quantity: ticketType ? String(ticketType.total_quantity) : '',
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

  if (!['ACTIVE', 'INACTIVE'].includes(form.status)) {
    errors.status = 'Trạng thái không hợp lệ.'
  }
  return errors
}

export function ticketTypePayload(form) {
  return {
    name: form.name.trim(),
    description: form.description.trim() || null,
    price: Number(form.price),
    total_quantity: Number(form.total_quantity),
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
