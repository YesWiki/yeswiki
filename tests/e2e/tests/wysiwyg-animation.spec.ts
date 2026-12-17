import { expect, Page, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { editorText, openEditorWith } from '../helpers/editor'
import { clickText, surface } from '../helpers/wysiwyg'

/** The entrance animations chosen in the wysiwyg editor play at once, and the page does not jump. */

const PAINT = '.yw-wrapper-layer > * > *'

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(
    page,
    'premier\n\n{{section bgcolor="var(--yw-primary)"}}\n\ndedans\n\n{{end elem="section"}}\n\ndernier',
  )
  await expect(page.locator(PAINT)).toHaveCount(1)
})

const openLook = async (page: Page) => {
  await page
    .locator('.yw-layout-bar')
    .getByTitle(/apparence|appearance/i)
    .click()
  await expect(page.locator('select[name="animation"]')).toBeVisible()
}

const pickSection = async (page: Page) => {
  await clickText(page, 'dedans')
  await page.keyboard.press('Escape')
  await openLook(page)
}

/** Choose a value and say what is moving right after, and whether the section ever lost its paint. */
const choose = (page: Page, name: string, value: string) =>
  page.evaluate(
    async ([name, value, paint]) => {
      const layer = document.querySelector('.yw-wrapper-layer')!
      let lost = false
      const watch = () => {
        if (!document.querySelector(paint)) lost = true
      }
      const observer = new MutationObserver(watch)
      observer.observe(layer, { childList: true, subtree: true })
      const form = document.querySelector<HTMLSelectElement>(
        'select[name="animation"]',
      )!.form!
      const choice = form.elements.namedItem(name) as
        HTMLSelectElement | RadioNodeList
      choice.value = value
      const field =
        choice instanceof RadioNodeList
          ? form.querySelector(`[name="${name}"]:checked`)!
          : choice
      field.dispatchEvent(new Event('change', { bubbles: true }))
      const isMoving = (element: Element) =>
        element.getAnimations().some((one) => one.playState === 'running')
      const moving = {
        paint: isMoving(layer.firstElementChild!),
        text: [
          ...document.querySelectorAll('.vditor-wysiwyg .vditor-reset > p'),
        ]
          .filter(isMoving)
          .map((element) => element.textContent!.trim()),
      }
      const tops = []
      for (let frame = 0; frame < 30; frame++) {
        await new Promise(requestAnimationFrame)
        watch()
        tops.push((layer.firstElementChild as HTMLElement).offsetTop)
      }
      observer.disconnect()

      return { moving, lost, steady: new Set(tops).size === 1 }
    },
    [name, value, PAINT],
  )

test('the first animation chosen for a paragraph plays at once', async ({
  page,
}) => {
  await clickText(page, 'premier')
  await openLook(page)

  const { moving } = await choose(page, 'animation', 'up')
  expect(moving).toEqual({ paint: false, text: ['premier'] })
  expect(await editorText(page)).toContain('{.yw-anim-up}\npremier')
})

test('a section plays with its text, keeps its paint and stays in place', async ({
  page,
}) => {
  await pickSection(page)
  const rendered: string[] = []
  page.on('request', (request) => {
    if (/wiki\/render/.test(request.url())) rendered.push(request.url())
  })

  for (const animation of ['up', 'zoom']) {
    expect(await choose(page, 'animation', animation)).toEqual({
      moving: { paint: true, text: ['dedans'] },
      lost: false,
      steady: true,
    })
  }
  expect(rendered, 'an animation changes nothing of the paint').toEqual([])
  await expect
    .poll(() =>
      surface(page).evaluate(
        (content) =>
          content.parentElement!.getAnimations({ subtree: true }).length,
      ),
    )
    .toBe(0)
})

test('a section keeps its paint while the next one is on its way', async ({
  page,
}) => {
  await pickSection(page)
  await page.route(/wiki\/render/, async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 150))
    await route.continue()
  })

  expect((await choose(page, 'shadow', 'lg')).lost).toBe(false)
  await expect(page.locator(`${PAINT}.yw-shadow-lg`)).toHaveCount(1)
})
