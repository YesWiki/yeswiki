import { expect, Page, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { editorText, openEditorWith } from '../helpers/editor'
import { clickText, components, surface } from '../helpers/wysiwyg'

/** A component that opens the page still leaves room to write above it. */

const FORM = '{{bazar id="1" vue="saisir"}}'

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
})

const openWithFormFirst = async (page: Page) => {
  await openEditorWith(page, `${FORM}\n\ndessous`)
  await expect(components(page)).toHaveCount(1)
}

/** Where the widgets sit once their frames have stopped resizing. */
const settledBoxes = async (page: Page) => {
  let last = ''
  await expect
    .poll(async () => {
      const boxes = JSON.stringify(
        await components(page).evaluateAll((all) =>
          all.map((widget) => widget.getBoundingClientRect().toJSON()),
        ),
      )
      const settled = boxes === last
      last = boxes
      return settled
    })
    .toBe(true)

  return JSON.parse(last) as DOMRect[]
}

const textAbove = async (page: Page) => {
  await page.keyboard.type('au-dessus')
  await expect
    .poll(() => editorText(page))
    .toMatch(/au-dessus\s+\{\{bazar id="1" vue="saisir"\}\}\s+dessous/)
}

test('the up arrow from the text under it opens a line above the form', async ({
  page,
}) => {
  await openWithFormFirst(page)
  await clickText(page, 'dessous')
  await page.keyboard.press('Home')
  await page.keyboard.press('ArrowUp')

  await textAbove(page)
})

test('the up arrow on a picked form opens a line above it', async ({
  page,
}) => {
  await openWithFormFirst(page)
  await components(page).first().click()
  await page.keyboard.press('ArrowUp')

  await textAbove(page)
})

test('a click over the form puts the caret on a line above it', async ({
  page,
}) => {
  await openWithFormFirst(page)
  const [top] = await settledBoxes(page)
  const editor = (await surface(page).boundingBox())!
  await page.mouse.click(top.x + 40, (editor.y + top.y) / 2)

  await textAbove(page)
})

test('a click between two stacked components opens a line between them', async ({
  page,
}) => {
  await openEditorWith(page, `${FORM}\n\n{{button text="ok"}}\n\ndessous`)
  await expect(components(page)).toHaveCount(2)
  await settledBoxes(page)
  await components(page).nth(1).scrollIntoViewIfNeeded()
  const [upper, lower] = await settledBoxes(page)
  await page.mouse.click(lower.x + 40, (upper.bottom + lower.top) / 2)

  await page.keyboard.type('entre')
  await expect
    .poll(() => editorText(page))
    .toMatch(/vue="saisir"\}\}\s+entre\s+\{\{button/)
})
