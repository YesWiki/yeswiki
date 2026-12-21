import { expect, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login, logout } from '../helpers/login'

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
})

test('the dashboard fits a screen or two, and its figures lead to their screens', async ({
  page,
}) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  const updates = page.waitForResponse(/admin\/todo/)
  await page.goto('/?dashboard')
  expect((await updates).ok()).toBe(true)
  expect(
    await page.evaluate(() => document.documentElement.scrollHeight),
  ).toBeLessThan(1800)

  await page.locator('.yw-figure').first().click()
  await expect(page).toHaveURL(/admin\/content/)
  await expect(page.locator('#acf-type')).toHaveValue('pages')
})

test('a page starts from its title', async ({ page }) => {
  await page.goto('/?dashboard')
  await page.fill('.yw-shortcuts__page [name="title"]', 'Une idée neuve')
  await page.click('.yw-shortcuts__page button')
  await expect(page).toHaveURL(/une-idee-neuve\/edit/)
})

test('a visitor gets the life of the wiki', async ({ page }) => {
  await logout(page)
  await page.goto('/?dashboard')
  await expect(page).toHaveURL(/dashboard\/activity/)
  await expect(page.locator('.yw-dashboard__canvas h1')).toBeVisible()
  await expect(page.locator('.yw-shortcuts')).toHaveCount(0)
})
