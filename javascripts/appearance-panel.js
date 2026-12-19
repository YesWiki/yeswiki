/** The brush rail: shows how the active block looks and reports each change, the editor writes it on the block's `{...}` line. */
import { claimRailSlot, registerRail } from './editor-rails.js'
import {
  SINGLE_LOOKS,
  SPACING_SIDES,
  appearanceClasses,
  appearanceOfLine,
} from './block-appearance.js'
import {
  contrastGrade,
  contrastRatio,
  showContrastBadge,
} from './colour-contrast.js'

const CONTRAST_NOTES = {
  AAA: () => _t('EDITOR_APPEARANCE_CONTRAST_AAA'),
  AA: () => _t('EDITOR_APPEARANCE_CONTRAST_AA'),
  'AA-large': () => _t('EDITOR_APPEARANCE_CONTRAST_AA_LARGE'),
  fail: () => _t('EDITOR_APPEARANCE_CONTRAST_FAIL'),
}

export default class AppearancePanel {
  isOpen = false
  options = null

  get panel() {
    return document.getElementById('yw-appearance-panel')
  }

  get form() {
    return this.panel.querySelector('[data-yw-appearance-form]')
  }

  constructor() {
    if (!this.panel) return
    registerRail(this)
    this.panel
      .querySelector('[data-yw-appearance-close]')
      .addEventListener('click', () => this.close())
    this.form.addEventListener('pointerdown', (event) => {
      const radio = event.target
        .closest('label')
        ?.querySelector('[data-yw-appearance-toggle]')
      this.toggling = radio?.checked ? radio : null
    })
    this.form.addEventListener('click', (event) => {
      if (event.target !== this.toggling) return
      this.toggling.checked = false
      this.toggling = null
      this.report()
    })
    this.form.addEventListener('input', (event) => {
      if (this.spacingInput(event.target)) return
      this.showAmount()
    })
    this.form.addEventListener('change', (event) => {
      if (event.target.name === 'animation') this.replaySoon = true
      this.report()
    })
    this.form.addEventListener('pointerdown', (event) => {
      if (event.target.type === 'range' && this.isSpacing(event.target)) {
        this.previewSpacing()
      }
    })
    document.addEventListener('pointerup', () => this.endSpacingPreview())
    this.form.addEventListener('focusout', () => this.endSpacingPreview())
    this.form.querySelectorAll('[data-yw-spacing-link]').forEach((button) =>
      button.addEventListener('click', () => {
        const group = button.closest('[data-yw-spacing]')
        this.link(group, button.getAttribute('aria-pressed') !== 'true')
        if (button.getAttribute('aria-pressed') === 'true') {
          const all = group.querySelector('[data-yw-spacing-range]')
          this.spread(group, all.value)
          this.report()
        }
      }),
    )
    this.panel
      .querySelector('[data-yw-appearance-replay]')
      .addEventListener('click', () => this.options?.onReplay?.())
    this.form.addEventListener('submit', (event) => event.preventDefault())
    this.panel
      .querySelector('[data-yw-appearance-reset]')
      .addEventListener('click', () => {
        this.fill(appearanceOfLine(null))
        this.report()
      })
    this.panel
      .querySelector('[data-yw-appearance-section]')
      .addEventListener('click', () => {
        const onSection = this.options?.onSection
        this.close()
        onSection?.()
      })
  }

  /** Open on a block: `line` is its `{...}` line, `onChange` gets each new appearance, `onSection` wraps it in a section. */
  open(options) {
    if (!this.panel) return
    claimRailSlot(this)
    this.options = options
    const appearance = appearanceOfLine(options.line)
    this.fill(appearance)
    this.offerFor(options.kind, appearance)
    this.panel.querySelector('[data-yw-reduced-motion-note]').hidden =
      !matchMedia('(prefers-reduced-motion: reduce)').matches
    this.panel.querySelector('[data-yw-appearance-section]').hidden =
      !options.onSection
    this.panel.hidden = false
    this.isOpen = true
  }

  /** Show only what makes sense for this kind of block, and whatever it already has. */
  offerFor(kind, appearance) {
    this.form.querySelectorAll('[data-yw-for]').forEach((part) => {
      const field =
        part.tagName === 'OPTION'
          ? part.value === appearance[part.parentElement.name]
          : [...part.querySelectorAll('[name]')].some(
              (input) => appearance[input.name],
            )
      part.hidden = !part.dataset.ywFor.split(' ').includes(kind) && !field
    })
  }

  close() {
    if (!this.isOpen) return
    this.endSpacingPreview()
    this.panel.hidden = true
    this.isOpen = false
    const onClose = this.options?.onClose
    this.options = null
    onClose?.()
  }

