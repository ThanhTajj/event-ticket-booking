export const DEFAULT_CLIENT_TIMEZONE = 'Asia/Ho_Chi_Minh'

const LEGACY_TIMEZONE_ALIASES = {
  'Asia/Saigon': 'Asia/Ho_Chi_Minh',
  'Asia/Calcutta': 'Asia/Kolkata',
  'Asia/Katmandu': 'Asia/Kathmandu',
  'Asia/Rangoon': 'Asia/Yangon',
  'Europe/Kiev': 'Europe/Kyiv',
}

// Accept only named IANA identifiers (e.g. Asia/Ho_Chi_Minh, UTC, Etc/GMT-7) and reject numeric offsets like +07:00.
const IANA_TIMEZONE_PATTERN = /^(UTC|GMT|[A-Za-z_]+(?:\/[A-Za-z0-9_+-]+)+)$/

export function isValidIanaTimezone(value) {
  if (typeof value !== 'string') return false

  const trimmed = value.trim()
  if (!trimmed || !IANA_TIMEZONE_PATTERN.test(trimmed)) {
    return false
  }

  try {
    new Intl.DateTimeFormat('en-US', { timeZone: trimmed })
    return true
  } catch {
    return false
  }
}

export function normalizeIanaTimezone(value, fallback = DEFAULT_CLIENT_TIMEZONE) {
  if (typeof value !== 'string') return fallback

  const trimmed = value.trim()
  if (!trimmed) return fallback

  const canonical = LEGACY_TIMEZONE_ALIASES[trimmed] || trimmed
  return isValidIanaTimezone(canonical) ? canonical : fallback
}

export function resolveClientTimezone() {
  try {
    const detected = Intl.DateTimeFormat().resolvedOptions().timeZone
    return normalizeIanaTimezone(detected, DEFAULT_CLIENT_TIMEZONE)
  } catch {
    return DEFAULT_CLIENT_TIMEZONE
  }
}
