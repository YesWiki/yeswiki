import { expect, Page, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { editorText, openEditorWith } from '../helpers/editor'
import { clickText, surface } from '../helpers/wysiwyg'

/** Text effects and utility looks are set without code, shown in the editor, and kept in the wiki text. */

const PAGE =
  '# Un *titre*{.yw-fx-wave} ici\n\nun **mot**{.yw-fx-shine} fort\n\n- rouge\n- vert\n- bleu\n\nfin'

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, PAGE)
})

const chooseEffect = async (page: Page, name: string) => {
  await page.locator('.vditor-toolbar button[data-type="yw-format"]').click()
  await page.locator(`[data-yw-format="effect-${name}"]`).click()
}

test('effects written in the wiki text show, and typing around them keeps them', async ({
  page,
}) => {
  await expect(surface(page).locator('h1 em.yw-fx-wave')).toHaveText('titre')
  await expect(surface(page).locator('strong.yw-fx-shine')).toHaveText('mot')

  await clickText(page, 'fin')
  await page.keyboard.press('End')
  await page.keyboard.type(' du texte')
  await expect
    .poll(() => editorText(page))
    .toContain('# Un *titre*{.yw-fx-wave} ici')
  expect(await editorText(page)).toContain('un **mot**{.yw-fx-shine} fort')
})

test('the Format menu gives the word at the caret an effect, changes it, and takes it off', async ({
  page,
}) => {
  await clickText(page, 'fin')
  await chooseEffect(page, 'gradient')
  await expect.poll(() => editorText(page)).toContain('*fin*{.yw-fx-gradient}')

  await clickText(page, 'fin')
  await chooseEffect(page, 'wave')
  await expect.poll(() => editorText(page)).toContain('*fin*{.yw-fx-wave}')

  await clickText(page, 'fin')
  await chooseEffect(page, 'wave')
  await expect.poll(() => editorText(page)).toMatch(/\n\nfin\s*$/)
})

test('a list set to scroll runs in the editor and keeps its three items in the text', async ({
  page,
}) => {
  await surface(page).locator('li', { hasText: 'vert' }).click()
  await page
    .locator('.yw-layout-bar')
    .getByTitle(/apparence|appearance/i)
    .click()
  await page.locator('select[name="loop"]').selectOption('marquee')
  await page.locator('select[name="hover"]').selectOption('glow')
  await clickText(page, 'fin')

  await expect(
    page.locator('.yw-marquee-layer .yw-loop-marquee--on'),
  ).toHaveCount(1)
  const text = await editorText(page)
  expect(text).toMatch(/\{\.yw-hover-glow \.yw-loop-marquee\}\n/)
  expect(text.match(/rouge/g)).toHaveLength(1)
})

test('a click on a scrolling list turns it into a plain list, ready to write in', async ({
  page,
}) => {
  test.slow()
  await openEditorWith(
    page,
    'debut\n\n{.yw-loop-marquee}\n- rouge\n- vert\n- bleu\n\nfin',
  )
  const list = surface(page).locator('ul')
  const layer = page.locator('.yw-marquee-layer .yw-loop-marquee--on')
  await clickText(page, 'debut')
  await expect(layer).toHaveCount(1)

  await page.waitForTimeout(3000)
  const spot = await layer
    .locator('li', { hasText: 'bleu' })
    .evaluateAll((items) => {
      const boxes = items.map((item) => item.getBoundingClientRect())
      const box = boxes.find((b) => b.left > 400)
      return { x: box.left + box.width / 2, y: box.top + box.height / 2 }
    })
  await page.mouse.click(spot.x, spot.y)
  await expect(layer).toHaveCount(0)
  const tops = await list
    .locator('li')
    .evaluateAll((items) => items.map((i) => i.getBoundingClientRect().top))
  expect(tops[0]).toBeLessThan(tops[1])
  expect(tops[1]).toBeLessThan(tops[2])

  await page.keyboard.type(' ciel')
  await page.keyboard.press('Enter')
  await page.keyboard.type('jaune')
  await expect(layer).toHaveCount(0)
  await expect(list.locator('li')).toHaveCount(4)

  await clickText(page, 'fin')
  await expect(layer).toHaveCount(1)
  expect(await editorText(page)).toMatch(
    /\{\.yw-loop-marquee\}\n[-*] rouge\n[-*] vert\n[-*] bleu ciel\n[-*] jaune\n/,
  )
})
