/** The bar on the active element of the wysiwyg editor: its width, its place, and for a group of columns its layout. */
import {
  COLUMN_LAYOUTS,
  GRID_WIDTHS,
  QUICK_WIDTHS,
  layoutOfSizes,
} from './layout-widths.js'
import {
  closingIndexes,
  dropDestination,
  moveDestination,
  nodeAt,
  parameterOf,
  widthOfAttributeLine,
  withClass,
  withColumnSize,
  withWidth,
} from './vditor-layout.js'
import {
  componentBlockElement,
  describeBlock,
  FENCE_LANGUAGE,
  isConfigurable,
  regionLabel,
  rewriteBlock,
  tagOfBlock,
  wrapperRegions,
} from './vditor-components.js'
import { enclosingRegions } from './vditor-active.js'
import { hasAppearance, withAppearance } from './block-appearance.js'
import { legacyIconToSprite } from './yw-icon-map.js'

const NEW_COLUMN_SIZE = 3
const MAX_COLUMNS = 4
const SIDE_NUDGE = 30
const EQUAL_ROW = 'yw-row--equal'

/** The bar for the active block or wrapper, whose opening block is `block`; `region` is set when a wrapper is active. */
export function layoutBar(editor, block, region) {
  const bar = document.createElement('div')
  bar.className = 'yw-layout-bar'
  bar.addEventListener('mousedown', (event) => {
    if (!event.target.closest('summary')) event.preventDefault()
  })

  bar.appendChild(dragHandle(editor, block))

  const name = region?.name ?? describeBlock(block).name
  const tag = tagOfBlock(block)
  const label = name ? regionLabel({ name, tag }) : ''
  if (label && isConfigurable(name)) {
    const settings = button(
      _t('COMPONENT_SETTINGS'),
      `${legacyIconToSprite('settings')}<span>${label}</span>`,
      () => editor.openSettings(block),
      Boolean(block.querySelector('.yw-component--editing')),
    )
    settings.classList.add('yw-layout-bar__label')
    bar.appendChild(settings)
  } else if (label) {
    bar.appendChild(element('span', 'yw-layout-bar__label', label))
  }
  if (tag.startsWith('{{') || tag.startsWith(':::')) {
    bar.appendChild(
      button(_t('COMPONENT_SOURCE'), legacyIconToSprite('code'), () =>
        editor.toggleSource(block),
      ),
    )
  }

  if (name === 'grid' && region) {
    bar.appendChild(layoutButtons(editor, block))
    const equal = parameterOf(tag, 'class').split(/\s+/).includes(EQUAL_ROW)
    bar.appendChild(
      button(
        _t('EDITOR_LAYOUT_EQUAL_HEIGHT'),
        legacyIconToSprite('arrows-vertical'),
        () =>
          change(editor, () =>
            rewriteBlock(block, withClass(tag, EQUAL_ROW, !equal)),
          ),
        equal,
      ),
    )
    if (columnsOf(editor, block).length < MAX_COLUMNS) {
      bar.appendChild(
        button(_t('EDITOR_LAYOUT_ADD_COLUMN'), legacyIconToSprite('plus'), () =>
          change(editor, () => addColumn(editor, block)),
        ),
      )
    }
  } else {
    bar.appendChild(widthButtons(editor, block, region))
  }
  if (block.tagName === 'TABLE') bar.appendChild(tableButtons(editor, block))
  const appearance = button(
    _t('EDITOR_APPEARANCE'),
    legacyIconToSprite('brush'),
    () => editor.openAppearance(block, appearanceTools(editor, block, name)),
    editor.appearanceOpenOn === block ||
      hasAppearance(widthLineOf(block)?.line ?? ''),
  )
  bar.appendChild(appearance)
  if (mayGoIntoColumns(editor, block, name)) {
    bar.appendChild(
      button(_t('EDITOR_LAYOUT_SPLIT'), legacyIconToSprite('columns'), () => {
        let grid = null
        change(editor, () => {
          grid = splitIntoColumns(editor, block)
        })
        if (!grid) return
        editor.pinSelection()
        editor.setActive({ region: grid })
      }),
    )
  }

  bar.appendChild(
    button(_t('EDITOR_LAYOUT_MOVE_UP'), legacyIconToSprite('arrow-up'), () =>
      change(editor, () => move(editor, block, true)),
    ),
  )
  bar.appendChild(
    button(
      _t('EDITOR_LAYOUT_MOVE_DOWN'),
      legacyIconToSprite('arrow-down'),
      () => change(editor, () => move(editor, block, false)),
    ),
  )
  const trash = button(
    _t('EDITOR_LAYOUT_DELETE'),
    legacyIconToSprite('trash'),
    () => {
      let next = null
      change(editor, () => {
        next = remove(editor, block)
      })
      if (next && !next.classList.contains('vditor-wysiwyg__block')) {
        const range = document.createRange()
        range.selectNodeContents(next)
        range.collapse(true)
        getSelection().removeAllRanges()
        getSelection().addRange(range)
      }
      editor.setActive(next ? { block: next } : null)
    },
  )
  trash.classList.add('yw-layout-bar__btn--danger')
  bar.appendChild(trash)

  return bar
}

