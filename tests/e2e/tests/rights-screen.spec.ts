import { expect, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'

/** The rights of a page, opened from its editor then as a page of its own. */

const PAGE = 'PagePrincipale'

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
})

test('the rights open over an editor with unsaved changes, and the advanced mode keeps working after', async ({
  page,
}) => {
  await page.goto(`/?${PAGE}/edit`)
  const title = page.locator('#ACEditor input[type="text"]').first()
  await title.fill('Un titre pas enregistré')
  const opener = page.locator('a.link-acls')
  await opener.click()

  const inModal = page.locator('.yw-modal--open [data-yw-acl]').first()
  await expect(inModal).toBeVisible()
  await expect(page.locator('dialog[open]')).toHaveCount(0)
  await expect(page).toHaveURL(/\/edit/)
  await expect(title).toHaveValue('Un titre pas enregistré')
  await inModal.locator('[data-yw-acl-toggle]').click()
  await expect(inModal.locator('.yw-acl__advanced')).toBeVisible()

  await page.evaluate((to) => {
    const link = document.createElement('a')
    link.href = to
    link.id = 'full-page'
    link.textContent = to
    document.querySelector('.yw-modal--open .yw-modal__body')!.prepend(link)
    ;(window as any).htmx.process(link)
  }, `?${PAGE}/acls`)
  await page.locator('#full-page').click()
  await page.locator('dialog[open] [data-yw-dialog-confirm]').click()
  await expect(page).toHaveURL(/\/acls$/)

  const onPage = page.locator('#yw-main [data-yw-acl]').first()
  await onPage.locator('[data-yw-acl-toggle]').click()
  await expect(onPage.locator('.yw-acl__advanced')).toBeVisible()
  await onPage.locator('[data-yw-acl-toggle]').click()
  await expect(onPage.locator('.yw-acl__advanced')).toBeHidden()
})

test('the share links stand beside the rights on a wide screen and under them on a phone', async ({
  page,
}) => {
  const rights = page.locator('form.yw-acls')
  const links = page.locator('#share-links')
  await page.setViewportSize({ width: 1400, height: 900 })
  await page.goto(`/?${PAGE}/acls`)
  await links.locator('#share-link-name').fill('Relecture')
  await links.locator('form button.yw-btn--primary').click()
  await expect(links.locator('.yw-share-links__item')).toHaveCount(1)

  const left = (await rights.boundingBox())!
  const right = (await links.boundingBox())!
  expect(right.x).toBeGreaterThanOrEqual(left.x + left.width)
  expect(Math.abs(right.width - left.width)).toBeLessThan(2)

  await page.setViewportSize({ width: 390, height: 800 })
  const above = (await rights.boundingBox())!
  expect((await links.boundingBox())!.y).toBeGreaterThanOrEqual(
    above.y + above.height,
  )
})

test('the rights in force are ticked each time the window opens, and a choice made there is kept', async ({
  page,
}) => {
  await page.goto(`/?${PAGE}`)
  const modal = page.locator('.yw-modal--open')
  const chosen = modal.locator('[data-yw-acl-audience]:checked')
  for (const _ of [1, 2]) {
    await page.locator('a.link-acls').click()
    await expect(chosen).toHaveCount(4)
    await modal.locator('[data-yw-dismiss="modal"]').first().click()
    await expect(modal).toHaveCount(0)
  }

  await page.locator('a.link-acls').click()
  await modal.locator('[name="comment_acl__audience"][value="+"]').check()
  await modal.locator('form.yw-acls button[type="submit"]').click()
  await page.goto(`/?${PAGE}/acls`)
  await expect(
    page.locator('[name="comment_acl__audience"][value="+"]'),
  ).toBeChecked()
})
