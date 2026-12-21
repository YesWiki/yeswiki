import { expect, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'

/** Groups are listed, created, filled by ticking names, and deleted. */

test('a group is created, filled and deleted, and the filter loses no member', async ({
  page,
}) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?admin/groups')
  const row = page.locator('tr', { hasText: 'redaction' })
  await expect(
    page.getByRole('button', { name: 'Supprimer le groupe admins' }),
  ).toHaveCount(0)

  await page.getByRole('button', { name: 'Nouveau groupe' }).first().click()
  await page.getByLabel('Nom du groupe').fill('redaction')
  await page.locator('#groups-create button[type="submit"]').click()

  const form = page.locator('[data-yw-group-members]')
  const admin = form.getByRole('checkbox', { name: ADMIN_USERNAME })
  await expect(form.locator('[data-yw-group-count]')).toHaveText('0')
  await expect(form.getByRole('checkbox', { name: 'redaction' })).toHaveCount(0)
  await admin.check()
  await expect(form.locator('[data-yw-group-count]')).toHaveText('1')

  const filter = form.getByRole('searchbox')
  await filter.fill('zzz')
  await expect(admin).toBeHidden()
  await expect(form.getByText('Aucun nom ne correspond.')).toBeVisible()
  await filter.fill('ADMINS')
  await expect(admin).toBeHidden()
  await form.getByRole('checkbox', { name: 'admins' }).check()
  await form.getByRole('button', { name: 'Enregistrer' }).click()

  await expect(page.locator('.yw-alert--success')).toContainText('redaction')
  await expect(admin, 'a filtered out member is kept').toBeChecked()
  await form.getByRole('link', { name: 'Retour à la liste' }).click()
  await expect(row).toContainText(ADMIN_USERNAME)
  await expect(row).toContainText('@admins')

  await row.getByRole('button', { name: 'Supprimer le groupe' }).click()
  await page.locator('dialog[open] [data-yw-dialog-confirm]').click()
  await expect(page.locator('.yw-alert--success')).toContainText('supprimé')
  await expect(row).toHaveCount(0)
})

test('an admin cannot leave the admins, and keeps what they had ticked', async ({
  page,
}) => {
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?admin/groups&group=admins')
  const admin = page.getByRole('checkbox', { name: ADMIN_USERNAME })
  await admin.uncheck()
  await page.getByRole('button', { name: 'Enregistrer' }).click()

  await expect(page.locator('.yw-alert--danger')).toBeVisible()
  await expect(admin).not.toBeChecked()
  await page.goto('/?admin/groups&group=admins')
  await expect(admin).toBeChecked()
})
