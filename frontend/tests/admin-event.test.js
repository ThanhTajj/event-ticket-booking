import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { createServer } from 'vite'
import { eventFormData, eventFormValues, eventPayload, eventValidationErrors, validateEvent } from '../src/services/adminEventValidation.js'

const form = {
  name: ' Sự kiện ', slug: 'su-kien', description: '', location: 'Hà Nội',
  start_at: '2027-01-02T10:00', end_at: '2027-01-02T12:00',
  sale_start_at: '2027-01-01T10:00', sale_end_at: '2027-01-01T12:00',
}

test('validates required fields, ordering and image files', () => {
  assert.deepEqual(validateEvent(form), {})
  const errors = validateEvent({
    ...form, name: ' ', end_at: form.start_at, sale_end_at: form.sale_start_at,
  }, { type: 'text/plain', size: 100 })
  assert.ok(errors.name)
  assert.ok(errors.end_at)
  assert.ok(errors.sale_end_at)
  assert.match(errors.image, /JPG/)
  assert.ok(validateEvent({ ...form, start_at: 'invalid' }).start_at)
  assert.match(validateEvent(form, { type: 'image/png', size: 5 * 1024 * 1024 + 1 }).image, /5 MB/)
})

test('sale end must not follow event start while equality is allowed', () => {
  assert.deepEqual(validateEvent({
    ...form,
    start_at: '2027-01-02T10:00',
    sale_end_at: '2027-01-02T09:59',
  }), {})
  assert.deepEqual(validateEvent({
    ...form,
    start_at: '2027-01-02T10:00',
    sale_end_at: '2027-01-02T10:00',
  }), {})
  assert.match(validateEvent({
    ...form,
    start_at: '2027-01-02T10:00',
    sale_end_at: '2027-01-02T10:01',
  }).sale_end_at, /trước hoặc bằng/)
})

test('sale end and event start are compared by instant across timezones', () => {
  assert.deepEqual(validateEvent({
    ...form,
    start_at: '2027-01-02T10:00:00+07:00',
    sale_end_at: '2027-01-02T03:00:00Z',
  }), {})
  assert.match(validateEvent({
    ...form,
    start_at: '2027-01-02T10:00:00+07:00',
    sale_end_at: '2027-01-02T03:00:01Z',
  }).sale_end_at, /trước hoặc bằng/)
})

test('creation payload includes only allowed fields and converts local time to UTC', () => {
  const payload = eventPayload({ ...form, status: 'PUBLISHED', created_by: 3 })
  assert.equal(payload.name, 'Sự kiện')
  assert.equal(payload.start_at, new Date(form.start_at).toISOString())
  assert.equal(payload.description, null)
  assert.equal('status' in payload, false)
  assert.equal('created_by' in payload, false)
})

test('backend validation errors are localized', () => {
  assert.deepEqual(eventValidationErrors({
    slug: ['The slug has already been taken.'],
    location: ['The location field is required.'],
  }), {
    slug: 'Slug này đã được sử dụng.',
    location: 'Thông tin này không hợp lệ. Vui lòng kiểm tra lại.',
  })
  assert.equal(eventValidationErrors({
    sale_end_at: ['Thời gian kết thúc bán phải trước hoặc bằng thời gian bắt đầu sự kiện.'],
  }).sale_end_at, 'Thời gian kết thúc bán phải trước hoặc bằng thời gian bắt đầu sự kiện.')
})

test('event form data contains multipart fields and the selected image', () => {
  const image = new File(['image'], 'banner.png', { type: 'image/png' })
  const payload = eventFormData(form, null, image, false)
  assert.equal(payload.get('name'), 'Sự kiện')
  assert.equal(payload.get('image'), image)
  assert.equal(payload.has('remove_image'), false)
  assert.equal(payload.has('image_path'), false)
})

let vite
let api
let createEvent
let updateEvent
let publishEvent
let cancelEvent
let eventActionError
let listEvents
let getEvent

const draft = {
  id: 8, name: 'Sự kiện', slug: 'su-kien', description: null, location: 'Hà Nội', image_path: null,
  start_at: '2027-01-02T03:00:30.123Z', end_at: '2027-01-02T05:00:30.123Z',
  sale_start_at: '2027-01-01T03:00:00.000Z', sale_end_at: '2027-01-01T05:00:00.000Z', status: 'DRAFT',
}

before(async () => {
  vite = await createServer({ server: { host: '127.0.0.1', port: 0 }, appType: 'custom', logLevel: 'silent' })
  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  const service = await vite.ssrLoadModule('/src/services/adminEventService.js')
  ;({ createEvent, updateEvent, publishEvent, cancelEvent, eventActionError, listEvents, getEvent } = service)
})

after(async () => {
  if (vite) await vite.close()
})

