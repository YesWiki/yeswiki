import { expect, Page, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { editorText, openEditorWith, saveEditor } from '../helpers/editor'
import { clickText, surface, toolbarButton } from '../helpers/wysiwyg'

/** The undo and redo buttons of the wysiwyg editor, on blocks moved with the mouse. */

const SECTION =
  '{{section bgcolor="var(--yw-primary)"}}\n\ndedans\n\n{{end elem="section"}}'
const BEFORE = `premier\n\n${SECTION}\n\nsecond\n\ntroisieme`

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, BEFORE)
})

const boxOf = async (page: Page, text: string) =>
  (await surface(page).locator('p', { hasText: text }).first().boundingBox())!

const dragActiveTo = async (page: Page, x: number, y: number) => {
  const handle = page.locator('.yw-layout-bar__handle')
  await expect(handle).toBeVisible()
  const from = (await handle.boundingBox())!
  await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2)
  await page.mouse.down()
  await page.mouse.move(x, y, { steps: 10 })
  await page.mouse.up()
}

const expectText = (page: Page, text: string) =>
  expect.poll(async () => (await editorText(page)).trim()).toBe(text)

const undoThenRedo = async (page: Page, after: string) => {
  const undo = toolbarButton(page, 'undo')
  const redo = toolbarButton(page, 'redo')
  await expect(undo).not.toHaveClass(/vditor-menu--disabled/)
  await expect(redo).toHaveClass(/vditor-menu--disabled/)

  await undo.click()
  await expectText(page, BEFORE)

  await redo.click()
  await expectText(page, after)
  await expect(redo).toHaveClass(/vditor-menu--disabled/)
}

test('a section moved with the mouse goes back, and forth again', async ({
  page,
}) => {
  await clickText(page, 'dedans')
  await page.keyboard.press('Escape')
  await expect(page.locator('.yw-active-frame--active')).toBeVisible()
  const last = await boxOf(page, 'troisieme')
  await dragActiveTo(page, last.x + 300, last.y + last.height - 2)

  const after = `premier\n\nsecond\n\ntroisieme\n\n${SECTION}`
  await expectText(page, after)
  await undoThenRedo(page, after)
})

test('a block dropped beside another leaves its column, and comes back to it', async ({
  page,
}) => {
  await clickText(page, 'premier')
  const second = await boxOf(page, 'second')
  await dragActiveTo(
    page,
    second.x + second.width - 8,
    second.y + second.height / 2,
  )

  await expect.poll(() => editorText(page)).toContain('{{grid}}')
  await undoThenRedo(page, (await editorText(page)).trim())
})

test('what was typed just before a move is a step of its own', async ({
  page,
}) => {
  await clickText(page, 'troisieme')
  await page.keyboard.press('End')
  await page.keyboard.type(' tape')
  await clickText(page, 'premier')
  const last = await boxOf(page, 'troisieme')
  await dragActiveTo(page, last.x + 300, last.y + last.height - 2)
  await expectText(page, `${SECTION}\n\nsecond\n\ntroisieme tape\n\npremier`)

  await toolbarButton(page, 'undo').click()
  await expectText(page, `${BEFORE} tape`)
  await toolbarButton(page, 'undo').click()
  await expectText(page, BEFORE)
})

test('a page just opened has nothing to undo, and an undone move keeps the previews dressed', async ({
  page,
}) => {
  await openEditorWith(
    page,
    'premier\n\n{{button link="BacASable" text="Bouton"}}\n\ndernier',
  )
  await saveEditor(page)
  await page.goto('/?PagePrincipale/edit')
  const frame = page.locator('.vditor-wysiwyg .yw-component__frame')
  const dressed = () =>
    frame.evaluate((element: HTMLIFrameElement) => {
      const body = element.contentDocument?.body
      return [
        element.style.height !== '',
        body && getComputedStyle(body).backgroundColor,
      ]
    })
  await expect.poll(dressed).toEqual([true, 'rgba(0, 0, 0, 0)'])
  await expect(toolbarButton(page, 'undo')).toHaveClass(/vditor-menu--disabled/)

  await clickText(page, 'premier')
  const last = await boxOf(page, 'dernier')
  await dragActiveTo(page, last.x + 300, last.y + last.height - 2)
  await expect.poll(() => editorText(page)).toMatch(/dernier\s+premier\s*$/)
  await toolbarButton(page, 'undo').click()
  await expect.poll(() => editorText(page)).toMatch(/^premier[^]*dernier\s*$/)
  await expect(toolbarButton(page, 'undo')).toHaveClass(/vditor-menu--disabled/)
  await expect.poll(dressed).toEqual([true, 'rgba(0, 0, 0, 0)'])
})
