import { expect, Page, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'

/** On a phone the menu of the bar folds behind a button; on a wide screen it stays in the bar. */

test.beforeAll(() => {
  resetEnv()
})

const menu = (page: Page) => page.locator('#yw-topnav .topnavpage')
const button = (page: Page) => page.locator('#yw-topnav .btn-menu')

test('a phone opens and folds the menu with the button', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 800 })
  await page.goto('/?PagePrincipale')
  await expect(menu(page)).toBeHidden()
  const bar = await page.locator('#yw-topnav').boundingBox()
  expect(bar?.height, 'the folded bar is one line high').toBeLessThan(70)

  await button(page).click()
  await expect(menu(page)).toBeVisible()
  await expect(button(page)).toHaveAttribute('aria-expanded', 'true')
  await page.keyboard.press('Escape')
  await expect(menu(page)).toBeHidden()

  await button(page).click()
  await page.locator('#yw-main').click({ position: { x: 5, y: 300 } })
  await expect(menu(page)).toBeHidden()
  await expect(button(page)).toHaveAttribute('aria-expanded', 'false')
})

test('following a link of the open menu folds it', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 800 })
  await page.goto('/?PagePrincipale')
  await button(page).click()
  const link = menu(page)
    .locator('a:not([data-yw-dropdown-toggle]):visible')
    .last()
  const href = await link.getAttribute('href')
  await link.click()
  await expect(page).toHaveURL(href as string)
  await expect(menu(page)).toBeHidden()
})

test('a wide screen shows the menu and no button', async ({ page }) => {
  await page.goto('/?PagePrincipale')
  await expect(menu(page)).toBeVisible()
  await expect(button(page)).toBeHidden()
})

test('buttons and cards keep their own ink in a section with white text', async ({
  page,
}) => {
  await page.goto('/?PagePrincipale')
  await page.addStyleTag({ url: '/styles/yw-entries.css' })
  const inks = await page.evaluate(() => {
    const section = document.createElement('section')
    section.className = 'white'
    section.innerHTML =
      '<a href="#">a</a><a class="btn btn-default" href="#">b</a>' +
      '<span class="yw-item__badge">c</span>' +
      '<div class="yw-item--card"><a class="yw-item__title" href="#">d</a></div>'
    document.querySelector('#yw-main')?.prepend(section)
    return [...section.querySelectorAll('a, span')].map(
      (element) => getComputedStyle(element).color,
    )
  })
  const white = 'rgb(255, 255, 255)'
  expect(inks[0]).toBe(white)
  expect(inks.slice(1)).not.toContain(white)
})
