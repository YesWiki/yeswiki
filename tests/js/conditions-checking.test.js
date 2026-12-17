// Unit tests for javascripts/inputs/conditions-checking.js: which conditions show a block, and that a condition is never run as code.

import { test } from 'node:test'
import assert from 'node:assert'
import vm from 'node:vm'
import { readFileSync } from 'node:fs'

const source = readFileSync(
  new URL('../../javascripts/inputs/conditions-checking.js', import.meta.url),
  'utf8',
)

const fieldValues = { color: 'red', tags: ['a', 'b'], empty: [], num: ['3'] }

function loadConditionsChecking() {
  const context = {
    blocks: [],
    document: {
      querySelectorAll: (selector) =>
        selector.includes('conditionschecking') ? context.blocks : [],
      addEventListener() {},
    },
    ywInit: (init) => {
      context.reload = init
      init()
    },
    window: { dispatchEvent() {} },
    Event: class {},
    WeakMap,
    console: { warn() {} },
    injected: false,
  }
  vm.createContext(context)
  vm.runInContext(
    `${source}\n;globalThis.ConditionsChecking = ConditionsChecking`,
    context,
  )
  const checker = context.ConditionsChecking
  checker.fieldNamesCache = {
    color: { isArray: false },
    tags: { isArray: true },
    empty: { isArray: true },
    num: { isArray: true },
  }
  checker.registerFieldName = () => {}
  checker.getFieldNameValues = (name) =>
    Array.isArray(fieldValues[name])
      ? [...fieldValues[name]]
      : fieldValues[name]
  checker.setDefaultChildren = () => {}
  checker.emptyChildren = () => {}
  return { checker, context }
}

function shows(condition) {
  const { checker } = loadConditionsChecking()
  const node = {
    dataset: { conditionschecking: condition },
    style: { display: '' },
    offsetParent: null,
  }
  checker.parseCondition(node)
  checker.resolveCondition(checker.conditionsCache.length - 1)
  return node.style.display !== 'none'
}

test('a single comparison shows the block when it holds', () => {
  assert.strictEqual(shows('color == red'), true)
  assert.strictEqual(shows('color == blue'), false)
  assert.strictEqual(shows('color != red'), false)
  assert.strictEqual(shows('tags in a'), true)
  assert.strictEqual(shows('tags in z'), false)
  assert.strictEqual(shows('empty is empty'), true)
  assert.strictEqual(shows('tags is not empty'), true)
  assert.strictEqual(shows('tags|length == 2'), true)
  assert.strictEqual(shows('tags|length > 5'), false)
})

test('and binds tighter than or, and not and parentheses group', () => {
  assert.strictEqual(shows('color == red and tags in a'), true)
  assert.strictEqual(shows('color == blue or tags in a'), true)
  assert.strictEqual(shows('false or color == red'), true)
  assert.strictEqual(shows('not (color == red)'), false)
  assert.strictEqual(
    shows('!(color == blue) and (tags in z or num in 3)'),
    true,
  )
  assert.strictEqual(
    shows('color == red and (tags|length >= 2 or empty is not empty)'),
    true,
  )
})

test('a condition with unbalanced parentheses hides the block', () => {
  assert.strictEqual(shows('(color == red'), false)
  assert.strictEqual(shows('color == red)'), false)
})

test('a quote in a compared value is not run as code', () => {
  const { checker, context } = loadConditionsChecking()
  const node = {
    dataset: { conditionschecking: 'color == x",injected=true,"' },
    style: { display: '' },
    offsetParent: null,
  }
  checker.parseCondition(node)
  checker.resolveCondition(0)
  assert.strictEqual(context.injected, false)
  assert.strictEqual(node.style.display, 'none')
})

test('a form that joins the page later has its conditions read too', () => {
  const { checker, context } = loadConditionsChecking()
  checker.registerFieldName = (name) => {
    checker.fieldNamesCache[name] = { isArray: false, conditionIds: [] }
  }
  const block = (condition) => ({
    dataset: { conditionschecking: condition },
    style: { display: 'none' },
    offsetParent: null,
  })

  const first = block('color == red')
  context.blocks = [first]
  context.reload()
  assert.strictEqual(first.style.display, '')

  const second = block('color == red')
  const hidden = block('color == blue')
  context.blocks = [second, hidden]
  context.reload()
  assert.strictEqual(second.style.display, '')
  assert.strictEqual(hidden.style.display, 'none')
  assert.strictEqual(checker.conditionsCache.length, 2)

  second.style.display = 'changed by the person'
  context.reload()
  assert.strictEqual(second.style.display, 'changed by the person')
})
