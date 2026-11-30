// Unit tests for the width lines in javascripts/vditor-components.js: they cross Vditor stuck to their block.

import { test } from 'node:test'
import assert from 'node:assert'

const {
  fenceComponents,
  unfenceComponents,
  isComponentLine,
  dropOrphanWidthLines,
} = await import('../../javascripts/vditor-components.js')

test('a width line travels as a component, so Vditor leaves it alone', () => {
  assert.strictEqual(isComponentLine('{.yw-col-6}'), true)
  assert.strictEqual(isComponentLine('{#ici .yw-col-4}'), true)
  assert.strictEqual(isComponentLine('{ pas une ligne }'), false)
})

test('a width line comes back right above its block, with no blank line between', () => {
  const page =
    'Avant\n\n{.yw-col-6}\nGauche\n\n{.yw-col-6}\n{{button text="ok"}}\n\nAprès'
  const fenced = fenceComponents(page)
  assert.match(fenced, /```yeswiki-component-below\n\{\.yw-col-6\}\n```/)
  const fromLute = fenced.replace(/```\n(?!\n)/g, '```\n\n')
  assert.strictEqual(unfenceComponents(fromLute), page)
})

test('a width line left with nothing to size is dropped, but not one inside a code fence', () => {
  assert.strictEqual(
    dropOrphanWidthLines(
      '{{col size="6"}}\nTexte\n\n{.yw-col-6}\n{{end elem="col"}}',
    ),
    '{{col size="6"}}\nTexte\n\n{{end elem="col"}}',
  )
  assert.strictEqual(dropOrphanWidthLines('A\n\n{.yw-col-6}\n\nB'), 'A\n\n\nB')
  assert.strictEqual(dropOrphanWidthLines('A\n\n{.yw-col-6}'), 'A\n')
  const fenced = '```\n{.yw-col-6}\n```'
  assert.strictEqual(dropOrphanWidthLines(fenced), fenced)
  const kept = '{.yw-col-6}\nTexte'
  assert.strictEqual(dropOrphanWidthLines(kept), kept)
})