function widthButtons(editor, block, region) {
  const isColumn = region?.name === 'col'
  const current = String(
    isColumn
      ? (/size\s*=\s*["']?(\d+)/.exec(tagOfBlock(block))?.[1] ?? 12)
      : (widthOfAttributeLine(widthLineOf(block)?.line ?? '') ?? 12),
  )
  const apply = (width) =>
    change(editor, () =>
      isColumn
        ? rewriteBlock(block, withColumnSize(tagOfBlock(block), width))
        : setWidth(block, width),
    )
  const choice = (width) =>
    button(
      GRID_WIDTHS[width].label(),
      GRID_WIDTHS[width].short,
      () => apply(width),
      width === current,
    )

  const group = element('span', 'yw-layout-bar__group')
  group.setAttribute('role', 'group')
  group.setAttribute('aria-label', _t('EDITOR_LAYOUT_WIDTH'))
  QUICK_WIDTHS.forEach((width) => group.appendChild(choice(width)))
  const others = Object.keys(GRID_WIDTHS).filter(
    (width) => !QUICK_WIDTHS.includes(width),
  )
  group.appendChild(
    more(
      _t('EDITOR_LAYOUT_MORE_WIDTHS'),
      others.map(choice),
      others.includes(current),
    ),
  )

  return group
}

function tableButtons(editor, table) {
  const action = (title, icon) =>
    button(
      title,
      `<svg class="yw-icon" aria-hidden="true"><use href="#vditor-icon-${icon}"/></svg>`,
      () => runTableAction(editor, table, icon),
    )
  const group = element('span', 'yw-layout-bar__group')
  group.setAttribute('role', 'group')
  group.setAttribute('aria-label', _t('EDITOR_TABLE'))
  group.append(
    action(_t('EDITOR_TABLE_ROW_ABOVE'), 'insert-rowb'),
    action(_t('EDITOR_TABLE_ROW_BELOW'), 'insert-row'),
    action(_t('EDITOR_TABLE_COLUMN_LEFT'), 'insert-columnb'),
    action(_t('EDITOR_TABLE_COLUMN_RIGHT'), 'insert-column'),
    action(_t('EDITOR_TABLE_DELETE_ROW'), 'delete-row'),
    action(_t('EDITOR_TABLE_DELETE_COLUMN'), 'delete-column'),
    more(
      _t('EDITOR_TABLE_ALIGN'),
      [
        action(_t('EDITOR_TABLE_ALIGN_LEFT'), 'align-left'),
        action(_t('EDITOR_TABLE_ALIGN_CENTER'), 'align-center'),
        action(_t('EDITOR_TABLE_ALIGN_RIGHT'), 'align-right'),
      ],
      false,
    ),
  )

  return group
}

/** Run one of Vditor's own table actions on the cell holding the caret, or on the first cell when the caret is elsewhere. */
function runTableAction(editor, table, icon) {
  const selection = getSelection()
  const cell = selection.rangeCount
    ? selection.getRangeAt(0).startContainer
    : null
  if (!cell || !table.contains(cell)) {
    const range = document.createRange()
    range.selectNodeContents(table.querySelector('td, th'))
    range.collapse(true)
    selection.removeAllRanges()
    selection.addRange(range)
    table.dispatchEvent(new MouseEvent('click', { bubbles: true }))
  }
  const panel = editor.content.parentElement.querySelector(
    ':scope > .vditor-panel',
  )
  const vditorButton = [...(panel?.querySelectorAll('button') ?? [])].find(
    (candidate) =>
      candidate.querySelector('use')?.getAttribute('xlink:href') ===
      `#vditor-icon-${icon}`,
  )
  vditorButton?.click()
  editor.setActive({ block: table.isConnected ? table : null })
}

function layoutButtons(editor, gridBlock) {
  const sizes = columnsOf(editor, gridBlock).map((column) =>
    String(column.width),
  )
  const current = layoutOfSizes(sizes)
  const choice = ([key, layout]) =>
    button(
      layout.label(),
      layout.short ?? layout.spans.map(fraction).join('+'),
      () => change(editor, () => applyLayout(editor, gridBlock, layout.spans)),
      key === current,
    )
  const entries = Object.entries(COLUMN_LAYOUTS)

  const group = element('span', 'yw-layout-bar__group')
  group.setAttribute('role', 'group')
  group.setAttribute('aria-label', _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_LABEL'))
  if (!current) {
    group.appendChild(
      element('span', 'yw-layout-bar__custom', _t('EDITOR_LAYOUT_CUSTOM')),
    )
  }
  entries
    .filter(([, layout]) => layout.short)
    .forEach((entry) => group.appendChild(choice(entry)))
  const others = entries.filter(([, layout]) => !layout.short)
  group.appendChild(
    more(
      _t('EDITOR_LAYOUT_MORE_LAYOUTS'),
      others.map(choice),
      others.some(([key]) => key === current),
    ),
  )

  return group
}

const fraction = (span) => GRID_WIDTHS[span]?.short ?? `${span}/12`

/** Apply a change to the document, then let the editor save it, record it for undo and repaint. */
function change(editor, apply, { transient = false } = {}) {
  editor.settleUndo()
  apply()
  editor.renderNewWidgets()
  editor.sync()
  if (!transient) editor.recordUndo()
}

/** The width line written above this block, if it has one. */
function widthLineOf(block) {
  const previous = block.previousElementSibling
  if (!previous || describeBlock(previous).role !== 'attr') return null

  return { element: previous, line: tagOfBlock(previous) }
}

function setWidth(block, width) {
  setLine(block, withWidth(widthLineOf(block)?.line ?? null, width))
}

/** Write this `{...}` line above the block, or take its line away when it is null. */
function setLine(block, line) {
  const existing = widthLineOf(block)
  if (existing && !line) {
    existing.element.remove()
  } else if (existing) {
    rewriteBlock(existing.element, line)
  } else if (line) {
    block.before(componentBlockElement(line, `${FENCE_LANGUAGE}-below`))
  }
}

/** What the brush rail needs to read and change how this block looks, and to put it in a section. */
function appearanceTools(editor, block, name) {
  return {
    line: () => widthLineOf(block)?.line ?? null,
    apply: (appearance, options = {}) =>
      change(
        editor,
        () =>
          setLine(
            block,
            withAppearance(widthLineOf(block)?.line ?? null, appearance),
          ),
        options,
      ),
    toSection:
      name === 'section'
        ? null
        : () => {
            let section = null
            change(editor, () => {
              section = wrapInSection(editor, block)
            })
            if (!section) return
            editor.pinSelection()
            editor.setActive({ region: section })
            editor.openSettings(section)
          },
  }
}

/** Put the block, or the wrapper it opens, in a section that keeps its `{...}` line; returns the section's opening block. */
function wrapInSection(editor, block) {
  const { blocks, described } = describe(editor)
  const unit = nodeAt(described, blocks.indexOf(block))?.node
  if (!unit) return null
  const section = componentBlockElement('{{section}}')
  blocks[unit.index].before(section)
  blocks[unit.close ?? unit.index].after(
    componentBlockElement('{{end elem="section"}}'),
  )

  return section
}

function describe(editor) {
  const blocks = [...editor.content.children]

  return { blocks, described: blocks.map(describeBlock) }
}

function move(editor, block, up) {
  const { blocks, described } = describe(editor)
  const destination = moveDestination(described, blocks.indexOf(block), up)
  if (!destination) return
  const moving = blocks.slice(destination.from, destination.end + 1)
  const before = blocks[destination.to]
  if (before) before.before(...moving)
  else editor.content.append(...moving)
}

/** Take the block, or the whole wrapper it opens, out of the document with its width line; returns the block to make active next. */
function remove(editor, block) {
  const { blocks, described } = describe(editor)
  const unit = nodeAt(described, blocks.indexOf(block))?.node
  if (!unit) return null
  const end = unit.close ?? unit.index
  const after = blocks[end + 1]
  const next =
    after && describeBlock(after).role !== 'close'
      ? after
      : (blocks[unit.start - 1] ?? after ?? null)
  blocks.slice(unit.start, end + 1).forEach((part) => part.remove())
  if (editor.content.children.length) return next
  const paragraph = emptyParagraph()
  editor.content.append(paragraph)

  return paragraph
}

function columnsOf(editor, gridBlock) {
  const { blocks, described } = describe(editor)
  const found = nodeAt(described, blocks.indexOf(gridBlock))

  return (found?.node.children ?? []).filter((node) => node.name === 'col')
}

function newColumn(size) {
  return [
    componentBlockElement(`{{col size="${size}"}}`),
    emptyParagraph(),
    componentBlockElement('{{end elem="col"}}'),
  ]
}

function emptyParagraph() {
  const paragraph = document.createElement('p')
  paragraph.setAttribute('data-block', '0')
  paragraph.textContent = '​'

  return paragraph
}

const isEmptyParagraph = (block) =>
  block.tagName === 'P' && !block.textContent.replace(/\u200b/g, '').trim()

/** Whether this block may be put in a group of columns: it is not one, nor a column, nor inside one. */
function mayGoIntoColumns(editor, block, name) {
  if (name === 'grid' || name === 'col') return false
  const index = [...editor.content.children].indexOf(block)

  return !enclosingRegions(wrapperRegions(editor.content), index).some(
    (region) => region.name === 'grid' || region.name === 'col',
  )
}

/** Put the block, or the wrapper it opens, in the first of two half columns, the second one empty; returns the group's opening block. */
function splitIntoColumns(editor, block) {
  const { blocks, described } = describe(editor)
  const unit = nodeAt(described, blocks.indexOf(block))?.node
  if (!unit) return null
  const moving = blocks.slice(unit.index, (unit.close ?? unit.index) + 1)
  const grid = componentBlockElement('{{grid}}')
  blocks[unit.start].before(grid, componentBlockElement('{{col size="6"}}'))
  if (unit.start !== unit.index) {
    const kept = withWidth(tagOfBlock(blocks[unit.start]), 12)
    if (kept) rewriteBlock(blocks[unit.start], kept)
    else blocks[unit.start].remove()
  }
  moving
    .at(-1)
    .after(
      componentBlockElement('{{end elem="col"}}'),
      ...newColumn(6),
      componentBlockElement('{{end elem="grid"}}'),
    )

  return grid
}

function addColumn(editor, gridBlock) {
  const { blocks, described } = describe(editor)
  const grid = nodeAt(described, blocks.indexOf(gridBlock))?.node
  if (!grid?.close) return
  blocks[grid.close].before(...newColumn(NEW_COLUMN_SIZE))
}

/** Give the group these column sizes: columns are added empty, and the content of columns taken away goes into the last one kept. */
function applyLayout(editor, gridBlock, spans) {
  const { blocks, described } = describe(editor)
  const grid = nodeAt(described, blocks.indexOf(gridBlock))?.node
  if (!grid?.close) return
  const columns = grid.children.filter((node) => node.name === 'col')

  columns.slice(0, spans.length).forEach((column, index) => {
    const opening = blocks[column.index]
    rewriteBlock(opening, withColumnSize(tagOfBlock(opening), spans[index]))
  })
  spans
    .slice(columns.length)
    .forEach((span) => blocks[grid.close].before(...newColumn(span)))

  const kept = columns[spans.length - 1]
  columns.slice(spans.length).forEach((column) => {
    const content = blocks.slice(column.index + 1, column.close)
    content.filter(isEmptyParagraph).forEach((block) => block.remove())
    blocks[kept.close].before(
      ...content.filter((block) => !isEmptyParagraph(block)),
    )
    blocks[column.index].remove()
    blocks[column.close].remove()
  })
}

function element(tag, className, text = '') {
  const node = document.createElement(tag)
  node.className = className
  node.textContent = text

  return node
}

function button(title, content, onClick, pressed = null) {
  const node = document.createElement('button')
  node.type = 'button'
  node.className = 'yw-layout-bar__btn'
  node.title = title
  node.setAttribute('aria-label', title)
  if (pressed !== null) node.setAttribute('aria-pressed', String(pressed))
  node.innerHTML = content
  node.addEventListener('click', onClick)

  return node
}

function more(title, buttons, holdsCurrent) {
  const details = element('details', 'yw-layout-bar__more')
  const summary = element('summary', 'yw-layout-bar__btn', '…')
  summary.title = title
  summary.setAttribute('aria-label', title)
  if (holdsCurrent) summary.setAttribute('aria-pressed', 'true')
  const menu = element('span', 'yw-layout-bar__menu')
  buttons.forEach((choice) => menu.appendChild(choice))
  details.append(summary, menu)

  return details
}

function dragHandle(editor, block) {
  const handle = button(_t('EDITOR_LAYOUT_DRAG'), '⠿', () => {})
  handle.classList.add('yw-layout-bar__handle')
  handle.addEventListener('pointerdown', (event) =>
    startDrag(editor, block, event),
  )

  return handle
}

/** Follow the pointer from the handle, show where the block would land, and move it there when the pointer is released. */
function startDrag(editor, block, event) {
  event.preventDefault()
  const { blocks, described } = describe(editor)
  const index = blocks.indexOf(block)
  const unit = nodeAt(described, index)?.node
  if (!unit) return

  const moving = blocks.slice(unit.start, (unit.close ?? unit.index) + 1)
  const source = columnAround(editor, unit.start)
  const host = editor.content.parentElement
  const line = element('div', 'yw-drop-line')
  host.appendChild(line)
  moving.forEach((part) => {
    part.style.opacity = '0.4'
  })
  document.body.classList.add('yw-dragging')
  let drop = null
  let side = null

  const onMove = (move) => {
    const hostBox = host.getBoundingClientRect()
    side = sideDrop(editor, blocks, described, moving, move, event.clientX)
    line.classList.toggle('yw-drop-line--side', Boolean(side))
    if (side) {
      drop = null
      line.hidden = false
      const x = side.after ? side.box.right : side.box.left
      line.style.top = `${side.box.top - hostBox.top}px`
      line.style.height = `${side.box.height}px`
      line.style.left = `${x - hostBox.left}px`
      line.style.width = ''
      return
    }
    const target = dropAt(blocks, described, moving, move.clientX, move.clientY)
    drop = target && dropDestination(described, index, target.to)
    line.hidden = !drop
    if (!drop) return
    line.style.height = ''
    line.style.top = `${target.y - hostBox.top}px`
    line.style.left = `${target.box.left - hostBox.left}px`
    line.style.width = `${target.box.width}px`
  }
  const finish = (commit) => {
    document.removeEventListener('pointermove', onMove)
    document.removeEventListener('pointerup', onUp)
    document.removeEventListener('keydown', onKey, true)
    line.remove()
    moving.forEach((part) => {
      part.style.opacity = ''
    })
    document.body.classList.remove('yw-dragging')
    if (!commit || (!drop && !side)) return
    change(editor, () => {
      const gridBlock = side ? dropBeside(moving, side) : null
      if (!side) {
        const before = blocks[drop.to]
        if (before) before.before(...moving)
        else editor.content.append(...moving)
      }
      dropEmptiedColumn(editor, source)
      if (gridBlock?.isConnected) shareWidth(editor, gridBlock)
    })
    editor.setActive({ block })
  }
  const onUp = () => finish(true)
  const onKey = (key) => {
    if (key.key !== 'Escape') return
    key.preventDefault()
    finish(false)
  }

  document.addEventListener('pointermove', onMove)
  document.addEventListener('pointerup', onUp)
  document.addEventListener('keydown', onKey, true)
}

/** The column, or the block outside any column, whose left or right edge the pointer has been carried to: dropping there puts the dragged block in a column beside it. */
function sideDrop(
  editor,
  blocks,
  described,
  moving,
  { clientX: x, clientY: y },
  startX,
) {
  if (Math.abs(x - startX) < SIDE_NUDGE) return null
  const holdsColumns = moving.some((part) => {
    const { role, name } = describeBlock(part)
    return role === 'open' && (name === 'grid' || name === 'col')
  })
  if (holdsColumns) return null

  const under = blockUnder(blocks, described, moving, x, y)
  if (under === -1) return null
  const regions = wrapperRegions(editor.content)
  const around = enclosingRegions(regions, under)
  const column = around.filter((region) => region.name === 'col').at(-1)

  if (column) {
    const grid = enclosingRegions(regions, column.from)
      .filter((region) => region.name === 'grid')
      .at(-1)
    if (!grid) return null
    const columns = regions.filter(
      (region) =>
        region.name === 'col' &&
        enclosingRegions(regions, region.from).at(-1) === grid,
    )
    const own = enclosingRegions(regions, blocks.indexOf(moving[0]))
      .filter((region) => region.name === 'col')
      .at(-1)
    const leaves =
      columns.includes(own) &&
      blocks
        .slice(own.from + 1, own.to)
        .every((block) => moving.includes(block))
    if (columns.length - (leaves ? 1 : 0) >= MAX_COLUMNS) return null
    const inside = blocks.slice(column.from + 1, column.to)
    if (inside.every((block) => moving.includes(block))) return null
    const box = spanBox(inside.filter((block) => !moving.includes(block)))
    const after = sideOf(box, x)

    return after === null ? null : { column, grid, after, box }
  }

  if (around.some((region) => region.name === 'grid')) return null
  const unit = nodeAt(described, under)?.node
  if (!unit) return null
  const target = blocks.slice(unit.start, (unit.close ?? unit.index) + 1)
  if (target.some((block) => moving.includes(block))) return null
  const box = spanBox(target)
  const after = sideOf(box, x)

  return after === null ? null : { target, after, box }
}

/** The text block the pointer is level with, reaching a little past its sides; -1 when there is none. */
function blockUnder(blocks, described, moving, x, y) {
  let best = -1
  let bestDistance = Infinity
  blocks.forEach((block, index) => {
    if (moving.includes(block) || described[index].role !== 'leaf') return
    if (!block.offsetParent) return
    const box = block.getBoundingClientRect()
    if (y < box.top || y > box.bottom) return
    const reach = sideReach(box)
    if (x < box.left - reach || x > box.right + reach) return
    const distance =
      x < box.left ? box.left - x : x > box.right ? x - box.right : 0
    if (distance < bestDistance) {
      best = index
      bestDistance = distance
    }
  })

  return best
}

const sideReach = (box) => Math.min(Math.max(box.width * 0.2, 32), 120)

/** True for the right edge, false for the left one, null for the middle. */
function sideOf(box, x) {
  if (!box) return null
  const reach = sideReach(box)
  if (x < box.left + reach) return false
  if (x > box.right - reach) return true

  return null
}

function spanBox(elements) {
  const boxes = elements
    .filter((element) => element.offsetParent)
    .map((element) => element.getBoundingClientRect())
    .filter((box) => box.height > 0)
  if (!boxes.length) return null
  const left = Math.min(...boxes.map((box) => box.left))
  const right = Math.max(...boxes.map((box) => box.right))
  const top = Math.min(...boxes.map((box) => box.top))
  const bottom = Math.max(...boxes.map((box) => box.bottom))

  return { left, right, top, bottom, width: right - left, height: bottom - top }
}

/** Put the dragged blocks in a new column on the chosen side; returns the opening block of the group they are now in. */
function dropBeside(moving, side) {
  dropWidth(moving)

  const holder = [
    componentBlockElement('{{col size="6"}}'),
    ...moving,
    componentBlockElement('{{end elem="col"}}'),
  ]
  let gridBlock
  if (side.column) {
    gridBlock = side.grid.block
    if (side.after) side.column.closeBlock.after(...holder)
    else startOf(side.column.block).before(...holder)
  } else {
    dropWidth(side.target)
    gridBlock = componentBlockElement('{{grid}}')
    const first = side.target[0]
    const last = side.target.at(-1)
    const column = componentBlockElement('{{col size="6"}}')
    const end = componentBlockElement('{{end elem="col"}}')
    const closing = componentBlockElement('{{end elem="grid"}}')
    if (side.after) {
      first.before(gridBlock, column)
      last.after(end, ...holder, closing)
    } else {
      first.before(gridBlock, ...holder, column)
      last.after(end, closing)
    }
  }

  return gridBlock
}

/** The innermost column holding the block at this index, if any. */
function columnAround(editor, index) {
  return (
    enclosingRegions(wrapperRegions(editor.content), index)
      .filter((region) => region.name === 'col')
      .at(-1) ?? null
  )
}

/** Give every column of the group the same width. */
function shareWidth(editor, gridBlock) {
  const columns = columnsOf(editor, gridBlock)
  if (!columns.length) return
  const size = Math.floor(12 / columns.length)
  const blocks = [...editor.content.children]
  columns.forEach((column) => {
    const opening = blocks[column.index]
    rewriteBlock(opening, withColumnSize(tagOfBlock(opening), size))
  })
}

/** A column a drag left empty goes; the others share its width, and a group left with one plain column is undone. */
function dropEmptiedColumn(editor, column) {
  if (!column?.block.isConnected) return
  if (column.block.nextElementSibling !== column.closeBlock) return
  const { blocks, described } = describe(editor)
  const grid = nodeAt(described, blocks.indexOf(column.block))?.parent
  const gridBlock = grid ? blocks[grid.index] : null
  const line = startOf(column.block)
  if (line !== column.block) line.remove()
  column.block.remove()
  column.closeBlock.remove()
  if (!gridBlock) return

  const left = columnsOf(editor, gridBlock)
  if (left.length > 1) {
    shareWidth(editor, gridBlock)
    return
  }
  const now = describe(editor)
  const group = nodeAt(now.described, now.blocks.indexOf(gridBlock))?.node
  if (!group?.close) return
  if (!left.length) {
    now.blocks
      .slice(group.start, group.close + 1)
      .forEach((part) => part.remove())
    return
  }
  const last = left[0]
  const lines = [now.blocks[group.start], now.blocks[last.start]].filter(
    (part) => describeBlock(part).role === 'attr',
  )
  if (lines.some((part) => hasAppearance(tagOfBlock(part)))) {
    shareWidth(editor, gridBlock)
    return
  }
  ;[
    ...lines,
    gridBlock,
    now.blocks[last.index],
    now.blocks[last.close],
    now.blocks[group.close],
  ].forEach((part) => part.remove())
}

/** A block's `{...}` line, if it has one, is where it starts. */
function startOf(block) {
  const previous = block.previousElementSibling
  return previous && describeBlock(previous).role === 'attr' ? previous : block
}

/** A width line counts in its old place only: in a column of its own the block is as wide as the column. */
function dropWidth(blocks) {
  const first = blocks[0]
  if (!first || describeBlock(first).role !== 'attr') return
  const kept = withWidth(tagOfBlock(first), 12)
  if (kept) rewriteBlock(first, kept)
  else {
    first.remove()
    blocks.shift()
  }
}

/** The gap under the pointer: before which block the dragged one would go, and where to draw the line. */
function dropAt(blocks, described, moving, x, y) {
  const closing = closingIndexes(described)
  const closers = new Set(closing.values())
  const candidates = blocks
    .filter(
      (candidate) => !moving.includes(candidate) && candidate.offsetParent,
    )
    .map((candidate) => ({
      element: candidate,
      box: candidate.getBoundingClientRect(),
    }))
  const under = candidates.filter(({ box }) => box.left <= x && x <= box.right)
  const pool = under.length ? under : candidates
  const distance = ({ box }) =>
    y < box.top ? box.top - y : y > box.bottom ? y - box.bottom : 0
  const nearest = pool.sort((a, b) => distance(a) - distance(b))[0]
  if (!nearest) return null

  const at = blocks.indexOf(nearest.element)
  const upper = y < nearest.box.top + nearest.box.height / 2
  const opens = closing.has(at)
  const start =
    opens || closers.has(at) ? at : nodeAt(described, at)?.node.start
  const to = upper ? (start ?? at) : at + 1

  return {
    to,
    box: nearest.box,
    y: upper ? nearest.box.top : nearest.box.bottom,
  }
}
