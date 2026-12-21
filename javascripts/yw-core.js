;(function () {
  function closeModal(modal) {
    if (modal && modal.classList.contains('yw-modal--open')) {
      modal.classList.remove('yw-modal--open')
      modal.dispatchEvent(new CustomEvent('yw-modal-hidden', { bubbles: true }))
    }
  }

  /** What a toggle says about its own menu, kept true wherever the menu is opened or closed. */
  function paintDropdownState(dropdown) {
    const toggle = dropdown.querySelector(':scope > [data-yw-dropdown-toggle]')
    if (toggle && toggle.hasAttribute('aria-expanded')) {
      toggle.setAttribute(
        'aria-expanded',
        dropdown.classList.contains('yw-dropdown--open') ? 'true' : 'false',
      )
    }
  }

  function closeDropdowns(except) {
    document.querySelectorAll('.yw-dropdown--open').forEach((dropdown) => {
      if (dropdown !== except) {
        dropdown.classList.remove('yw-dropdown--open')
        paintDropdownState(dropdown)
      }
    })
    document.querySelectorAll('.open > .dropdown-menu').forEach((menu) => {
      if (menu.parentElement !== except)
        menu.parentElement.classList.remove('open')
    })
  }

  /** The arrow keys open a menu from its button and walk through its links. */
  function walkDropdown(e) {
    const step = { ArrowUp: -1, ArrowDown: 1 }[e.key]
    const dropdown = step && e.target.closest('.yw-dropdown')
    const toggle = dropdown?.querySelector(':scope > [data-yw-dropdown-toggle]')
    if (!toggle) return
    const links = [
      ...dropdown.querySelectorAll('.yw-dropdown__menu :is(a, button)'),
    ]
    const from = links.indexOf(e.target)
    if (!links.length || (from < 0 && e.target !== toggle)) return
    e.preventDefault()
    if (!dropdown.classList.contains('yw-dropdown--open')) toggle.click()
    links.at(from < 0 && step < 0 ? -1 : (from + step) % links.length).focus()
  }

  /** Opens or folds the menu of the bar on a narrow screen. */
  function unfoldTopMenu(open) {
    const button = document.querySelector('#yw-topnav .btn-menu')
    if (!button) return
    button.closest('#yw-topnav').classList.toggle('yw-topnav--open', open)
    button.setAttribute('aria-expanded', String(open))
  }

  function remoteModalShell() {
    let modal = document.getElementById('yw-modal-remote')
    if (!modal) {
      modal = document.createElement('div')
      modal.className = 'yw-modal'
      modal.id = 'yw-modal-remote'
      modal.innerHTML = `
        <div class="yw-modal__dialog">
          <div class="yw-modal__content">
            <div class="yw-modal__header">
              <h3 class="yw-modal__title"></h3>
              <button type="button" class="yw-close" data-yw-dismiss="modal"
                aria-label="close">&times;</button>
            </div>
            <div class="yw-modal__body"></div>
          </div>
        </div>`
      document.body.appendChild(modal)
      turnOnSwipe(modal)
    }
    return modal
  }

  function loadMissingAssets(doc) {
    doc.querySelectorAll('script[src]').forEach((script) => {
      const src = script.getAttribute('src')
      if (src && !window.ywAssets.has(src)) {
        window.ywAssets.remember(src)
        const newScript = document.createElement('script')
        newScript.src = src
        newScript.async = false
        if (script.type === 'module') newScript.type = 'module'
        document.head.appendChild(newScript)
      }
    })
    doc.querySelectorAll('link[rel="stylesheet"]').forEach((link) => {
      const href = link.getAttribute('href')
      if (href && !window.ywAssets.has(href)) {
        window.ywAssets.remember(href)
        const newLink = document.createElement('link')
        newLink.rel = 'stylesheet'
        newLink.href = href
        document.head.appendChild(newLink)
      }
    })
  }

  function isOfThisSite(url) {
    return new URL(url, window.location.href).origin === window.location.origin
  }

  function addIframeHandlerTo(url) {
    if (/\??.*\/(edit)?iframe(&.*)?/.test(url)) return url
    if (new RegExp(`^${wiki.baseUrl}`).test(url)) return `${url}/iframe`
    return url
  }

  function opensPicture(opener) {
    return (
      opener.hasAttribute('data-yw-modal-picture') ||
      /\.(gif|jpe?g|png|svg|webp|tiff)$/i.test(
        opener.getAttribute('href') || '',
      )
    )
  }

  /** The visible pictures shown alongside this one: those of the closest element holding several. */
  function galleryOf(opener) {
    let holder = opener.parentElement
    while (holder) {
      const pictures = [...holder.querySelectorAll('a.modalbox')].filter(
        (link) => opensPicture(link) && link.getClientRects().length,
      )
      if (pictures.length > 1) return pictures
      holder = holder.parentElement
    }
    return [opener]
  }

  function showPicture(modal, opener) {
    const caption = (
      opener.closest('figure, .yw-attach-card') || opener
    ).querySelector('figcaption')
    modal.querySelector('.yw-modal__title').textContent =
      opener.getAttribute('title') || caption?.textContent.trim() || ''
    const img = document.createElement('img')
    img.src = opener.getAttribute('href')
    img.alt = opener.querySelector('img')?.alt || ''
    modal.querySelector('.yw-modal__body').replaceChildren(img)
    modal.ywPicture = opener
  }

  /** Show the picture before or after the one on screen, going round at the ends. */
  function turnPicture(modal, step) {
    const pictures = modal.ywGallery
    const at = pictures.indexOf(modal.ywPicture) + step
    showPicture(modal, pictures.at(at % pictures.length))
  }

  /** A finger sliding sideways turns the picture, unless the page is zoomed in or a second finger is down. */
  function turnOnSwipe(modal) {
    let start = null
    modal.addEventListener(
      'touchstart',
      (e) => {
        const zoomed = (window.visualViewport?.scale ?? 1) > 1.01
        start = e.touches.length === 1 && !zoomed ? e.touches[0] : null
      },
      { passive: true },
    )
    modal.addEventListener('touchcancel', () => {
      start = null
    })
    modal.addEventListener('touchend', (e) => {
      if (!start || !(modal.ywGallery?.length > 1)) return
      const across = e.changedTouches[0].clientX - start.clientX
      const down = e.changedTouches[0].clientY - start.clientY
      start = null
      if (Math.abs(across) < 50 || Math.abs(across) < 1.5 * Math.abs(down)) {
        return
      }
      turnPicture(modal, across < 0 ? 1 : -1)
    })
  }

  function addPictureArrows(modal) {
    const arrows = [
      [-1, _t('PREVIOUS'), 'left'],
      [1, _t('NEXT'), 'right'],
    ]
    arrows.forEach(([step, label, side]) => {
      const button = document.createElement('button')
      button.type = 'button'
      button.className = `yw-modal__turn yw-modal__turn--${side}`
      button.title = label
      button.setAttribute('aria-label', label)
      button.innerHTML = `<svg class="yw-icon" aria-hidden="true"><use href="src/assets/icons.svg#chevron-${side}"/></svg>`
      button.addEventListener('click', () => turnPicture(modal, step))
      modal.querySelector('.yw-modal__dialog').appendChild(button)
    })
  }

  function openRemoteModal(opener) {
    const url = opener.getAttribute('href')
    if (!url) return

    const modal = remoteModalShell()
    const dialog = modal.querySelector('.yw-modal__dialog')
    const body = modal.querySelector('.yw-modal__body')
    const title = modal.querySelector('.yw-modal__title')
    const header = modal.querySelector('.yw-modal__header')

    dialog.className = 'yw-modal__dialog'
    const size = (opener.getAttribute('data-size') || '').replace(/^modal-/, '')
    if (size) dialog.classList.add(`yw-modal__dialog--${size}`)
    header.hidden = opener.getAttribute('data-header') === 'false'
    title.textContent = opener.getAttribute('title') || ''
    modal.querySelectorAll('.yw-modal__turn').forEach((arrow) => arrow.remove())
    modal.ywGallery = opensPicture(opener) ? galleryOf(opener) : []

    if (opensPicture(opener)) {
      dialog.classList.add('yw-modal__dialog--picture')
      showPicture(modal, opener)
      if (modal.ywGallery.length > 1) addPictureArrows(modal)
    } else if (
      opener.getAttribute('data-iframe') === '1' &&
      !(wiki.staticSite && isOfThisSite(url))
    ) {
      const iframeUrl = addIframeHandlerTo(url)
      if (!title.textContent) title.textContent = url.substring(0, 128)
      body.innerHTML = `<span class="yw-modal__loading"></span>
        <iframe class="yw-modal__iframe" src="${iframeUrl}" referrerpolicy="no-referrer"></iframe>`
      const loading = body.querySelector('.yw-modal__loading')
      body.querySelector('.yw-modal__iframe').addEventListener('load', () => {
        if (loading) loading.remove()
      })
    } else {
      body.innerHTML = '<span class="yw-modal__loading"></span>'
      const fragmentSelector =
        opener.getAttribute('data-yw-modal-fragment') || '.page'
      fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then((response) => {
          if (!response.ok) throw new Error(`HTTP ${response.status}`)
          return response.text()
        })
        .then((html) => {
          const doc = new DOMParser().parseFromString(html, 'text/html')
          loadMissingAssets(doc)
          const target = doc.querySelector(fragmentSelector) || doc.body
          target
            .querySelectorAll('.yw-editbar')
            .forEach((editbar) => editbar.remove())
          body.innerHTML = target ? target.innerHTML : ''
          document.dispatchEvent(new CustomEvent('yw-modal-open'))
        })
        .catch(() => {
          body.innerHTML =
            '<div class="yw-alert yw-alert--danger" role="alert"></div>'
        })
    }

    modal.classList.add('yw-modal--open')
  }

  function toggleTarget(toggle, ywAttribute) {
    const selector =
      toggle.getAttribute(ywAttribute) ||
      toggle.getAttribute('data-target') ||
      (/^#./.test(toggle.getAttribute('href') || '')
        ? toggle.getAttribute('href')
        : null)
    return selector ? document.querySelector(selector) : null
  }

  function tabNavFor(link, pane) {
    const ownNav = link.closest('ul')
    if (ownNav && ownNav.querySelector('a[data-toggle="tab"], a[data-yw-tab]'))
      return ownNav
    let el = pane.parentElement
    while (el && el.previousElementSibling) {
      el = el.previousElementSibling
      if (
        el.matches('ul') &&
        el.querySelector('a[data-toggle="tab"], a[data-yw-tab]')
      )
        return el
    }
    return null
  }

  function activateTab(link) {
    const href = link.getAttribute('href')
    if (!href || !/^#./.test(href)) return
    const pane = document.querySelector(href)
    if (!pane) return

    Array.from(pane.parentElement.children).forEach((sibling) => {
      sibling.classList.toggle('active', sibling === pane)
    })
    const nav = tabNavFor(link, pane)
    if (nav) {
      nav.querySelectorAll('li').forEach((item) => {
        const itemLink = item.querySelector('a[href]')
        item.classList.toggle(
          'active',
          !!itemLink && itemLink.getAttribute('href') === href,
        )
      })
    }
    if (nav && !nav.contains(link)) {
      nav.scrollIntoView({ behavior: 'smooth', block: 'start' })
    }
  }

  /** Splits the URL anchor into a tab id and list parameters. */
  function splitHash(hash = window.location.hash) {
    const isParameter = (part) => {
      try {
        return decodeURIComponent(part).includes('=')
      } catch {
        return true
      }
    }
    const parts = hash.replace(/^#/, '').split('&').filter(Boolean)
    return {
      anchor: parts.find((part) => !isParameter(part)) || '',
      rest: parts.filter(isParameter).join('&'),
    }
  }
  window.ywSplitHash = splitHash

  function recordTabInHistory(href) {
    const state = { url: href }
    const { anchor, rest } = splitHash()
    const url =
      window.location.pathname +
      window.location.search +
      href +
      (rest ? `&${rest}` : '')
    if (anchor && href !== `#${anchor}`) {
      window.history.pushState(state, document.title, url)
    } else {
      window.history.replaceState(state, document.title, url)
    }
  }

  function tabLinkFor(href) {
    return document.querySelector(
      `a[data-toggle="tab"][href="${href}"], a[data-yw-tab][href="${href}"]`,
    )
  }

  window.addEventListener('popstate', (event) => {
    if (event.state && event.state.url) {
      const link = tabLinkFor(event.state.url)
      if (link) activateTab(link)
    }
  })

  ywInitEach('body', () => {
    const { anchor } = splitHash()
    if (anchor) {
      const link = tabLinkFor(`#${anchor}`)
      if (link) activateTab(link)
    }
  })

  const SCHEME_ICON = { system: 'device-desktop', light: 'sun', dark: 'moon' }

  /** The readout beside the options: which scheme is on, as its own glyph and its name. */
  function paintSchemeState() {
    const scheme = window.ywScheme ? window.ywScheme.current() : 'system'

    document.querySelectorAll('[data-yw-scheme]').forEach((readout) => {
      const use = readout.querySelector('use')
      if (use) {
        const href = use.getAttribute('href') || ''
        use.setAttribute('href', `${href.split('#')[0]}#${SCHEME_ICON[scheme]}`)
      }
      const label =
        readout.dataset[`label${scheme[0].toUpperCase()}${scheme.slice(1)}`]
      if (label) readout.setAttribute('title', label)
    })

    document.querySelectorAll('[data-yw-scheme-set]').forEach((option) => {
      option.setAttribute(
        'aria-pressed',
        option.dataset.ywSchemeSet === scheme ? 'true' : 'false',
      )
    })
  }

  ywInitEach('[data-yw-scheme-set]', (option) => {
    option.addEventListener('click', () => {
      if (window.ywScheme) window.ywScheme.set(option.dataset.ywSchemeSet)
    })
  })

  ywInitEach('[data-yw-scheme]', paintSchemeState)
  document.addEventListener('yw:scheme', paintSchemeState)

  ywInitEach('[data-yw-autofocus]', (field) => {
    const active = document.activeElement
    if (active && active !== document.body && active !== field) return
    field.focus({ preventScroll: true })
    if (typeof field.setSelectionRange === 'function' && field.value) {
      field.setSelectionRange(field.value.length, field.value.length)
    }
  })

  document.addEventListener('click', (e) => {
    const menuButton = e.target.closest('#yw-topnav .btn-menu')
    if (menuButton) {
      unfoldTopMenu(menuButton.getAttribute('aria-expanded') !== 'true')
      return
    }
    const menuLink = e.target.closest('#yw-topnav .topnavpage a')
    if (
      !e.target.closest('#yw-topnav .topnavpage') ||
      (menuLink && !menuLink.matches('[data-yw-dropdown-toggle]'))
    ) {
      unfoldTopMenu(false)
    }

    const opener = e.target.closest(
      '[data-yw-modal-target], [data-toggle="modal"]',
    )
    if (opener) {
      const modal = toggleTarget(opener, 'data-yw-modal-target')
      if (modal && modal.classList.contains('yw-modal')) {
        e.preventDefault()
        modal.classList.add('yw-modal--open')
        modal.dispatchEvent(
          new CustomEvent('yw-modal-shown', {
            bubbles: true,
            detail: { relatedTarget: opener },
          }),
        )
      }
      return
    }

    const remoteOpener = e.target.closest('a.modalbox, a.modal, .modalbox a')
    if (remoteOpener) {
      e.stopPropagation()
      e.preventDefault()
      closeDropdowns()
      openRemoteModal(remoteOpener)
      return
    }

    const dismisser = e.target.closest('[data-yw-dismiss], [data-dismiss]')
    if (dismisser) {
      const kind =
        dismisser.getAttribute('data-yw-dismiss') ||
        dismisser.getAttribute('data-dismiss')
      if (kind === 'modal') {
        closeModal(dismisser.closest('.yw-modal'))
      } else if (kind === 'alert') {
        const alertEl = dismisser.closest('.yw-alert, .alert')
        if (alertEl) {
          alertEl.remove()
        }
      }
      return
    }

    const toggle = e.target.closest(
      '[data-yw-dropdown-toggle], [data-toggle="dropdown"]',
    )
    if (toggle) {
      const dropdown = toggle.closest('.yw-dropdown')
      if (dropdown) {
        e.preventDefault()
        const willOpen = !dropdown.classList.contains('yw-dropdown--open')
        closeDropdowns()
        dropdown.classList.toggle('yw-dropdown--open', willOpen)
        paintDropdownState(dropdown)
      } else if (
        toggle.parentElement &&
        toggle.parentElement.querySelector('.dropdown-menu')
      ) {
        e.preventDefault()
        const parent = toggle.parentElement
        const willOpen = !parent.classList.contains('open')
        closeDropdowns()
        parent.classList.toggle('open', willOpen)
      }
      return
    }

    const tabLink = e.target.closest('a[data-yw-tab], a[data-toggle="tab"]')
    if (tabLink) {
      e.preventDefault()
      activateTab(tabLink)
      recordTabInHistory(tabLink.getAttribute('href'))
      return
    }

    const collapseToggle = e.target.closest(
      '[data-yw-collapse-toggle], [data-toggle="collapse"]',
    )
    if (collapseToggle) {
      closeDropdowns()
      const target = toggleTarget(collapseToggle, 'data-yw-collapse-toggle')
      if (
        target &&
        !target.classList.contains('yw-collapse') &&
        target.classList.contains('collapse')
      ) {
        e.preventDefault()
        const willOpen = !target.classList.contains('in')
        const accordionSelector =
          collapseToggle.getAttribute('data-yw-accordion') ||
          collapseToggle.getAttribute('data-parent')
        if (accordionSelector) {
          const accordion = document.querySelector(accordionSelector)
          if (accordion) {
            accordion.querySelectorAll('.collapse.in').forEach((el) => {
              if (el !== target) el.classList.remove('in')
            })
            accordion
              .querySelectorAll(
                '[data-toggle="collapse"][aria-expanded="true"]',
              )
              .forEach((btn) => {
                if (btn !== collapseToggle) {
                  btn.setAttribute('aria-expanded', 'false')
                  btn.classList.add('collapsed')
                }
              })
          }
        }
        target.classList.toggle('in', willOpen)
        collapseToggle.setAttribute(
          'aria-expanded',
          willOpen ? 'true' : 'false',
        )
        collapseToggle.classList.toggle('collapsed', !willOpen)
        if (willOpen) announceReveal()
        return
      }
      if (target && target.classList.contains('yw-collapse')) {
        e.preventDefault()
        const willOpen = !target.classList.contains('yw-collapse--open')
        const accordionSelector =
          collapseToggle.getAttribute('data-yw-accordion') ||
          collapseToggle.getAttribute('data-parent')
        if (accordionSelector) {
          const accordion = document.querySelector(accordionSelector)
          if (accordion) {
            accordion.querySelectorAll('.yw-collapse--open').forEach((el) => {
              if (el !== target) el.classList.remove('yw-collapse--open')
            })
            const openToggleSelector =
              '[data-yw-collapse-toggle][aria-expanded="true"],' +
              ' [data-toggle="collapse"][aria-expanded="true"]'
            accordion.querySelectorAll(openToggleSelector).forEach((btn) => {
              if (btn !== collapseToggle) {
                btn.setAttribute('aria-expanded', 'false')
                btn.classList.add('collapsed')
              }
            })
          }
        }
        target.classList.toggle('yw-collapse--open', willOpen)
        collapseToggle.setAttribute(
          'aria-expanded',
          willOpen ? 'true' : 'false',
        )
        collapseToggle.classList.toggle('collapsed', !willOpen)
        if (willOpen) announceReveal()
      }
      return
    }

    if (e.target.closest('.yw-dropdown__menu form')) return

    if (e.target.closest('.yw-dropdown__menu')) {
      closeDropdowns()
      return
    }

    if (
      e.target.classList.contains('yw-modal') &&
      e.target.classList.contains('yw-modal--open')
    ) {
      closeModal(e.target)
      return
    }

    closeDropdowns()
  })

  let publishedViewportWidth = null

  /** How wide a full-bleed section may be: the window, less whatever the chrome reserves. */
  function publishViewportWidth() {
    const container = document.getElementById('yw-container')
    const chrome = container ? getComputedStyle(container) : null
    const reserved = chrome
      ? (parseFloat(chrome.paddingLeft) || 0) +
        (parseFloat(chrome.paddingRight) || 0)
      : 0
    const full = document.documentElement.clientWidth
    const width = full - reserved
    if (width === publishedViewportWidth) return
    publishedViewportWidth = width
    document.documentElement.style.setProperty('--yw-window-width', full + 'px')
    document.documentElement.style.setProperty(
      '--yw-viewport-width',
      width + 'px',
    )
  }

  publishViewportWidth()
  window.addEventListener('resize', publishViewportWidth)
  document.addEventListener('htmx:afterSettle', publishViewportWidth)
  new ResizeObserver(publishViewportWidth).observe(document.documentElement)

  /** How far down the window the banner still reaches, so what docks below it knows where to start. */
  function publishHeaderBottom() {
    const header = document.getElementById('yw-header')
    const bottom = header
      ? Math.max(0, header.getBoundingClientRect().bottom)
      : 0
    document.documentElement.style.setProperty(
      '--yw-header-bottom',
      `${Math.round(bottom)}px`,
    )
  }

  publishHeaderBottom()

  /** How tall the menu across the top really is: a logo or large text takes more than the height that was set. */
  function publishNavbarRoom([{ target }]) {
    const { offsetWidth, offsetHeight } = target
    const across = offsetHeight > 0 && offsetWidth > offsetHeight
    document.documentElement.style.setProperty(
      '--yw-navbar-room',
      across ? `${offsetHeight}px` : '',
    )
  }

  const navbarSize = new ResizeObserver(publishNavbarRoom)

  /** Follows the menu on the page now: a boosted navigation or the layout screen replaces it. */
  function followNavbar() {
    const navbar = document.getElementById('yw-topnav')
    navbarSize.disconnect()
    if (navbar) navbarSize.observe(navbar, { box: 'border-box' })
  }

  followNavbar()
  document.addEventListener('htmx:afterSettle', followNavbar)

  /** Fires a resize when a details element opens. */
  function announceReveal() {
    window.dispatchEvent(new Event('resize'))
  }

  document.addEventListener(
    'toggle',
    (e) => {
      if (e.target instanceof HTMLDetailsElement && e.target.open)
        announceReveal()
    },
    true,
  )
  window.addEventListener('scroll', publishHeaderBottom, { passive: true })
  window.addEventListener('resize', publishHeaderBottom)
  document.addEventListener('htmx:afterSettle', publishHeaderBottom)
  document.addEventListener('yw:assets-ready', publishHeaderBottom)

  /** Reveal-on-scroll for `{{section animation="..."}}` and the `yw-anim-*` classes of a block's look. */
  const revealOnScroll = () => {
    const waiting = document.querySelectorAll(
      ":is(.yw-animate, [class*='yw-anim-']):not([data-yw-animate]):not(.vditor-reset *, .yw-wrapper-layer *)",
    )
    if (!waiting.length) {
      return
    }

    const reduced = window.matchMedia(
      '(prefers-reduced-motion: reduce)',
    ).matches
    if (reduced || typeof IntersectionObserver === 'undefined') {
      waiting.forEach((el) => {
        el.setAttribute('data-yw-animate', 'shown')
        el.classList.add('yw-animate--in')
      })
      return
    }

    const observer = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) {
            return
          }
          entry.target.classList.add('yw-animate--in')
          observer.unobserve(entry.target)
        })
      },
      { rootMargin: '0px 0px -10% 0px' },
    )

    waiting.forEach((el) => {
      el.setAttribute('data-yw-animate', 'waiting')
      observer.observe(el)
    })
  }

  revealOnScroll()
  document.addEventListener('htmx:afterSettle', revealOnScroll)

  const MARQUEE_SPEED = 45

  /** Run a `yw-loop-marquee` list without end: its items are copied until they fill it, and all travel by the length of one set. */
  const startMarquee = (list) => {
    list.querySelectorAll(':scope > [data-yw-copy]').forEach((copy) => {
      copy.remove()
    })
    list.classList.remove('yw-loop-marquee--on')
    const items = [...list.children]
    const length = items.reduce(
      (sum, item) => sum + item.getBoundingClientRect().width,
      0,
    )
    if (
      !length ||
      window.matchMedia('(prefers-reduced-motion: reduce)').matches
    ) {
      return
    }
    const sets = Math.ceil(list.clientWidth / length)
    for (let set = 0; set < sets; set += 1) {
      items.forEach((item) => {
        const copy = item.cloneNode(true)
        copy.setAttribute('data-yw-copy', '')
        copy.setAttribute('aria-hidden', 'true')
        copy.inert = true
        list.appendChild(copy)
      })
    }
    list.style.setProperty('--yw-marquee-length', `${length}px`)
    list.style.setProperty('--yw-marquee-time', `${length / MARQUEE_SPEED}s`)
    list.classList.add('yw-loop-marquee--on')
  }
  window.ywStartMarquee = startMarquee

  const marqueeWidths = new WeakMap()
  const marqueeSizes = new ResizeObserver((entries) => {
    entries.forEach(({ target, contentRect }) => {
      if (marqueeWidths.get(target) === contentRect.width) return
      marqueeWidths.set(target, contentRect.width)
      startMarquee(target)
    })
  })
  const watchMarquees = () => {
    document
      .querySelectorAll(
        '.yw-loop-marquee:not([data-yw-marquee]):not(.vditor-reset *)',
      )
      .forEach((list) => {
        list.setAttribute('data-yw-marquee', '')
        marqueeSizes.observe(list)
      })
  }
  watchMarquees()
  document.addEventListener('htmx:afterSettle', watchMarquees)

  document.addEventListener('keydown', (e) => {
    walkDropdown(e)
    const step = { ArrowLeft: -1, ArrowRight: 1 }[e.key]
    const gallery = document.querySelector('#yw-modal-remote.yw-modal--open')
    if (step && gallery?.ywGallery?.length > 1) {
      e.preventDefault()
      turnPicture(gallery, step)
      return
    }
    if (e.key === 'Escape') {
      const open = document.querySelectorAll('.yw-modal--open')
      if (open.length) {
        closeModal(open[open.length - 1])
      }
      document.activeElement
        ?.closest('.yw-dropdown--open')
        ?.querySelector(':scope > [data-yw-dropdown-toggle]')
        ?.focus()
      closeDropdowns()
      unfoldTopMenu(false)
    }
  })
})()

