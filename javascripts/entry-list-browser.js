// Filters, sorts and pages an exported entry list in the browser, where no
// server answers its forms. The index it reads is drawn by EntryListAction.
;(function () {
  const REDRAWN = '.yw-entry-map, .yw-entry-calendar'
  const HEADING = /(^|\s)(yw-items__year|letter-title)(\s|$)/

  const plain = (text) =>
    text
      .normalize('NFD')
      .replace(/\p{Diacritic}/gu, '')
      .toLowerCase()

  /** A typed search as alternatives, each a list of words that must or must not be there. */
  function parse(phrase) {
    return phrase
      .split('|')
      .map((part) =>
        [...part.matchAll(/(-?)(?:"([^"]+)"|(\S+))/g)].map((found) => ({
          excluded: found[1] === '-',
          word: plain(found[2] ?? found[3]),
        })),
      )
      .filter((words) => words.length)
  }

  function matches(text, alternatives) {
    return (
      !alternatives.length ||
      alternatives.some((words) =>
        words.every(({ excluded, word }) => text.includes(word) !== excluded),
      )
    )
  }

  ywInitEach('.yw-entry-list', (root) => {
    const holder = root.querySelector(':scope > .yw-entry-list__index')
    if (!holder) return
    const index = JSON.parse(holder.textContent)
    const results = root.querySelector('.yw-entry-list__results')
    const list = results.querySelector('.entry-list > .list')
    const toolbar = root.querySelector('.yw-entry-list__toolbar')
    const facets = results.querySelector('form.filters')
    const tables = [...list.querySelectorAll('table[data-yw-datatable]')]
    const items = index.entries.map((entry) => ({
      ...entry,
      text: plain(entry.text),
      nodes: [
        ...new Set([
          ...list.querySelectorAll('[data-yw-list-entry]'),
          ...tables.flatMap((table) => table.ywRows ?? []),
        ]),
      ].filter((node) => node.dataset.ywListEntry === entry.tag),
    }))
    const inTable = (node) =>
      !node.parentElement || tables.some((table) => table.contains(node))
    const sources = [...list.querySelectorAll('template[data-yw-list-source]')]
    let page = 1

    function checkedFacets() {
      const checked = {}
      if (!facets) return checked
      new FormData(facets).forEach((value, name) => {
        const found = /^facet\[([^\]]+)\](\[\])?$/.exec(name)
        if (!found || !value) return
        const values = found[2] ? [value] : value.split(',')
        checked[found[1]] = [...(checked[found[1]] ?? []), ...values]
      })
      return checked
    }

    function asked() {
      const fields = toolbar ? new FormData(toolbar) : new FormData()
      return {
        keywords: fields.get('keywords') ?? '',
        sort: fields.get('sort') ?? '',
        form: fields.get('selectedID') ?? '',
        facets: checkedFacets(),
      }
    }

    const choices = new Map(
      [...(facets?.querySelectorAll('[data-yw-tag-input-options]') ?? [])].map(
        (widget) => [widget, JSON.parse(widget.dataset.ywTagInputOptions)],
      ),
    )

    function recount(found) {
      if (!facets) return
      choices.forEach((offered, widgetParam) => {
        const widget = widgetParam
        const holder = widget.querySelector('[data-yw-tag-input-value]')
        const name = /^facet\[([^\]]+)\]/.exec(holder.name)[1]
        const left = Object.entries(offered)
          .map(([value, label]) => {
            const count = found.filter((item) =>
              item.facets[name]?.includes(value),
            ).length
            return [value, label.replace(/\(\d+\)$/, `(${count})`), count]
          })
          .filter(
            ([value, , count]) =>
              count || holder.value.split(',').includes(value),
          )
        widget.dataset.ywTagInputOptions = JSON.stringify(
          Object.fromEntries(left),
        )
      })
      const nodes = [...facets.querySelectorAll('.facet-node')]
      nodes.reverse().forEach((nodeParam) => {
        const node = nodeParam
        const box = node.querySelector('.filter-checkbox')
        const name = /^facet\[([^\]]+)\]/.exec(box.name)[1]
        const count = found.filter((item) =>
          item.facets[name]?.includes(box.value),
        ).length
        node.querySelector('.nb').textContent = count
        const useless =
          count === 0 &&
          !box.checked &&
          !node.querySelector('.facet-node .filter-checkbox:checked')
        node.style.display = useless ? 'none' : ''
      })
    }

    let drawnTags = items.map((item) => item.tag).join()

    function redraw(shown) {
      const tags = new Set(shown.map((item) => item.tag))
      if ([...tags].join() === drawnTags) return
      drawnTags = [...tags].join()
      sources.forEach((source) => {
        const fresh = source.content.firstElementChild.cloneNode(true)
        const data = fresh.querySelector('script[type="application/json"]')
        const setup = JSON.parse(data.textContent)
        ;['points', 'events'].forEach((key) => {
          if (setup[key]) {
            setup[key] = setup[key].filter((drawn) => tags.has(drawn.tag))
          }
        })
        data.textContent = JSON.stringify(setup)
        const drawn = source.nextElementSibling
        if (drawn?.matches(REDRAWN)) drawn.replaceWith(fresh)
        fresh.dispatchEvent(new CustomEvent('htmx:load', { bubbles: true }))
      })
    }

    function hideEmptyGroups() {
      const groups = new Set()
      items.forEach((item) =>
        item.nodes.forEach((node) => {
          if (inTable(node)) return
          for (
            let group = node.parentElement;
            group && group !== list;
            group = group.parentElement
          ) {
            groups.add(group)
          }
        }),
      )
      groups.forEach((groupParam) => {
        const group = groupParam
        const alive = [...group.querySelectorAll('[data-yw-list-entry]')].some(
          (node) => node.style.display !== 'none',
        )
        group.style.display = alive ? '' : 'none'
      })
      new Set(
        items.flatMap((item) => item.nodes.map((node) => node.parentElement)),
      ).forEach((parent) => {
        let heading = null
        ;[...(parent?.children ?? [])].forEach((childParam) => {
          const child = childParam
          if (HEADING.test(child.className) || /^H[1-6]$/.test(child.tagName)) {
            heading = child
            heading.style.display = 'none'
          } else if (
            heading &&
            child.matches('[data-yw-list-entry]') &&
            child.style.display !== 'none'
          ) {
            heading.style.display = ''
          }
        })
      })
    }

    function reorder(ordered) {
      const parents = new Map()
      ordered.forEach((item) =>
        item.nodes.forEach((node) => {
          if (inTable(node)) return
          parents.set(node.parentElement, [
            ...(parents.get(node.parentElement) ?? []),
            node,
          ])
        }),
      )
      parents.forEach((nodes, parent) => {
        const headed = [...parent.children].some(
          (child) =>
            HEADING.test(child.className) || /^H[1-6]$/.test(child.tagName),
        )
        if (headed) return
        const marks = nodes
          .map((node) => {
            const mark = document.createComment('')
            node.replaceWith(mark)
            return mark
          })
          .sort((a, b) =>
            a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING
              ? -1
              : 1,
          )
        marks.forEach((mark, position) => mark.replaceWith(nodes[position]))
      })
    }

    function drawPager(total) {
      root.querySelector('.bazar_numero')?.remove()
      if (total < 2) return
      const pager = document.createElement('div')
      pager.className = 'bazar_numero yw-text-center'
      const links = document.createElement('ul')
      links.className = 'yw-pagination'
      const add = (target, label) => {
        const item = document.createElement('li')
        item.className = `yw-pagination__item${label === target && target === page ? ' yw-pagination__item--active' : ''}`
        const link = document.createElement('a')
        link.className = 'yw-pagination__link'
        link.href = `?pageID=${target}`
        link.textContent = label
        link.dataset.page = target
        item.append(link)
        links.append(item)
      }
      const first =
        Math.floor((page - 1) / index.pagesShown) * index.pagesShown + 1
      if (page > 1) add(page - 1, index.labels.previous)
      for (
        let number = first;
        number < first + index.pagesShown && number <= total;
        number += 1
      ) {
        add(number, number)
      }
      if (page < total) add(page + 1, index.labels.next)
      pager.append(links)
      list.append(pager)
    }

    function remember(state) {
      const query = new URLSearchParams(window.location.search)
      ;[...query.keys()]
        .filter((name) =>
          /^(facet(\[.*)?|keywords|sort|selectedID|pageID)$/.test(name),
        )
        .forEach((name) => query.delete(name))
      if (state.keywords) query.set('keywords', state.keywords)
      if (state.sort) query.set('sort', state.sort)
      if (state.form) query.set('selectedID', state.form)
      Object.entries(state.facets).forEach(([name, values]) =>
        values.forEach((value) => query.append(`facet[${name}][]`, value)),
      )
      if (page > 1) query.set('pageID', page)
      const search = query.toString()
      window.history.replaceState(
        window.history.state,
        '',
        window.location.pathname +
          (search ? `?${search}` : '') +
          window.location.hash,
      )
    }

    const arrivedWith = window.location.search

    function recall() {
      const query = new URLSearchParams(arrivedWith)
      ;['keywords', 'sort', 'selectedID'].forEach((name) => {
        const field = toolbar?.elements[name]
        if (field && query.has(name)) field.value = query.get(name)
      })
      const wanted = {}
      query.forEach((value, name) => {
        const found = /^facet\[([^\]]+)\](\[\d*\])?$/.exec(name)
        if (!found) return
        const values = found[2] ? [value] : value.split(',')
        wanted[found[1]] = [...(wanted[found[1]] ?? []), ...values]
      })
      Object.entries(wanted).forEach(([name, values]) => {
        facets?.querySelectorAll('.filter-checkbox').forEach((boxParam) => {
          const box = boxParam
          if (box.name === `facet[${name}][]` && values.includes(box.value)) {
            box.checked = true
          }
        })
        const holder = facets?.elements[`facet[${name}]`]
        const widget = holder?.closest('[data-yw-tag-input]')
        values.forEach((value) =>
          widget?.dispatchEvent(
            new CustomEvent('yw:tags-add', { bubbles: true, detail: value }),
          ),
        )
      })
      page = Math.max(1, parseInt(query.get('pageID'), 10) || 1)
    }

    function apply(changed = true) {
      const state = asked()
      const alternatives = parse(state.keywords)
      const order = index.orders[state.sort]
      const ordered = order ? order.map((position) => items[position]) : items
      const found = ordered.filter(
        (item) =>
          matches(item.text, alternatives) &&
          (!state.form || item.form === state.form),
      )
      const kept = found.filter((item) =>
        Object.entries(state.facets).every(([name, values]) =>
          values.some((value) => item.facets[name]?.includes(value)),
        ),
      )
      const pages = index.perPage ? Math.ceil(kept.length / index.perPage) : 1
      page = Math.min(Math.max(1, page), Math.max(1, pages))
      const shown = index.perPage
        ? kept.slice((page - 1) * index.perPage, page * index.perPage)
        : kept

      const visible = new Set(shown)
      ordered.forEach((item, rank) =>
        item.nodes.forEach((nodeParam) => {
          const node = nodeParam
          node.style.display = visible.has(item) ? '' : 'none'
          node.toggleAttribute('data-yw-list-hidden', !visible.has(item))
          node.dataset.ywListRank = rank
        }),
      )
      reorder(ordered)
      hideEmptyGroups()
      tables.forEach((table) =>
        table.dispatchEvent(new CustomEvent('yw-datatable-refresh')),
      )
      recount(found)
      drawPager(pages)
      if (sources.length && changed) redraw(shown)

      root.querySelectorAll('.nb-results').forEach((number) => {
        number.textContent = kept.length
        const label = number.parentElement.querySelector('.results-label')
        if (label) {
          label.textContent =
            kept.length > 1 ? index.labels.many : index.labels.one
        }
      })
      const count = list.querySelector('[data-yw-list-count]')
      if (count) {
        const label =
          kept.length > 1 ? index.labels.count : index.labels.countOne
        count.textContent = label.replace('%d', kept.length)
      }
      list.querySelector('[data-yw-list-empty]')?.remove()
      if (!kept.length && items.length && !sources.length) {
        const empty = document.createElement('p')
        empty.className = 'yw-items__empty'
        empty.dataset.ywListEmpty = ''
        empty.textContent = index.labels.none
        list.append(empty)
      }
      if (changed) remember(state)
    }

    recall()
    if (choices.size && arrivedWith && document.readyState !== 'complete') {
      window.addEventListener('load', () => {
        recall()
        apply()
      })
    }
    const restart = () => {
      page = 1
      apply()
    }
    let waiting
    toolbar?.addEventListener('input', (event) => {
      if (event.target.name !== 'keywords') return
      window.clearTimeout(waiting)
      waiting = window.setTimeout(restart, 200)
    })
    toolbar?.addEventListener('change', (event) => {
      if (event.target.name !== 'keywords') restart()
    })
    ;[toolbar, facets].forEach((form) =>
      form?.addEventListener('submit', (event) => {
        event.preventDefault()
        restart()
      }),
    )
    facets?.addEventListener('change', (event) => {
      if (event.target.matches('.filter-checkbox')) restart()
    })
    facets?.addEventListener('yw:tags-changed', restart)
    results.addEventListener('click', (event) => {
      const target = event.target.closest('a[data-page], .reset-filters')
      if (!target) return
      event.preventDefault()
      if (target.matches('.reset-filters')) {
        facets.querySelectorAll('.filter-checkbox').forEach((boxParam) => {
          const box = boxParam
          box.checked = false
        })
        facets
          .querySelectorAll('[data-yw-tag-input-remove]')
          .forEach((button) => button.click())
        if (toolbar) {
          ;['keywords', 'sort', 'selectedID'].forEach((name) => {
            if (toolbar.elements[name]) toolbar.elements[name].value = ''
          })
        }
        restart()
        return
      }
      page = Number(target.dataset.page)
      apply()
      root.scrollIntoView({ block: 'start' })
    })

    apply(page > 1 || arrivedWith !== '')
  })
})()
