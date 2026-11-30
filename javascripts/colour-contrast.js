// WCAG contrast between two CSS colours, and which ink reads best on a fill, as PresetService::inkOn() does in PHP (end-users 09).
let probe = null
let pixel = null

/** The red, green and blue of any CSS colour, as the browser resolves it, or null. */
export function rgbOf(value) {
  if (!probe) {
    probe = document.createElement('span')
    probe.setAttribute('aria-hidden', 'true')
    probe.style.display = 'none'
    document.body.appendChild(probe)
  }
  probe.style.color = ''
  probe.style.color = String(value ?? '').trim()
  if (probe.style.color === '') return null
  const computed = getComputedStyle(probe).color
  if (/^rgba?\(/.test(computed)) {
    const parts = computed.match(/[\d.]+/g)
    return parts && parts.length >= 3 ? parts.slice(0, 3).map(Number) : null
  }
  return rgbThroughCanvas(computed)
}

/** A colour the browser computes outside sRGB syntax, oklch for one, painted on a pixel and read back. */
function rgbThroughCanvas(colour) {
  if (!pixel) {
    const canvas = document.createElement('canvas')
    canvas.width = 1
    canvas.height = 1
    pixel = canvas.getContext('2d', { willReadFrequently: true })
  }
  if (!pixel) return null
  pixel.clearRect(0, 0, 1, 1)
  pixel.fillStyle = '#000'
  pixel.fillStyle = colour
  pixel.fillRect(0, 0, 1, 1)
  const [r, g, b] = pixel.getImageData(0, 0, 1, 1).data
  return [r, g, b]
}

/** WCAG 2.1 relative luminance: sRGB linearised, then weighted. */
function luminance([r, g, b]) {
  const channel = (value) => {
    const v = value / 255
    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4
  }
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b)
}

/** The WCAG ratio between two colours: 1 (identical) to 21 (black on white), null when one does not resolve. */
export function contrastRatio(a, b) {
  const first = rgbOf(a)
  const second = rgbOf(b)
  if (!first || !second) return null
  const light = Math.max(luminance(first), luminance(second))
  const dark = Math.min(luminance(first), luminance(second))
  return (light + 0.05) / (dark + 0.05)
}

/** Whichever of the theme's two inks contrasts more with that fill, null when there is no fill. */
export function inkOn(fill) {
  if (!fill) return null
  const root = getComputedStyle(document.documentElement)
  const onLight = root.getPropertyValue('--yw-ink-on-light').trim() || '#000000'
  const onDark = root.getPropertyValue('--yw-ink-on-dark').trim() || '#ffffff'
  return (contrastRatio(fill, onLight) ?? 0) >=
    (contrastRatio(fill, onDark) ?? 0)
    ? onLight
    : onDark
}

/** The WCAG 2.1 grade a contrast ratio earns: AAA, AA, AA-large (headings only) or fail. */
export function contrastGrade(ratio) {
  if (ratio >= 7) return 'AAA'
  if (ratio >= 4.5) return 'AA'
  if (ratio >= 3) return 'AA-large'
  return 'fail'
}

/** Write a ratio and its grade on a badge, or empty it when there is no ratio. */
export function showContrastBadge(badge, ratio) {
  if (ratio === null || ratio === undefined) {
    badge.textContent = ''
    badge.removeAttribute('data-grade')
    return
  }
  const grade = contrastGrade(ratio)
  badge.textContent = `${ratio.toFixed(1)} ${grade === 'fail' ? '✕' : grade}`
  badge.dataset.grade = grade
}