test('admin queries send filters and pagination and parse list and detail', async () => {
  const requests = []
  api.defaults.adapter = async (config) => {
    requests.push(config)
    return config.url === '/admin/events'
      ? { data: { data: { events: [draft], pagination: { current_page: 2, last_page: 3, per_page: 15, total: 40 } } }, status: 200, config, headers: {} }
      : { data: { data: { event: draft } }, status: 200, config, headers: {} }
  }
  const result = await listEvents({ keyword: 'Hà Nội', status: 'DRAFT', page: 2, perPage: 15 })
  assert.deepEqual(result.events, [draft])
  assert.equal(result.pagination.total, 40)
  assert.deepEqual(requests[0].params, { keyword: 'Hà Nội', status: 'DRAFT', page: 2, per_page: 15 })
  assert.equal(requests[0].requiresAuth, true)
  assert.deepEqual(await getEvent(8), draft)
  assert.equal(requests[1].url, '/admin/events/8')
  assert.equal(requests[1].requiresAuth, true)
})

test('admin queries omit empty filters and reject malformed responses', async () => {
  let request
  api.defaults.adapter = async (config) => {
    request = config
    return { data: { data: { events: [], pagination: {} } }, status: 200, config, headers: {} }
  }
  await assert.rejects(listEvents({ keyword: '', status: '', page: 1, perPage: 15 }), /không hợp lệ/)
  assert.deepEqual(request.params, { page: 1, per_page: 15 })
  api.defaults.adapter = async (config) => ({
    data: { data: { event: { ...draft, id: 9 } } }, status: 200, config, headers: {},
  })
  await assert.rejects(getEvent(8), /không hợp lệ/)
})

test('create calls protected admin endpoint and returns the draft', async () => {
  let request
  api.defaults.adapter = async (config) => {
    request = config
    return { data: { data: { event: draft } }, status: 201, config, headers: {} }
  }
  assert.deepEqual(await createEvent(eventPayload(form)), draft)
  assert.equal(request.url, '/admin/events')
  assert.equal(request.method, 'post')
  assert.equal(request.requiresAuth, true)
  assert.equal(JSON.parse(request.data).created_by, undefined)
})

test('edit date values round-trip without losing seconds or timezone', () => {
  const values = eventFormValues(draft)
  const payload = eventPayload(values)
  assert.equal(payload.start_at, draft.start_at)
  assert.equal(payload.end_at, draft.end_at)
})

test('unchanged edit dates retain their original instant during an ambiguous local hour', () => {
  const previous = process.env.TZ
  process.env.TZ = 'America/New_York'
  try {
    const event = { ...draft, start_at: '2027-11-07T06:30:00.000000Z' }
    const values = eventFormValues(event)
    assert.notEqual(new Date(values.start_at).toISOString(), '2027-11-07T06:30:00.000Z')
    assert.equal(eventPayload(values, event).start_at, event.start_at)
  } finally {
    if (previous === undefined) delete process.env.TZ
    else process.env.TZ = previous
  }
})

test('update, publish and cancel call the protected endpoints and return updated data', async () => {
  const requests = []
  api.defaults.adapter = async (config) => {
    requests.push(config)
    const status = config.url.endsWith('/publish') ? 'PUBLISHED'
      : config.url.endsWith('/cancel') ? 'CANCELLED' : 'DRAFT'
    return { data: { data: { event: { ...draft, status } } }, status: 200, config, headers: {} }
  }
  assert.equal((await updateEvent(8, { name: 'Tên mới' })).id, 8)
  assert.equal((await publishEvent(8)).status, 'PUBLISHED')
  assert.equal((await cancelEvent(8)).status, 'CANCELLED')
  assert.deepEqual(requests.map(({ method, url, requiresAuth }) => [method, url, requiresAuth]), [
    ['patch', '/admin/events/8', true],
    ['post', '/admin/events/8/publish', true],
    ['post', '/admin/events/8/cancel', true],
  ])
})

test('multipart update uses method spoofing and preserves the image when none is selected', async () => {
  let request
  api.defaults.adapter = async (config) => {
    request = config
    return { data: { data: { event: draft } }, status: 200, config, headers: {} }
  }
  const payload = eventFormData(form, draft)
  await updateEvent(8, payload)
  assert.equal(request.method, 'post')
  assert.equal(request.url, '/admin/events/8')
  assert.equal(request.data.get('_method'), 'PATCH')
  assert.equal(request.data.has('image'), false)
  assert.equal(request.data.has('remove_image'), false)
})

test('mutation rejects wrong event or status and localizes booking conflicts', async () => {
  api.defaults.adapter = async (config) => ({
    data: { data: { event: { ...draft, id: 9 } } }, status: 200, config, headers: {},
  })
  await assert.rejects(updateEvent(8, {}), /không hợp lệ/)
  await assert.rejects(publishEvent(8), /không hợp lệ/)
  assert.match(eventActionError({ apiCode: 'EVENT_HAS_BOOKINGS' }), /đã có đơn đặt vé/)
  assert.match(eventActionError({ apiCode: 'EVENT_STATUS_CONFLICT' }), /đã thay đổi/)
})

test('create rejects an invalid response instead of reporting success', async () => {
  api.defaults.adapter = async (config) => ({
    data: { data: { event: { id: 8, status: 'PUBLISHED' } } }, status: 201, config, headers: {},
  })
  await assert.rejects(createEvent(eventPayload(form)), /không hợp lệ/)
})
