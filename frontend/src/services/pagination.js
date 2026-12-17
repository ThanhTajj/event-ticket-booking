function isNonNegativeInteger(value) {
  return Number.isInteger(value) && value >= 0
}

function isPositiveInteger(value) {
  return Number.isInteger(value) && value >= 1
}

export function parsePagination(value) {
  if (
    !value ||
    !isPositiveInteger(value.current_page) ||
    !isPositiveInteger(value.last_page) ||
    !isPositiveInteger(value.per_page) ||
    !isNonNegativeInteger(value.total)
  ) {
    return null
  }

  const from = value.from
  const to = value.to
  if (
    (from !== null && from !== undefined && !isPositiveInteger(from)) ||
    (to !== null && to !== undefined && !isNonNegativeInteger(to)) ||
    (value.next_page_url != null && typeof value.next_page_url !== 'string') ||
    (value.prev_page_url != null && typeof value.prev_page_url !== 'string')
  ) {
    return null
  }

  return {
    current_page: value.current_page,
    last_page: value.last_page,
    per_page: value.per_page,
    total: value.total,
    from: Object.hasOwn(value, 'from')
      ? from
      : (value.total === 0 ? null : (value.current_page - 1) * value.per_page + 1),
    to: Object.hasOwn(value, 'to')
      ? to
      : (value.total === 0 ? null : Math.min(value.current_page * value.per_page, value.total)),
    next_page_url: value.next_page_url ?? null,
    prev_page_url: value.prev_page_url ?? null,
  }
}
