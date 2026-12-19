/** A panel's title edited in place in the wysiwyg, over the heading its paint draws. */
import { tagOfBlock, wrapperRegions } from './vditor-components.js'

const TITLE = /(\stitle\s*=\s*")([^"]*)(")/

/** The painted panel title under this point, and the region it heads. */
export function panelTitleAt(content, x, y) {
  const layer = content.parentElement?.querySelector(
    ':scope > .yw-wrapper-layer',
  )
  if (!layer) return null
  const regions = wrapperRegions(content)
  for (const heading of layer.querySelectorAll(
    '.yw-panel__title, [data-yw-panel-title]',
  )) {
    const box = heading.getBoundingClientRect()
    if (!box.width) continue
    if (x < box.left || x > box.right || y < box.top || y > box.bottom) {
      continue
    }
    const slot = [...layer.children].find((child) => child.contains(heading))
    const region = regions[[...layer.children].indexOf(slot)]
    if (region?.name === 'panel') return { heading, block: region.block }
  }

  return null
}

/** Put a field over the heading; Enter or leaving it writes the title through `write`, Escape drops it. */
export function editPanelTitle({ heading, block }, write) {
  const tag = tagOfBlock(block)
  const host = heading.closest('.yw-wrapper-layer').parentElement
  const field = document.createElement('input')
  field.type = 'text'
  field.className = 'yw-panel-title-edit'
  const before = (TITLE.exec(tag)?.[2] ?? '').replace(/&quot;/g, '"')
  field.value = before
  field.setAttribute('aria-label', heading.textContent.trim() || 'title')
  place(field, heading, host)
  heading.style.visibility = 'hidden'
  host.appendChild(field)
  field.focus()
  field.select()

  let done = false
  const finish = (keep) => {
    if (done) return
    done = true
    heading.style.visibility = ''
    field.remove()
    if (keep && field.value !== before)
      write(block, withTitle(tag, field.value))
  }
  field.addEventListener('keydown', (event) => {
    event.stopPropagation()
    if (event.key === 'Enter') {
      event.preventDefault()
      finish(true)
    } else if (event.key === 'Escape') {
      event.preventDefault()
      finish(false)
    }
  })
  field.addEventListener('blur', () => finish(true))
  field.addEventListener('mousedown', (event) => event.stopPropagation())
  field.addEventListener('input', (event) => event.stopPropagation())
}

function place(field, heading, host) {
  const box = heading.getBoundingClientRect()
  const origin = host.getBoundingClientRect()
  const style = getComputedStyle(heading)
  Object.assign(field.style, {
    top: `${box.top - origin.top}px`,
    left: `${box.left - origin.left}px`,
    width: `${box.width}px`,
    height: `${box.height}px`,
    font: style.font,
    color: style.color,
    letterSpacing: style.letterSpacing,
    textTransform: style.textTransform,
  })
}

/** The tag with this title, a double quote written `&quot;` as every parameter writes it. */
function withTitle(tag, title) {
  const value = title.replace(/"/g, '&quot;')
  if (TITLE.test(tag)) {
    return tag.replace(TITLE, (all, start, old, end) => start + value + end)
  }

  return tag.replace(/\s*\}\}\s*$/, ` title="${value}"}}`)
}
