import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { test } from 'node:test'

test('ended or unavailable event detail is localized and does not render booking controls', async () => {
  const source = await readFile(new URL('../src/views/EventDetailView.vue', import.meta.url), 'utf8')
  const [unavailableBranch] = source.split('<template v-else-if="event">').slice(0, 1)
  const bookingBranch = source.split('<template v-else-if="event">')[1]

  assert.match(unavailableBranch, /Sự kiện không khả dụng/)
  assert.match(unavailableBranch, /Sự kiện đã kết thúc/)
  assert.doesNotMatch(unavailableBranch, /@click="continueSelection"/)
  assert.match(bookingBranch, /@click="continueSelection"/)
})
