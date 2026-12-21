/** PROTOTYPE -- YesWiki components (`{{action ...}}`) as WYSIWYG widgets inside Vditor. */
import { legacyIconToSprite } from './yw-icon-map.js'
import { pairRegions } from './vditor-active.js'
import {
  appearanceClasses,
  appearanceOfLine,
  withAppearance,
} from './block-appearance.js'
import {
  TRACKS,
  closingIndexes,
  columnSize,
  layoutBlocks,
  needsGrid,
  widthOfAttributeLine,
} from './vditor-layout.js'
import {
  accordionOf,
  foldedIndexes,
  isLastPanel,
  isOpen,
  tabOnShow,
} from './vditor-folds.js'

/** The fence a component travels in. */
export const FENCE_LANGUAGE = 'yeswiki-component'

/** ...carrying which of its neighbours it was written against, with no blank line between. */
export const FENCE_LANGUAGES = [
  FENCE_LANGUAGE,
  `${FENCE_LANGUAGE}-above`,
  `${FENCE_LANGUAGE}-below`,
  `${FENCE_LANGUAGE}-around`,
]

const fenceLanguage = (above, below) => {
  if (above && below) return FENCE_LANGUAGES[3]
  if (below) return FENCE_LANGUAGES[2]
  if (above) return FENCE_LANGUAGES[1]

  return FENCE_LANGUAGE
}

/** One tag and nothing else on the line -- the same shape the server recognises as a block (ActionBlockStartParser), tempered dot included so a line holding a *pair* of tags is not read as one enormous tag. */
const STANDALONE_TAG = /^\{\{((?:(?!\}\})[\s\S])*)\}\}[ \t]*$/

