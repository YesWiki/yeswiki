/** The brush rail: shows how the active block looks and reports each change, the editor writes it on the block's `{...}` line. */
import { claimRailSlot, registerRail } from './editor-rails.js'
import { SPACING_SIDES, appearanceOfLine } from './block-appearance.js'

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
    ;['background', 'text', 'align'].forEach((name) => {
      fields[name].value = appearance[name] ?? ''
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
    }
  }

  showAmount() {
    const fields = this.form.elements
    fields.amount.disabled = !fields.background.value
    this.panel.querySelector('[data-yw-appearance-amount]').textContent =
      fields.amount.value
  }

  report() {
    this.showAmount()
    this.options?.onChange(this.read())
  }
}
