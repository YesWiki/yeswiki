// Unit tests for javascripts/vditor-layout.js: where sized blocks and columns sit in the wysiwyg editor.

import { test } from 'node:test'
import assert from 'node:assert'

const {
  layoutBlocks,
  needsGrid,
  widthOfAttributeLine,
  columnSize,
  parameterOf,
  withParameter,
  withClass,
} = await import('../../javascripts/vditor-layout.js')

const text = { role: 'leaf' }
const attr = (width) => ({ role: 'attr', width })
const open = (name, size) => ({ role: 'leaf', name, size })
const close = (name) => ({ role: 'close', name: 'end', closes: name })

const rows = (blocks, options) =>
  layoutBlocks(blocks, () => 1, options).map((p) =>
    p ? [p.x, p.span, p.y] : null,
  )

test('width lines and column sizes are read off the tags', () => {
  assert.strictEqual(widthOfAttributeLine('{.yw-col-6}'), 6)
  assert.strictEqual(widthOfAttributeLine('{#ici .yw-col-4}'), 4)
  assert.strictEqual(widthOfAttributeLine('{.yw-col-5}'), null)
  assert.strictEqual(widthOfAttributeLine('{.autre}'), null)
  assert.strictEqual(columnSize('{{col size="8"}}'), 8)
  assert.strictEqual(columnSize('{{col}}'), 12)
})

test('a page without widths or columns keeps its usual flow', () => {
  assert.strictEqual(
    needsGrid([text, open('section'), text, close('section')]),
    false,
  )
  assert.strictEqual(needsGrid([attr(6), text]), true)
  assert.strictEqual(
    needsGrid([open('grid'), open('col', 6), close('col'), close('grid')]),
    true,
  )
  assert.strictEqual(needsGrid([open('col', 6), text]), false)
})

test('two halves sit side by side, and the width line itself is not placed', () => {
  assert.deepStrictEqual(rows([text, attr(6), text, attr(6), text, text]), [
    [0, 144, 0],
    null,
    [0, 72, 1],
    null,
    [72, 72, 1],
    [0, 144, 2],
  ])
})

test('columns stand side by side and blocks inside take a share of their column', () => {
  const blocks = [
    open('grid'),
    open('col', 8),
    attr(6),
    text,
    attr(6),
    text,
    close('col'),
    open('col', 4),
    text,
    close('col'),
    close('grid'),
  ]
  assert.deepStrictEqual(rows(blocks), [
    [0, 144, 0],
    [0, 96, 1],
    null,
    [0, 48, 2],
    null,
    [48, 48, 2],
    [0, 96, 3],
    [96, 48, 1],
    [96, 48, 2],
    [96, 48, 3],
    [0, 144, 4],
  ])
})

test('each column stacks on its own heights', () => {
  const blocks = [
    open('grid'),
    open('col', 6),
    text,
    text,
    close('col'),
    open('col', 6),
    text,
    close('col'),
    close('grid'),
  ]
  const heights = [10, 10, 100, 30, 10, 10, 20, 10, 10]
  const placed = layoutBlocks(blocks, (index) => heights[index])
  assert.strictEqual(
    placed[3].y,
    120,
    'second block of the left column sits under the first',
  )
  assert.strictEqual(
    placed[7].y,
    40,
    'the right column closes under its own short content',
  )
  assert.strictEqual(
    placed[8].y,
    160,
    'the group closes under its tallest column',
  )
})

test('a width that does not divide the column is rounded to the nearest track', () => {
  const blocks = [
    open('col', 8),
    attr(4),
    open('section'),
    attr(4),
    text,
    close('section'),
    close('col'),
  ]
  const placed = layoutBlocks(blocks, () => 1)
  assert.strictEqual(placed[0].span, 96)
  assert.strictEqual(placed[2].span, 32)
  assert.strictEqual(placed[4].span, 11)
})

test('on a phone everything takes the whole width, one block under the other', () => {
  assert.deepStrictEqual(
    rows(
      [
        open('grid'),
        open('col', 6),
        text,
        close('col'),
        open('col', 6),
        text,
        close('col'),
        close('grid'),
      ],
      { mobile: true },
    ),
    [
      [0, 144, 0],
      [0, 144, 1],
      [0, 144, 2],
      [0, 144, 3],
      [0, 144, 4],
      [0, 144, 5],
      [0, 144, 6],
      [0, 144, 7],
    ],
  )
})

const { moveDestination } = await import('../../javascripts/vditor-layout.js')

const page = [
  text, // 0
  attr(6), // 1
  text, // 2
  open('grid'), // 3
  open('col', 6), // 4
  text, // 5
  attr(6), // 6
  text, // 7
  close('col'), // 8
  open('col', 6), // 9
  text, // 10
  close('col'), // 11
  close('grid'), // 12
  text, // 13
]

test('a block moves past its neighbour, taking its width line with it', () => {
  assert.deepStrictEqual(moveDestination(page, 2, true), {
    from: 1,
    end: 2,
    to: 0,
  })
  assert.deepStrictEqual(moveDestination(page, 0, false), {
    from: 0,
    end: 0,
    to: 3,
  })
  assert.deepStrictEqual(moveDestination(page, 2, false), {
    from: 1,
    end: 2,
    to: 13,
  })
})

test('a block at the edge of a column moves into the next column', () => {
  assert.deepStrictEqual(moveDestination(page, 7, false), {
    from: 6,
    end: 7,
    to: 10,
  })
  assert.deepStrictEqual(moveDestination(page, 10, true), {
    from: 10,
    end: 10,
    to: 8,
  })
})

