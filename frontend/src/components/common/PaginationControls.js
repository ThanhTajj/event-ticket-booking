import { computed, defineComponent, h } from 'vue'

export default defineComponent({
  name: 'PaginationControls',
  props: {
    currentPage: { type: Number, required: true },
    lastPage: { type: Number, required: true },
    total: { type: Number, required: true },
    from: { type: Number, default: null },
    to: { type: Number, default: null },
    loading: { type: Boolean, default: false },
    noun: { type: String, default: 'bản ghi' },
  },
  emits: ['change'],
  setup(props, { emit }) {
    const pageItems = computed(() => {
      if (props.lastPage <= 7) {
        return Array.from({ length: props.lastPage }, (_, index) => index + 1)
      }

      const candidates = new Set([
        1,
        props.currentPage - 1,
        props.currentPage,
        props.currentPage + 1,
        props.lastPage,
      ])
      const pages = [...candidates]
        .filter((page) => page >= 1 && page <= props.lastPage)
        .sort((a, b) => a - b)
      const items = []

      for (const page of pages) {
        const previous = items.at(-1)
        if (typeof previous === 'number' && page - previous > 1) items.push(`ellipsis-${page}`)
        items.push(page)
      }

      return items
    })

    const range = computed(() => {
      if (props.total === 0) return `Tổng số 0 ${props.noun}`
      if (props.from == null || props.to == null) return `Tổng số ${props.total} ${props.noun}`
      return `Hiển thị ${props.from}–${props.to} trên tổng số ${props.total} ${props.noun}`
    })

    function changePage(page) {
      if (
        props.loading ||
        page < 1 ||
        page > props.lastPage ||
        page === props.currentPage
      ) return

      emit('change', page)
    }

    return () => h('div', { class: 'pagination-controls' }, [
      h('p', { class: 'pagination-range' }, [
        `Trang ${props.currentPage} / ${props.lastPage} · ${range.value}`,
      ]),
      h('nav', { class: 'pagination-nav', 'aria-label': 'Phân trang' }, [
        h('button', {
          type: 'button',
          disabled: props.loading || props.currentPage <= 1,
          onClick: () => changePage(props.currentPage - 1),
        }, 'Trước'),
        h('div', { class: 'page-numbers', 'aria-label': 'Chọn trang' },
          pageItems.value.map((item) => typeof item === 'string'
            ? h('span', { class: 'ellipsis', 'aria-hidden': 'true', key: item }, '…')
            : h('button', {
                type: 'button',
                class: ['page-number', { active: item === props.currentPage }],
                'aria-current': item === props.currentPage ? 'page' : undefined,
                disabled: props.loading,
                key: item,
                onClick: () => changePage(item),
              }, String(item)))),
        h('button', {
          type: 'button',
          disabled: props.loading || props.currentPage >= props.lastPage,
          onClick: () => changePage(props.currentPage + 1),
        }, 'Tiếp theo'),
      ]),
    ])
  },
})
