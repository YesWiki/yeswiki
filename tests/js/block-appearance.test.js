// Unit tests for javascripts/block-appearance.js: the classes a block's look is written with.

import { test } from 'node:test'
import assert from 'node:assert'

const { appearanceOfLine, withAppearance, emptyAppearance, hasAppearance } =
  await import('../../javascripts/block-appearance.js')

test('a line is read back into spacing, background, text colour and alignment', () => {
  const state = appearanceOfLine(
    '{.yw-col-6 .yw-mt-3 .yw-pl-1 .yw-bg-primary .yw-bg-20 .yw-text-light .yw-text-center}',
  )
  assert.deepStrictEqual(state, {
    ...emptyAppearance(),
    spacing: { mt: '3', pl: '1' },
    background: 'primary',
    amount: '20',
    text: 'light',
    align: 'center',
  })
})

test('corners are read back and written after the alignment', () => {
  assert.strictEqual(appearanceOfLine('{.yw-rounded-lg}').corners, 'lg')
  assert.strictEqual(
    withAppearance('{.yw-col-6}', {
      ...emptyAppearance(),
      align: 'center',
      corners: 'none',
    }),
    '{.yw-col-6 .yw-text-center .yw-rounded-none}',
  )
})

test('shadow and entrance animation are read back and written last', () => {
  const state = appearanceOfLine('{.yw-shadow-lg .yw-anim-up}')
  assert.strictEqual(state.shadow, 'lg')
  assert.strictEqual(state.animation, 'up')
  assert.strictEqual(
    withAppearance('{.yw-col-6}', {
      ...emptyAppearance(),
      corners: 'sm',
      shadow: 'sm',
      animation: 'zoom',
    }),
    '{.yw-col-6 .yw-rounded-sm .yw-shadow-sm .yw-anim-zoom}',
  )
  assert.strictEqual(hasAppearance('{.yw-anim-fade}'), true)
})

test('writing an appearance keeps the width, ids and unknown classes', () => {
  const appearance = {
    ...emptyAppearance(),
    spacing: { pb: '2' },
    background: 'danger',
    amount: '100',
  }
  assert.strictEqual(
    withAppearance('{#top .yw-col-4 .mine .yw-mt-5 .yw-bg-info}', appearance),
    '{#top .yw-col-4 .mine .yw-pb-2 .yw-bg-danger}',
  )
})

test('an amount without a background is not written', () => {
  assert.strictEqual(
    withAppearance(null, { ...emptyAppearance(), amount: '40' }),
    null,
  )
})

test('clearing everything leaves the width alone, or nothing at all', () => {
  assert.strictEqual(
    withAppearance('{.yw-col-6 .yw-text-right}', emptyAppearance()),
    '{.yw-col-6}',
  )
  assert.strictEqual(
    withAppearance('{.yw-text-right}', emptyAppearance()),
    null,
  )
})

test('only appearance classes count as an appearance', () => {
  assert.strictEqual(hasAppearance('{.yw-col-6 .mine}'), false)
  assert.strictEqual(hasAppearance('{.yw-col-6 .yw-mr-0}'), true)
})

test('every single look is read back, written, and has its rule in the stylesheet', async () => {
  const { SINGLE_LOOKS } = await import('../../javascripts/block-appearance.js')
  const { readFileSync } = await import('node:fs')
  const css = readFileSync(
    new URL('../../styles/yw-core.css', import.meta.url),
    'utf8',
  )
  for (const [name, { prefix, values }] of Object.entries(SINGLE_LOOKS)) {
    for (const value of values) {
      const line = `{.yw-${prefix}-${value}}`
      assert.strictEqual(appearanceOfLine(line)[name], value)
      assert.strictEqual(
        withAppearance(null, { ...emptyAppearance(), [name]: value }),
        line,
      )
      assert.ok(css.includes(`.yw-${prefix}-${value}`), line)
    }
  }
})
