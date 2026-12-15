<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { fetchEvents } from '../services/eventService'
import { requestError } from '../services/display'
import EventGrid from '../components/events/EventGrid.vue'
import LoadingState from '../components/common/LoadingState.vue'
import ErrorState from '../components/common/ErrorState.vue'
import EmptyState from '../components/common/EmptyState.vue'

const DEBOUNCE_MS = 400
const PER_PAGE = 9

const route = useRoute()
const router = useRouter()

const keywordInput = ref(typeof route.query.keyword === 'string' ? route.query.keyword : '')
const keyword = ref(keywordInput.value.trim())
const page = ref(Math.max(1, parseInt(route.query.page, 10) || 1))

const events = ref([])
const pagination = ref({ currentPage: 1, lastPage: 1, total: 0 })
const loading = ref(false)
const errorMessage = ref('')

let debounceTimer = null
let controller = null

const hasKeyword = computed(() => keyword.value !== '')
const canPrev = computed(() => !loading.value && pagination.value.currentPage > 1)
const canNext = computed(
  () => !loading.value && pagination.value.currentPage < pagination.value.lastPage,
)

function syncUrl() {
  const query = {}
  if (keyword.value) query.keyword = keyword.value
  if (page.value > 1) query.page = String(page.value)
  router.replace({ query })
}

async function load() {
  controller?.abort()
  const current = new AbortController()
  controller = current

  loading.value = true
  errorMessage.value = ''

  try {
    const result = await fetchEvents(
      { keyword: keyword.value, page: page.value, perPage: PER_PAGE },
      current.signal,
    )
    if (controller !== current) return

    // Page beyond the last one (e.g. stale URL): go to the last valid page.
    if (page.value > result.pagination.lastPage) {
      page.value = Math.max(1, result.pagination.lastPage)
      syncUrl()
      return load()
    }

    events.value = result.events
    pagination.value = result.pagination
  } catch (error) {
    if (controller !== current || error.code === 'ERR_CANCELED') return

    errorMessage.value = requestError(error)
  } finally {
    if (controller === current) loading.value = false
  }
}

function onSearchInput() {
  clearTimeout(debounceTimer)
  debounceTimer = setTimeout(applySearch, DEBOUNCE_MS)
}

function applySearch() {
  clearTimeout(debounceTimer)
  const next = keywordInput.value.trim()
  if (next === keyword.value) return

  keyword.value = next
  page.value = 1
  syncUrl()
  load()
}

function clearSearch() {
  keywordInput.value = ''
  applySearch()
}

function goToPage(target) {
  if (target === pagination.value.currentPage || target < 1 || target > pagination.value.lastPage) {
    return
  }
  page.value = target
  syncUrl()
  load()
  window.scrollTo({ top: 0 })
}

onMounted(load)

onBeforeUnmount(() => {
  clearTimeout(debounceTimer)
  controller?.abort()
})
</script>

<template>
  <section class="events-page" aria-labelledby="events-title">
    <header class="page-header">
      <div>
        <h1 id="events-title">Khám phá sự kiện</h1>
        <p class="page-description">Tìm sự kiện sắp diễn ra theo tên hoặc địa điểm.</p>
      </div>

      <form class="search" role="search" @submit.prevent="applySearch">
        <label class="search-label" for="event-search">Tìm kiếm sự kiện</label>
        <input
          id="event-search"
          v-model="keywordInput"
          type="search"
          maxlength="255"
          placeholder="Tìm theo tên hoặc địa điểm"
          autocomplete="off"
          @input="onSearchInput"
        />
      </form>
    </header>

    <LoadingState v-if="loading && events.length === 0" />

    <ErrorState v-else-if="errorMessage" :message="errorMessage" @retry="load" />

    <EmptyState
      v-else-if="events.length === 0"
      :title="hasKeyword ? 'Không tìm thấy sự kiện phù hợp' : 'Chưa có sự kiện nào'"
      :description="
        hasKeyword
          ? `Không tìm thấy sự kiện nào cho “${keyword}”.`
          : 'Hiện chưa có sự kiện nào được xuất bản. Vui lòng quay lại sau.'
      "
    >
      <button v-if="hasKeyword" class="button-secondary" type="button" @click="clearSearch">
        Xóa tìm kiếm
      </button>
    </EmptyState>

    <template v-else>
      <div :class="{ 'is-refreshing': loading }" :aria-busy="loading">
        <EventGrid :events="events" />
      </div>

      <nav class="pagination" aria-label="Phân trang">
        <button type="button" :disabled="!canPrev" @click="goToPage(pagination.currentPage - 1)">
          Trước
        </button>
        <span class="pagination-status" aria-live="polite">
          Trang {{ pagination.currentPage }} / {{ pagination.lastPage }}
        </span>
        <button type="button" :disabled="!canNext" @click="goToPage(pagination.currentPage + 1)">
          Tiếp theo
        </button>
      </nav>
    </template>
  </section>
</template>

<style scoped>
.events-page {
  width: min(calc(100% - 2 * var(--space-6)), var(--container-width));
  margin: 0 auto;
  padding: var(--space-8) 0 var(--space-12);
}

.page-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: var(--space-4);
  margin-bottom: var(--space-8);
}

.page-description {
  margin-top: var(--space-2);
  color: var(--color-text-muted);
}

.search {
  flex: 1 1 280px;
  max-width: 420px;
}

.search-label {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}

.is-refreshing {
  opacity: 0.6;
  transition: opacity 0.15s ease;
}

.pagination {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: var(--space-4);
  margin-top: var(--space-8);
}

.pagination-status {
  color: var(--color-text-muted);
  font-weight: 600;
}

.pagination button:disabled {
  cursor: not-allowed;
  opacity: 0.5;
}

@media (max-width: 600px) {
  .search {
    max-width: none;
  }
}
</style>