/** A fence opening or closing, so that a tag written inside one is left alone. */
const FENCE_DELIMITER = /^ {0,3}(`{3,}|~{3,})/

/** The other pair of tags that wraps ordinary prose: HedgeDoc's `:::info` ... */
const ALERT = ':::'
const ALERT_OPEN = /^:::[ \t]*(success|info|warning|danger)[ \t]*$/i
const ALERT_CLOSE = /^:::[ \t]*$/

/** A `{.class #id}` line, which gives the block under it its attributes. */
const ATTRIBUTE_LINE = /^\{[.#][^{}]*\}[ \t]*$/

const alertType = (line) => (ALERT_OPEN.exec(line)?.[1] || '').toLowerCase()

/** Written out, so `php src/build-js-lang-keys.php` can see each key. */
function alertLabel(type) {
  switch (type) {
    case 'success':
      return _t('ALERT_SUCCESS')
    case 'info':
      return _t('ALERT_INFO')
    case 'warning':
      return _t('ALERT_WARNING')
    case 'danger':
      return _t('ALERT_DANGER')
    default:
      return _t('ALERT')
  }
}

const actionsData = () =>
  typeof actionsBuilderData === 'object' ? actionsBuilderData : null

/** The Component that writes this tag, or null for a tag nothing declares. */
function actionConfiguration(name) {
  const data = actionsData()
  if (!data) return null
  const components = Object.values(data.components || {})

  return (
    components.find((c) => (c.tags || []).includes(name) && !c.pins) ||
    components.find((c) => (c.tags || []).includes(name)) ||
    null
  )
}

/** `{{grid}}` and `{{end elem="grid"}}` are half a component each, not two components -- and `:::info` and `:::` are the same thing written differently. */
function tagRole(tag) {
  const line = tag.trim()
  if (ATTRIBUTE_LINE.test(line)) return { name: 'attr', role: 'attr' }
  if (ALERT_OPEN.test(line)) return { name: ALERT, role: 'open' }
  if (ALERT_CLOSE.test(line))
    return { name: ALERT, role: 'close', closes: ALERT }

  const name = line
    .replace(/^\{\{/, '')
    .replace(/\}\}$/, '')
    .trim()
    .split(/\s/)[0]
  if (name === 'end')
    return { name, role: 'close', closes: closedElement(line) }

  return {
    name,
    role: actionConfiguration(name)?.isWrapper ? 'open' : 'leaf',
  }
}

/** The half that closes this one, which is what a wrapper has to be rendered with. */
function closingFor(tag) {
  const { name } = tagRole(tag)

  return name === ALERT ? ALERT : `{{end elem="${name}"}}`
}

/** A line that is a component on its own, and so travels through Vditor in a fence. */
export const isComponentLine = (line) =>
  (STANDALONE_TAG.test(line) && line !== '{{}}') ||
  ATTRIBUTE_LINE.test(line) ||
  ALERT_OPEN.test(line) ||
  ALERT_CLOSE.test(line)

/** Wrap every standalone tag in a fence, so Vditor makes a widget of it. */
export function fenceComponents(markdown) {
  const lines = String(markdown).split('\n')
  const out = []
  let openFence = null
  let alertDepth = 0

  lines.forEach((line, index) => {
    const delimiter = FENCE_DELIMITER.exec(line)
    if (openFence) {
      if (
        delimiter &&
        delimiter[1][0] === openFence[0] &&
        delimiter[1].length >= openFence.length
      ) {
        openFence = null
      }
      out.push(line)

      return
    }
    if (delimiter) {
      openFence = delimiter[1]
      out.push(line)

      return
    }

    if (ALERT_OPEN.test(line)) {
      alertDepth += 1
    } else if (ALERT_CLOSE.test(line)) {
      if (alertDepth === 0) {
        out.push(line)

        return
      }
      alertDepth -= 1
    } else if (!isComponentLine(line)) {
      out.push(line)

      return
    }

    const above = index > 0 && lines[index - 1].trim() !== ''
    const below = index < lines.length - 1 && lines[index + 1].trim() !== ''
    out.push('```' + fenceLanguage(above, below), line, '```')
  })

  return out.join('\n')
}

/** Drop each width line with no block under it, outside code fences, so the server never sizes a closing tag. */
export function dropOrphanWidthLines(markdown) {
  const lines = String(markdown).split('\n')
  let openFence = null

  return lines
    .filter((line, index) => {
      const delimiter = FENCE_DELIMITER.exec(line)
      if (openFence) {
        if (delimiter && delimiter[1][0] === openFence[0]) openFence = null
        return true
      }
      if (delimiter) {
        openFence = delimiter[1]
        return true
      }
      if (!ATTRIBUTE_LINE.test(line)) return true
      const next = lines[index + 1]

      return (
        next !== undefined &&
        next.trim() !== '' &&
        !ATTRIBUTE_LINE.test(next) &&
        !(isComponentLine(next) && tagRole(next).role === 'close')
      )
    })
    .join('\n')
}

/** The reverse, and deliberately narrower than the wrapping: only a fence of ours whose whole body is one tag is unwrapped; `written` gives each tag as the document holds it, since Lute decodes the entities in a fence. */
export function unfenceComponents(markdown, written = []) {
  const tags = [...written]
  const lines = String(markdown).split('\n')
  const opening = new RegExp(
    `^(\`{3,})(${[...FENCE_LANGUAGES].reverse().join('|')})[ \t]*$`,
  )
  const out = []

  for (let i = 0; i < lines.length; i += 1) {
    const fence = opening.exec(lines[i])
    const tag = fence ? tags.shift() : undefined
    const body = lines[i + 1]
    const closing = lines[i + 2]
    if (
      fence &&
      body !== undefined &&
      isComponentLine(body) &&
      closing !== undefined &&
      new RegExp('^' + fence[1] + '[ \t]*$').test(closing)
    ) {
      const attached = fence[2].slice(FENCE_LANGUAGE.length)
      if (/above|around/.test(attached) && out[out.length - 1] === '') out.pop()
      out.push(tag !== undefined && decodeEntities(tag) === body ? tag : body)
      i += 2
      if (/below|around/.test(attached) && lines[i + 1] === '') i += 1
    } else {
      out.push(lines[i])
    }
  }

  return out.join('\n')
}

/** Each top-level component's tag as its block holds it, entities included, in document order. */
export function writtenTags(content) {
  return [...(content?.children ?? [])].map(blockTag).filter((tag) => tag)
}

function decodeEntities(text) {
  const element = document.createElement('textarea')
  element.innerHTML = text

  return element.value
}

/** The block Lute would have built for that fence, built by hand -- so that a component inserted from the palette can be dropped straight into the document instead of going through setValue(), which would rebuild every widget on the page (and reload every preview iframe in it) for the sake of adding one. */
export function componentBlockElement(tag, language = FENCE_LANGUAGE) {
  const block = document.createElement('div')
  block.className = 'vditor-wysiwyg__block'
  block.setAttribute('data-type', 'code-block')
  block.setAttribute('data-block', '0')
  block.setAttribute('data-marker', '```')

  const escaped = tag
    .trim()
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
  const code = `<code class="language-${language}">${escaped}\n</code>`
  block.innerHTML =
    `<pre class="vditor-wysiwyg__pre" style="display: none">${code}</pre>` +
    `<pre class="vditor-wysiwyg__preview" data-render="2">${code}</pre>`

  return block
}

/** The tag a widget currently holds, read off the source half nobody renders. */
export function tagOfBlock(block) {
  return (
    block.querySelector('.vditor-wysiwyg__pre code')?.textContent || ''
  ).trim()
}

/** Rewrite the component a widget holds, in place, and re-render its preview. */
export function rewriteBlock(block, tag) {
  block.querySelectorAll('code').forEach((code) => {
    code.textContent = `${tag.trim()}\n`
  })
  const preview = block.querySelector('.vditor-wysiwyg__preview')
  preview.setAttribute('data-render', '2')
  renderComponent(preview)
  preview.setAttribute('data-render', '1')
}

const icon = (name) => legacyIconToSprite(name) || ''

const labelFor = (name) =>
  actionConfiguration(name)?.label ||
  (name === 'col' ? _t('EDITOR_LAYOUT_COLUMN') : name)

/** Whether the settings rail has anything to say about this component. */
export const isConfigurable = (name) => {
  const configuration = actionConfiguration(name)

  return Boolean(configuration && !configuration.addOnly)
}

/** What a `{{end elem="..."}}` closes. */
const closedElement = (tag) =>
  /elem\s*=\s*["']([^"']+)["']/.exec(tag)?.[1] || 'end'

/** Which alert a `:::` closes. */
function alertTypeClosedBy(previewElement) {
  const root = previewElement.closest('.vditor-wysiwyg') || document
  const codes = [...root.querySelectorAll('.vditor-wysiwyg__pre code')]
  const own = previewElement
    .closest('.vditor-wysiwyg__block')
    ?.querySelector('.vditor-wysiwyg__pre code')
  let depth = 0

  for (let i = codes.indexOf(own) - 1; i >= 0; i -= 1) {
    const line = codes[i].textContent.trim()
    if (ALERT_CLOSE.test(line)) depth += 1
    else if (ALERT_OPEN.test(line)) {
      if (depth === 0) return alertType(line)
      depth -= 1
    }
  }

  return ''
}

/** Whether this tag is half of a wrapper, and so has no preview of its own -- `{{grid}}` without its `{{end}}` is not a grid, it is an error message about a missing `{{end}}`. */
function componentRole(previewElement, tag) {
  const { name, role } = tagRole(tag)
  if (role !== 'leaf') return { name, role }

  const root = previewElement.closest('.vditor-wysiwyg') || document
  const closing = new RegExp(`^\\{\\{end\\s+elem\\s*=\\s*["']${name}["']`)
  const isOpened = [...root.querySelectorAll('.vditor-wysiwyg__pre code')].some(
    (code) => closing.test(code.textContent.trim()),
  )

  return { name, role: isOpened ? 'open' : 'leaf' }
}

/** Fill a preview panel with a component, showing `pendingTag` instead of the block's own tag while the settings rail is being filled in. */
export function renderComponent(previewElement, pendingTag = null) {
  const source = previewElement
    .closest('.vditor-wysiwyg__block')
    ?.querySelector('.vditor-wysiwyg__pre code')?.textContent
  const tag = (pendingTag ?? source ?? previewElement.textContent ?? '').trim()
  const { name, role } = componentRole(previewElement, tag)
  if (role === 'attr') {
    previewElement.innerHTML =
      '<div class="yw-component yw-component--attr" contenteditable="false"></div>'

    return
  }
  const label =
    name === ALERT
      ? alertLabel(
          role === 'close' ? alertTypeClosedBy(previewElement) : alertType(tag),
        )
      : labelFor(role === 'close' ? closedElement(tag) : name)

  const widget = document.createElement('div')
  widget.className = `yw-component yw-component--${role}`
  widget.setAttribute('data-yw-component', name)
  if (role === 'close')
    widget.setAttribute('data-yw-closes', closedElement(tag))
  widget.setAttribute('contenteditable', 'false')

  if (role !== 'leaf') {
    const roleIcon = role === 'open' ? 'chevron-down' : 'chevron-up'
    widget.innerHTML = `<div class="yw-component__bar"><span class="yw-component__name">${icon(roleIcon)}${label}</span></div>`
  }

  if (role === 'leaf') {
    const body = document.createElement('div')
    body.className = 'yw-component__body'
    body.innerHTML =
      `<iframe class="yw-component__frame" title="${label}" src="${wiki.url('wiki/render', { content: tag })}"></iframe>` +
      `<div class="yw-component__blocker"></div>`
    widget.appendChild(body)
    fitFrameToItsContent(body.querySelector('iframe'))
  }

  previewElement.innerHTML = ''
  previewElement.appendChild(widget)
}

/** What a wrapper looks like, painted behind what it wraps. */
const wrapperPaints = new Map()
const PAINT_MARK = 'ywpaintmark'

/** Empty a rendered wrapper but for the elements between its box and where its content goes, and what comes before them, like a panel's heading; the way in is marked. */
function keepOnlyTheWayIn(rendered) {
  const mark = [...rendered.querySelectorAll('p')].find(
    (paragraph) => paragraph.textContent.trim() === PAINT_MARK,
  )
  let keep = null
  let holder = mark?.parentElement ?? null
  if (!holder || !rendered.contains(holder)) holder = rendered
  while (holder) {
    let before = keep !== null
    ;[...holder.childNodes].forEach((child) => {
      if (child === keep) {
        before = false
        child.setAttribute(WAY_IN, '')
      } else if (!before || child.nodeType !== Node.ELEMENT_NODE) {
        child.remove()
      }
    })
    if (holder === rendered) break
    keep = holder
    holder = holder.parentElement
  }
}

const WAY_IN = 'data-yw-way-in'

/** The element a rendered wrapper is, with a tab strip and the box under it held together. */
function wrapperElement(widget) {
  const first = widget?.firstElementChild
  if (first?.matches('.yw-accordion')) return first.firstElementChild
  if (!first?.matches('.yw-nav')) return first
  const tabs = document.createElement('div')
  tabs.append(...widget.children)

  return tabs
}

/** Name the title of an accordion's panel as a panel's own, so that it is found and edited alike. */
function markPanelTitle(rendered) {
  const summary = rendered.querySelector(
    ':scope > .yw-accordion__summary:not(.yw-panel__heading)',
  )
  if (!summary) return
  const title = document.createElement('span')
  title.setAttribute('data-yw-panel-title', '')
  title.append(...summary.childNodes)
  summary.append(title)
}

function wrapperPaint(openTag, attributeLine = '', inAccordion = false) {
  const key = `${inAccordion}\n${attributeLine}\n${openTag}`
  if (!wrapperPaints.has(key)) {
    const own = `${attributeLine}\n${openTag}\n\n${PAINT_MARK}\n\n${closingFor(openTag)}`
    const content = inAccordion
      ? `{{accordion}}\n${own}\n{{end elem="accordion"}}`
      : own
    wrapperPaints.set(
      key,
      fetch(wiki.url('wiki/render', { content }))
        .then((response) => (response.ok ? response.text() : ''))
        .then((html) => {
          const rendered = wrapperElement(
            new DOMParser()
              .parseFromString(html, 'text/html')
              .querySelector('.page-widget'),
          )
          if (!rendered) return null
          keepOnlyTheWayIn(rendered)
          markPanelTitle(rendered)

          return rendered
        })
        .catch(() => null),
    )
  }

  return wrapperPaints.get(key)
}

/** A wrapper the settings rail is being filled in for, shown as it is being described rather than as the document still has it -- the same "a preview is not a change" the leaf widgets get, for the one thing you cannot see by looking at a chip. */
let pending = null

export function setPendingWrapper(block, tag) {
  pending = block ? { block, tag } : null
}

const pendingTag = (block) => (pending?.block === block ? pending.tag : null)

/** The block that opens the wrapper this one closes -- which is the component a closing chip is about. */
export function openingBlockFor(content, closeBlock) {
  return (
    wrapperRegions(content).find((region) => region.closeBlock === closeBlock)
      ?.block || null
  )
}

/** The tag a block holds, or null for a block that is not a component. */
function blockTag(block) {
  if (!block.classList?.contains('vditor-wysiwyg__block')) return null
  const code = block.querySelector('.vditor-wysiwyg__pre code')
  if (!code || !/^language-yeswiki-component/.test(code.className)) return null

  return code.textContent.trim()
}

/** The wrapper regions of the document, outermost first, each with its opening and closing block. */
export function wrapperRegions(content) {
  const blocks = [...content.children]
  const regions = pairRegions(
    blocks.map((block) => pendingTag(block) ?? blockTag(block)),
    tagRole,
  )
  regions.forEach((region) => {
    region.block = blocks[region.from]
    region.closeBlock = blocks[region.to]
    const before = blocks[region.from - 1]
    const line = before ? (pendingTag(before) ?? blockTag(before)) : null
    region.attributeLine = line && tagRole(line).role === 'attr' ? line : ''
    region.inAccordion = accordionOf(regions, region) !== null
  })

  return regions
}

/** The painted element standing for a wrapper in the editor, when it paints something. */
export function regionPaint(content, regions, region) {
  const host = content.parentElement
  const layer = host?.querySelector(':scope > .yw-wrapper-layer')
  const slot = layer?.children[regions.indexOf(region)]

  return slot?.firstElementChild ?? null
}

/** The slots painted for a wrapper and for the wrappers inside it. */
export function regionSlots(content, regions, region) {
  const layer = content.parentElement?.querySelector(
    ':scope > .yw-wrapper-layer',
  )

  return [...(layer?.children ?? [])].filter(
    (_, index) =>
      regions[index]?.from >= region.from && regions[index].to <= region.to,
  )
}

/** What a wrapper is called in the editor, from its opening tag. */
export function regionLabel(region) {
  if (region.name === ALERT) return alertLabel(alertType(region.tag))

  return labelFor(region.name)
}

/** What the layout needs to know of a block: its role, and the width or column size its tag gives. */
export function describeBlock(block) {
  const tag = pendingTag(block) ?? blockTag(block)
  if (!tag) return { role: 'leaf' }
  const { name, role, closes } = tagRole(tag)
  if (role === 'attr') return { role, width: widthOfAttributeLine(tag) }

  return { role, name, closes, size: name === 'col' ? columnSize(tag) : null }
}

/** Place every block of the editor on the grid, or put them back in plain flow when nothing asks for the grid. */
export function layOut(content, options = {}) {
  const blocks = [...content.children]
  const described = blocks.map(describeBlock)
  const gridded = needsGrid(described)
  content.classList.toggle('yw-editor-grid', gridded)
  if (!gridded) {
    blocks.forEach((block) => place(block, null))

    return false
  }

  const hidden = new Set(
    blocks.flatMap((block, index) =>
      block.classList.contains(FOLDED) ? [index] : [],
    ),
  )
  const columns = layoutBlocks(described, () => 1, { ...options, hidden })
  blocks.forEach((block, index) => place(block, columns[index]))
  const boxes = blocks.map((block) => roomOf(block))
  const margins = blocks.map(marginsMeeting)
  const placed = layoutBlocks(
    described,
    (index) => boxes[index] + margins[index].ownTop + margins[index].ownBottom,
    { ...options, hidden, margins },
  )
  blocks.forEach((block, index) => place(block, placed[index]))

  return true
}

const FOLDED = 'yw-folded'

/** Put away the blocks of the panels that are closed and of the tabs not on show. */
export function foldAway(content) {
  const folded = foldedIndexes(wrapperRegions(content))
  ;[...content.children].forEach((block, index) =>
    block.classList.toggle(FOLDED, folded.has(index)),
  )
}

/** The height a block counts for: none for a wrapper's chip that holds no room of its own. */
function roomOf(block) {
  const height = Math.max(
    block.getBoundingClientRect().height,
    block.offsetHeight,
  )

  return height <= CHIP_EDGES && describeBlock(block).name ? 0 : height
}

const CHIP_EDGES = 2.5

/** The margins of a block, and of the widget showing through it, that meet those of its neighbours. */
function marginsMeeting(block) {
  const style = getComputedStyle(block)
  const ownTop = parseFloat(style.marginTop) || 0
  const ownBottom = parseFloat(style.marginBottom) || 0
  const widget = block.querySelector(
    ':scope > .vditor-wysiwyg__preview > .yw-component--leaf',
  )
  const inner = widget ? getComputedStyle(widget) : null
  const through = (side) =>
    inner && !parseFloat(style[`padding${side}`])
      ? parseFloat(inner[`margin${side}`]) || 0
      : 0

  return {
    ownTop,
    ownBottom,
    top: [ownTop, through('Top')],
    bottom: [ownBottom, through('Bottom')],
  }
}

function place(block, placement) {
  block.style.gridColumn = placement
    ? `${placement.x + 1} / span ${placement.span}`
    : ''
  block.style.gridRow = placement
    ? `${placement.y + 1} / span ${placement.h}`
    : ''
  block.style.setProperty(
    '--yw-block-width',
    placement ? `${(placement.span / TRACKS) * 100}cqi` : '',
  )
}

/** Give each block in the editor the look its `{...}` line asks for, as it will have on the page. */
export function showAppearance(content) {
  const blocks = [...content.children]
  const described = blocks.map(describeBlock)
  const opens = closingIndexes(described)
  blocks.forEach((block, index) => {
    const line =
      described[index - 1]?.role === 'attr'
        ? tagOfBlock(blocks[index - 1])
        : null
    const wanted =
      line !== null && described[index].role === 'leaf' && !opens.has(index)
        ? appearanceClasses(appearanceOfLine(line))
        : []
    const shown = (block.dataset.ywAppearance || '').split(' ').filter(Boolean)
    if (wanted.join(' ') !== shown.join(' ')) {
      block.classList.remove(...shown)
      block.classList.add(...wanted)
      if (wanted.length) block.dataset.ywAppearance = wanted.join(' ')
      else delete block.dataset.ywAppearance
    }
  })
}

/** Grey out the `{# ... */
export function markComments(content) {
  let inside = false

  for (const block of content.children) {
    const text = block.textContent || ''
    let isComment = inside

    if (inside) {
      if (text.includes('#}')) inside = false
    } else if (text.includes('{#')) {
      isComment = true
      inside = !text.includes('#}', text.indexOf('{#') + 2)
    }

    block.classList.toggle('yw-comment', isComment)
  }
}

/** The markdown-extra that may follow a link, and what is inside its braces. */
export const LINK_EXTRA = /^\{([^}]*)\}/

/** A link's `{.newtab}`, drawn as a mark on the link rather than as the braces it is written with. */
const HTML_CHIP = (tag) =>
  `<code data-type="html-inline">\u200b&lt;${tag}&gt;</code>`

/** Vditor's Lute splits a paragraph around a real `<u>` and shows saved ones as raw HTML chips: give it chips, and get real underlines back. */
export function teachUnderline(lute) {
  const toChips = (html) =>
    html.replaceAll('<u>', HTML_CHIP('u')).replaceAll('</u>', HTML_CHIP('/u'))
  const wrap = (name, before, after) => {
    const original = lute[name]?.bind(lute)
    if (!original) return
    lute[name] = (input, ...rest) => after(original(before(input), ...rest))
  }
  const same = (value) => value
  wrap('Md2VditorDOM', same, underlineChips)
  wrap('HTML2VditorDOM', same, underlineChips)
  wrap('SpinVditorDOM', toChips, underlineChips)
  wrap('VditorDOM2Md', toChips, same)
  wrap('VditorDOM2HTML', toChips, same)
}

/** This HTML with each pair of `<u>` and `</u>` chips turned into an underlined element. */
export function underlineChips(html) {
  if (!html.includes('&lt;u&gt;')) return html
  const holder = document.createElement('template')
  holder.innerHTML = html
  const isTag = (node, tag) =>
    node?.nodeType === Node.ELEMENT_NODE &&
    node.matches('code[data-type="html-inline"]') &&
    node.textContent
      .replace(/\u200b/g, '')
      .trim()
      .toLowerCase() === tag

  for (const opening of [
    ...holder.content.querySelectorAll('code[data-type="html-inline"]'),
  ]) {
    if (!opening.parentNode || !isTag(opening, '<u>')) continue
    const inside = []
    let node = opening.nextSibling
    while (node && !isTag(node, '</u>')) {
      inside.push(node)
      node = node.nextSibling
    }
    if (!node) continue
    const underline = document.createElement('u')
    underline.append(...inside)
    opening.replaceWith(underline)
    node.remove()
  }

  return holder.innerHTML
}

const CLASSED = /([*_]|<\/em>|<\/strong>)\{(\.[\w-]+(?:\s+\.[\w-]+)*)\}/g
const CLASS_MARK = /\u2045([^\u2046]*)\u2046/g

/** Lute drops the `{.class}` written after emphasis, in headings above all: carry it through as a mark it leaves alone, and as a class in the editor. */
export function teachInlineClasses(lute) {
  const wrap = (name, before, after) => {
    const original = lute[name]?.bind(lute)
    if (!original) return
    lute[name] = (input, ...rest) => after(original(before(input), ...rest))
  }
  const written = (text) =>
    text.replace(CLASSED, (_, end, names) => `${end}\u2045${names}\u2046`)
  const restored = (text) => text.replace(CLASS_MARK, '{$1}')
  const fromDom = (html) => written(classesToMarks(html))
  const toDom = (html) => restored(marksToClasses(html))
  wrap('Md2VditorDOM', written, toDom)
  wrap('HTML2VditorDOM', fromDom, toDom)
  wrap('SpinVditorDOM', fromDom, toDom)
  wrap('VditorDOM2Md', fromDom, restored)
}

/** Each classed `<em>` or `<strong>` with its classes moved into a mark after it. */
function classesToMarks(html) {
  if (!/<(em|strong)[^>]*\sclass=/.test(html)) return html
  const holder = document.createElement('template')
  holder.innerHTML = html
  holder.content
    .querySelectorAll('em[class], strong[class]')
    .forEach((element) => {
      const names = [...element.classList].map((name) => `.${name}`).join(' ')
      element.removeAttribute('class')
      if (names) element.after(`\u2045${names}\u2046`)
    })

  return holder.innerHTML
}

/** Each mark sitting right after an `<em>` or a `<strong>` turned back into its classes. */
export function marksToClasses(html) {
  if (!html.includes('\u2045')) return html
  const holder = document.createElement('template')
  holder.innerHTML = html
  holder.content.querySelectorAll('em, strong').forEach((element) => {
    let next = element.nextSibling
    if (next?.nodeName === 'WBR') next = next.nextSibling
    if (next?.nodeType !== Node.TEXT_NODE) return
    const mark = /^\u2045([^\u2046]*)\u2046/.exec(next.data)
    if (!mark) return
    element.classList.add(
      ...mark[1].split(/\s+/).map((name) => name.replace(/^\./, '')),
    )
    next.data = next.data.slice(mark[0].length)
  })

  return holder.innerHTML
}

export function markLinkExtras(content) {
  const caret = getSelection()?.anchorNode

  for (const anchor of content.querySelectorAll('a[href]')) {
    const next = anchor.nextSibling
    if (next?.nodeType !== Node.TEXT_NODE) continue
    const match = LINK_EXTRA.exec(next.textContent)
    if (!match || next === caret) continue

    next.splitText(match[0].length)
    const chip = document.createElement('span')
    chip.className = 'yw-link-extra'
    chip.setAttribute('contenteditable', 'false')
    chip.append(brace('{'), match[1], brace('}'))
    next.replaceWith(chip)
  }
}

function brace(character) {
  const span = document.createElement('span')
  span.className = 'yw-link-extra__brace'
  span.textContent = character

  return span
}

/** Classes a wrapper puts on its CONTENT rather than on its box -- the ink it derives from its own background travels the same way. */
const CONTENT_CLASSES = [
  'white',
  'black',
  'yw-text-left',
  'yw-text-center',
  'yw-text-right',
  'yw-text-justify',
]

/** What a wrapper gives the blocks it holds: classes, and the ink its background calls for. */
function contentLook(region, inherited) {
  const written = /class\s*=\s*["']([^"']*)["']/.exec(region.tag)?.[1] ?? ''
  const look = appearanceClasses(appearanceOfLine(region.attributeLine))
  const paint = region.slot?.firstElementChild
  const painted = paint && look.length ? getComputedStyle(paint).color : ''

  return {
    classes: [...written.split(/\s+/), ...look].filter((name) =>
      CONTENT_CLASSES.includes(name),
    ),
    ink: paint?.style.color || (painted === inherited ? '' : painted),
  }
}

const styledContents = new WeakMap()

/** Give the blocks of each wrapper its classes and ink, all reads before all writes, and nothing at all when neither blocks nor paints changed. */
function styleRegionContent(content, regions) {
  const blocks = [...content.children]
  const inherited = getComputedStyle(content).color
  const signature = () => [
    inherited,
    ...regions.flatMap((region) => [
      region.from,
      region.to,
      region.tag,
      region.attributeLine,
      region.slot?.firstElementChild,
    ]),
    ...blocks.flatMap((block) => [block, block.className]),
  ]
  const before = styledContents.get(content)
  const now = signature()
  if (
    before?.length === now.length &&
    now.every((value, index) => value === before[index])
  ) {
    return
  }

  blocks.forEach((block) => {
    const given = (block.dataset.ywRegionClasses ?? '')
      .split(' ')
      .filter(Boolean)
    if (given.length) block.classList.remove(...given)
    delete block.dataset.ywRegionClasses
    if (block.style.color) block.style.color = ''
  })
  const takesInk = blocks.map(
    (block) => getComputedStyle(block).color === inherited,
  )
  const looks = regions.map((region) => contentLook(region, inherited))
  const given = blocks.map(() => new Set())
  const inks = blocks.map(() => '')
  for (let at = regions.length - 1; at >= 0; at -= 1) {
    const { classes, ink } = looks[at]
    for (let i = regions[at].from + 1; i < regions[at].to; i += 1) {
      classes.forEach((name) => {
        if (!blocks[i].classList.contains(name)) given[i].add(name)
        if (name === 'white' || name === 'black') takesInk[i] = false
      })
      if (ink && takesInk[i]) {
        inks[i] = ink
        takesInk[i] = false
      }
    }
  }
  blocks.forEach((block, index) => {
    if (given[index].size) {
      block.classList.add(...given[index])
      block.dataset.ywRegionClasses = [...given[index]].join(' ')
    }
    if (inks[index]) block.style.color = inks[index]
  })
  styledContents.set(content, signature())
}

/** The callout region the caret's block sits in, or null. */
export function calloutRegionAt(content, block) {
  if (!block) return null
  const blocks = [...content.children]
  const index = blocks.indexOf(block)
  if (index === -1) return null

  return (
    wrapperRegions(content).find(
      (region) =>
        tagRole(region.tag).name === ALERT &&
        region.from < index &&
        region.to > index,
    ) ?? null
  )
}

/** Put every block back in plain flow, where a wrapper's reserved room is measured as the page measures it. */
export function layFlat(content) {
  content.classList.remove('yw-editor-grid')
  ;[...content.children].forEach((block) => place(block, null))
}

const slotBlocks = new WeakMap()

/** Give each wrapper its slot in the layer: the one it already had, else one a block that is gone left with the same paint, else a new one. */
function giveSlots(layer, regions) {
  const slots = [...layer.children]
  const taken = new Set()
  const take = (region, found) => {
    if (!found || region.slot) return
    region.slot = found
    taken.add(found)
  }
  const free = (matches) =>
    slots.find((slot) => !taken.has(slot) && matches(slot))
  regions.forEach((region) =>
    take(
      region,
      free((slot) => slotBlocks.get(slot) === region.block),
    ),
  )
  regions.forEach((region) =>
    take(
      region,
      free((slot) => slot.dataset.painting === paintKey(region)),
    ),
  )
  regions.forEach((region) => {
    region.slot ??= document.createElement('div')
    slotBlocks.set(region.slot, region.block)
  })
  if (
    slots.length !== regions.length ||
    slots.some((slot, index) => slot !== regions[index].slot)
  ) {
    layer.replaceChildren(...regions.map((region) => region.slot))
  }
}

/** Paint every wrapper behind its blocks; `keepReservations` leaves the room already reserved round them, for a layout measured with it. */
export function paintWrappers(content, { keepReservations = false } = {}) {
  const layer = wrapperLayer(content)
  const regions = wrapperRegions(content)
  giveSlots(layer, regions)

  regions.forEach((region) => {
    if (!keepReservations) clearReservation(region)
    paintInto(region.slot, region, content)
    showFold(region, regions)
  })

  styleRegionContent(content, regions)
  spaceRegions(content, regions)

  if (!keepReservations) [...regions].reverse().forEach(reserveDeclaredHeight)

  const layerBox = layer.getBoundingClientRect()
  const gridded = content.classList.contains('yw-editor-grid')
  const places = regions.map((region) => ({
    box: region.block.getBoundingClientRect(),
    height: spannedHeight(region),
    bleed: paintBleed(region.slot),
    placed: gridded && !region.slot.querySelector('.full-width'),
  }))
  regions.forEach((region, index) => {
    const { box, height, bleed, placed } = places[index]
    const { left, right } = region.margins
    region.slot.style.top = `${box.top - layerBox.top}px`
    region.slot.style.height = `${height}px`
    region.slot.style.left = placed
      ? `${box.left - layerBox.left + left - bleed.left}px`
      : ''
    region.slot.style.width = placed
      ? `${box.width - left - right + bleed.left + bleed.right}px`
      : ''
    region.slot.style.right = placed ? 'auto' : ''
    region.slot.style.setProperty('--yw-paint-ml', `${left}px`)
    region.slot.style.setProperty('--yw-paint-mr', `${right}px`)
  })
  equalizeColumns(regions)
}

/** Draw a panel open or closed, the tab on show as the chosen one, and nothing of a wrapper that is put away. */
function showFold(region, regions) {
  const { slot } = region
  slot.hidden = region.block.classList.contains(FOLDED)
  slot.toggleAttribute(
    'data-yw-more',
    region.inAccordion && !isLastPanel(regions, region),
  )
  slot
    .querySelector('details')
    ?.toggleAttribute('open', isOpen(regions, region))
  if (region.name !== 'tabs') return
  const open = tabOnShow(region)
  slot
    .querySelectorAll('.yw-nav li')
    .forEach((tab, index) => tab.classList.toggle('active', index + 1 === open))
}

/** In a group of columns asked to keep one height, every column's paint reaches as low as the tallest. */
function equalizeColumns(regions) {
  regions
    .filter(
      (grid) =>
        grid.name === 'grid' && /class="[^"]*\byw-row--equal\b/.test(grid.tag),
    )
    .forEach((grid) => {
      const columns = regions.filter(
        (column) =>
          column.name === 'col' &&
          column.from > grid.from &&
          column.to < grid.to &&
          column.slot,
      )
      const lowest = Math.max(
        ...columns.map((column) => column.slot.getBoundingClientRect().bottom),
      )
      columns.forEach((column) => {
        const box = column.slot.getBoundingClientRect()
        column.slot.style.height = `${lowest - box.top}px`
      })
    })
}

/** Move the columns of a vertically aligned group down to where the page puts them, once everything has its place. */
export function alignColumns(content) {
  const blocks = [...content.children]
  const regions = wrapperRegions(content)
  const layer = wrapperLayer(content)
  regions.forEach((region, index) => {
    region.slot = layer.children[index]
  })
  ;[...layer.children, ...blocks]
    .filter((element) => element.style.translate)
    .forEach((element) => {
      element.style.translate = ''
    })
  regions
    .filter((grid) => grid.name === 'grid')
    .forEach((grid) => {
      const { valign } = appearanceOfLine(grid.attributeLine)
      if (!valign) return
      const columns = regions.filter(
        (column) =>
          column.name === 'col' &&
          column.from > grid.from &&
          column.to < grid.to,
      )
      const rows = Map.groupBy(columns, (column) =>
        Math.round(column.block.getBoundingClientRect().top),
      )
      rows.forEach((row) => {
        const heights = row.map(spannedHeight)
        const tallest = Math.max(...heights)
        row.forEach((column, index) => {
          const missing = tallest - heights[index]
          const shift = valign === 'center' ? missing / 2 : missing
          if (shift < 1) return
          blocks.slice(column.from, column.to + 1).forEach((block) => {
            block.style.translate = `0 ${shift}px`
          })
          regions
            .filter((r) => r.from >= column.from && r.to <= column.to)
            .forEach((r) => {
              if (r.slot) r.slot.style.translate = `0 ${shift}px`
            })
        })
      })
    })
}

/** Hide each endless list under its moving copy, except the one being edited, which stays a plain list. */
export function coverMarquees(content, activeBlock) {
  for (const block of content.children) {
    block.classList.toggle(
      'yw-marquee-covered',
      block !== activeBlock && block.matches('.yw-loop-marquee'),
    )
  }
}

/** The item of a covered list whose moving copy is under this point. */
export function marqueeItemAt(content, x, y) {
  const layer = content.parentElement.querySelector(
    ':scope > .yw-marquee-layer',
  )
  const within = (element) => {
    const box = element.getBoundingClientRect()
    return x >= box.left && x < box.right && y >= box.top && y < box.bottom
  }
  const copy = [...(layer?.children ?? [])].find(within)
  const list = copy?.ywList
  if (!list?.isConnected) return null
  const at = [...copy.children].findIndex(within)

  return list.children[Math.max(at, 0) % list.children.length] ?? null
}

/** Run each endless list over its own place while it is not the block being edited. */
export function showMarquees(content, activeBlock) {
  const host = content.parentElement
  const lists = [...content.children].filter((block) =>
    block.matches(`.yw-loop-marquee:not(.${FOLDED})`),
  )
  let layer = host.querySelector(':scope > .yw-marquee-layer')
  if (!layer) {
    if (!lists.length) return
    layer = document.createElement('div')
    layer.className = 'yw-marquee-layer'
    layer.setAttribute('aria-hidden', 'true')
    host.appendChild(layer)
  }
  const shown = lists.filter((list) => list !== activeBlock)
  const blocks = [...content.children]
  const regions = shown.length ? wrapperRegions(content) : []
  /** The list's own line across the band holding it, when that band gives its content its whole width. */
  const lineOf = (list) => {
    const own = list.getBoundingClientRect()
    const at = blocks.indexOf(list)
    const band = regions.findLast(
      (region) => region.from < at && region.to > at,
    )
    const paint =
      band && /nocontainer\s*=\s*["']1/.test(band.tag)
        ? regionPaint(content, regions, band)?.getBoundingClientRect()
        : null

    return {
      top: own.top,
      left: paint?.left ?? own.left,
      width: paint?.width ?? own.width,
    }
  }
  coverMarquees(content, activeBlock)
  while (layer.children.length > shown.length) layer.lastChild.remove()
  const layerBox = layer.getBoundingClientRect()
  shown.forEach((list, index) => {
    const box = lineOf(list)
    const key = `${Math.round(box.width)} ${list.className} ${list.innerHTML}`
    let copy = layer.children[index]
    if (copy?.ywKey !== key) {
      const fresh = list.cloneNode(true)
      fresh.removeAttribute('data-block')
      fresh.classList.remove('yw-marquee-covered')
      fresh.ywKey = key
      if (copy) copy.replaceWith(fresh)
      else layer.appendChild(fresh)
      copy = fresh
      copy.style.cssText = `width: ${box.width}px`
      window.ywStartMarquee?.(copy)
    }
    copy.style.color = getComputedStyle(list).color
    copy.style.top = `${box.top - layerBox.top}px`
    copy.style.left = `${box.left - layerBox.left}px`
    copy.ywList = list
  })
}

/** How much room a wrapper's own blocks take, from the top of its opening chip to the bottom of its closing one. */
function spannedHeight(region) {
  const from = region.block.getBoundingClientRect()
  const to = region.closeBlock.getBoundingClientRect()
  const end = to.height <= CHIP_EDGES ? to.top : to.bottom

  return Math.max(0, end - from.top)
}

/** Where a band's reserved height is put: a chip's own box, which no block margin collapses through. */
function spacerOf(block) {
  return block.querySelector('.vditor-wysiwyg__preview') ?? block
}

function clearReservation(region) {
  reserved.delete(region.block)
  spacerOf(region.block).style.paddingBottom = ''
  spacerOf(region.closeBlock).style.paddingTop = ''
}

const reserved = new WeakMap()

/** Give back the room reserved in excess once the blocks are in the grid, where they can take more height than in plain flow; says whether anything moved. */
export function settleHeights(content) {
  const layer = wrapperLayer(content)
  let moved = false
  ;[...wrapperRegions(content).entries()]
    .reverse()
    .forEach(([index, region]) => {
      const { missing = 0, padding } = reserved.get(region.block) ?? {}
      const paint = layer.children[index]?.firstElementChild
      if (!missing || !paint) return
      const wanted = parseFloat(getComputedStyle(paint).minHeight) || 0
      const excess = Math.min(missing, spannedHeight(region) - wanted)
      if (excess <= 1) return
      region.padding = padding
      reserve(region, paint, missing - excess)
      moved = true
    })

  return moved
}

/** A band asking for more height than its blocks fill gets the rest reserved around them -- innermost first, so a nested band's reservation is part of what its parent has to hold. */
function reserveDeclaredHeight(region) {
  const paint = region.slot?.firstElementChild
  if (!paint) return

  reservePadding(region, paint)
  const spanned = spannedHeight(region)
  region.slot.style.height = `${spanned}px`
  const wanted = paint.offsetHeight
  if (wanted - spanned <= 1) return

  reserve(region, paint, wanted - spanned)
  const overshoot = spannedHeight(region) - wanted
  if (overshoot > 1) {
    reserve(region, paint, Math.max(0, wanted - spanned - overshoot))
  }
}

/** Room for the band's own padding above and under its blocks, where the two chips alone would leave less. */
function reservePadding(region, paint) {
  const edge = innerEdge(paint)
  region.padding = {
    above: Math.max(0, edge.top - region.block.getBoundingClientRect().height),
    under: Math.max(
      0,
      edge.bottom - region.closeBlock.getBoundingClientRect().height,
    ),
  }
  spacerOf(region.block).style.paddingBottom = `${region.padding.above}px`
  spacerOf(region.closeBlock).style.paddingTop = `${region.padding.under}px`
}

/** Split as the band splits it: half above the blocks when the band centres what it holds, all under them when it does not. */
function reserve(region, paint, missing) {
  const aligned = getComputedStyle(paint).alignItems
  const above =
    aligned === 'center' ? missing / 2 : aligned === 'flex-end' ? missing : 0
  const { above: padAbove = 0, under: padUnder = 0 } = region.padding ?? {}
  reserved.set(region.block, { missing, padding: region.padding })
  spacerOf(region.block).style.paddingBottom = `${padAbove + above}px`
  spacerOf(region.closeBlock).style.paddingTop =
    `${padUnder + missing - above}px`
}

/** Whether a wrapper's `{...}` line gives it a look of its own, which then pads its blocks in from its paint as the page does. */
const hasAppearance = (region) =>
  appearanceClasses(appearanceOfLine(stillLine(region.attributeLine))).length >
  0

/** Whether a wrapper's blocks stand in from its paint: not across a band, whose text stays in line with the page's. */
const padsItsBlocks = (region) =>
  !region.slot?.querySelector('.full-width') &&
  (region.inAccordion || region.name === 'section' || hasAppearance(region))

/** A `{...}` line without its entrance animation, which changes nothing of what is painted. */
const stillLine = (line) =>
  withAppearance(line, { ...appearanceOfLine(line), animation: '' }) ?? ''

/** What a wrapper's paint depends on: two wrappers with the same key are painted alike. */
const paintKey = ({ tag, attributeLine = '', inAccordion = false }) =>
  `${inAccordion ? 'accordion' : ''}${stillLine(attributeLine)}\n${tag}`

const knownMargins = new Map()

/** The margins a `{...}` line gives its wrapper, read once off a throwaway element wearing its margin classes. */
function marginsOf(attributeLine, host) {
  const classes = appearanceClasses(appearanceOfLine(attributeLine)).filter(
    (name) => /^yw-m[tblr]-/.test(name),
  )
  if (!classes.length) return { top: 0, right: 0, bottom: 0, left: 0 }
  const key = classes.join(' ')
  if (knownMargins.has(key)) return knownMargins.get(key)
  const probe = document.createElement('div')
  probe.className = classes.join(' ')
  probe.style.position = 'absolute'
  host.appendChild(probe)
  const style = getComputedStyle(probe)
  const margins = {
    top: parseFloat(style.marginTop) || 0,
    right: parseFloat(style.marginRight) || 0,
    bottom: parseFloat(style.marginBottom) || 0,
    left: parseFloat(style.marginLeft) || 0,
  }
  probe.remove()
  knownMargins.set(key, margins)

  return margins
}

/** Hold each wrapper's margins outside its paint: above and under its chips, and in from the sides for every block it wraps. */
function spaceRegions(content, regions) {
  const blocks = [...content.children]
  const inset = blocks.map(() => ({ left: 0, right: 0 }))
  blocks.forEach((block) => {
    if (block.dataset.ywWrapperMargin === undefined) return
    block.style.marginLeft = ''
    block.style.marginRight = ''
    block.style.marginTop = ''
    block.style.marginBottom = ''
    delete block.dataset.ywWrapperMargin
  })

  regions.forEach((region) => {
    region.margins = marginsOf(region.attributeLine, content.parentElement)
    const paint = padsItsBlocks(region) ? region.slot?.firstElementChild : null
    region.edge = paint ? innerEdge(paint) : { left: 0, right: 0 }
  })
  regions.forEach((region) => {
    const { top, right, bottom, left } = region.margins
    const innerLeft = left + region.edge.left
    const innerRight = right + region.edge.right
    if (!top && !bottom && !innerLeft && !innerRight) return
    region.block.dataset.ywWrapperMargin = ''
    region.block.style.marginTop = `${top}px`
    region.closeBlock.dataset.ywWrapperMargin = ''
    region.closeBlock.style.marginBottom = `${bottom}px`
    for (let i = region.from + 1; i < region.to; i += 1) {
      inset[i].left += innerLeft
      inset[i].right += innerRight
    }
  })

  const own = blocks.map((block, index) => {
    const { left, right } = inset[index]
    if (!left && !right) return null
    const style = getComputedStyle(block)

    return {
      left: parseFloat(style.marginLeft) + left,
      right: parseFloat(style.marginRight) + right,
    }
  })
  blocks.forEach((block, index) => {
    if (!own[index]) return
    block.dataset.ywWrapperMargin = ''
    block.style.marginLeft = `${own[index].left}px`
    block.style.marginRight = `${own[index].right}px`
  })
}

/** How far in from a paint's outer edge its content starts: the borders and padding of every element on the way in, and a column's own gutter for a group of columns. */
function innerEdge(paint) {
  const edge = { top: 0, right: 0, bottom: 0, left: 0 }
  for (let element = paint; element; element = wayInFrom(element)) {
    const style = getComputedStyle(element)
    ;['Top', 'Right', 'Bottom', 'Left'].forEach((side) => {
      edge[side.toLowerCase()] +=
        (parseFloat(style[`border${side}Width`]) || 0) +
        (parseFloat(style[`padding${side}`]) || 0)
    })
    const next = wayInFrom(element)
    for (let sibling = next?.previousElementSibling; sibling;) {
      edge.top += outerHeight(sibling)
      sibling = sibling.previousElementSibling
    }
    if (element.matches('details:not([open])')) break
  }
  if (paint.classList.contains('yw-row')) {
    const column = document.createElement('div')
    column.className = 'yw-col'
    paint.appendChild(column)
    const gutter = getComputedStyle(column)
    edge.left += parseFloat(gutter.paddingLeft) || 0
    edge.right += parseFloat(gutter.paddingRight) || 0
    column.remove()
  }

  return edge
}

/** The child a paint's content goes through, when the wrapper has more than one. */
function wayInFrom(element) {
  return (
    element.querySelector(`:scope > [${WAY_IN}]`) ?? element.firstElementChild
  )
}

function outerHeight(element) {
  const style = getComputedStyle(element)

  return (
    element.getBoundingClientRect().height +
    (parseFloat(style.marginTop) || 0) +
    (parseFloat(style.marginBottom) || 0)
  )
}

/** How far a paint reaches out past the blocks it holds, on each side. */
function paintBleed(slot) {
  return {
    left: parseFloat(slot.style.getPropertyValue('--yw-paint-inset-l')) || 0,
    right: parseFloat(slot.style.getPropertyValue('--yw-paint-inset-r')) || 0,
  }
}

/** Put a wrapper's paint in its slot, unless it is already there or on its way; the paint it had stays until the new one is here. */
function paintInto(slot, region, content = null) {
  const { tag, attributeLine = '', inAccordion } = region
  const key = paintKey(region)
  if (slot.dataset.painting === key) return
  slot.dataset.painting = key

  wrapperPaint(tag, stillLine(attributeLine), inAccordion).then((paint) => {
    if (!arrivedPaints.length) requestAnimationFrame(hangPaints)
    arrivedPaints.push({ slot, region, content, key, paint })
  })
}

let arrivedPaints = []

/** Hang the paints that came in since the last frame, all put in place before any is measured. */
function hangPaints() {
  const hung = arrivedPaints.filter(
    ({ slot, key }) => slot.isConnected && slot.dataset.painting === key,
  )
  arrivedPaints = []
  hung.forEach((arrival) => {
    const { slot, paint } = arrival
    arrival.clone = paint?.cloneNode(true)
    arrival.hadPaint = slot.firstElementChild !== null
    slot.replaceChildren(...(arrival.clone ? [arrival.clone] : []))
    slot.style.removeProperty('--yw-paint-inset-l')
    slot.style.removeProperty('--yw-paint-inset-r')
  })
  hung.forEach((arrival) => {
    const { slot, region, clone } = arrival
    arrival.shows = clone && (paintsSomething(clone) || hasHeading(clone))
    if (!arrival.shows || region.nested || padsItsBlocks({ ...region, slot })) {
      return
    }
    arrival.edge = innerEdge(clone)
  })
  hung.forEach(({ slot, clone, shows, edge }) => {
    if (!shows) clone?.remove()
    if (!edge) return
    slot.style.setProperty('--yw-paint-inset-l', `${edge.left}px`)
    slot.style.setProperty('--yw-paint-inset-r', `${edge.right}px`)
  })
  const changed = hung.filter(({ shows, hadPaint }) => shows || hadPaint)
  new Set(changed.map(({ content }) => content)).forEach((content) => {
    if (content?.isConnected)
      content.dispatchEvent(new CustomEvent('yw:painted'))
  })
}

/** Whether a wrapper shows something over what it holds: a tab strip, or an accordion panel's title. */
const hasHeading = (paint) =>
  paint.querySelector(':scope > .yw-nav, :scope > .yw-accordion__summary') !==
  null

/** Whether this element, or one of its pseudo-elements, paints a colour, an image, a border or a shadow. */
function paintsSomething(element) {
  return [null, '::before', '::after'].some((pseudo) => {
    const style = getComputedStyle(element, pseudo)
    if (pseudo !== null && style.content === 'none') return false

    return (
      !isTransparent(style.backgroundColor) ||
      style.backgroundImage !== 'none' ||
      style.boxShadow !== 'none' ||
      ['Top', 'Right', 'Bottom', 'Left'].some(
        (side) =>
          parseFloat(style[`border${side}Width`]) > 0 &&
          style[`border${side}Style`] !== 'none' &&
          !isTransparent(style[`border${side}Color`]),
      )
    )
  })
}

/** Whether a computed colour paints nothing at all -- which is to say, whether its ALPHA is zero. */
function isTransparent(color) {
  if (!color || color === 'transparent') return true
  const parts = /^rgba?\(([^)]+)\)/.exec(color)?.[1].split(',')

  return parts !== undefined && parts.length > 3 && parseFloat(parts[3]) === 0
}

function wrapperLayer(content) {
  const host = content.parentElement
  let layer = host.querySelector(':scope > .yw-wrapper-layer')
  if (!layer) {
    layer = document.createElement('div')
    layer.className = 'yw-wrapper-layer'
    layer.setAttribute('aria-hidden', 'true')
    host.insertBefore(layer, host.firstChild)
  }

  return layer
}

/** Whether some component previews of the page are still on their way. */
export function previewsLoading(content) {
  return [...content.querySelectorAll('.yw-component__frame')].some((frame) => {
    const page = frame.contentDocument
    return (
      page && (page.URL === 'about:blank' || page.readyState !== 'complete')
    )
  })
}

const FRAME_SKIN = `
html, body, .page-widget { background: transparent !important; }
body > .container { width: auto; max-width: none; margin: 0; padding: 0; }
`

/** The classes that act on what a component shows, and so have to be in its frame. */
const LOOKS_INSIDE = /^yw-(ratio|loop|rounded|text)-|^yw-rotate-(up|down)$/

/** Let the frame's page show the editor through it and line up as its block does. */
function skinFrame(frame) {
  const document = frame.contentDocument
  const style = document.createElement('style')
  style.textContent = FRAME_SKIN
  document.head.appendChild(style)
  const block = frame.closest('.vditor-wysiwyg__block')
  const align = () => {
    document.body.style.textAlign = getComputedStyle(
      frame.parentElement,
    ).textAlign
  }
  const lookInside = () => {
    const widget = document.querySelector('.page-widget')
    if (!widget || !block) return
    const wanted = (block.dataset.ywAppearance || '')
      .split(' ')
      .filter((name) => LOOKS_INSIDE.test(name))
    const given = (widget.dataset.ywAppearance || '').split(' ').filter(Boolean)
    if (wanted.join(' ') === given.join(' ')) return
    widget.classList.remove(...given)
    widget.classList.add(...wanted)
    widget.dataset.ywAppearance = wanted.join(' ')
  }
  const scale = () => {
    const { fontSize } = getComputedStyle(frame.ownerDocument.documentElement)
    document.documentElement.style.setProperty(
      'font-size',
      fontSize,
      'important',
    )
  }
  const follow = () => {
    scale()
    align()
    lookInside()
  }
  follow()
  frame.ownerDocument.defaultView.addEventListener('resize', scale)
  if (block) {
    new MutationObserver(follow).observe(block, {
      attributes: true,
      attributeFilter: ['class', 'style', 'data-yw-appearance'],
    })
  }
}

/** Grow the iframe to whatever it turned out to hold, its outer margins put round the widget and what hangs out of it left hanging, as on the page. */
function fitFrameToItsContent(frame) {
  let lifted = 0
  const fit = () => {
    try {
      const { body, documentElement: root } = frame.contentDocument
      if (!body || !frame.offsetWidth) return
      const box = body.getBoundingClientRect()
      const end = root.getBoundingClientRect().bottom
      const above = Math.max(0, box.top + lifted)
      const under = Math.max(0, end - box.bottom)
      const height = Math.max(body.scrollHeight, Math.ceil(box.height))
      lifted = above
      root.style.marginTop = `${-above}px`
      frame.style.height = `${height}px`
      frame.style.marginBottom = `${box.height - height}px`
      const widget = frame.closest('.yw-component')
      widget.style.marginTop = `${above}px`
      widget.style.marginBottom = `${under}px`
    } catch {}
  }
  frame.addEventListener('load', () => {
    try {
      skinFrame(frame)
    } catch {}
    fit()
    try {
      new ResizeObserver(fit).observe(frame.contentDocument.body)
    } catch {}
  })
}
