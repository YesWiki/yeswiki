/** The brush rail: shows how the active block looks and reports each change, the editor writes it on the block's `{...}` line. */
import { claimRailSlot, registerRail } from './editor-rails.js'
import {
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
    this.form.addEventListener('input', () => this.showAmount())
    this.form.addEventListener('change', () => this.report())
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
    this.fill(appearanceOfLine(options.line))
    this.panel.querySelector('[data-yw-appearance-section]').hidden =
      !options.onSection
    this.panel.hidden = false
    this.isOpen = true
  }

  close() {
    if (!this.isOpen) return
    this.panel.hidden = true
    this.isOpen = false
    const onClose = this.options?.onClose
    this.options = null
    onClose?.()
  }

  fill(appearance) {
    const fields = this.form.elements
    SPACING_SIDES.forEach((side) => {
      fields[side].value = appearance.spacing[side] ?? ''
    })
    fields.amount.value = appearance.amount || '100'
    ;['background', 'text', 'align', 'corners'].forEach((name) => {
      const value = appearance[name] ?? ''
      const group = fields[name]
      if (group instanceof RadioNodeList) {
        group.forEach((radio) => {
          radio.checked = radio.value === value
        })
      } else {
        group.value = value
      }
    })
    this.showAmount()
  }

  read() {
    const fields = this.form.elements
    const spacing = {}
    SPACING_SIDES.forEach((side) => {
      if (fields[side].value) spacing[side] = fields[side].value
    })

    return {
      spacing,
      background: fields.background.value,
      amount: fields.amount.value,
      text: fields.text.value,
      align: fields.align.value,
      corners: fields.corners.value,
    }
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
  }
}
