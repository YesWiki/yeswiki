/** PROTOTYPE -- Vditor editing page/entry wiki syntax, with components rendered in place. */
import {
  filePickerIsOpen,
  filePickerMenuItem,
  hasFilePicker,
} from './vditor-toolbar-file.js'
import { legacyIconToSprite } from './yw-icon-map.js'
import { restoreStashedValue, switchEditorTo } from './editor-switch.js'
import { closeRails } from './editor-rails.js'
import { editPanelTitle, panelTitleAt } from './vditor-panel-title.js'
import { foldAt, reveal, setFold } from './vditor-folds.js'
import { registerEditor } from './editor-handles.js'
import ActionsBuilder from './actions-builder.js'
import {
  groupWysiwygFormatMenu,
  wysiwygMarkupItems,
} from './editor-markup-syntax.js'
import LinkPanel from './link-panel.js'
import AppearancePanel from './appearance-panel.js'
import { emojiMenuItem } from './emoji-popover.js'
import {
  alignColumns,
  foldAway,
  settleHeights,
  coverMarquees,
  previewsLoading,
  marqueeItemAt,
  showMarquees,
  teachInlineClasses,
  FENCE_LANGUAGES,
  fenceComponents,
  describeBlock,
  dropOrphanWidthLines,
  isConfigurable,
  isComponentLine,
  layFlat,
  layOut,
  LINK_EXTRA,
  calloutRegionAt,
  componentBlockElement,
  markComments,
  markLinkExtras,
  showAppearance,
  teachUnderline,
  openingBlockFor,
  paintWrappers,
  regionLabel,
  regionPaint,
  regionSlots,
  renderComponent,
  rewriteBlock,
  setPendingWrapper,
  tagOfBlock,
  unfenceComponents,
  writtenTags,
  wrapperRegions,
} from './vditor-components.js'
import {
  enclosingRegions,
  insertionPoint,
  regionAbove,
  regionBoundedAt,
} from './vditor-active.js'
import { layoutBar } from './vditor-layout-bar.js'
import { appearanceClasses, appearanceOfLine } from './block-appearance.js'
import {
  parameterOf,
  structuralIndexes,
  withParameter,
} from './vditor-layout.js'
import { followScheme, vditorThemeOptions } from './editor-scheme.js'
import { maskTwig, unmaskTwig } from './twig-in-vditor.js'
import { uploadIntoEditor, uploadTargetOf } from './editor-paste-upload.js'
import { copyFormFields, openPhoneView, phoneHost } from './phone-view.js'

const VDITOR_CDN = 'javascripts/vendor/vditor'

const narrow = window.matchMedia('(max-width: 767px)')

/** The `{{...}}` braces off, which is the form the actions builder reads and writes. */
const withoutBraces = (tag) =>
  tag.trim().replace(/^\{\{/, '').replace(/\}\}$/, '')

/** Whether a block's widget opens a wrapper, closes one, or is a component on its own. */
const tagRoleOf = (block) =>
  block
    .querySelector('.yw-component')
    ?.classList.contains('yw-component--close')
    ? 'close'
    : 'other'