test('a block at the edge of the last column leaves the group of columns', () => {
  assert.deepStrictEqual(moveDestination(page, 10, false), {
    from: 10,
    end: 10,
    to: 13,
  })
  assert.deepStrictEqual(moveDestination(page, 5, true), {
    from: 5,
    end: 5,
    to: 3,
  })
})

test('a column swaps with its neighbour and goes no further', () => {
  assert.deepStrictEqual(moveDestination(page, 4, false), {
    from: 4,
    end: 8,
    to: 12,
  })
  assert.strictEqual(moveDestination(page, 4, true), null)
  assert.strictEqual(moveDestination(page, 9, false), null)
})

test('the first block of the page does not move up', () => {
  assert.strictEqual(moveDestination(page, 0, true), null)
  assert.strictEqual(moveDestination(page, 13, false), null)
})

const { withWidth, withColumnSize } =
  await import('../../javascripts/vditor-layout.js')

test('a width is written, changed or taken off, and other attributes stay', () => {
  assert.strictEqual(withWidth(null, 6), '{.yw-col-6}')
  assert.strictEqual(withWidth('{.yw-col-6}', 4), '{.yw-col-4}')
  assert.strictEqual(withWidth('{.yw-col-6}', 12), null)
  assert.strictEqual(withWidth('{#ici .yw-col-6}', 12), '{#ici}')
  assert.strictEqual(withWidth('{#ici}', 8), '{#ici .yw-col-8}')
})

test('a column tag is given the size asked for', () => {
  assert.strictEqual(withColumnSize('{{col size="6"}}', 4), '{{col size="4"}}')
  assert.strictEqual(withColumnSize('{{col}}', 3), '{{col size="3"}}')
  assert.strictEqual(
    withColumnSize('{{col size=8 class="x"}}', 9),
    '{{col size="9" class="x"}}',
  )
})

const { dropDestination } = await import('../../javascripts/vditor-layout.js')

test('a block dropped into another column lands there', () => {
  assert.deepStrictEqual(dropDestination(page, 0, 10), {
    from: 0,
    end: 0,
    to: 10,
  })
  assert.deepStrictEqual(dropDestination(page, 13, 8), {
    from: 13,
    end: 13,
    to: 8,
  })
})

test('a block is not dropped on itself, nor between two columns of a group', () => {
  assert.strictEqual(dropDestination(page, 2, 1), null)
  assert.strictEqual(dropDestination(page, 2, 3), null)
  assert.strictEqual(dropDestination(page, 0, 9), null)
  assert.strictEqual(dropDestination(page, 0, 12), null)
})

test('a column moves only among the columns of its own group', () => {
  assert.deepStrictEqual(dropDestination(page, 9, 4), {
    from: 9,
    end: 11,
    to: 4,
  })
  assert.strictEqual(dropDestination(page, 9, 0), null)
  assert.strictEqual(dropDestination(page, 9, 5), null)
})

test('a group of columns is not dropped inside a column', () => {
  const nested = [
    ...page,
    open('grid'),
    open('col', 12),
    text,
    close('col'),
    close('grid'),
  ]
  assert.strictEqual(dropDestination(nested, 14, 5), null)
  assert.deepStrictEqual(dropDestination(nested, 14, 0), {
    from: 14,
    end: 18,
    to: 0,
  })
})

test('a parameter is read, set, replaced and taken away', () => {
  const tag = '{{section bgcolor="red" minheight="50"}}'
  assert.strictEqual(parameterOf(tag, 'minheight'), '50')
  assert.strictEqual(parameterOf(tag, 'height'), '')
  assert.strictEqual(
    withParameter(tag, 'minheight', '480px'),
    '{{section bgcolor="red" minheight="480px"}}',
  )
  assert.strictEqual(
    withParameter('{{section}}', 'minheight', '100svh'),
    '{{section minheight="100svh"}}',
  )
  assert.strictEqual(
    withParameter(tag, 'minheight', ''),
    '{{section bgcolor="red"}}',
  )
})

test('a class is added once and taken out without touching the others', () => {
  assert.strictEqual(
    withClass('{{grid class="mine"}}', 'yw-row--equal', true),
    '{{grid class="mine yw-row--equal"}}',
  )
  assert.strictEqual(
    withClass('{{grid class="yw-row--equal"}}', 'yw-row--equal', true),
    '{{grid class="yw-row--equal"}}',
  )
  assert.strictEqual(
    withClass('{{grid class="yw-row--equal"}}', 'yw-row--equal', false),
    '{{grid}}',
  )
})

test('margins of stacked blocks merge, and a block put away takes no room', () => {
  const margins = [
    { top: [10, 0], bottom: [30, 0] },
    { top: [20, 0], bottom: [5, 0] },
    { top: [8, 0], bottom: [8, 0] },
  ]
  const heights = [140, 125, 116]
  const tops = (options) =>
    layoutBlocks([text, text, text], (index) => heights[index], options).map(
      (p) => p && p.y,
    )
  assert.deepStrictEqual(tops({}), [0, 140, 265])
  assert.deepStrictEqual(tops({ margins }), [0, 120, 240])
  assert.deepStrictEqual(tops({ margins, hidden: new Set([1]) }), [
    0,
    null,
    132,
  ])
})

test('margins of blocks side by side keep adding up, as in the grid of the page', () => {
  const margins = [0, 1, 2, 3].map(() => ({ top: [10], bottom: [10] }))
  const placed = layoutBlocks([attr(6), text, attr(6), text], () => 50, {
    margins,
  })
  assert.deepStrictEqual([placed[1].y, placed[3].y], [0, 0])
})
