/** PROTOTYPE -- swapping the wiki-syntax editor for the other one, mid-edit. */
const COOKIE = 'yw_editor'
const STASH = 'yw-editor-stash'
const FOCUS = 'yw-editor-focus'

/** Which editor the reader last asked for, if they have asked. */
export const preferredEditor = () =>
  document.cookie.match(new RegExp(`(?:^|;\\s*)${COOKIE}=([^;]*)`))?.[1] || ''

/**
 * Leave for the other editor, carrying what is written.
 *
 * @param textarea the field being edited -- its `name` is what the stash is keyed on, so
 *   a form with several editors on it puts each one's text back where it came from.
 */
export function switchEditorTo(name, textarea, focus = null) {
  const stash = readStash()
  stash[textarea.name] = textarea.value
  sessionStorage.setItem(STASH, JSON.stringify(stash))
  if (focus) {
    sessionStorage.setItem(FOCUS, JSON.stringify({ [textarea.name]: focus }))
  }
  document.cookie = `${COOKIE}=${name}; path=/; max-age=${60 * 60 * 24 * 365}; samesite=lax`
  document.dispatchEvent(new CustomEvent('yw:changes-carried'))
  window.location.replace(window.location.href.split('#')[0])
}

/** Put back what the other editor was holding, if this field is coming back from a switch. */
export function restoreStashedValue(textareaParam) {
  const textarea = textareaParam
  const stash = readStash()
  if (!Object.prototype.hasOwnProperty.call(stash, textarea.name)) return

  const changed = textarea.value !== stash[textarea.name]
  textarea.value = stash[textarea.name]
  if (changed) textarea.dispatchEvent(new Event('input', { bubbles: true }))
  delete stash[textarea.name]
  if (Object.keys(stash).length === 0) {
    sessionStorage.removeItem(STASH)
  } else {
    sessionStorage.setItem(STASH, JSON.stringify(stash))
  }
}

/** The stretch of text, `{ from, to }`, the other editor asked this field to open on; read once. */
export function takeStashedFocus(textarea) {
  try {
    const focus =
      JSON.parse(sessionStorage.getItem(FOCUS))?.[textarea.name] ?? null
    sessionStorage.removeItem(FOCUS)

    return focus
  } catch {
    return null
  }
}

function readStash() {
  try {
    return JSON.parse(sessionStorage.getItem(STASH)) || {}
  } catch {
    return {}
  }
}
