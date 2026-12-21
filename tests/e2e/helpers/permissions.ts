import { expect, Page } from '@playwright/test'

/** Saves who may write a page, from the advanced mode of its rights screen. */
export const setWritePermission = async (
  page: Page,
  tag: string,
  acl: string,
) => {
  await page.goto(`/?${tag}/acls`)
  const list = page.locator('[name="write_acl"]')
  await page
    .locator('#yw-main [data-yw-acl]', { has: list })
    .locator('[data-yw-acl-toggle]')
    .click()
  await list.fill(acl)
  await page.getByRole('button', { name: 'Enregistrer' }).click()
  await expect(page).not.toHaveURL(/\/acls/)
}
