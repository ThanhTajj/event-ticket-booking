import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { readFile } from 'node:fs/promises'
import { createServer } from 'vite'

let vite, api, service
const requests = []

before(async () => {
  vite = await createServer({
    server: { host: '127.0.0.1', port: 0 },
    appType: 'custom',
    logLevel: 'silent',
  })
  await vite.listen()
  api = (await vite.ssrLoadModule('/src/services/api.js')).default
  service = await vite.ssrLoadModule('/src/services/ticketService.js')
})

after(async () => {
  if (vite) await vite.close()
})

function installAdapter(handler) {
  requests.length = 0
  api.defaults.adapter = async (config) => {
    requests.push({ url: config.url, params: config.params, authorization: config.headers.get('Authorization') })
    const result = handler(config)
    const response = { data: result.data, status: result.status || 200, headers: {}, config }
    if (response.status >= 400) {
      const error = new Error('Request failed')
      error.config = config
      error.response = response
      throw error
    }
    return response
  }
}

function ticket(id, code) {
  return {
    id,
    ticket_code: code,
    status: 'VALID',
    issued_at: '2026-12-16T06:38:49.000000Z',
    booking: { code: `BK-${id}`, status: 'CONFIRMED' },
    ticket_type: { id: 2, name: 'Vé thường' },
    event: {
      id: 1,
      name: 'Sự kiện kiểm thử',
      slug: 'su-kien-kiem-thu',
      location: 'Hà Nội',
      start_at: '2026-12-20T10:00:00.000000Z',
      end_at: '2026-12-20T12:00:00.000000Z',
    },
  }
}

test('ticket list validates and preserves each ticket response', async () => {
  const tickets = [
    ticket(3, 'TK-BEACAB0C4BA8779564E330F597E9FADC'),
    ticket(4, 'TK-565F27BDC5B80E25AC4DA77C9B7F381C'),
  ]
  installAdapter(() => ({
    data: {
      data: {
        tickets,
        pagination: { current_page: 1, last_page: 1, per_page: 15, total: 2 },
      },
    },
  }))

  const result = await service.fetchTickets(1)
  assert.deepEqual(result.tickets.map(({ id, ticket_code }) => ({ id, ticket_code })), [
    { id: 3, ticket_code: tickets[0].ticket_code },
    { id: 4, ticket_code: tickets[1].ticket_code },
  ])
  assert.equal(result.pagination.total, 2)
  assert.equal(requests[0].url, '/tickets')
  assert.equal(requests[0].params.page, 1)
})

test('empty list is valid and malformed list fails explicitly', async () => {
  installAdapter(() => ({
    data: {
      data: {
        tickets: [],
        pagination: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
      },
    },
  }))
  assert.equal((await service.fetchTickets(1)).tickets.length, 0)

  installAdapter(() => ({ data: { data: { tickets: [] } } }))
  await assert.rejects(service.fetchTickets(1), (error) => error.code === 'INVALID_TICKET_RESPONSE')
})

test('ticket detail loads exact ticket and localizes not found', async () => {
  const value = ticket(4, 'TK-565F27BDC5B80E25AC4DA77C9B7F381C')
  installAdapter(() => ({ data: { data: { ticket: value } } }))
  assert.equal((await service.fetchTicket(4)).ticket_code, value.ticket_code)
  assert.equal(requests[0].url, '/tickets/4')

  installAdapter(() => ({ status: 404, data: { message: 'Not found.' } }))
  await assert.rejects(service.fetchTicket(999), (error) => {
    assert.equal(error.apiStatus, 404)
    assert.match(service.ticketError(error), /không tồn tại|không thuộc/)
    return true
  })
})

test('ticket code missing or malformed remains safe for QR component handling', async () => {
  for (const value of [undefined, null, '', 42, { wrong: true }]) {
    const result = ticket(3, value)
    installAdapter(() => ({ data: { data: { ticket: result } } }))
    assert.equal((await service.fetchTicket(3)).ticket_code, value)
  }
})

test('ticket pages include loading empty error states and reuse TicketCard', async () => {
  const [list, detail] = await Promise.all([
    readFile(new URL('../src/views/MyTicketsView.vue', import.meta.url), 'utf8'),
    readFile(new URL('../src/views/TicketDetailView.vue', import.meta.url), 'utf8'),
  ])

  assert.match(list, /<LoadingState/)
  assert.match(list, /<ErrorState/)
  assert.match(list, /<EmptyState/)
  assert.match(list, /v-for="ticket in tickets"/)
  assert.match(list, /<TicketCard :ticket="ticket"/)
  assert.match(list, /name: 'ticket-detail'/)
  assert.match(detail, /<TicketCard :ticket="ticket"/)
  assert.match(detail, /Không tìm thấy vé/)
})
