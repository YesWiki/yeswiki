import { test, expect, Page } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'

/** Adding fields to a new form from the palette, by click or by drag. */

test.beforeEach(async () => {
  resetEnv()
})

const openDesigner = async (page: Page) => {
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?BazaR&view=formulaire&action=new')
  await expect(page.locator('.yw-fb__palette-grid')).toBeVisible()
}

const cards = (page: Page) => page.locator('.yw-fb__canvas > [data-fb-id]')

test('a palette field dragged above the title lands above it', async ({
  page,
}) => {
  await openDesigner(page)
  const from = (await page
    .locator('.yw-fb__palette-item[data-fb-type="textarea"]')
    .boundingBox())!
  const title = (await cards(page).first().boundingBox())!

  await page.mouse.move(from.x + 20, from.y + 20)
  await page.mouse.down()
  const steps = 20
  for (let i = 1; i <= steps; i++) {
    await page.mouse.move(
      from.x + 20 + ((title.x + 100 - from.x - 20) * i) / steps,
      from.y + 20 + ((title.y + 5 - from.y - 20) * i) / steps,
    )
    await page.waitForTimeout(25)
  }
  await page.waitForTimeout(100)
  await page.mouse.up()

  await expect(cards(page)).toHaveCount(2)
  await expect(cards(page).first()).toContainText('Texte long')
  await expect(page.locator('textarea[name="template"]')).toHaveValue(
    /bf_description[\s\S]*bf_titre/,
  )
})

test('a click on a palette field still adds it at the end', async ({
  page,
}) => {
  await openDesigner(page)
  await page.locator('.yw-fb__palette-item[data-fb-type="textarea"]').click()

  await expect(cards(page)).toHaveCount(2)
  await expect(cards(page).last()).toContainText('Texte long')
})
