const requiredFields = {
  name: 'Tên sự kiện',
  slug: 'Slug',
  location: 'Địa điểm',
  start_at: 'Thời gian bắt đầu',
  end_at: 'Thời gian kết thúc',
  sale_start_at: 'Thời gian mở bán',
  sale_end_at: 'Thời gian kết thúc bán',
}

export function validateEvent(form) {
  const errors = {}
  for (const [field, label] of Object.entries(requiredFields)) {
    if (!form[field].trim()) errors[field] = `Vui lòng nhập ${label.toLowerCase()}.`
  }
  for (const field of ['name', 'slug', 'location']) {
    if (form[field].trim().length > 255) errors[field] = 'Không được vượt quá 255 ký tự.'
  }
  const imagePath = form.image_path.trim()
  if (imagePath.length > 1024 || /^(\/|.*\\)/.test(imagePath) ||
      /(^|\/)\.\.(\/|$)/.test(imagePath) || /^[a-z][a-z\d+.-]*:\/\//i.test(imagePath)) {
    errors.image_path = 'Vui lòng nhập đường dẫn lưu trữ tương đối hợp lệ, tối đa 1024 ký tự.'
  }
  for (const field of ['start_at', 'end_at', 'sale_start_at', 'sale_end_at']) {
    if (form[field] && !Number.isFinite(Date.parse(form[field]))) {
      errors[field] = 'Thời gian không hợp lệ.'
    }
  }
  for (const [start, end] of [['start_at', 'end_at'], ['sale_start_at', 'sale_end_at']]) {
    if (!errors[start] && !errors[end] && Date.parse(form[end]) <= Date.parse(form[start])) {
      errors[end] = 'Thời gian kết thúc phải sau thời gian bắt đầu.'
    }
  }
  return errors
}

export function eventPayload(form, original = null) {
  const originalValues = original ? eventFormValues(original) : null
  const dateValue = (field) => originalValues && form[field] === originalValues[field]
    ? original[field]
    : new Date(form[field]).toISOString()
  return {
    name: form.name.trim(),
    slug: form.slug.trim(),
    description: form.description.trim() || null,
    location: form.location.trim(),
    image_path: form.image_path.trim() || null,
    start_at: dateValue('start_at'),
    end_at: dateValue('end_at'),
    sale_start_at: dateValue('sale_start_at'),
    sale_end_at: dateValue('sale_end_at'),
  }
}

export function eventFormValues(event) {
  const localDate = (value) => {
    const date = new Date(value)
    const pad = (number, width = 2) => String(number).padStart(width, '0')
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}` +
      `T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}.${pad(date.getMilliseconds(), 3)}`
  }
  return {
    name: event.name,
    slug: event.slug,
    description: event.description || '',
    location: event.location,
    image_path: event.image_path || '',
    start_at: localDate(event.start_at),
    end_at: localDate(event.end_at),
    sale_start_at: localDate(event.sale_start_at),
    sale_end_at: localDate(event.sale_end_at),
  }
}

export function eventValidationErrors(errors) {
  return Object.fromEntries(Object.keys(errors || {}).map((field) => [
    field,
    field === 'slug' && errors[field].some((message) => /already been taken/i.test(message))
      ? 'Slug này đã được sử dụng.'
      : 'Thông tin này không hợp lệ. Vui lòng kiểm tra lại.',
  ]))
}
