import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { readFile } from 'node:fs/promises'
import { createServer } from 'vite'
import QRCode from 'qrcode'

let vite, ticketQr

before(async () => {
  vite = await createServer({ server: { host: '127.0.0.1', port: 0 }, appType: 'custom', logLevel: 'silent' })
  await vite.listen()
  ticketQr = await vite.ssrLoadModule('/src/services/ticketQr.js')
})

after(async () => {
  if (vite) await vite.close()
})

function ticket(id, ticketCode) {
  return {
    id,
    booking_item_id: 12,
    ticket_code: ticketCode,
    status: 'VALID',
    issued_at: '2026-12-16T06:38:49.000000Z',
  }
}

test('each confirmed ticket produces a QR from its exact ticket code', async () => {
  const first = ticket(3, 'TK-BEACAB0C4BA8779564E330F597E9FADC')
  const second = ticket(4, 'TK-565F27BDC5B80E25AC4DA77C9B7F381C')
  const booking = { status: 'CONFIRMED', tickets: [first, second] }

  const visible = ticketQr.confirmedTickets(booking)
  assert.equal(visible.length, 2)
  assert.equal(ticketQr.ticketQrPayload(visible[0]), first.ticket_code)
  assert.equal(ticketQr.ticketQrPayload(visible[1]), second.ticket_code)

  const firstQr = await ticketQr.createTicketQrDataUrl(visible[0])
  const secondQr = await ticketQr.createTicketQrDataUrl(visible[1])
  assert.match(firstQr, /^data:image\/png;base64,/)
  assert.match(secondQr, /^data:image\/png;base64,/)
  assert.equal(firstQr, await QRCode.toDataURL(first.ticket_code, ticketQr.TICKET_QR_OPTIONS))
  assert.equal(secondQr, await QRCode.toDataURL(second.ticket_code, ticketQr.TICKET_QR_OPTIONS))
  assert.notEqual(firstQr, secondQr)
})

test('tickets are not available for QR before confirmation or without ticket records', () => {
  for (const status of ['PENDING_PAYMENT', 'EXPIRED', 'CANCELLED', 'PAYMENT_REVIEW']) {
    assert.deepEqual(ticketQr.confirmedTickets({
      status,
      tickets: [ticket(3, 'TK-ONE')],
    }), [])
  }

  assert.deepEqual(ticketQr.confirmedTickets({ status: 'CONFIRMED', tickets: [] }), [])
  assert.deepEqual(ticketQr.confirmedTickets({ status: 'CONFIRMED' }), [])
})

test('missing and invalid ticket codes do not generate a QR or throw', async () => {
  for (const value of [undefined, null, '', ' ', 42, {}, `TK-${'A'.repeat(101)}`]) {
    const malformed = { id: 3, ticket_code: value }
    assert.equal(ticketQr.ticketQrPayload(malformed), null)
    assert.equal(await ticketQr.createTicketQrDataUrl(malformed), null)
  }
})

test('both ticket views use the shared card for each confirmed ticket', async () => {
  const [detail, result, card, qr] = await Promise.all([
    readFile(new URL('../src/views/BookingDetailView.vue', import.meta.url), 'utf8'),
    readFile(new URL('../src/views/PaymentResultView.vue', import.meta.url), 'utf8'),
    readFile(new URL('../src/components/tickets/TicketCard.vue', import.meta.url), 'utf8'),
    readFile(new URL('../src/components/tickets/TicketQRCode.vue', import.meta.url), 'utf8'),
  ])

  assert.match(detail, /v-for="ticket in issuedTickets"/)
  assert.match(result, /v-for="ticket in issuedTickets"/)
  assert.match(card, /<TicketQRCode :ticket="ticket"/)
  assert.match(qr, /createTicketQrDataUrl\(props\.ticket\)/)
  assert.doesNotMatch(qr, /booking|payment|user|email|phone/)
})
