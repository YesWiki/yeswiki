import { expect, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'

/** The administration screens do what their buttons say: accounts, keywords, spam and rights. */

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
})

test('an account is created from the head of the screen, then deleted', async ({
  page,
}) => {
  await page.goto('/?admin/users')
  const row = page.locator('tbody tr', { hasText: 'NouvelleRecrue' })
  await expect(page.locator('#newUserName')).toBeHidden()
  await page.getByRole('button', { name: 'Créer un compte' }).first().click()
  await page.fill('#newUserName', 'NouvelleRecrue')
  await page.fill('#newUserEmail', 'recrue@example.org')
  await page.locator('#users-create button[type="submit"]').click()
  await expect(page.locator('.yw-alert--success')).toContainText(
    'NouvelleRecrue',
  )
  await expect(row).toHaveCount(1)

  await row.getByRole('button', { name: /Supprimer le compte/ }).click()
  await page.locator('dialog[open] [data-yw-dialog-confirm]').click()
  await expect(page.locator('.yw-alert--success')).toContainText('supprimé')
  await expect(row).toHaveCount(0)
})

test('a vandalised page goes back to its version, another goes to the trash', async ({
  page,
}) => {
  for (const [tag, text] of [
    ['PageVandalisee', 'Le bon texte'],
    ['PageVandalisee', 'Achetez nos pilules'],
    ['PageDeSpam', 'Achetez nos montres'],
  ]) {
    await page.goto(`/?${tag}/edit`)
    const saved = await page.evaluate(
      async ([name, body]) => {
        const form = document.querySelector<HTMLFormElement>('#ACEditor')!
        const data = new FormData(form)
        data.set('body', body)
        data.set('submit', 'Sauver')
        return (await fetch(`?${name}/edit`, { method: 'POST', body: data })).ok
      },
      [tag, text],
    )
    expect(saved).toBe(true)
  }

  await page.goto('/?admin/spam')
  const vandalised = page.locator('select[name="spam[PageVandalisee]"]')
  await expect(vandalised.locator('option')).toHaveCount(3)
  await vandalised.selectOption({ index: 2 })
  await page
    .locator('select[name="spam[PageDeSpam]"]')
    .selectOption({ label: 'Mettre à la corbeille' })
  await page.getByRole('button', { name: 'Appliquer' }).click()
  await page.locator('dialog[open] [data-yw-dialog-confirm]').click()

  await expect(page.locator('.yw-alert--success')).toContainText('PageDeSpam')
  await page.goto('/?PageVandalisee')
  await expect(page.locator('#yw-main')).toContainText('Le bon texte')
  await page.goto('/?dashboard/trash')
  await expect(page.locator('.yw-table')).toContainText('PageDeSpam')
})

test('a display mode is closed to visitors from the rights screen', async ({
  page,
}) => {
  await page.goto('/?admin/rights')
  await page.locator('#acl-handler').selectOption('raw')
  await page.waitForURL(/handlername=raw/)
  await page.getByRole('radio', { name: 'Utilisateurs connectés' }).check()
  await page.getByRole('button', { name: 'Enregistrer' }).click()
  await expect(page.locator('.yw-alert--success')).toContainText('raw')
  await expect(
    page.getByRole('radio', { name: 'Utilisateurs connectés' }),
  ).toBeChecked()
})
