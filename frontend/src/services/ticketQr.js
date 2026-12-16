import QRCode from 'qrcode'

const MAX_TICKET_CODE_LENGTH = 100

export const TICKET_QR_OPTIONS = Object.freeze({
  errorCorrectionLevel: 'M',
  margin: 4,
  width: 320,
  color: {
    dark: '#111827',
    light: '#ffffff',
  },
})

export function ticketQrPayload(ticket) {
  const value = ticket?.ticket_code
  if (
    typeof value !== 'string' ||
    value.length === 0 ||
    value.length > MAX_TICKET_CODE_LENGTH ||
    value !== value.trim()
  ) {
    return null
  }

  return value
}

export function confirmedTickets(booking) {
  if (booking?.status !== 'CONFIRMED' || !Array.isArray(booking.tickets)) return []
  return booking.tickets
}

export async function createTicketQrDataUrl(ticket) {
  const payload = ticketQrPayload(ticket)
  if (payload === null) return null
  return QRCode.toDataURL(payload, TICKET_QR_OPTIONS)
}