/** Whether a wiki text holds a block of code, fenced or indented. */
const hasCode = (text) => /^(?: {4}|\t|\s*(?:`{3}|~{3}))/m.test(text)

/** What the actions builder talks to. */
class ComponentEditor {
  constructor(vditorInstance) {
    this.vditor = vditorInstance
    this.watchUndo()
  }

  get content() {
    return this.vditor.vditor.wysiwyg.element
  }

  /** Make a block, or the wrapper opened by a block, the one the next insertion is placed against. */
  setActive(target) {
    const block = target?.block ? this.topBlockOf(target.block) : null
    if (block) this.reveal(block)
    const next = target?.region
      ? { region: target.region }
      : block
        ? { block }
        : null
    if (
      next?.block === this.active?.block &&
      next?.region === this.active?.region
    )
      return
    this.active = next
    this.paintActive()
    showMarquees(this.content, this.active?.block ?? null)
  }

  /** Keep the active element chosen without the caret until the caret actually moves. */
  pinSelection() {
    const selection = getSelection()
    this.pinned = selection.rangeCount
      ? { node: selection.anchorNode, offset: selection.anchorOffset }
      : null
  }

  /** Whether the caret has moved since the active element was chosen without it. */
  caretMoved(selection) {
    if (!this.pinned) return true
    if (
      selection.anchorNode === this.pinned.node &&
      selection.anchorOffset === this.pinned.offset
    ) {
      return false
    }
    this.pinned = null

    return true
  }

  /** Open the closed panels and the tabs a block is put away in. */
  reveal(block) {
    const index = [...this.content.children].indexOf(block)
    if (reveal(wrapperRegions(this.content), index)) this.repaint()
  }

  topBlockOf(node) {
    let block = node
    while (block && block.parentElement !== this.content) {
      block = block.parentElement
    }

    return block
  }

  /** The active element as the document's regions and block indexes see it, or null once it is gone. */
  activeTarget(regions, blocks) {
    const region = this.active?.region
      ? regions.find((candidate) => candidate.block === this.active.region)
      : null
    if (region) return { region }
    const index = this.active?.block ? blocks.indexOf(this.active.block) : -1

    return index === -1 ? null : { index }
  }

  /** Where the palette puts what it is asked for: below the active block, or inside the active wrapper. */
  insertionPoint() {
    const blocks = [...this.content.children]
    const regions = wrapperRegions(this.content)
    const point = insertionPoint(regions, this.activeTarget(regions, blocks))
    if (!point) return null

    return 'before' in point
      ? { before: blocks[point.before] }
      : { after: blocks[point.after] }
  }

  /** Frame the active element, and draw a dashed frame with a selectable label round each wrapper holding it; a drawing that comes out the same is left as it was, so typing does not make it blink. */
  paintActive() {
    const layer = activeLayer(this.content)
    this.followSwappedBlock()
    const blocks = [...this.content.children]
    const regions = wrapperRegions(this.content)
    const target = this.activeTarget(regions, blocks)
    if (!target) {
      layer.replaceChildren()
      this.painted = null
      return
    }

    const layerBox = layer.getBoundingClientRect()
    const index = target.region ? target.region.from : target.index
    const holders = enclosingRegions(regions, index)
    const region = target.region ?? regionBoundedAt(regions, index)
    const columns =
      region?.name === 'grid'
        ? regions.filter(
            (column) =>
              column.name === 'col' &&
              column.from > region.from &&
              column.to < region.to,
          )
        : []
    const drawn = [
      ...holders.map((holder, depth) =>
        this.frame(holder, regions, layerBox, holders.length - depth, false),
      ),
      ...columns.map((column) =>
        this.frame(column, regions, layerBox, 1, false),
      ),
    ]
    const frame = region
      ? frameAround(
          regionShape(this.content, regions, region),
          layerBox,
          0,
          true,
        )
      : frameAround(blockShape(blocks[index]), layerBox, 0, true)
    const bar = layoutBar(this, region?.block ?? blocks[index], region)
    if (
      this.appearanceOpenOn ||
      this.content.querySelector('.yw-component--editing')
    ) {
      bar.classList.add('yw-layout-bar--left')
    }
    frame.appendChild(bar)
    if (region?.name === 'section') {
      const handle = this.heightHandle(region.block)
      if (handle) frame.appendChild(handle)
    }
    drawn.push(frame)
    if (this.spacingPreview) {
      const shape = region
        ? regionShape(this.content, regions, region)
        : blockShape(blocks[index])
      drawn.push(...spacingOverlay(layer, shape, layerBox, this.spacingPreview))
    }
    const previous = [...layer.children]
    layer.append(...drawn)
    const toolbar = this.vditor.vditor.toolbar?.element?.getBoundingClientRect()
    if (toolbar && bar.getBoundingClientRect().top < toolbar.bottom) {
      bar.classList.add('yw-layout-bar--below')
    }
    separateLabels(drawn, bar)

    const spans = [...holders, ...columns, region].map((one) =>
      one ? [one.block, one.closeBlock, one.from, one.to] : [],
    )
    const painted = {
      html: drawn.map((node) => node.outerHTML).join(''),
      refs: [blocks[index], index, ...spans.flat()],
    }
    if (
      this.painted?.html === painted.html &&
      this.painted.refs.length === painted.refs.length &&
      this.painted.refs.every((ref, at) => ref === painted.refs[at]) &&
      previous.every((node) => node.isConnected)
    ) {
      drawn.forEach((node) => node.remove())
      return
    }
    previous.forEach((node) => node.remove())
    this.painted = painted
  }

  /** A grip on the bottom edge of the active section: drag it to set the section's height in steps, double-click it to go back to automatic. */
  heightHandle(block) {
    if (parameterOf(tagOfBlock(block), 'minheight').endsWith('vh')) return null
    const handle = document.createElement('button')
    handle.type = 'button'
    handle.className = 'yw-height-handle'
    handle.title = _t('EDITOR_SECTION_HEIGHT')
    handle.setAttribute('aria-label', _t('EDITOR_SECTION_HEIGHT'))
    const bubble = document.createElement('span')
    bubble.className = 'yw-height-handle__bubble'
    handle.appendChild(bubble)
    const write = (height) =>
      this.replaceRange(
        block,
        withParameter(
          tagOfBlock(block),
          'minheight',
          height ? `${height}px` : '',
        ),
      )
    handle.addEventListener('mousedown', (event) => event.preventDefault())
    handle.addEventListener('dblclick', () => write(0))
    handle.addEventListener('pointerdown', (event) => {
      if (event.button !== 0) return
      event.preventDefault()
      const regions = wrapperRegions(this.content)
      const region = regions.find((candidate) => candidate.block === block)
      const paint = region && regionPaint(this.content, regions, region)
      const start = event.clientY
      const from = handle.parentElement.getBoundingClientRect().height
      let height = null
      handle.setPointerCapture(event.pointerId)
      handle.classList.add('yw-height-handle--dragging')
      const move = (moved) => {
        const wanted = from + moved.clientY - start
        height = Math.min(
          MAX_SECTION_HEIGHT,
          Math.max(0, Math.round(wanted / HEIGHT_STEP) * HEIGHT_STEP),
        )
        bubble.textContent = height
          ? `${height} px`
          : _t('EDITOR_APPEARANCE_AUTO')
        handle.parentElement.style.height = `${Math.max(height, 0)}px`
        if (paint) paint.style.minHeight = `${height}px`
      }
      const stop = () => {
        handle.removeEventListener('pointermove', move)
        handle.removeEventListener('pointerup', stop)
        handle.removeEventListener('pointercancel', stop)
        handle.classList.remove('yw-height-handle--dragging')
        if (height !== null) write(height)
      }
      handle.addEventListener('pointermove', move)
      handle.addEventListener('pointerup', stop)
      handle.addEventListener('pointercancel', stop)
    })

    return handle
  }

  /** Lay the page out again and repaint its wrappers, at the next frame. */
  repaint() {
    this.content.dispatchEvent(new CustomEvent('yw:repaint'))
  }

  /** Escape: make the wrapper one level out active, or nothing at the top of the page. */
  climb() {
    const regions = wrapperRegions(this.content)
    const target = this.activeTarget(regions, [...this.content.children])
    if (!target) return false
    const above = regionAbove(regions, target)
    this.pinSelection()
    this.setActive(above ? { region: above.block } : null)

    return true
  }

  /** The innermost wrapper whose paint is under this point, outside any of its blocks. */
  regionUnder(x, y) {
    const regions = wrapperRegions(this.content)
    let found = null
    let smallest = Infinity
    regions.forEach((region) => {
      const paint = regionPaint(this.content, regions, region)
      const box = (paint ?? region.block).getBoundingClientRect()
      const bottom = paint
        ? box.bottom
        : region.closeBlock.getBoundingClientRect().bottom
      if (x < box.left || x > box.right || y < box.top || y > bottom) return
      const area = box.width * (bottom - box.top)
      if (area < smallest) {
        smallest = area
        found = region
      }
    })

    return found
  }

  /** Play the entrance animation of a block, or of a wrapper with all it holds, once, as a visitor would see it arrive. */
  replayAnimation(block) {
    this.stopAnimation()
    this.paintNow?.()
    const blocks = [...this.content.children]
    const regions = wrapperRegions(this.content)
    const region = regions.find((candidate) => candidate.block === block)
    const paint = region ? regionPaint(this.content, regions, region) : null
    const chosen = region
      ? appearanceOfLine(region.attributeLine).animation
      : appearanceOfLine(`{.${[...block.classList].join(' .')}}`).animation
    const classes = chosen
      ? `yw-anim-${chosen}`
      : paint?.matches(ANIMATED)
        ? paint.className
        : ''
    const motion = classes && entranceOf(classes, this.content.parentElement)
    if (!motion) return

    const shape = (paint ?? block).getBoundingClientRect()
    const elements = region
      ? [
          ...regionSlots(this.content, regions, region),
          ...blocks.slice(region.from, region.to + 1),
        ]
      : [block]
    this.playing = elements.map((element) =>
      element.animate(keyframesWithin(motion.keyframes, shape, element), {
        duration: motion.duration,
        delay: motion.delay,
        fill: 'backwards',
      }),
    )
  }

  stopAnimation() {
    this.playing?.forEach((animation) => animation.cancel())
    this.playing = null
  }

  /** Lay out and measure as if nothing was moving, then let the animation go on from where it was. */
  whileStill(measure) {
    const moving = (this.playing ?? [])
      .filter((animation) => animation.playState === 'running')
      .map((animation) => [animation, animation.currentTime])
    moving.forEach(([animation]) => animation.cancel())
    measure()
    moving.forEach(([animation, time]) => {
      animation.play()
      animation.currentTime = time
    })
  }

  /** Vditor rewrites the block being typed in as a new element; the active one becomes the block now holding the caret. */
  followSwappedBlock() {
    const block = this.active?.block
    if (!block || block.isConnected) return
    const selection = getSelection()
    const caretBlock = selection.rangeCount
      ? this.topBlockOf(selection.anchorNode)
      : null
    this.active = caretBlock ? { block: caretBlock } : null
  }

  /** Draw the widgets of component blocks added straight into the document. */
  renderNewWidgets() {
    this.content
      .querySelectorAll(".vditor-wysiwyg__preview[data-render='2']")
      .forEach((preview) => {
        renderComponent(preview)
        preview.setAttribute('data-render', '1')
      })
  }

  frame(region, regions, layerBox, depth, active) {
    const frame = frameAround(
      regionShape(this.content, regions, region),
      layerBox,
      depth,
      active,
    )
    const label = document.createElement('button')
    label.type = 'button'
    label.className = 'yw-active-frame__label'
    label.textContent = regionLabel(region)
    label.addEventListener('mousedown', (event) => event.preventDefault())
    label.addEventListener('click', () => {
      this.pinSelection()
      this.setActive({ region: region.block })
      this.openSettings?.(region.block)
    })
    frame.appendChild(label)

    return frame
  }

  /** Which widget the rail is on, said in the document rather than only in the panel. */
  highlight(block) {
    this.clearHighlight()
    block
      ?.querySelector('.yw-component')
      ?.classList.add('yw-component--editing')
    this.paintActive()
  }

  clearHighlight() {
    const editing = this.content.querySelectorAll('.yw-component--editing')
    editing.forEach((element) =>
      element.classList.remove('yw-component--editing'),
    )
    if (editing.length) this.paintActive()
  }

  /** Rewrite the component the rail was opened on, in place. */
  replaceRange(block, wikiCode) {
    this.settleUndo()
    this.cancelPendingPreview()
    setPendingWrapper(null)
    rewriteBlock(block, wikiCode)
    this.repaint()
    this.highlight(block)
    this.sync()
    this.recordUndo()
  }

  /** Vditor writes its undo stack 0.8 s after the last change: know what is still waiting, and write it before an undo or a redo. */
  watchUndo() {
    const { undo, wysiwyg } = this.vditor.vditor
    const settled = () => {
      this.settledRender = wysiwyg.afterRenderTimeoutId
    }
    const record = undo.addToUndoStack.bind(undo)
    undo.addToUndoStack = (vditor) => {
      record(vditor)
      settled()
    }
    ;['undo', 'redo'].forEach((name) => {
      const step = undo[name].bind(undo)
      undo[name] = (vditor) => {
        this.settleUndo()
        step(vditor)
        settled()
        this.renderFrames()
      }
    })
  }

  /** Draw again the widgets holding a frame: an undo writes them back as text, without what sizes and dresses the frame. */
  renderFrames() {
    this.content
      .querySelectorAll('.vditor-wysiwyg__preview:has(.yw-component__frame)')
      .forEach((preview) => renderComponent(preview))
  }

  /** Make what Vditor has not recorded yet a step of its own, so the change that follows is undone alone. */
  settleUndo() {
    const { wysiwyg } = this.vditor.vditor
    if (wysiwyg.afterRenderTimeoutId === this.settledRender) return
    clearTimeout(wysiwyg.afterRenderTimeoutId)
    this.recordUndo()
  }

  /** Put what the rail just wrote on Vditor's undo stack, and give the focus back to the rail's field if Vditor took it. */
  recordUndo() {
    const vditor = this.vditor.vditor
    const field = document.activeElement
    const outside =
      field && field !== document.body && !this.content.contains(field)
    const caret =
      outside && 'selectionStart' in field
        ? [field.selectionStart, field.selectionEnd]
        : null
    try {
      vditor.undo.addToUndoStack(vditor)
    } catch {}
    if (!outside || document.activeElement === field) return
    field.focus({ preventScroll: true })
    if (caret?.[0] != null) field.setSelectionRange(...caret)
  }

  /** Show what the settings rail currently says, on the widget, without writing it into the document. */
  previewComponent(block, wikiCode) {
    this.cancelPendingPreview()
    this.pendingPreview = setTimeout(() => {
      renderComponent(block.querySelector('.vditor-wysiwyg__preview'), wikiCode)
      setPendingWrapper(block, wikiCode)
      this.repaint()
    }, 400)
  }

  /** Back to what the document actually says: the change was abandoned, or never made. */
  restoreComponent(block) {
    this.cancelPendingPreview()
    setPendingWrapper(null)
    if (!this.content.contains(block)) return
    renderComponent(
      block.querySelector('.vditor-wysiwyg__preview'),
      tagOfBlock(block),
    )
    this.repaint()
  }

  cancelPendingPreview() {
    clearTimeout(this.pendingPreview)
  }

  /** Write a component the document does not have yet, at the point given, or at the end of the document. */
  insertAt(point, wikiCode) {
    this.settleUndo()
    const anchor = point?.before || point?.after || point || this.lastBlock()
    const place = (...nodes) => {
      if (point?.before) anchor.before(...nodes)
      else if (anchor) anchor.after(...nodes)
      else this.content.append(...nodes)
    }
    let inserted

    if (wikiCode.trim().includes('\n')) {
      const holder = document.createElement('div')
      holder.innerHTML = this.vditor.vditor.lute.Md2VditorDOM(
        fenceComponents(wikiCode.trim()),
      )
      inserted = holder.firstElementChild
      place(...holder.childNodes)
    } else {
      inserted = componentBlockElement(wikiCode)
      place(inserted)
    }

    this.renderNewWidgets()
    this.highlight(inserted)
    this.setActive({ block: inserted })
    this.sync()
    this.recordUndo()
    inserted.scrollIntoView({ block: 'nearest', behavior: 'smooth' })

    return inserted
  }

  lastBlock() {
    const blocks = this.content.querySelectorAll('[data-block="0"]')
    return blocks[blocks.length - 1] || this.content.lastElementChild
  }

  /** Where the caret is -- the live selection, or the one Vditor saved when the toolbar took the focus. */
  range() {
    const selection = getSelection()
    if (selection?.rangeCount) {
      const live = selection.getRangeAt(0)
      if (this.content.contains(live.startContainer)) return live
    }

    return this.vditor.vditor.wysiwyg.range || null
  }

  /** The block the caret is in, which is where the palette inserts what it is asked for. */
  blockAtCursor() {
    const range = this.range()
    if (!range) return null
    let node = range.startContainer
    if (node.nodeType === Node.TEXT_NODE) node = node.parentElement
    if (!this.content.contains(node)) return null

    return node.closest('[data-block="0"]')
  }

  sync() {
    this.onChange?.()
  }
}

/** The layer the active frames are drawn on, beside the content so that nothing of them is written into the page. */
function activeLayer(content) {
  const host = content.parentElement
  let layer = host.querySelector(':scope > .yw-active-layer')
  if (!layer) {
    layer = document.createElement('div')
    layer.className = 'yw-active-layer'
    host.appendChild(layer)
  }

  return layer
}

const ANIMATED = "[class*='yw-anim-'], .animate__animated"

/** The keyframes and timing the stylesheet gives these animation classes, read off a throwaway element; null when they animate nothing. */
function entranceOf(classes, host) {
  const probe = document.createElement('div')
  probe.className = `${classes} yw-anim-play`
  probe.style.cssText = 'position:absolute;visibility:hidden;'
  host.appendChild(probe)
  const effect = probe.getAnimations()[0]?.effect
  const { duration, delay } = effect?.getTiming() ?? {}
  const keyframes = effect?.getKeyframes()
  probe.remove()

  return keyframes ? { keyframes, duration, delay } : null
}

/** These keyframes for one part of a moving shape, so every part turns and grows around the same centre and travels as far. */
function keyframesWithin(keyframes, shape, element) {
  const box = element.getBoundingClientRect()
  const transformOrigin = `${shape.left + shape.width / 2 - box.left}px ${shape.top + shape.height / 2 - box.top}px`

  return keyframes.map((keyframe) => {
    const transform = keyframe.transform?.replace(
      /translate(3d|X|Y)?\(([^)]*)\)/g,
      (_, kind = '', lengths) =>
        `translate${kind}(${lengths
          .split(',')
          .map((length, axis) =>
            length.replace(
              /(-?[\d.]+)%/,
              (_, percent) =>
                `${(percent / 100) * (kind === 'Y' || axis === 1 ? shape.height : shape.width)}px`,
            ),
          )
          .join(',')})`,
    )

    return {
      ...keyframe,
      ...(transform ? { transform } : {}),
      transformOrigin,
    }
  })
}
const HEIGHT_STEP = 20
const SEAM = 5
const LABEL_GAP = 4
const MAX_SECTION_HEIGHT = 1200

/** Bands showing the margin and padding a spacing slider gives, drawn round the active block while the slider is held. */
function spacingOverlay(layer, shape, layerBox, appearance) {
  const probe = document.createElement('div')
  probe.className = appearanceClasses({ ...appearance, animation: '' }).join(
    ' ',
  )
  probe.style.cssText = 'position:absolute;visibility:hidden;'
  layer.appendChild(probe)
  const style = getComputedStyle(probe)
  const sides = ['Top', 'Right', 'Bottom', 'Left']
  const margin = sides.map((side) => parseFloat(style[`margin${side}`]) || 0)
  const padding = sides.map((side) => parseFloat(style[`padding${side}`]) || 0)
  probe.remove()

  const band = (kind, top, left, width, height, widths) => {
    const element = document.createElement('div')
    element.className = `yw-spacing-band yw-spacing-band--${kind}`
    element.style.top = `${top - layerBox.top}px`
    element.style.left = `${left - layerBox.left}px`
    element.style.width = `${width}px`
    element.style.height = `${height}px`
    element.style.borderWidth = widths.map((width) => `${width}px`).join(' ')

    return element
  }

  return [
    band(
      'margin',
      shape.top - margin[0],
      shape.left - margin[3],
      shape.width + margin[1] + margin[3],
      shape.height + margin[0] + margin[2],
      margin,
    ),
    band('padding', shape.top, shape.left, shape.width, shape.height, padding),
  ]
}

/** The box a frame follows, and its corners: the wrapper's paint when it has one, else the span of its chips. */
function regionShape(content, regions, region) {
  const paint = regionPaint(content, regions, region)
  if (paint) return elementShape(paint)
  const top = region.block.getBoundingClientRect()
  const bottom = region.closeBlock.getBoundingClientRect()
  const left = Math.min(top.left, bottom.left)

  return {
    top: top.top,
    left,
    width: Math.max(top.right, bottom.right) - left,
    height: bottom.bottom - top.top,
    radius: '',
  }
}

function blockShape(block) {
  return elementShape(block)
}

function elementShape(element) {
  const box = element.getBoundingClientRect()
  const radius = getComputedStyle(element).borderRadius

  return {
    top: box.top,
    left: box.left,
    width: box.width,
    height: box.height,
    radius: radius === '0px' ? '' : radius,
  }
}

function frameAround(shape, layerBox, depth, active) {
  const frame = document.createElement('div')
  frame.className = `yw-active-frame${active ? ' yw-active-frame--active' : ''}`
  frame.style.setProperty('--yw-frame-depth', depth)
  if (shape.radius) frame.style.setProperty('--yw-frame-radius', shape.radius)
  frame.style.top = `${shape.top - layerBox.top}px`
  frame.style.left = `${shape.left - layerBox.left}px`
  frame.style.width = `${shape.width}px`
  frame.style.height = `${shape.height}px`

  return frame
}

/** Slide the labels of nested wrappers to the left until none is under the bar or under another label. */
function separateLabels(frames, bar) {
  const placed = [bar.getBoundingClientRect()]
  frames
    .map((frame) => frame.querySelector(':scope > .yw-active-frame__label'))
    .filter(Boolean)
    .reverse()
    .forEach((label) => {
      const box = label.getBoundingClientRect()
      let shift = 0
      const covering = () =>
        placed.find(
          (other) =>
            box.left - shift < other.right + LABEL_GAP &&
            box.right - shift > other.left - LABEL_GAP &&
            box.top < other.bottom &&
            box.bottom > other.top,
        )
      for (let other = covering(); other; other = covering()) {
        shift = box.right - other.left + LABEL_GAP
      }
      if (shift) label.style.marginRight = `${shift}px`
      placed.push(new DOMRect(box.x - shift, box.y, box.width, box.height))
    })
}

function initVditorWiki(textareaParam) {
  const textarea = textareaParam
  textarea.setAttribute('data-vditor-ready', '')
  textarea.style.display = 'none'
  restoreStashedValue(textarea)
  const phone = phoneHost()
  if (phone?.ywField?.name === textarea.name) {
    textarea.value = phone.ywField.value
    if (phone.ywHostForm && textarea.form) {
      copyFormFields(phone.ywHostForm, textarea.form)
      phone.ywGuestForm = textarea.form
    }
  }

  const container = document.createElement('div')
  textarea.insertAdjacentElement('afterend', container)

  const saveButton = textarea.form?.querySelector('.vditor-wiki-save')
  const rows = parseInt(textarea.getAttribute('rows'), 10) || 10
  const lang = textarea.getAttribute('data-vditor-lang') || 'en_US'
  const isTwigTemplate = textarea.hasAttribute('data-yw-twig-template')
  const hidesCode = !isTwigTemplate && !phone
  const toEditor = (text) =>
    fenceComponents(isTwigTemplate ? maskTwig(text) : text)
  const fromEditor = () => {
    const text = dropOrphanWidthLines(
      unfenceComponents(
        editor.getValue(),
        writtenTags(editor.vditor?.wysiwyg?.element),
      ),
    )
    return isTwigTemplate ? unmaskTwig(text) : text
  }
  const actionsBuilder = new ActionsBuilder()
  const linkPanel = new LinkPanel()
  const appearancePanel = new AppearancePanel()
  let componentEditor = null

  const themeOptions = vditorThemeOptions(VDITOR_CDN)
  themeOptions.preview.hljs.enable = hasCode(textarea.value)

  const editor = new Vditor(container, {
    cdn: VDITOR_CDN,
    ...themeOptions,
    mode: 'wysiwyg',
    lang,
    minHeight: Math.min(600, Math.max(300, rows * 30)),
    width: '100%',
    placeholder: textarea.getAttribute('placeholder') || '',
    toolbar: [
      ...(saveButton
        ? [
            {
              name: 'yw-save',
              tip: saveButton.textContent.trim(),
              tipPosition: 'se',
              icon: `${legacyIconToSprite('device-floppy')}<span>${saveButton.textContent.trim()}</span>`,
              click() {
                if (phone) {
                  phone.ywClose({ save: true })
                  return
                }
                flush()
                saveButton.form.requestSubmit(saveButton)
              },
            },
            '|',
          ]
        : []),
      ...wysiwygMarkupItems({
        heading: applyHeading,
        wrap: wrapBlockWith,
        surround: surroundSelection,
        callout: applyCallout,
        effect: applyEffect,
      }),
      {
        name: 'link',
        tip: _t('ACEDITOR_LINK'),
        tipPosition: 'n',
        icon: legacyIconToSprite('link'),
      },
      emojiMenuItem((emoji) => editor.insertValue(emoji)),
      '|',
      ...(hasFilePicker()
        ? [
            filePickerMenuItem({
              format: 'wiki',
              labelled: true,
              target: () => uploadTargetOf(container),
              onComplete: (wikiCode) =>
                componentEditor.insertAt(
                  componentEditor.insertionPoint(),
                  wikiCode,
                ),
            }),
          ]
        : []),
      {
        name: 'yw-component',
        tip: _t('ADD_COMPONENT'),
        tipPosition: 'n',
        icon: `${legacyIconToSprite('stack-2')}<span>${_t('ACEDITOR_ACTIONS')}</span>`,
        click() {
          openBuilderForNewComponent()
        },
      },
      '|',
      {
        name: 'undo',
        tipPosition: 'n',
        icon: legacyIconToSprite('undo'),
      },
      {
        name: 'redo',
        tipPosition: 'n',
        icon: legacyIconToSprite('redo'),
      },
      '|',
      {
        name: 'yw-view',
        tip: phone ? _t('EDITOR_VIEW_DESKTOP') : _t('EDITOR_VIEW_MOBILE'),
        tipPosition: 'sw',
        icon: legacyIconToSprite(phone ? 'device-desktop' : 'device-mobile'),
        click() {
          togglePhoneView()
        },
      },
      ...(isTwigTemplate
        ? []
        : [
            {
              name: 'yw-switch-editor',
              tip: _t('SWITCH_TO_SOURCE_EDITOR'),
              tipPosition: 'sw',
              icon: `${legacyIconToSprite('source-code')}<span>${_t('SWITCH_TO_SOURCE_EDITOR_SHORT')}</span>`,
              click() {
                flush()
                switchEditorTo('aceditor', textarea)
              },
            },
          ]),
    ],
    cache: { enable: false },
    upload: {
      multiple: true,
      handler(files) {
        uploadIntoEditor(files, {
          host: container,
          format: 'wiki',
          insert: (wikiCode) =>
            componentEditor.insertAt(
              componentEditor.insertionPoint(),
              wikiCode,
            ),
        })
        return null
      },
    },
    resize: { enable: true },
    customWysiwygToolbar() {},
    toolbarConfig: { pin: true },
    customRenders: FENCE_LANGUAGES.map((language) => ({
      language,
      render: (element) => renderComponent(element),
    })),
    after() {
      teachUnderline(editor.vditor.lute)
      teachInlineClasses(editor.vditor.lute)
      componentEditor = new ComponentEditor(editor)
      container.classList.add('yw-vditor-wiki')
      container.classList.toggle('yw-vditor-code-hidden', hidesCode)
      componentEditor.onChange = sync
      componentEditor.paintNow = paintNow
      componentEditor.openSettings = toggleSettings
      componentEditor.openAppearance = toggleAppearance
      componentEditor.toggleSource = toggleSource
      if (phone?.ywGuestForm) {
        phone.ywLeave = () => {
          flush()
          return textarea.value
        }
        textarea.form?.addEventListener(
          'submit',
          (event) => {
            event.preventDefault()
            event.stopImmediatePropagation()
            phone.ywClose({ save: true })
          },
          true,
        )
      }
      narrow.addEventListener('change', repaint)
      editor.setValue(toEditor(textarea.value))
      editor.vditor.undo.clearStack(editor.vditor)
      componentEditor.settleUndo()
      container
        .querySelectorAll('.vditor-toolbar > .vditor-toolbar__item > button')
        .forEach((button) => button.classList.add('yw-btn'))
      container
        .querySelector('.vditor-toolbar button[data-type="yw-save"]')
        ?.classList.add('yw-btn--primary')
      const formatMenu = container
        .querySelector('.vditor-toolbar button[data-type="yw-format"]')
        ?.parentElement.querySelector('.vditor-hint')
      formatMenu?.classList.add('yw-format-menu')
      groupWysiwygFormatMenu(formatMenu)
      componentEditor.content.addEventListener('click', onContentClick, true)
      ;['pointerdown', 'keydown'].forEach((type) =>
        componentEditor.content.addEventListener(
          type,
          () => {
            componentEditor.pinned = null
          },
          true,
        ),
      )
      document.addEventListener('selectionchange', () => {
        const selection = getSelection()
        const node = selection.rangeCount
          ? selection.getRangeAt(0).startContainer
          : null
        const content = componentEditor.content
        if (!node || node === content || !content.contains(node)) return
        if (hidesCode && leaveComponentCode(selection)) return
        keepSelectionInItsColumn(selection)
        if (componentEditor.caretMoved(selection)) {
          componentEditor.setActive({ block: node })
        }
      })
      container.addEventListener('mousedown', onPanelTitlePress, true)
      container.addEventListener('mousedown', onFoldPress, true)
      container.addEventListener('mousedown', onMarqueePress, true)
      if (hidesCode) {
        document.addEventListener('keydown', onKeyOnPickedWidget, true)
        container.addEventListener('keydown', onDeleteBeside, true)
        container.addEventListener('keydown', onArrowUpUnderWidget, true)
        container.addEventListener('mousedown', keepCaretOffWidget, true)
      }
      componentEditor.content.addEventListener('keydown', onGridArrow, true)
      componentEditor.content.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return
        const hint = container.querySelector('.vditor-wysiwyg .vditor-hint')
        if (hint && hint.style.display === 'block') return
        if (componentEditor.climb()) event.preventDefault()
      })
      componentEditor.content.addEventListener(
        'keydown',
        () => keepSelectionInItsColumn(getSelection()),
        true,
      )
      componentEditor.content.addEventListener('keydown', onArrowKeyDown, true)
      componentEditor.content.addEventListener('keyup', onArrowKeyUp, true)
      componentEditor.content.addEventListener('keyup', (event) => {
        if (event.key === 'Enter' && convertSetextHeadings()) sync()
      })
      repaint()
      new ResizeObserver(repaintOnArrival).observe(componentEditor.content)
      blocksSwapped = new MutationObserver(paintNow)
      blocksSwapped.observe(componentEditor.content, { childList: true })
      blockSizes = new ResizeObserver(repaintOnArrival)
      componentEditor.content.addEventListener('yw:repaint', repaint)
      componentEditor.content.addEventListener('yw:painted', repaintOnArrival)
      registerEditor(textarea.name, {
        getValue: fromEditor,
        setValue(text) {
          writeDocument(text)
          sync()
        },
        insert(text) {
          editor.insertValue(isTwigTemplate ? maskTwig(text) : text)
          sync()
        },
      })
    },
    input() {
      convertSetextHeadings()
      sync()
    },
  })

  followScheme(editor, VDITOR_CDN)

  textarea.form?.addEventListener('submit', flush, true)

  /** Have code blocks coloured from the first one on: the highlighter is too heavy to load for a page without any. */
  function highlightCodeOf(text) {
    const { hljs } = editor.vditor.options.preview
    hljs.enable ||= hasCode(text)
  }

  /** Put this text in the editor, as one step of the undo history. */
  function writeDocument(text) {
    highlightCodeOf(text)
    componentEditor.settleUndo()
    editor.setValue(toEditor(text))
    componentEditor.settleUndo()
  }

  /** Write what the editor holds into the textarea now, without waiting for the debounced input. */
  function flush() {
    if (!componentEditor) return
    textarea.value = fromEditor()
  }

  /** The textarea stays the thing that gets posted: the editor writes into it and says so, so validation, unsaved-changes and live conditions keep working off the field they always watched. */
  function sync() {
    textarea.value = fromEditor()
    highlightCodeOf(textarea.value)
    textarea.dispatchEvent(new Event('input', { bubbles: true }))
    textarea.dispatchEvent(new Event('change', { bubbles: true }))
    repaint()
  }

  /** At most once a frame: this is called from an observer and from every keystroke. */
  let repaintQueued = false
  let blockSizes = null
  let blocksSwapped = null
  function repaint() {
    if (repaintQueued || !componentEditor) return
    repaintQueued = true
    requestAnimationFrame(() => {
      if (repaintQueued) paintNow()
    })
  }

  let arrivals = null
  /** Repaint for a preview that came in or changed size; while others are still loading, once for all those of the same moment. */
  function repaintOnArrival() {
    if (arrivals) return
    if (!previewsLoading(componentEditor.content)) {
      repaint()
      return
    }
    arrivals = setTimeout(() => {
      arrivals = null
      repaint()
    }, 200)
  }

  /** Lay the page out at once: Vditor swaps a block for a new one on each keystroke, and a block with no place in the grid shows for a frame otherwise. */
  function paintNow() {
    repaintQueued = false
    blocksSwapped?.disconnect()
    const content = componentEditor.content
    componentEditor.followSwappedBlock()
    componentEditor.whileStill(() => {
      keepALineAtTheEnd(content)
      markComments(content)
      markLinkExtras(content)
      showAppearance(content)
      coverMarquees(content, componentEditor.active?.block ?? null)
      foldAway(content)
      layFlat(content)
      paintWrappers(content)
      if (layOut(content, { mobile: narrow.matches })) {
        for (const block of content.children) blockSizes?.observe(block)
        paintWrappers(content, { keepReservations: true })
        if (settleHeights(content)) {
          layOut(content, { mobile: narrow.matches })
          paintWrappers(content, { keepReservations: true })
        }
      }
      alignColumns(content)
      showMarquees(content, componentEditor.active?.block ?? null)
      componentEditor.paintActive()
    })
    blocksSwapped?.observe(content, { childList: true })
  }

  /** Edit the whole page inside a phone-sized frame, or, from that frame, go back to the desktop page with what was written there. */
  function togglePhoneView() {
    if (phone) {
      phone.ywClose()
      return
    }
    flush()
    openPhoneView(textarea, (value, save) => {
      if (value !== null && value !== textarea.value) {
        writeDocument(value)
        sync()
      }
      if (!save) return
      flush()
      if (saveButton) saveButton.form.requestSubmit(saveButton)
      else textarea.form?.requestSubmit()
    })
  }

  /** `Titre` with a line of `=` under it is a heading -- CommonMark calls it setext, and Lute reads one correctly when a page is opened. */
  function convertSetextHeadings() {
    const caretBlock = componentEditor.blockAtCursor()
    let converted = false

    for (const block of [...componentEditor.content.children]) {
      if (block === caretBlock || block.tagName !== 'P') continue
      if (!/^=+$/.test((block.textContent || '').trim())) continue
      const titled = block.previousElementSibling
      if (!titled || titled.tagName !== 'P') continue

      const heading = document.createElement('h1')
      heading.setAttribute('data-block', '0')
      heading.setAttribute('data-marker', '=')
      heading.innerHTML = titled.innerHTML
      titled.replaceWith(heading)
      block.remove()
      converted = true
    }

    return converted
  }

  /** Make the block at the caret a callout of this type -- or, if it already is one, make it that type instead. */
  function applyCallout(type) {
    componentEditor.settleUndo()
    const block = componentEditor.blockAtCursor()
    if (!block) return

    const existing = calloutRegionAt(componentEditor.content, block)
    if (existing) {
      rewriteBlock(existing.block, `:::${type}`)
      renderComponent(
        existing.closeBlock.querySelector('.vditor-wysiwyg__preview'),
        ':::',
      )
      sync()
      componentEditor.recordUndo()

      return
    }

    wrapBlockWith(`:::${type}`, ':::')
  }

  /** Put an opening and a closing line around the block at the caret, each as the widget it is. */
  function wrapBlockWith(open, close) {
    componentEditor.settleUndo()
    const block = componentEditor.blockAtCursor()
    if (!block) return

    block.before(blockElementFor(open))
    block.after(blockElementFor(close))
    componentEditor.renderNewWidgets()
    sync()
    componentEditor.recordUndo()
  }

  function blockElementFor(line) {
    if (isComponentLine(line)) return componentBlockElement(line)

    const holder = document.createElement('div')
    holder.innerHTML = editor.vditor.lute.Md2VditorDOM(line)

    return holder.firstElementChild
  }

  /** Write these delimiters around the selection, as markup rather than as the text of it. */
  function surroundSelection(open, close) {
    componentEditor.settleUndo()
    const range = componentEditor.range()
    if (!range) return

    const holder = document.createElement('template')
    holder.innerHTML = `${open}<span data-yw-selection></span>${close}`
    holder.content
      .querySelector('[data-yw-selection]')
      .replaceWith(range.extractContents())
    range.insertNode(holder.content)
    range.collapse()
    sync()
    componentEditor.recordUndo()
  }

  /** Give the selected words this effect, or take it off when they already have it; with no selection, the word at the caret. */
  function applyEffect(name) {
    componentEditor.settleUndo()
    const range = componentEditor.range()
    if (!range) return
    const at =
      range.commonAncestorContainer.nodeType === Node.ELEMENT_NODE
        ? range.commonAncestorContainer
        : range.commonAncestorContainer.parentElement
    const wanted = `yw-fx-${name}`
    const existing = at.closest("[class*='yw-fx-']")
    if (existing && componentEditor.content.contains(existing)) {
      if (existing.classList.contains(wanted)) {
        existing.replaceWith(...existing.childNodes)
      } else {
        existing.className = wanted
      }
    } else {
      if (range.collapsed) {
        const selection = getSelection()
        selection.removeAllRanges()
        selection.addRange(range)
        selection.modify('move', 'backward', 'word')
        selection.modify('extend', 'forward', 'word')
        range.setStart(
          selection.getRangeAt(0).startContainer,
          selection.getRangeAt(0).startOffset,
        )
        range.setEnd(
          selection.getRangeAt(0).endContainer,
          selection.getRangeAt(0).endOffset,
        )
      }
      const text = range.toString()
      const block = componentEditor.topBlockOf(range.startContainer)
      if (
        !text.trim() ||
        block !== componentEditor.topBlockOf(range.endContainer)
      ) {
        return
      }
      const words = document.createElement('em')
      words.setAttribute('data-marker', '*')
      words.className = wanted
      words.append(range.extractContents())
      const trailing = /\s+$/.exec(text)?.[0] ?? ''
      const last = words.lastChild
      if (trailing && last?.nodeType === Node.TEXT_NODE) {
        last.data = last.data.trimEnd()
      }
      range.insertNode(words)
      if (trailing) words.after(trailing)
    }
    sync()
    componentEditor.recordUndo()
  }

  /** Make the block at the caret a heading of this level, or an ordinary paragraph of it again. */
  function applyHeading(level) {
    componentEditor.settleUndo()
    const block = componentEditor.blockAtCursor()
    if (!block || block.classList.contains('vditor-wysiwyg__block')) return

    componentEditor.range().insertNode(document.createElement('wbr'))
    const tagName =
      block.tagName.toLowerCase() === `h${level}` ? 'p' : `h${level}`
    const heading = document.createElement(tagName)
    heading.setAttribute('data-block', '0')
    heading.innerHTML = block.innerHTML
    block.replaceWith(heading)
    putCaretWhereTheWbrIs(heading)
    sync()
    componentEditor.recordUndo()
  }

  /** Vditor marks the caret with a `<wbr>` before rewriting a block; this is the other half. */
  function putCaretWhereTheWbrIs(element) {
    const wbr = element.querySelector('wbr')
    if (!wbr) return

    const range = document.createRange()
    range.setStartBefore(wbr)
    range.collapse(true)
    const selection = getSelection()
    selection.removeAllRanges()
    selection.addRange(range)
    wbr.remove()
  }

  /** The palette, for a component the page does not have yet. */
  function openBuilderForNewComponent() {
    const point = componentEditor.insertionPoint()
    componentEditor.clearHighlight()
    actionsBuilder.open(componentEditor, { insertAt: point })
  }

  /** The settings panel, for the component that was clicked. */
  function openBuilderForBlock(clicked) {
    const block =
      tagRoleOf(clicked) === 'close'
        ? openingBlockFor(componentEditor.content, clicked)
        : clicked
    if (!block) return

    const tag = tagOfBlock(block)
    if (!tag.startsWith('{{') || !isConfigurable(describeBlock(block).name))
      return

    componentEditor.highlight(block)
    actionsBuilder.open(componentEditor, {
      action: withoutBraces(tag),
      target: block,
      insertAt: block,
      key: `${textarea.id}:${tag}`,
    })
  }

  /** Open the settings panel of a component, or close it when it is already open on that one. */
  function toggleSettings(block) {
    if (block.querySelector('.yw-component--editing')) {
      closeRails()
      componentEditor.clearHighlight()
      return
    }
    openBuilderForBlock(block)
  }

  /** What sort of block the brush rail is opened on, which decides what it offers. */
  function kindOf(block) {
    const { role, name } = describeBlock(block)
    if (name) return role === 'leaf' ? 'component' : name

    return block.matches('ul, ol') ? 'list' : 'text'
  }

  /** Open the brush rail on a block, or close it when it is already open on that one. */
  function toggleAppearance(block, tools) {
    if (componentEditor.appearanceOpenOn === block) {
      closeRails()
      return
    }
    componentEditor.clearHighlight()
    appearancePanel.open({
      line: tools.line(),
      kind: kindOf(block),
      onChange: tools.apply,
      onSection: tools.toSection,
      onSpacingPreview: (appearance) => {
        componentEditor.spacingPreview = appearance
        componentEditor.paintActive()
      },
      onReplay: () => componentEditor.replayAnimation(block),
      onClose: () => {
        componentEditor.appearanceOpenOn = null
        componentEditor.spacingPreview = null
        componentEditor.paintActive()
      },
    })
    componentEditor.appearanceOpenOn = block
    componentEditor.paintActive()
  }

  /** Show the wiki code behind a widget: in the source editor, on its tag, or in place where there is no source editor. */
  function toggleSource(block) {
    if (hidesCode) {
      openCodeAt(block)

      return
    }
    const source = block.querySelector('.vditor-wysiwyg__pre')
    if (source.style.display !== 'none') {
      source.style.display = 'none'

      return
    }

    showSource(block)
  }

  /** Leave for the source editor with this block's tag selected. */
  function openCodeAt(block) {
    flush()
    const text = textarea.value
    const tag = tagOfBlock(block)
    const blocks = [...componentEditor.content.children]
    const twins = blocks
      .slice(0, blocks.indexOf(block))
      .filter((other) => tagOfBlock(other) === tag).length
    let from = -1
    for (let seen = 0; tag && seen <= twins; seen += 1) {
      from = text.indexOf(tag, from + 1)
      if (from === -1) break
    }
    const focus = from === -1 ? null : { from, to: from + tag.length }
    switchEditorTo('aceditor', textarea, focus)
  }

  let lastCaretBlock = null

  /** A caret that lands in a widget's hidden code is moved on to the text beside it, the way it was travelling, opening a line above a widget with no text over it. */
  function leaveComponentCode(selection) {
    const block = componentEditor.topBlockOf(selection.focusNode)
    if (!isComponentBlock(block)) {
      lastCaretBlock = block
      return false
    }
    if (!selection.isCollapsed) return false
    const blocks = [...componentEditor.content.children]
    const index = blocks.indexOf(block)
    const cameFrom = blocks.indexOf(lastCaretBlock)
    const down = cameFrom === -1 || cameFrom < index
    const target =
      editableNear(blocks, index, down) ??
      (down
        ? paragraphAfter(blocks[blocks.length - 1])
        : paragraphBefore(block))
    placeCaret(target, !down)

    return true
  }

  /** The nearest block a caret can sit in, going down or up from this index. */
  function editableNear(blocks, index, down) {
    const step = down ? 1 : -1
    for (let i = index + step; i >= 0 && i < blocks.length; i += step) {
      if (!isComponentBlock(blocks[i])) return blocks[i]
    }

    return null
  }

  /** A page that ends on a widget gets an empty line under it, so there is always somewhere to write below. */
  function keepALineAtTheEnd(content) {
    if (isComponentBlock(content.lastElementChild)) {
      paragraphAfter(content.lastElementChild)
    }
  }

  /** A click in the room under the last block puts the caret on the last line, making one if a widget ends the page. */
  function clickedBelowTheEnd(event) {
    const content = componentEditor.content
    if (event.target !== content || !content.lastElementChild) return false
    const bottom = Math.max(
      ...[...content.children].map(
        (block) => block.getBoundingClientRect().bottom,
      ),
    )
    if (event.clientY <= bottom) return false
    const last = content.lastElementChild
    placeCaret(isComponentBlock(last) ? paragraphAfter(last) : last, true)
    componentEditor.setActive({ block: lastCaretBlock })

    return true
  }

  /** A click in the room over a widget with no text above it puts the caret on a new line there. */
  function clickedAboveAWidget(event) {
    const content = componentEditor.content
    const next =
      event.target === content
        ? [...content.children].find(
            (block) => block.getBoundingClientRect().top > event.clientY,
          )
        : widgetUnderTheSeam(event)
    if (!isComponentBlock(next)) return false
    const previous = next.previousElementSibling
    if (previous && !isComponentBlock(previous)) return false
    pickedWidget = null
    placeCaret(paragraphBefore(next), false)
    componentEditor.setActive({ block: lastCaretBlock })

    return true
  }

  /** The lower of two widgets stacked against each other, when the click falls where they touch. */
  function widgetUnderTheSeam({ clientX: x, clientY: y }) {
    const isWidget = (block) =>
      Boolean(
        block?.querySelector(
          ':scope > .vditor-wysiwyg__preview > .yw-component--leaf',
        ),
      )

    return [...componentEditor.content.children].find((block) => {
      const above = block.previousElementSibling
      if (!isWidget(block) || !isWidget(above)) return false
      const box = block.getBoundingClientRect()
      const seam = box.top
      if (x < box.left || x > box.right || Math.abs(y - seam) > SEAM) {
        return false
      }

      return Math.abs(above.getBoundingClientRect().bottom - seam) <= SEAM
    })
  }

  /** The up arrow on the first line of text under a widget with no text above it opens a line over the widget, which the browser would never reach. */
  function onArrowUpUnderWidget(event) {
    if (event.key !== 'ArrowUp' || event.shiftKey) return
    const selection = getSelection()
    if (!selection.rangeCount || !selection.isCollapsed) return
    const block = componentEditor.topBlockOf(selection.focusNode)
    const widget = block?.previousElementSibling
    if (isComponentBlock(block) || !isComponentBlock(widget)) return
    const blocks = [...componentEditor.content.children]
    if (editableNear(blocks, blocks.indexOf(widget), false)) return
    const range = selection.getRangeAt(0)
    const caret = range.getClientRects()[0] ?? block.getBoundingClientRect()
    const line = parseFloat(getComputedStyle(block).lineHeight) || 20
    if (caret.top - block.getBoundingClientRect().top > line * 0.8) return

    event.preventDefault()
    event.stopPropagation()
    placeCaret(paragraphBefore(widget), false)
  }

  function emptyParagraph() {
    const paragraph = document.createElement('p')
    paragraph.setAttribute('data-block', '0')
    paragraph.appendChild(document.createElement('br'))

    return paragraph
  }

  function paragraphAfter(block) {
    const paragraph = emptyParagraph()
    block.after(paragraph)

    return paragraph
  }

  function paragraphBefore(block) {
    const paragraph = emptyParagraph()
    block.before(paragraph)

    return paragraph
  }

  /** Put the caret at the start or the end of a block's text. */
  function placeCaret(block, atEnd) {
    const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT)
    let text = walker.nextNode()
    while (atEnd && text) {
      const next = walker.nextNode()
      if (!next) break
      text = next
    }
    const range = document.createRange()
    if (text) {
      range.setStart(text, atEnd ? text.length : 0)
    } else {
      range.selectNodeContents(block)
      range.collapse(!atEnd)
    }
    range.collapse(true)
    const selection = getSelection()
    selection.removeAllRanges()
    selection.addRange(range)
    lastCaretBlock = block
  }

  /** Pressing on a tab's name shows that tab, and on the heading of a panel, away from its title, opens or closes it. */
  function onFoldPress(event) {
    const { content } = componentEditor
    if (event.button !== 0 || !content.contains(event.target)) return
    const found = foldAt(
      content,
      wrapperRegions(content),
      event.clientX,
      event.clientY,
    )
    if (!found) return
    event.preventDefault()
    event.stopImmediatePropagation()
    swallowNextClick()
    setFold(found)
    getSelection().removeAllRanges()
    componentEditor.setActive({ region: found.region.block })
    repaint()
  }

  /** Pressing on a moving list stops it as a plain list, the caret at the end of the item that was under the pointer. */
  function onMarqueePress(event) {
    const { content } = componentEditor
    if (event.button !== 0 || !content.contains(event.target)) return
    const item = marqueeItemAt(content, event.clientX, event.clientY)
    if (!item) return
    event.preventDefault()
    event.stopImmediatePropagation()
    swallowNextClick()
    select(null)
    closeRails()
    content.focus({ preventScroll: true })
    placeCaret(item, true)
    lastCaretBlock = componentEditor.topBlockOf(item)
    componentEditor.setActive({ block: lastCaretBlock })
  }

  function swallowNextClick() {
    window.addEventListener(
      'click',
      (click) => {
        click.preventDefault()
        click.stopPropagation()
      },
      { capture: true, once: true },
    )
  }

  /** Pressing on a panel's painted title edits it there, and the click that follows does nothing else. */
  function onPanelTitlePress(event) {
    if (event.button !== 0) return
    const found = panelTitleAt(
      componentEditor.content,
      event.clientX,
      event.clientY,
    )
    if (!found) return
    event.preventDefault()
    event.stopImmediatePropagation()
    swallowNextClick()
    if (found.block.querySelector('.yw-component--editing')) {
      closeRails()
      componentEditor.clearHighlight()
    }
    editPanelTitle(found, (block, tag) =>
      componentEditor.replaceRange(block, tag),
    )
  }

  /** Pressing on a widget picks it on click; it must not drop the caret into its hidden code first. */
  function keepCaretOffWidget(event) {
    pickedWidget = null
    const preview = event.target.closest?.('.vditor-wysiwyg__preview')
    const block = preview ? componentEditor.topBlockOf(preview) : null
    if (isComponentBlock(block)) {
      event.preventDefault()
      pickedWidget = block
    }
  }

  let pickedWidget = null

  /** A key pressed on a clicked widget acts beside it, never at the caret left elsewhere on the page: text and Enter open a line under it, arrows reach its neighbours. */
  function onKeyOnPickedWidget(event) {
    const widget = pickedWidget
    if (!widget || event.isComposing) return
    if (
      !widget.isConnected ||
      (event.target !== document.body &&
        !componentEditor.content.contains(event.target))
    ) {
      pickedWidget = null
      return
    }
    if (event.ctrlKey || event.metaKey || event.altKey) return
    if (['Shift', 'CapsLock', 'Tab'].includes(event.key)) return
    pickedWidget = null
    if (document.activeElement !== componentEditor.content) {
      componentEditor.content.focus({ preventScroll: true })
    }
    const blocks = [...componentEditor.content.children]
    const index = blocks.indexOf(widget)
    if (event.key === 'Escape') {
      componentEditor.setActive(null)
      return
    }
    if (event.key === 'Backspace' || event.key === 'Delete') {
      event.preventDefault()
      pickedWidget = widget
      return
    }
    if (event.key.startsWith('Arrow')) {
      const back = event.key === 'ArrowUp' || event.key === 'ArrowLeft'
      const target = editableNear(blocks, index, !back)
      event.preventDefault()
      placeCaret(
        target ?? (back ? paragraphBefore(widget) : paragraphAfter(widget)),
        back,
      )
      return
    }
    if (event.key !== 'Enter' && event.key.length !== 1) {
      pickedWidget = widget
      return
    }
    const next = widget.nextElementSibling
    const line =
      next?.tagName === 'P' && next.textContent.replace(/\u200b/g, '') === ''
        ? next
        : paragraphAfter(widget)
    placeCaret(line, false)
    componentEditor.setActive({ block: line })
    if (event.key === 'Enter') {
      event.preventDefault()
      sync()
    }
  }

  /** Backspace or Delete against a widget never reaches into its hidden code: an empty line beside it goes, otherwise the widget is picked, its bar offering the trash. */
  function onDeleteBeside(event) {
    if (event.key !== 'Backspace' && event.key !== 'Delete') return
    const selection = getSelection()
    if (!selection.rangeCount || !selection.isCollapsed) return
    const block = componentEditor.topBlockOf(selection.focusNode)
    if (!block || isComponentBlock(block)) return
    const back = event.key === 'Backspace'
    const neighbour = back
      ? block.previousElementSibling
      : block.nextElementSibling
    if (!isComponentBlock(neighbour)) return
    if (!atEdgeOf(block, selection.getRangeAt(0), back)) return

    event.preventDefault()
    event.stopPropagation()
    if (block.textContent.replace(/\u200b/g, '').trim() === '') {
      const blocks = [...componentEditor.content.children]
      const target =
        editableNear(blocks, blocks.indexOf(block), !back) ??
        editableNear(blocks, blocks.indexOf(block), back)
      block.remove()
      if (target) placeCaret(target, back)
      sync()

      return
    }
    componentEditor.setActive({ block: neighbour })
  }

  /** Whether nothing but the caret stands between it and the start (or end) of its block. */
  function atEdgeOf(block, range, start) {
    const before = document.createRange()
    before.selectNodeContents(block)
    if (start) before.setEnd(range.startContainer, range.startOffset)
    else before.setStart(range.endContainer, range.endOffset)

    return before.toString().replace(/\u200b/g, '') === ''
  }

  /** Put the caret in a widget's wiki code, which is the only text its block holds. */
  function showSource(block, atEnd = false) {
    const source = block.querySelector('.vditor-wysiwyg__pre')
    source.style.display = 'block'
    const code = source.firstElementChild
    if (!code.firstChild) code.appendChild(document.createTextNode(''))
    const range = document.createRange()
    range.selectNodeContents(code)
    range.collapse(!atEnd)
    const selection = getSelection()
    selection.removeAllRanges()
    selection.addRange(range)
  }

  /** On the grid, the block above or below is the one on screen, not the one before or after in the document. */
  function onGridArrow(event) {
    const content = componentEditor.content
    if (event.shiftKey || !['ArrowUp', 'ArrowDown'].includes(event.key)) return
    const selection = getSelection()
    if (!selection.rangeCount) return
    const range = selection.getRangeAt(0).cloneRange()
    range.collapse(true)
    const block = componentEditor.topBlockOf(range.startContainer)
    if (!block) return

    const box = block.getBoundingClientRect()
    const caret = range.getClientRects()[0] || box
    const line = parseFloat(getComputedStyle(block).lineHeight) || 20
    const up = event.key === 'ArrowUp'
    const atEdge = up
      ? caret.top - box.top <= line * 0.8
      : box.bottom - caret.bottom <= line * 0.8
    if (!atEdge) return

    const blocks = [...content.children]
    const beside = editableNear(blocks, blocks.indexOf(block), !up)
    if (beside?.classList.contains('yw-folded')) {
      event.preventDefault()
      componentEditor.reveal(beside)
      paintNow()
      placeCaret(beside, up)
      return
    }
    if (!content.classList.contains('yw-editor-grid')) return

    const target = blockOnScreen(content, block, box, caret.left, up)
    if (!target) return
    event.preventDefault()
    arrowFrom = null
    if (!hidesCode && isComponentBlock(target.element)) {
      showSource(target.element, !up)

      return
    }
    const x = Math.min(
      Math.max(caret.left, target.box.left + 1),
      target.box.right - 1,
    )
    const y = up ? target.box.bottom - line / 2 : target.box.top + line / 2
    const landing = document.caretRangeFromPoint?.(x, y)
    if (!landing || !target.element.contains(landing.startContainer)) return
    selection.removeAllRanges()
    selection.addRange(landing)
  }

  function blockOnScreen(content, from, box, x, up) {
    const blocks = [...content.children]
    const structural = structuralIndexes(blocks.map(describeBlock))
    const candidates = blocks
      .filter((element, index) => !structural.has(index))
      .filter((element) => !hidesCode || !isComponentBlock(element))
      .filter((element) => element !== from && element.offsetParent)
      .map((element) => ({ element, box: element.getBoundingClientRect() }))
      .filter((candidate) =>
        up
          ? candidate.box.bottom <= box.top + 1
          : candidate.box.top >= box.bottom - 1,
      )
    const below = candidates.filter(
      (candidate) =>
        candidate.box.left - 1 <= x && x <= candidate.box.right + 1,
    )
    const pool = below.length ? below : candidates
    pool.sort(
      (a, b) =>
        (up ? b.box.bottom - a.box.bottom : a.box.top - b.box.top) ||
        Math.abs(a.box.left - x) - Math.abs(b.box.left - x),
    )

    return pool[0] ?? null
  }

  /** A selection stays in the column, section or callout it started in, and takes a wrapper it reaches into whole. */
  function keepSelectionInItsColumn(selection) {
    if (
      selection.isCollapsed ||
      !selection.anchorNode ||
      !selection.focusNode
    ) {
      return
    }
    const content = componentEditor.content
    if (selection.focusNode === content) return
    const blocks = [...content.children]
    const from = blocks.indexOf(
      componentEditor.topBlockOf(selection.anchorNode),
    )
    const to = blocks.indexOf(componentEditor.topBlockOf(selection.focusNode))
    if (from === -1 || to === -1 || from === to) return

    const regions = wrapperRegions(content)
    const lane = enclosingRegions(regions, from).at(-1) ?? null
    const forward = to > from
    let edge = null
    if (lane && (to <= lane.from || to >= lane.to)) {
      edge = forward ? lane.to : lane.from + 1
    } else {
      const reached = enclosingRegions(regions, to).find(
        (region) => !(region.from < from && region.to > from),
      )
      if (reached) edge = forward ? reached.to + 1 : reached.from
    }
    if (edge === null) return
    selection.setBaseAndExtent(
      selection.anchorNode,
      selection.anchorOffset,
      content,
      edge,
    )
  }

  const isComponentBlock = (block) =>
    Boolean(
      block?.classList?.contains('vditor-wysiwyg__block') &&
      block.querySelector('.yw-component'),
    )

  let arrowFrom = null

  const onArrowKeyDown = (event) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      arrowFrom = componentEditor.blockAtCursor()
    }
  }

  /** A widget's block holds no text but its wiki code, which is hidden, so the arrow keys step straight over it. Putting the caret back in that code keeps the component on the keyboard's path -- and, on this same event, makes vditor offer its own move and delete panel. */
  function onArrowKeyUp(event) {
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return
    const from = arrowFrom
    arrowFrom = null
    if (!from) return

    const down = event.key === 'ArrowDown'
    const skipped = down ? from.nextElementSibling : from.previousElementSibling
    const landed = componentEditor.blockAtCursor()
    if (hidesCode || !isComponentBlock(skipped) || !landed) return
    if (landed === from || landed === skipped) return

    showSource(skipped, !down)
  }

  /** A link, and the `{...}` that may follow it. */
  function linkTargetFrom(anchor) {
    const next = anchor.nextSibling
    const chip = next?.classList?.contains('yw-link-extra') ? next : null
    const carrier = chip || (next?.nodeType === Node.TEXT_NODE ? next : null)
    const extra = carrier ? LINK_EXTRA.exec(carrier.textContent) : null

    return {
      anchor,
      extraNode: extra ? carrier : null,
      wholeNode: Boolean(chip),
      extraLength: extra ? extra[0].length : 0,
      extra: extra ? extra[1] : '',
    }
  }

  /** A link in the editor is not a link to follow -- following it would leave the page being written -- it is the thing to edit. */
  function openLinkPanelFor(anchor) {
    const target = linkTargetFrom(anchor)
    const href = anchor.getAttribute('href') || ''
    componentEditor.clearHighlight()
    linkPanel.open(componentEditor, {
      action: 'edit',
      link: href,
      text: anchor.textContent || '',
      title: anchor.getAttribute('title') || '',
      extra: target.extra,
      key: `${textarea.id}:link:${href}:${anchor.textContent}`,
      onComplete: (markdown) => replaceLink(target, markdown),
    })
  }

  /** Write the rail's link over the one it was opened on, markdown-extra included. */
  function replaceLink(target, markdown) {
    const holder = document.createElement('div')
    holder.innerHTML = editor.vditor.lute.Md2VditorDOM(markdown)
    const produced = holder.firstElementChild
    if (!produced || !target.anchor.isConnected) return

    if (target.wholeNode) {
      target.extraNode?.remove()
    } else if (target.extraNode) {
      target.extraNode.textContent = target.extraNode.textContent.slice(
        target.extraLength,
      )
    }
    target.anchor.replaceWith(...produced.childNodes)
    sync()
  }

  /** The component being worked on, which is what keeps its bar on screen after the pointer has left it. */
  function select(widget) {
    componentEditor.content
      .querySelectorAll('.yw-component--selected')
      .forEach((other) => other.classList.remove('yw-component--selected'))
    widget?.classList.add('yw-component--selected')
  }

  /** A widget is not text, so the click that would put a caret in it does something else: the gear (and the preview itself) opens the rail, and the source button shows the wiki code -- which is the only way to edit a component the rail will not touch. */
  function onContentClick(event) {
    if (clickedBelowTheEnd(event) || clickedAboveAWidget(event)) return
    const clicked =
      event.target.closest?.('.yw-link-extra')?.previousElementSibling ||
      event.target
    const anchor = clicked.closest?.('a[href]')
    if (anchor && componentEditor.content.contains(anchor)) {
      event.preventDefault()
      event.stopPropagation()
      select(null)
      openLinkPanelFor(anchor)

      return
    }

    const chipSpacer = event.target.matches?.(
      '.vditor-wysiwyg__preview:has(> .yw-component--open, > .yw-component--close)',
    )
    if (chipSpacer) {
      event.preventDefault()
      event.stopPropagation()
      select(null)
      componentEditor.setActive({
        block: event.target.closest('.vditor-wysiwyg__block'),
      })

      return
    }

    const widget = event.target.closest?.('.yw-component')
    select(widget)
    if (!widget) {
      if (event.target !== componentEditor.content) {
        componentEditor.setActive({ block: event.target })
      } else {
        const region = componentEditor.regionUnder(event.clientX, event.clientY)
        if (region) {
          componentEditor.pinSelection()
          componentEditor.setActive({ region: region.block })
        }
      }
      if (
        !event.target.closest?.('.vditor-wysiwyg__pre') &&
        !filePickerIsOpen()
      ) {
        closeRails()
        componentEditor.clearHighlight()
      }

      return
    }

    const block = widget.closest('.vditor-wysiwyg__block')
    componentEditor.setActive({ block })
    openBuilderForBlock(block)

    event.preventDefault()
    event.stopPropagation()
  }
}

ywInit((root) => {
  if (
    root.matches &&
    root.matches('textarea.vditor-wiki:not([data-vditor-ready])')
  ) {
    initVditorWiki(root)
  }
  ;(root.querySelectorAll ? root : document)
    .querySelectorAll('textarea.vditor-wiki:not([data-vditor-ready])')
    .forEach(initVditorWiki)
})
