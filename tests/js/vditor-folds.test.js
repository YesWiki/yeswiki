// Unit tests for javascripts/vditor-folds.js: what closed panels and tabs not on show put away.

import { test } from 'node:test'
import assert from 'node:assert'

const { foldedIndexes, isLastPanel, reveal, setFold } =
  await import('../../javascripts/vditor-folds.js')

const region = (name, tag, from, to) => ({ name, tag, from, to, block: {} })
const folded = (regions) => [...foldedIndexes(regions)].sort((a, b) => a - b)

test('an accordion opens on its first panel, unless a panel says otherwise', () => {
  const regions = [
    region('accordion', '{{accordion}}', 0, 10),
    region('panel', '{{panel title="a"}}', 1, 3),
    region('panel', '{{panel title="b"}}', 4, 6),
    region('panel', '{{panel title="c" type="collapsible"}}', 7, 9),
  ]
  assert.deepStrictEqual(folded(regions), [5])
  assert.strictEqual(isLastPanel(regions, regions[1]), false)
  assert.strictEqual(isLastPanel(regions, regions[3]), true)
  setFold({ region: regions[1], state: false })
  assert.deepStrictEqual(folded(regions), [2, 5])
  assert.strictEqual(reveal(regions, 5), true)
  assert.strictEqual(reveal(regions, 5), false)
  assert.deepStrictEqual(folded(regions), [2])
})

test('a panel on its own closes only when it is written to', () => {
  assert.deepStrictEqual(
    folded([region('panel', '{{panel title="a"}}', 0, 2)]),
    [],
  )
  assert.deepStrictEqual(
    folded([region('panel', '{{panel title="a" type="collapsed"}}', 0, 2)]),
    [1],
  )
})

test('only the chosen tab shows, whole, and a block in another one brings it up', () => {
  const regions = [
    region('tabs', '{{tabs titles="a, b" selectedtab="2"}}', 0, 7),
    region('tab', '{{tab}}', 1, 3),
    region('tab', '{{tab}}', 4, 6),
  ]
  assert.deepStrictEqual(folded(regions), [1, 2, 3])
  reveal(regions, 2)
  assert.deepStrictEqual(folded(regions), [4, 5, 6])
})
