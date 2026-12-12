/** How a block looks, written as classes on the `{...}` line above it: spacing, background, text colour, alignment, corners, shadow and entrance animation. */

export const SPACING_SIDES = ['mt', 'mb', 'ml', 'mr', 'pt', 'pb', 'pl', 'pr']
export const SPACING_STEPS = ['0', '1', '2', '3', '4', '5']
export const BACKGROUNDS = [
  'primary',
  'secondary',
  'success',
  'info',
  'warning',
  'danger',
]
export const AMOUNTS = ['10', '20', '30', '40', '50', '60', '70', '80', '90']
export const TEXT_COLORS = ['light', 'dark', 'primary', 'secondary']
export const ALIGNMENTS = ['left', 'center', 'right', 'justify']
export const CORNERS = ['none', 'sm', 'lg']
export const SHADOWS = ['sm', 'lg']
export const ANIMATIONS = ['fade', 'up', 'left', 'right', 'zoom']

const PATTERNS = [
  [
    new RegExp(
      `^yw-(${SPACING_SIDES.join('|')})-(${SPACING_STEPS.join('|')})$`,
    ),
    (state, [, side, step]) => {
      state.spacing[side] = step
    },
  ],
  [
    new RegExp(`^yw-bg-(${BACKGROUNDS.join('|')})$`),
    (state, [, color]) => {
      state.background = color
    },
  ],
  [
    new RegExp(`^yw-bg-(${AMOUNTS.join('|')})$`),
    (state, [, amount]) => {
      state.amount = amount
    },
  ],
  [
    new RegExp(`^yw-text-(${TEXT_COLORS.join('|')})$`),
    (state, [, color]) => {
      state.text = color
    },
  ],
  [
    new RegExp(`^yw-text-(${ALIGNMENTS.join('|')})$`),
    (state, [, align]) => {
      state.align = align
    },
  ],
  [
    new RegExp(`^yw-rounded-(${CORNERS.join('|')})$`),
    (state, [, corners]) => {
      state.corners = corners
    },
  ],
  [
    new RegExp(`^yw-shadow-(${SHADOWS.join('|')})$`),
    (state, [, shadow]) => {
      state.shadow = shadow
    },
  ],
  [
    new RegExp(`^yw-anim-(${ANIMATIONS.join('|')})$`),
    (state, [, animation]) => {
      state.animation = animation
    },
  ],
]

/** An appearance with nothing set. */
export const emptyAppearance = () => ({
  spacing: {},
  background: '',
  amount: '',
  text: '',
  align: '',
  corners: '',
  shadow: '',
  animation: '',
})

/** The parts of a `{...}` line: `.class`, `#id` and `key=value` items, in order. */
function partsOf(line) {
  return (line ?? '')
    .trim()
    .replace(/^\{|\}$/g, '')
    .split(/\s+/)
    .filter(Boolean)
}

/** What the classes of this `{...}` line say about how its block looks. */
export function appearanceOfLine(line) {
  const state = emptyAppearance()
  partsOf(line)
    .filter((part) => part.startsWith('.'))
    .forEach((part) => {
      const name = part.slice(1)
      const found = PATTERNS.find(([pattern]) => pattern.test(name))
      if (found) found[1](state, found[0].exec(name))
    })

  return state
}

/** The classes this appearance is written with. */
export function appearanceClasses(appearance) {
  const classes = SPACING_SIDES.filter(
    (side) => appearance.spacing?.[side],
  ).map((side) => `yw-${side}-${appearance.spacing[side]}`)
  if (appearance.background) {
    classes.push(`yw-bg-${appearance.background}`)
    if (appearance.amount && appearance.amount !== '100')
      classes.push(`yw-bg-${appearance.amount}`)
  }
  if (appearance.text) classes.push(`yw-text-${appearance.text}`)
  if (appearance.align) classes.push(`yw-text-${appearance.align}`)
  if (appearance.corners) classes.push(`yw-rounded-${appearance.corners}`)
  if (appearance.shadow) classes.push(`yw-shadow-${appearance.shadow}`)
  if (appearance.animation) classes.push(`yw-anim-${appearance.animation}`)

  return classes
}

const isAppearanceClass = (name) =>
  PATTERNS.some(([pattern]) => pattern.test(name))

/** The `{...}` line with this appearance, keeping its width and anything else it says; null when nothing is left to write. */
export function withAppearance(line, appearance) {
  const others = partsOf(line).filter(
    (part) => !part.startsWith('.') || !isAppearanceClass(part.slice(1)),
  )
  const parts = [
    ...others,
    ...appearanceClasses(appearance).map((name) => `.${name}`),
  ]

  return parts.length ? `{${parts.join(' ')}}` : null
}

/** Whether this `{...}` line gives its block any appearance. */
export const hasAppearance = (line) =>
  appearanceClasses(appearanceOfLine(line)).length > 0
