import { expect, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { editorText, openEditorWith } from '../helpers/editor'
import { surface } from '../helpers/wysiwyg'

/** A panel in the wysiwyg shows its heading, and its title can be changed from the rail. */

const PANEL = [
  'avant',
  '',
  '{{panel title="Mon titre" class="panel-primary"}}',
  '',
  'dedans',
  '',
  '{{end elem="panel"}}',
  '',
  'après',
].join('\n')

const title = (page) => page.locator('.yw-wrapper-layer .yw-panel__title')

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, PANEL)
})

test('the panel title shows above what the panel holds', async ({ page }) => {
  await expect(title(page)).toHaveText('Mon titre')

  const inside = surface(page).locator('p', { hasText: 'dedans' })
  await expect
    .poll(async () => {
      const heading = (await title(page).boundingBox())!
      const text = (await inside.boundingBox())!
      return heading.y + heading.height <= text.y
    })
    .toBe(true)
})

test('a title changed in the rail shows on the panel and keeps its colour', async ({
  page,
}) => {
  await surface(page).locator('p', { hasText: 'dedans' }).click()
  await page.locator('.yw-active-frame__label', { hasText: 'Encadré' }).click()
  await page.locator('button.yw-layout-bar__label').click()
  const field = page.locator('#actions-builder-panel input[value="Mon titre"]')
  await expect(field).toBeVisible()

  await field.selectText()
  await field.pressSequentially('Nouveau titre', { delay: 20 })

  await expect(title(page)).toHaveText('Nouveau titre')
  await expect
    .poll(() => editorText(page))
    .toContain('{{panel class="panel-primary" title="Nouveau titre"}}')
})

test('a click on the panel title edits it in place', async ({ page }) => {
  await title(page).click({ force: true })
  const field = page.locator('.yw-panel-title-edit')
  await expect(field).toBeFocused()
  await expect(field).toHaveValue('Mon titre')

  await page.keyboard.type('Titre "direct"')
  await page.keyboard.press('Enter')

  await expect(field).toHaveCount(0)
  await expect(title(page)).toHaveText('Titre "direct"')
  await expect
    .poll(() => editorText(page))
    .toContain(
      '{{panel title="Titre &quot;direct&quot;" class="panel-primary"}}',
    )
  await expect(page.locator('#actions-builder-panel')).toBeHidden()
})

test('Escape leaves the panel title as it was', async ({ page }) => {
  await title(page).click({ force: true })
  await page.keyboard.type('Oublié')
  await page.keyboard.press('Escape')

  await expect(page.locator('.yw-panel-title-edit')).toHaveCount(0)
  await expect(title(page)).toHaveText('Mon titre')
  expect(await editorText(page)).toContain('title="Mon titre"')
})
