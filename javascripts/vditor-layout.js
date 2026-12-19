/** Where each block of the wysiwyg editor sits on a 144-track grid, so that sized blocks and columns show as they will on the page. */

import { GRID_WIDTHS } from './layout-widths.js'

export const TRACKS = 144

export const WIDTHS = Object.keys(GRID_WIDTHS)

const ATTRIBUTE_WIDTH = /(?:^\{|\s)\.yw-col-(\d+)(?=\s|\}|$)/

/** The width a `{.yw-col-N}` line gives, in twelfths, or null for a line that gives none. */
export function widthOfAttributeLine(line) {
  const width = ATTRIBUTE_WIDTH.exec(line)?.[1]

  return width && WIDTHS.includes(width) ? Number(width) : null
}

/** The attribute line giving this width, keeping its other attributes; null when nothing is left to write. */
export function withWidth(line, width) {
  const others = (line ?? '{}')
    .replace(/^\{|\}\s*$/g, '')
    .split(/\s+/)
    .filter((part) => part && !/^\.yw-col-\d+$/.test(part))
  const parts = Number(width) === 12 ? others : [...others, `.yw-col-${width}`]

  return parts.length ? `{${parts.join(' ')}}` : null
}

/** The same column tag, asking for this size. */
export function withColumnSize(tag, size) {
  return /size\s*=/.test(tag)
    ? tag.replace(/size\s*=\s*["']?\d+["']?/, `size="${size}"`)
    : tag.replace(/\}\}\s*$/, ` size="${size}"}}`)
}

/** The value of one parameter of a `{{tag ...}}`, or '' when it is not written. */
export function parameterOf(tag, name) {
  const found = new RegExp(`(?:^|\\s)${name}\\s*=\\s*"([^"]*)"`).exec(tag)

  return found ? found[1] : ''
}

/** The tag with this parameter set, or taken away when the value is empty. */
export function withParameter(tag, name, value) {
  const written = new RegExp(`\\s${name}\\s*=\\s*"[^"]*"`)
  if (!value) return tag.replace(written, '')
  if (written.test(tag)) return tag.replace(written, ` ${name}="${value}"`)

  return tag.replace(/\s*\}\}\s*$/, ` ${name}="${value}"}}`)
}

/** The tag with this class added to or taken out of its `class` parameter. */
export function withClass(tag, name, on) {
  const classes = parameterOf(tag, 'class').split(/\s+/).filter(Boolean)
  const kept = classes.filter((one) => one !== name)

  return withParameter(tag, 'class', (on ? [...kept, name] : kept).join(' '))
}

