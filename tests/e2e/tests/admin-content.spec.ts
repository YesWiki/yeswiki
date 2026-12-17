import { expect, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'

/** `admin/content`: a content is picked from its box, its line or the keyboard. */

test('a content is picked by its box, its line and the space bar', async ({
  page,
}) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?admin/content')
  const boxes = page.locator('.page-checkbox')
  const panel = page.locator('#admin-bulk-panel')
  const count = page.locator('#bulk-count-label')
  const first = boxes.first()
  await expect(first).toBeAttached()

  await first.click()
  await expect(first).toBeChecked()
  await expect(panel).toHaveClass(/visible/)
  await expect(count).toContainText('1')
  await first.click()
  await expect(first).not.toBeChecked()
  await expect(panel).not.toHaveClass(/visible/)

  const type = page.locator('.admin-content-table tbody tr').first()
  await type.locator('td').nth(2).click()
  await expect(first).toBeChecked()
  await first.press('Space')
  await expect(first).not.toBeChecked()

  await first.click()
  await boxes.nth(3).click({ modifiers: ['Shift'] })
  await expect(page.locator('.page-checkbox:checked')).toHaveCount(4)
  await expect(count).toContainText('4')

  await page.locator('#select-all-current').click()
  await expect(page.locator('.page-checkbox:not(:checked)')).toHaveCount(0)
})
