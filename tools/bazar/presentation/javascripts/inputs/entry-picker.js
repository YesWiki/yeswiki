// Entry picker input: every entry a field offers, loaded once from its address into a scrolling list that only draws the rows in sight,
// filtered on title and details as one types. The chosen entries are the form inputs, shown as chips above the list.
const ROW_HEIGHT = 34
const OVERSCAN = 6
const loads = new Map()

/** The rows [tag, title, details] at an address, fetched once per page whatever the number of pickers using it. */
function rowsAt(url) {
  if (!loads.has(url)) {
    loads.set(
      url,
      fetch(url, { credentials: 'same-origin' }).then((response) => {
        if (!response.ok) throw new Error(response.statusText)
        return response.json()
      }),
    )
  }
  return loads.get(url)
}

/** Lower case text without accents, to match what one types. */
function folded(text) {
  return text
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
}

/** A label with its {placeholders} replaced. */
function label(template, values) {
  return template.replace(/\{(\w+)\}/g, (_, key) => values[key] ?? '')
}

class EntryPicker {
  constructor(root) {
    this.root = root
    this.name = root.dataset.name
    this.multiple = root.dataset.multiple === '1'
    this.chips = root.querySelector('.entry-picker-chosen')
    this.search = root.querySelector('.entry-picker-search')
    this.count = root.querySelector('.entry-picker-count')
    this.viewport = root.querySelector('.entry-picker-viewport')
    this.spacer = root.querySelector('.entry-picker-spacer')
    this.list = root.querySelector('.entry-picker-rows')
    this.chosen = new Map(
      [...this.chips.children].map((chip) => [
        chip.dataset.id,
        chip.querySelector('span').textContent,
      ]),
    )
    this.rows = []
    this.shown = []
    this.active = -1
    this.chips.addEventListener('click', (event) => {
      const button = event.target.closest('.entry-picker-remove')
      if (button) this.unchoose(button.closest('.entry-picker-chip').dataset.id)
    })
    this.search.addEventListener('input', () => this.filter())
    this.search.addEventListener('keydown', (event) => this.onKey(event))
    this.viewport.addEventListener('scroll', () => this.draw())
    this.list.addEventListener('mousedown', (event) => event.preventDefault())
    this.list.addEventListener('click', (event) => {
      const option = event.target.closest('.entry-picker-option')
      if (option) this.toggle(this.shown[Number(option.dataset.index)])
    })
    rowsAt(root.dataset.url)
      .then((rows) => {
        this.rows = rows.map(([id, title, detail]) => ({
          id,
          title,
          detail,
          key: folded(`${title} ${detail}`),
        }))
        this.filter()
      })
      .catch(() => {
        this.count.textContent = root.dataset.labelError
      })
  }

  /** Keeps the rows matching every word typed, and draws the list again from its top. */
  filter() {
    const words = folded(this.search.value).split(/\s+/).filter(Boolean)
    this.shown = words.length
      ? this.rows.filter((row) => words.every((word) => row.key.includes(word)))
      : this.rows
    this.active = words.length && this.shown.length ? 0 : -1
    this.count.textContent = words.length
      ? label(this.root.dataset.labelFiltered, {
          count: this.shown.length,
          total: this.rows.length,
        })
      : label(this.root.dataset.labelCount, { count: this.rows.length })
    this.spacer.style.height = `${this.shown.length * ROW_HEIGHT}px`
    this.viewport.scrollTop = 0
    this.draw()
  }

  /** Draws the rows in sight, and a few around them. */
  draw() {
    const first = Math.max(
      0,
      Math.floor(this.viewport.scrollTop / ROW_HEIGHT) - OVERSCAN,
    )
    const last = Math.min(
      this.shown.length,
      first + Math.ceil(this.viewport.clientHeight / ROW_HEIGHT) + 2 * OVERSCAN,
    )
    this.list.style.transform = `translateY(${first * ROW_HEIGHT}px)`
    this.list.replaceChildren(
      ...this.shown.slice(first, last).map((row, offset) => {
        const index = first + offset
        const chosen = this.chosen.has(row.id)
        const option = document.createElement('div')
        option.className = `entry-picker-option${index === this.active ? ' active' : ''}`
        option.setAttribute('role', 'option')
        option.setAttribute('aria-selected', chosen ? 'true' : 'false')
        option.dataset.index = index
        option.style.height = `${ROW_HEIGHT}px`
        const mark = document.createElement('span')
        mark.className = 'entry-picker-mark'
        const title = document.createElement('span')
        title.className = 'entry-picker-title'
        title.textContent = row.title
        option.append(mark, title)
        if (row.detail) {
          const detail = document.createElement('span')
          detail.className = 'entry-picker-detail'
          detail.textContent = row.detail
          option.append(detail)
        }
        return option
      }),
    )
  }

  /** Arrow keys move through the list, Enter chooses the highlighted entry instead of sending the form. */
  onKey(event) {
    if (!['ArrowDown', 'ArrowUp', 'Enter'].includes(event.key)) return
    event.preventDefault()
    if (event.key === 'Enter') {
      if (this.shown[this.active]) this.toggle(this.shown[this.active])
      return
    }
    const step = event.key === 'ArrowDown' ? 1 : -1
    this.active = Math.min(
      this.shown.length - 1,
      Math.max(0, this.active + step),
    )
    const top = this.active * ROW_HEIGHT
    if (top < this.viewport.scrollTop) this.viewport.scrollTop = top
    else if (
      top + ROW_HEIGHT >
      this.viewport.scrollTop + this.viewport.clientHeight
    )
      this.viewport.scrollTop = top + ROW_HEIGHT - this.viewport.clientHeight
    this.draw()
  }

  /** Chooses an entry, or takes it back when it is chosen. */
  toggle(row) {
    if (this.chosen.has(row.id)) {
      this.unchoose(row.id)
      return
    }
    if (!this.multiple) {
      ;[...this.chosen.keys()].forEach((id) => this.unchoose(id, false))
    }
    this.chosen.set(row.id, row.title)
    this.chips.append(this.chip(row.id, row.title))
    this.changed()
  }

  /** Takes an entry out of the chosen ones. */
  unchoose(id, notify = true) {
    this.chosen.delete(id)
    ;[...this.chips.children]
      .filter((chip) => chip.dataset.id === id)
      .forEach((chip) => chip.remove())
    if (notify) this.changed()
  }

  /** The chip of a chosen entry, holding the input the form sends. */
  chip(id, title) {
    const chip = document.createElement('li')
    chip.className = 'entry-picker-chip'
    chip.dataset.id = id
    const input = document.createElement('input')
    input.hidden = true
    input.checked = true
    if (this.multiple) {
      input.type = 'checkbox'
      input.name = `${this.name}[${id}]`
      input.value = '1'
    } else {
      input.type = 'radio'
      input.name = this.name
      input.value = id
    }
    const text = document.createElement('span')
    text.textContent = title
    const remove = document.createElement('button')
    remove.type = 'button'
    remove.className = 'entry-picker-remove'
    remove.title = this.root.dataset.labelRemove
    remove.setAttribute(
      'aria-label',
      `${this.root.dataset.labelRemove} ${title}`,
    )
    remove.textContent = '×'
    chip.append(text, remove, input)
    return chip
  }

  /** Draws the marks again and tells the form an input changed. */
  changed() {
    this.draw()
    this.root.dispatchEvent(new Event('change', { bubbles: true }))
  }
}

document.querySelectorAll('.entry-picker:not([data-ready])').forEach((root) => {
  root.dataset.ready = '1'
  new EntryPicker(root)
})
