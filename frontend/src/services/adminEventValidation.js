const requiredFields = {
  name: 'Tên sự kiện',
  slug: 'Slug',
  location: 'Địa điểm',
  start_at: 'Thời gian bắt đầu',
  end_at: 'Thời gian kết thúc',
  sale_start_at: 'Thời gian mở bán',
  sale_end_at: 'Thời gian kết thúc bán',
}

export const EVENT_IMAGE_MAX_BYTES = 5 * 1024 * 1024
export const EVENT_IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp']

export function validateEvent(form, image = null) {
  const errors = {}
  for (const [field, label] of Object.entries(requiredFields)) {
    if (!form[field].trim()) errors[field] = `Vui lòng nhập ${label.toLowerCase()}.`
  }
  for (const field of ['name', 'slug', 'location']) {
    if (form[field].trim().length > 255) errors[field] = 'Không được vượt quá 255 ký tự.'
  }
  if (image && !EVENT_IMAGE_MIME_TYPES.includes(image.type)) {
    errors.image = 'Chỉ chấp nhận ảnh JPG, JPEG, PNG hoặc WEBP.'
  } else if (image && image.size > EVENT_IMAGE_MAX_BYTES) {
    errors.image = 'Ảnh sự kiện không được lớn hơn 5 MB.'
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
  if (!errors.start_at && !errors.sale_end_at &&
      Date.parse(form.sale_end_at) > Date.parse(form.start_at)) {
    errors.sale_end_at = 'Thời gian kết thúc bán phải trước hoặc bằng thời gian bắt đầu sự kiện.'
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
    start_at: dateValue('start_at'),
    end_at: dateValue('end_at'),
    sale_start_at: dateValue('sale_start_at'),
    sale_end_at: dateValue('sale_end_at'),
  }
}

export function eventFormData(form, original = null, image = null, removeImage = false) {
  const data = new FormData()

  for (const [field, value] of Object.entries(eventPayload(form, original))) {
    data.append(field, value == null ? '' : value)
  }

  if (image) data.append('image', image)
  if (removeImage) data.append('remove_image', '1')

  return data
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
      : field === 'image'
        ? 'Ảnh không hợp lệ. Vui lòng chọn JPG, JPEG, PNG hoặc WEBP dung lượng tối đa 5 MB.'
      : field === 'sale_end_at' && errors[field].some((message) => /Thời gian kết thúc bán/)
        ? errors[field][0]
      : 'Thông tin này không hợp lệ. Vui lòng kiểm tra lại.',
  ]))
}
