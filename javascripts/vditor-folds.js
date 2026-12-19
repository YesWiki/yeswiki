/** Tabs and accordions in the wysiwyg editor: which blocks a closed panel or a tab not on show puts away, and what opens them. */
import { parameterOf } from './vditor-layout.js'

const shown = new WeakMap()

/** The wrappers of this name held directly by `region`, not by another one of its kind. */
const held = (regions, region, name) =>
  regions.filter(
    (one) =>
      one.name === name &&
      one.from > region.from &&
      one.to < region.to &&
      !regions.some(
        (between) =>
          between.name === region.name &&
          between.from > region.from &&
          between.from < one.from &&
          between.to > one.to,
      ),
  )

/** The accordion a panel belongs to, or null for a panel standing alone. */
export const accordionOf = (regions, panel) =>
  panel.name === 'panel'
    ? (regions.findLast(
        (one) =>
          one.name === 'accordion' &&
          one.from < panel.from &&
          one.to > panel.to,
      ) ?? null)
    : null

/** Whether a panel is the last of its accordion, which the page draws without a line under it. */
export const isLastPanel = (regions, panel) => {
  const accordion = accordionOf(regions, panel)

  return (
    !accordion || held(regions, accordion, 'panel').at(-1)?.from === panel.from
  )
}

/** Whether a panel can be closed, and whether the page opens on it open. */
function panelState(regions, panel) {
  const type = parameterOf(panel.tag, 'type')
  const accordion = accordionOf(regions, panel)
  if (!accordion && !['collapsible', 'collapsed'].includes(type)) return null
  if (type === 'collapsed') return false
  if (type === 'collapsible') return true

  return held(regions, accordion, 'panel')[0].from === panel.from
}

/** The number, from 1, of the tab the page opens on. */
function firstTab(tag) {
  const count = parameterOf(tag, 'titles').split(',').length
  const wanted = parseInt(parameterOf(tag, 'selectedtab'), 10)

  return wanted > 0 && wanted <= count ? wanted : 1
}

/** Whether this panel is open, for the author or else as the page opens; true for a wrapper that does not close. */
export function isOpen(regions, region) {
  if (region.name !== 'panel') return true
  const state = panelState(regions, region)

  return state === null || (shown.get(region.block) ?? state)
}

/** The number, from 1, of the tab on show in these tabs. */
export const tabOnShow = (region) =>
  shown.get(region.block) ?? firstTab(region.tag)

/** The indexes of the blocks a closed panel or a tab not on show puts away. */
export function foldedIndexes(regions) {
  const folded = new Set()
  const putAway = (from, to) => {
    for (let index = from; index <= to; index += 1) folded.add(index)
  }
  regions.forEach((region) => {
    if (!isOpen(regions, region)) putAway(region.from + 1, region.to - 1)
    if (region.name !== 'tabs' || !parameterOf(region.tag, 'titles')) return
    const open = tabOnShow(region)
    held(regions, region, 'tab').forEach((tab, index) => {
      if (index + 1 !== open) putAway(tab.from, tab.to)
    })
  })

  return folded
}

/** Open every panel and tab the block at this index is put away in; says whether anything opened. */
export function reveal(regions, index) {
  let opened = false
  regions
    .filter((region) => region.from < index && region.to > index)
    .forEach((region) => {
      if (!isOpen(regions, region)) {
        shown.set(region.block, true)
        opened = true
      }
      if (region.name !== 'tabs' || !parameterOf(region.tag, 'titles')) return
      const at = held(regions, region, 'tab').findIndex(
        (tab) => tab.from <= index && tab.to >= index,
      )
      if (at === -1 || at + 1 === tabOnShow(region)) return
      shown.set(region.block, at + 1)
      opened = true
    })

  return opened
}

/** What a press at this point would open or close: a tab that is not on show, or a panel's heading. */
export function foldAt(content, regions, x, y) {
  const layer = content.parentElement?.querySelector(
    ':scope > .yw-wrapper-layer',
  )
  const under = (element) => {
    const box = element.getBoundingClientRect()

    return x >= box.left && x <= box.right && y >= box.top && y <= box.bottom
  }
  for (const [index, region] of regions.entries()) {
    const slot = layer?.children[index]
    if (!slot || slot.hidden) continue
    if (region.name === 'tabs') {
      const tab = [...slot.querySelectorAll('.yw-nav li')].findIndex(under)
      if (tab !== -1 && tab + 1 !== tabOnShow(region)) {
        return { region, state: tab + 1 }
      }
    }
    if (region.name === 'panel') {
      const heading = slot.querySelector('summary')
      if (heading && under(heading)) {
        return { region, state: !isOpen(regions, region) }
      }
    }
  }

  return null
}

export const setFold = ({ region, state }) => shown.set(region.block, state)
