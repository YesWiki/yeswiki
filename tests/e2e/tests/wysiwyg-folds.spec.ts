import { expect, Page, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { editorText, openEditorWith } from '../helpers/editor'
import { clickText, surface } from '../helpers/wysiwyg'

/** Tabs and accordions open and close in the wysiwyg as on the page, and blocks stand as far apart as there. */

const TABS = [
  '{{tabs titles="Un, Deux"}}',
  '{{tab}}',
  'premier texte',
  '{{end elem="tab"}}',
  '{{tab}}',
  'second texte',
  '{{end elem="tab"}}',
  '{{end elem="tabs"}}',
].join('\n\n')

const ACCORDION = [
  '{{accordion}}',
  '{{panel title="Ouvert"}}',
  'contenu ouvert',
  '{{end elem="panel"}}',
  '{{panel title="Ferme"}}',
  'contenu ferme',
  '{{end elem="panel"}}',
  '{{end elem="accordion"}}',
].join('\n\n')

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
})

const line = (page: Page, text: string) =>
  surface(page).locator('p', { hasText: text })

test('a tab shows when its name is pressed, and its text stays in the page', async ({
  page,
}) => {
  await openEditorWith(page, `avant\n\n${TABS}\n\nfin`)
  await expect(line(page, 'premier texte')).toBeVisible()
  await expect(line(page, 'second texte')).toBeHidden()

  await page
    .locator('.yw-wrapper-layer .yw-nav li', { hasText: 'Deux' })
    .click({ force: true })
  await expect(line(page, 'second texte')).toBeVisible()
  await expect(line(page, 'premier texte')).toBeHidden()

  await clickText(page, 'second texte')
  await page.keyboard.press('End')
  await page.keyboard.type(' complet')
  await expect.poll(() => editorText(page)).toContain('second texte complet')
  expect(await editorText(page)).toContain('premier texte')
})

test('a closed panel opens from its heading, or when the caret goes down into it', async ({
  page,
}) => {
  await openEditorWith(page, `avant\n\n${ACCORDION}\n\nfin`)
  await expect(line(page, 'contenu ouvert')).toBeVisible()
  await expect(line(page, 'contenu ferme')).toBeHidden()

  const heading = page.locator('.yw-wrapper-layer summary').nth(1)
  await heading.click({ force: true, position: { x: 5, y: 20 } })
  await expect(line(page, 'contenu ferme')).toBeVisible()
  await heading.click({ force: true, position: { x: 5, y: 20 } })
  await expect(line(page, 'contenu ferme')).toBeHidden()

  await clickText(page, 'contenu ouvert')
  await page.keyboard.press('End')
  await page.keyboard.press('ArrowDown')
  await expect(line(page, 'contenu ferme')).toBeVisible()
})

test('a component has the size it has on the page, and the gap between blocks is the same', async ({
  page,
}) => {
  const text =
    '## Titre\n\nun paragraphe\n\n{.yw-col-6}\ngauche\n\n{.yw-col-6}\n{{button class="btn-lg" link="PagePrincipale" text="Aller"}}\n\n{{grid}}\n\n{{col size="12"}}\n\n## Dans la colonne\n\nsous le titre\n\n{{end elem="col"}}\n\n{{end elem="grid"}}'
  await openEditorWith(page, text)
  const gap = (root: string) =>
    page.evaluate((root) => {
      const within = [...document.querySelectorAll(`${root} h2, ${root} p`)]
      const box = (start: string) =>
        within
          .find((one) => one.textContent!.trim().startsWith(start))!
          .getBoundingClientRect()

      return Math.round(
        box('sous le titre').top - box('Dans la colonne').bottom,
      )
    }, root)
  const button = page
    .frameLocator('.vditor-wysiwyg .yw-component__frame')
    .locator('a.btn-lg')
  await expect(button).toBeVisible()
  const inEditor = {
    gap: await gap('.vditor-wysiwyg .vditor-reset'),
    button: Math.round((await button.boundingBox())!.height),
  }

  await page.locator('.vditor-toolbar button[data-type="yw-save"]').click()
  const saved = page.locator('.BAZ_texte a.btn-lg, #yw-main a.btn-lg').first()
  await expect(saved).toBeVisible()
  await expect(page.locator('.vditor-wysiwyg')).toHaveCount(0)
  const onPage = {
    gap: await gap('#yw-main'),
    button: Math.round((await saved.boundingBox())!.height),
  }
  expect(Math.abs(inEditor.gap - onPage.gap)).toBeLessThanOrEqual(1)
  expect(Math.abs(inEditor.button - onPage.button)).toBeLessThanOrEqual(1)
})