/** The size a `{{col size="N"}}` tag asks for, in twelfths. */
export function columnSize(tag) {
  const size = Number(/size\s*=\s*["']?(\d+)/.exec(tag)?.[1])

  return size >= 1 && size <= 12 ? size : 12
}

/** The index of the tag that closes each opening tag, paired by name the way the server pairs them. */
export function closingIndexes(blocks) {
  const open = []
  const closing = new Map()
  blocks.forEach((block, index) => {
    if (!block.name || block.role === 'attr') return
    if (block.role !== 'close') {
      open.push({ name: block.name, index })
      return
    }
    const opener = open.findLastIndex(
      (candidate) => candidate.name === block.closes,
    )
    if (opener === -1) return
    closing.set(open[opener].index, index)
    open.splice(opener, 1)
  })

  return closing
}

/** The blocks that are tags of the layout rather than content: width lines, and both tags of each wrapper. */
export function structuralIndexes(blocks) {
  const closing = closingIndexes(blocks)
  const structural = new Set([...closing.keys(), ...closing.values()])
  blocks.forEach((block, index) => {
    if (block.role === 'attr') structural.add(index)
  })

  return structural
}

/** Whether these blocks need the grid at all: a page with no width and no column keeps its usual flow. */
export function needsGrid(blocks) {
  const closing = closingIndexes(blocks)

  return blocks.some(
    (block, index) =>
      (block.role === 'attr' && block.width !== null) ||
      (block.name === 'col' && closing.has(index)),
  )
}

/** The blocks as a tree: a wrapper holds what lies between its two tags, and a width line sizes what follows it. */
export function blockTree(blocks) {
  const closing = closingIndexes(blocks)
  const root = { children: [] }
  const stack = [root]
  let width = null
  let widthLine = null

  blocks.forEach((block, index) => {
    if (block.role === 'attr') {
      width = block.width
      widthLine = index
      return
    }
    if (block.role === 'close') {
      width = null
      widthLine = null
      const opener = stack.findLastIndex((node) => node.close === index)
      if (opener > 0) stack.length = opener
      return
    }
    const wraps = closing.has(index)
    const size = wraps && block.name === 'col' ? block.size : null
    const node = {
      index,
      start: widthLine ?? index,
      name: block.name ?? null,
      width: size ?? width ?? 12,
      ...(wraps ? { close: closing.get(index), children: [] } : {}),
    }
    width = null
    widthLine = null
    stack[stack.length - 1].children.push(node)
    if (wraps) stack.push(node)
  })

  return root
}

const total = (lengths) => lengths.reduce((sum, length) => sum + length, 0)

/** Lay the blocks out: their placement by index, given each block's height (1 for every block lays them out on rows). Blocks in `hidden` take no room, and the `margins` of blocks stacked as the page stacks them merge instead of adding up. */
export function layoutBlocks(
  blocks,
  heightOf,
  { mobile = false, hidden = new Set(), margins = null } = {},
) {
  const placements = new Array(blocks.length).fill(null)
  const place = (index, x, span, y) => {
    const height = heightOf(index)
    const top = Math.round(y)
    placements[index] = {
      x,
      span,
      y: top,
      h: Math.max(1, Math.round(y + height) - top),
    }

    return height
  }
  const merged = (before, after) => {
    const meeting = [
      ...(before
        ? (margins?.[before.close ?? before.index]?.bottom ?? [])
        : []),
      ...(after ? (margins?.[after.index]?.top ?? []) : []),
    ]

    return total(meeting) - Math.max(0, ...meeting)
  }

  const spanOf = (node, lane) =>
    mobile
      ? lane
      : Math.min(lane, Math.max(1, Math.round((lane * node.width) / 12)))

  function flow(all, x0, lane, y0) {
    const nodes = all.filter((node) => !hidden.has(node.index))
    const stacked = nodes.every(
      (node) => node.name !== 'col' && (mobile || node.width === 12),
    )
    let x = 0
    let y = y0
    let rowHeight = 0
    nodes.forEach((node, position) => {
      const span = spanOf(node, lane)
      if (x > 0 && x + span > lane) {
        y += rowHeight
        x = 0
        rowHeight = 0
      }
      if (stacked) y -= merged(nodes[position - 1], node)
      const height = node.children
        ? wrapper(node, x0 + x, span, y)
        : place(node.index, x0 + x, span, y)
      rowHeight = Math.max(rowHeight, height)
      x += span
    })

    return y + rowHeight - y0 - (stacked ? merged(nodes.at(-1), null) : 0)
  }

  function wrapper(node, x, span, y) {
    const top = place(node.index, x, span, y)
    const inner = flow(node.children, x, span, y + top)
    const bottom = place(node.close, x, span, y + top + inner)

    return top + inner + bottom
  }

  flow(blockTree(blocks).children, 0, TRACKS, 0)

  return placements
}

const endOf = (node) => node.close ?? node.index

/** The node of the tree that block opens, with the node holding it and the one holding that. */
export function nodeAt(blocks, index) {
  const walk = (node, parent) => {
    for (const child of node.children ?? []) {
      if (child.index === index)
        return { node: child, parent: node, grand: parent }
      if (child.children && child.index < index && index < child.close) {
        return walk(child, node)
      }
    }

    return null
  }

  return walk(blockTree(blocks), null)
}

/** Where a block, with its width line or its whole wrapper, goes when moved one step: `to` is the index it is put before. */
export function moveDestination(blocks, index, up) {
  const found = nodeAt(blocks, index)
  if (!found) return null
  const { node, parent, grand } = found
  const siblings = parent.children
  const position = siblings.indexOf(node)
  const from = node.start
  const end = endOf(node)
  const neighbour = siblings[position + (up ? -1 : 1)]

  if (neighbour) {
    return { from, end, to: up ? neighbour.start : endOf(neighbour) + 1 }
  }
  if (node.name === 'col' || !grand) return null

  if (parent.name === 'col') {
    const columns = grand.children
    const next = columns[columns.indexOf(parent) + (up ? -1 : 1)]
    if (next?.name === 'col') {
      return { from, end, to: up ? next.close : next.index + 1 }
    }
    if (!grand.close) return null

    return { from, end, to: up ? grand.start : grand.close + 1 }
  }

  return { from, end, to: up ? parent.start : parent.close + 1 }
}

/** The wrappers holding the gap before block `to`, outermost first. */
function wrappersAround(root, to) {
  const chain = []
  let node = root
  for (;;) {
    const inside = (node.children ?? []).find(
      (child) => child.children && child.index < to && to <= child.close,
    )
    if (!inside) return chain
    chain.push(inside)
    node = inside
  }
}

/** Whether the block opening at `index` may be dropped before block `to`; the move to make, or null when it may not. */
export function dropDestination(blocks, index, to) {
  const tree = blockTree(blocks)
  const found = nodeAt(blocks, index)
  if (!found) return null
  const { node, parent } = found
  const from = node.start
  const end = endOf(node)
  if (to >= from && to <= end + 1) return null

  const around = wrappersAround(tree, to)
  const holder = around.at(-1) ?? null
  const isColumns = (wrapper) =>
    wrapper?.children?.some((child) => child.name === 'col') ?? false

  if (node.name === 'col') {
    return holder?.index === parent.index ? { from, end, to } : null
  }
  if (isColumns(holder)) return null
  if (isColumns(node) && around.some((wrapper) => wrapper.name === 'col')) {
    return null
  }

  return { from, end, to }
}
