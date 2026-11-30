/** The whole page shown again in a phone-sized frame, where the theme's mobile media queries apply, with the edit form's content carried in and back. */
const FRAME_CLASS = 'yw-phone-view__frame'

/** The frame this page is shown in as a phone, or null when it is not. */
export function phoneHost() {
  try {
    return window.frameElement?.classList.contains(FRAME_CLASS)
      ? window.frameElement
      : null
  } catch {
    return null
  }
}

/** Open this page in a phone frame, editing `field` from its current value; `onClose` gets the value it ends with and whether saving was asked. */
export function openPhoneView(field, onClose) {
  const overlay = document.createElement('div')
  overlay.className = 'yw-phone-view'
  const frame = document.createElement('iframe')
  frame.className = FRAME_CLASS
  frame.title = _t('EDITOR_VIEW_MOBILE')
  frame.ywField = { name: field.name, value: field.value }
  frame.ywHostForm = field.form
  frame.src = location.href
  overlay.appendChild(frame)

  const close = ({ save = false } = {}) => {
    const value = frame.ywLeave?.() ?? null
    if (frame.ywGuestForm && field.form) {
      copyFormFields(frame.ywGuestForm, field.form)
    }
    overlay.remove()
    document.documentElement.classList.remove('yw-phone-viewing')
    document.removeEventListener('keydown', onKey)
    onClose(value, save)
  }
  const onKey = (event) => {
    if (event.key === 'Escape') close()
  }
  frame.ywClose = close
  overlay.addEventListener('click', (event) => {
    if (event.target === overlay) close()
  })
  document.addEventListener('keydown', onKey)

  document.documentElement.classList.add('yw-phone-viewing')
  document.body.appendChild(overlay)
}

/** Copy what one form holds into the same fields of another, tag chips included; the wysiwyg fields are left to their editors. */
export function copyFormFields(from, to) {
  for (const source of from.elements) {
    if (!source.name || ['file', 'submit', 'button'].includes(source.type))
      continue
    if (source.matches('textarea.vditor-wiki')) continue
    const targets = [...to.elements].filter(
      (target) => target.name === source.name && target.type === source.type,
    )
    const checkable = ['checkbox', 'radio'].includes(source.type)
    targets
      .filter((target) => !checkable || target.value === source.value)
      .forEach((target) => {
        const field = target
        if (
          checkable
            ? field.checked === source.checked
            : field.value === source.value
        )
          return
        if (checkable) field.checked = source.checked
        else field.value = source.value
        field.dispatchEvent(new Event('input', { bubbles: true }))
        field.dispatchEvent(new Event('change', { bubbles: true }))
      })
  }

  const tagWidgets = (form) =>
    new Map(
      [...form.querySelectorAll('[data-yw-tag-input]')].map((widget) => [
        widget.querySelector('[data-yw-tag-input-value]')?.name,
        widget,
      ]),
    )
  const sources = tagWidgets(from)
  tagWidgets(to).forEach((widget, name) => {
    const source = sources.get(name)
    if (!source) return
    widget
      .querySelectorAll('[data-yw-tag-input-chip]')
      .forEach((chip) => chip.remove())
    const search = widget.querySelector('[data-yw-tag-input-search]')
    source
      .querySelectorAll('[data-yw-tag-input-chip]')
      .forEach((chip) =>
        widget.insertBefore(
          widget.ownerDocument.importNode(chip, true),
          search,
        ),
      )
  })
}