;(function () {
  function parsed(text) {
    try {
      return JSON.parse(text)
    } catch {
      return null
    }
  }

  function messageFor(event) {
    if (event.type === 'htmx:timeout') return _t('HTMX_ERROR_TIMEOUT')
    if (event.type === 'htmx:sendError' || !navigator.onLine) {
      return _t('HTMX_ERROR_OFFLINE')
    }
    const xhr = event.detail?.xhr
    const status = xhr?.status ?? 0
    const payload = parsed(xhr?.responseText ?? '')
    if (payload && typeof payload.error === 'string' && payload.error) {
      return payload.error
    }
    if (status === 403) return _t('HTMX_ERROR_FORBIDDEN')
    if (status === 404) return _t('HTMX_ERROR_NOT_FOUND')

    return _t('HTMX_ERROR_SERVER', { status: String(status) })
  }

  function toast(message) {
    if (typeof toastMessage === 'function') {
      toastMessage(message, 8000, 'alert alert-danger')
      return
    }
    const inner = document.createElement('div')
    inner.className = 'alert alert-danger'
    inner.textContent = message
    const toastEl = document.createElement('div')
    toastEl.className = 'toast-message visible'
    toastEl.style.opacity = 1
    toastEl.appendChild(inner)
    document.body.insertAdjacentElement('afterend', toastEl)
    window.setTimeout(() => toastEl.remove(), 8300)
  }

  function announce(message) {
    const announcer = document.getElementById('yw-navigation-announcer')
    if (!announcer) return
    announcer.textContent = ''
    window.setTimeout(() => {
      announcer.textContent = message
    }, 50)
  }

  function onFailure(event) {
    if (event.defaultPrevented) return
    const message = messageFor(event)
    toast(message)
    announce(message)
  }

  ;['htmx:responseError', 'htmx:sendError', 'htmx:timeout'].forEach((name) =>
    document.addEventListener(name, onFailure),
  )
})()
