import { expect, test } from '@playwright/test'
import { createEntry } from '../helpers/bazar'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'

/** A source is added by its address, looked at before it is imported, then followed on its card. The wiki reads itself: it may reach no other local address. */

const home = (process.env.YESWIKI_BASE_URL ?? 'http://localhost/').replace(
  /\?.*$/,
  '',
)

test.beforeEach(async ({ page }) => {
  resetEnv({ workers: 2 })
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?admin/imports')
  await expect(page).toHaveURL(/dashboard\/sources/)
})

test('an address leads to a preview, then to an import followed on its card', async ({
  page,
}) => {
  await createEntry(page, 4, {
    bf_titre: 'Framasoft',
    bf_url: 'https://framasoft.org',
    bf_type: '3',
  })
  await page.goto('/?dashboard/sources')
  await page.locator('#source-address').fill(home)
  await page.getByRole('button', { name: 'Continuer' }).click()
  await page.locator('.yw-source__offers a', { hasText: 'Ressources' }).click()

  await expect(page.locator('#source-name')).toHaveValue('Ressources')
  await expect(page.locator('#source-preview li').first()).toBeVisible()

  await page.locator('#source-name').fill('Ressources copiées')
  await page.getByRole('button', { name: 'Importer', exact: true }).click()

  const card = page.locator('.yw-source', { hasText: 'Ressources copiées' })
  await expect(card).toHaveAttribute('data-state', 'done', { timeout: 30000 })
  await expect(card).toContainText(/[1-9]\d* importé/)

  await card.getByRole('link', { name: 'Modifier' }).click()
  await expect(page.locator('#source-every')).toHaveValue('1440')
  await expect(
    page.locator('select[name="fieldsMapping[bf_titre]"]'),
  ).toHaveValue('bf_titre')
})

test('a feed is recognised, and a source that fails says why', async ({
  page,
}) => {
  await page.locator('#source-address').fill(`${home}?api/entries/rss`)
  await page.getByRole('button', { name: 'Continuer' }).click()
  await page
    .locator('article', { hasText: 'Flux RSS' })
    .locator('.yw-source__offers a')
    .first()
    .click()
  await expect(page.locator('#source-preview li').first()).toBeVisible()

  await page.locator('#source-name').fill('Flux coupé')
  await page.locator('#source-url').fill('http://127.0.0.1:1/feed')
  await page.getByRole('button', { name: 'Importer', exact: true }).click()

  const card = page.locator('.yw-source', { hasText: 'Flux coupé' })
  await expect(card).toHaveAttribute('data-state', 'failed', { timeout: 30000 })
  await expect(card.getByRole('status')).toContainText('127.0.0.1:1')

  await card.getByRole('button', { name: 'Supprimer' }).click()
  await page.locator('dialog[open] [data-yw-dialog-confirm]').click()
  await expect(card).toHaveCount(0)
})

test('an address that offers nothing says so and leaves the choice of a type', async ({
  page,
}) => {
  await page.locator('#source-address').fill('http://127.0.0.1:1/')
  await page.getByRole('button', { name: 'Continuer' }).click()

  await expect(page.locator('.yw-alert--warning')).toContainText('127.0.0.1:1')
  await page.locator('summary', { hasText: 'Choisir le type' }).click()
  await page.getByRole('link', { name: 'Emails (imap)' }).click()
  await expect(page.locator('#source-imap_password')).toHaveAttribute(
    'type',
    'password',
  )
})
