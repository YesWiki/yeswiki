// Unit tests for javascripts/vditor-active.js: where a component added from the palette lands.

import { test } from 'node:test'
import assert from 'node:assert'

const { pairRegions, enclosingRegions, insertionPoint, regionAbove } =
  await import('../../javascripts/vditor-active.js')

const roleOf = (tag) => {
  const end = /^\{\{end elem="(\w+)"\}\}$/.exec(tag)
  if (end) return { name: 'end', role: 'close', closes: end[1] }
  const name = /^\{\{(\w+)/.exec(tag)[1]

  return {
    name,
    role: ['grid', 'col', 'section'].includes(name) ? 'open' : 'leaf',
  }
}

const page = [
  null,
  '{{section}}',
  null,
  '{{end elem="section"}}',
  '{{grid}}',
  '{{col size="6"}}',
  null,
  '{{end elem="col"}}',
  '{{col size="6"}}',
  '{{button}}',
  '{{end elem="col"}}',
  '{{end elem="grid"}}',
  null,
]

const regions = pairRegions(page, roleOf)
const named = (name, from) =>
  regions.find((region) => region.name === name && region.from === from)

test('regions pair a col with its own end, not the grid', () => {
  assert.deepStrictEqual(
    regions.map((region) => [region.name, region.from, region.to]),
    [
      ['section', 1, 3],
      ['grid', 4, 11],
      ['col', 5, 7],
      ['col', 8, 10],
    ],
  )
  assert.strictEqual(named('col', 5).nested, true)
  assert.strictEqual(named('grid', 4).nested, false)
})

test('a block holds its wrappers outermost first', () => {
  assert.deepStrictEqual(
    enclosingRegions(regions, 9).map((region) => region.name),
    ['grid', 'col'],
  )
})

test('nothing active inserts at the end', () => {
  assert.strictEqual(insertionPoint(regions, null), null)
})

test('a text block or a plain component takes the new block just below', () => {
  assert.deepStrictEqual(insertionPoint(regions, { index: 0 }), { after: 0 })
  assert.deepStrictEqual(insertionPoint(regions, { index: 9 }), { after: 9 })
})

test('a column or a section takes the new block inside, at its end', () => {
  assert.deepStrictEqual(insertionPoint(regions, { region: named('col', 5) }), {
    before: 7,
  })
  assert.deepStrictEqual(insertionPoint(regions, { index: 1 }), { before: 3 })
  assert.deepStrictEqual(insertionPoint(regions, { index: 3 }), { before: 3 })
})

test('a group of columns takes the new block after it', () => {
  assert.deepStrictEqual(
    insertionPoint(regions, { region: named('grid', 4) }),
    { after: 11 },
  )
  assert.deepStrictEqual(insertionPoint(regions, { index: 4 }), { after: 11 })
})

test('Escape climbs from a block to its column, then the grid, then the page', () => {
  assert.strictEqual(regionAbove(regions, { index: 9 }), named('col', 8))
  assert.strictEqual(
    regionAbove(regions, { region: named('col', 8) }),
    named('grid', 4),
  )
  assert.strictEqual(regionAbove(regions, { region: named('grid', 4) }), null)
  assert.strictEqual(regionAbove(regions, { index: 0 }), null)
})

test('Escape on a wrapper chip climbs past the wrapper it bounds', () => {
  assert.strictEqual(regionAbove(regions, { index: 5 }), named('grid', 4))
  assert.strictEqual(regionAbove(regions, { index: 2 }), named('section', 1))
})