  fill(appearance) {
    const fields = this.form.elements
    SPACING_SIDES.forEach((side) => {
      fields[side].value = this.position(appearance.spacing[side] ?? '')
    })
    this.form.querySelectorAll('[data-yw-spacing]').forEach((group) => {
      const values = this.sideRanges(group).map((range) => range.value)
      const same = values.every((value) => value === values[0])
      group.querySelector('[data-yw-spacing-range]').value = same
        ? values[0]
        : '0'
      this.link(group, same)
    })
    fields.amount.value = appearance.amount || '100'
    ;['background', 'text', 'align', ...Object.keys(SINGLE_LOOKS)].forEach(
      (name) => {
        const value = appearance[name] ?? ''
        const group = fields[name]
        if (group instanceof RadioNodeList) {
          group.forEach((radio) => {
            radio.checked = radio.value === value
          })
        } else {
          group.value = value
        }
      },
    )
    this.showSpacing()
    this.showAmount()
  }

  read() {
    const fields = this.form.elements
    const spacing = {}
    SPACING_SIDES.forEach((side) => {
      const step = this.step(fields[side].value)
      if (step) spacing[side] = step
    })

    return {
      spacing,
      background: fields.background.value,
      amount: fields.amount.value,
      text: fields.text.value,
      align: fields.align.value,
      ...Object.fromEntries(
        Object.keys(SINGLE_LOOKS).map((name) => [name, fields[name].value]),
      ),
    }
  }

  /** A slider position for a spacing step: 0 is automatic, then 0 to XL. */
  position(step) {
    return step === '' ? '0' : String(Number(step) + 1)
  }

  step(position) {
    return position === '0' ? '' : String(Number(position) - 1)
  }

  label(position) {
    const labels = JSON.parse(this.form.dataset.ywSpacingLabels || '{}')

    return labels[this.step(position)] ?? position
  }

  isSpacing(range) {
    return Boolean(range.closest('[data-yw-spacing]'))
  }

  sideRanges(group) {
    return [...group.querySelectorAll('[data-yw-spacing-sides] input')]
  }

  link(group, linked) {
    const button = group.querySelector('[data-yw-spacing-link]')
    button.setAttribute('aria-pressed', linked ? 'true' : 'false')
    button.title = linked
      ? button.dataset.titleLinked
      : button.dataset.titleUnlinked
    group.querySelector('[data-yw-spacing-all]').hidden = !linked
    group.querySelector('[data-yw-spacing-sides]').hidden = linked
  }

  spread(group, position) {
    this.sideRanges(group).forEach((range) => {
      range.value = position
    })
  }

  /** A spacing slider moved: show its step, and the block follows without an undo step until it is let go. */
  spacingInput(range) {
    if (range.type !== 'range' || !this.isSpacing(range)) return false
    if (range.hasAttribute('data-yw-spacing-range')) {
      this.spread(range.closest('[data-yw-spacing]'), range.value)
    }
    this.showSpacing()
    this.options?.onChange(this.read(), { transient: true })
    this.previewSpacing()

    return true
  }

  showSpacing() {
    this.form.querySelectorAll('[data-yw-spacing] input').forEach((range) => {
      const output = range.parentElement.querySelector(
        '[data-yw-spacing-output]',
      )
      if (output) output.textContent = this.label(range.value)
    })
  }

  previewSpacing() {
    this.previewing = true
    this.options?.onSpacingPreview?.(this.read())
  }

  endSpacingPreview() {
    if (!this.previewing) return
    this.previewing = false
    this.options?.onSpacingPreview?.(null)
  }

  showAmount() {
    const fields = this.form.elements
    fields.amount.disabled = !fields.background.value
    this.panel.querySelector('[data-yw-appearance-amount]').textContent =
      fields.amount.value
    this.showContrast()
  }

  /** Measure the text against its background on a hidden copy of the block, styled by the same classes. */
  showContrast() {
    const probe = this.panel.querySelector('[data-yw-appearance-probe]')
    probe.className = appearanceClasses(this.read()).join(' ')
    const style = getComputedStyle(probe)
    const ground =
      style.getPropertyValue('--yw-bg-mixed').trim() || 'var(--yw-surface)'
    const ratio = contrastRatio(style.color, this.resolved(ground))
    showContrastBadge(
      this.panel.querySelector('[data-yw-appearance-contrast]'),
      ratio,
    )
    this.panel.querySelector('[data-yw-appearance-contrast-note]').textContent =
      ratio === null ? '' : (CONTRAST_NOTES[contrastGrade(ratio)]?.() ?? '')
  }

  /** A colour written with the theme's variables, as this page computes it. */
  resolved(colour) {
    const probe = this.panel.querySelector('[data-yw-appearance-probe]')
    probe.style.setProperty('--yw-appearance-ground', colour)
    probe.style.outlineColor = 'var(--yw-appearance-ground)'
    const computed = getComputedStyle(probe).outlineColor
    probe.style.removeProperty('outline-color')

    return computed
  }

  report() {
    this.showAmount()
    this.options?.onChange(this.read())
    if (this.replaySoon) {
      this.replaySoon = false
      this.options?.onReplay?.()
    }
  }
}
