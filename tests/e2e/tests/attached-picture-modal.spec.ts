import { expect, Page, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { openEditorWith } from '../helpers/editor'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { setPageContent } from '../helpers/page'

/** A click on an attached picture shows it large over the page, under its caption. */

test.beforeAll(() => {
  resetEnv()
})

const modal = (page: Page) => page.locator('#yw-modal-remote')

/** Upload a plain white picture and return its tag. */
const uploadPicture = (page: Page) =>
  page.evaluate(async () => {
    const canvas = document.createElement('canvas')
    canvas.width = 900
    canvas.height = 1600
    const context = canvas.getContext('2d')
    context.fillStyle = 'white'
    context.fillRect(0, 0, 900, 1600)
    const blob = await new Promise<Blob>((resolve) =>
      canvas.toBlob(resolve, 'image/webp', 0.9),
    )
    const body = new FormData()
    body.append(
      'upFile',
      new File([blob], 'picture.webp', { type: 'image/webp' }),
    )
    body.append('pageTag', wiki.pageTag)
    const response = await fetch(wiki.url('api/files'), {
      method: 'POST',
      body,
    })
    return (await response.json()).tag
  })

test('a click opens the picture in a modal, not in the editor', async ({
  page,
}) => {
  test.slow()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?PagePrincipale')
  const tag = await uploadPicture(page)
  const attach = (options: string) =>
    `{{attach file="${tag}" desc="Une image" caption="Ma légende" size="small" ${options}}}`

  for (const options of ['class="caption-overlay"', 'template="card"']) {
    await setPageContent(page, 'TestPictureModal', attach(options))
    const address = page.url()
    await page.locator('.page a.modalbox img').click()
    const picture = modal(page).getByRole('img', { name: 'Une image' })
    await expect(picture).toBeInViewport({ ratio: 1 })
    await expect(modal(page).locator('.yw-modal__title')).toHaveText(
      'Ma légende',
    )
    expect(page.url()).toBe(address)
    await page.keyboard.press('Escape')
    await expect(modal(page)).toBeHidden()
  }

  await setPageContent(
    page,
    'TestPictureModal',
    attach('class="new-window" link="PagePrincipale"'),
  )
  await expect(page.locator('.page a:has(img)')).not.toHaveClass(/modalbox/)
  await setPageContent(page, 'TestPictureModal', attach('nofullimagelink="1"'))
  await expect(page.locator('.page a:has(img)')).toHaveCount(0)

  await openEditorWith(page, attach(''), 'TestPictureModal')
  const drawn = page.locator('.vditor .yw-component__frame').first()
  await expect(drawn).toBeVisible()
  const box = await drawn.boundingBox()
  await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2)
  await page.waitForTimeout(500)
  await expect(modal(page)).toBeHidden()
})

test('a caption laid over the picture stays light in both schemes', async ({
  page,
}) => {
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?PagePrincipale')
  const tag = await uploadPicture(page)
  for (const look of ['class="caption-overlay"', 'template="banner"']) {
    await setPageContent(
      page,
      'TestPictureCaption',
      `{{attach file="${tag}" caption="Ma légende" ${look}}}`,
    )
    for (const colorScheme of ['light', 'dark'] as const) {
      await page.emulateMedia({ colorScheme })
      await expect(page.locator('.page figcaption')).toHaveCSS(
        'color',
        'rgb(255, 255, 255)',
      )
    }
  }
})

/** Slide one finger over the open modal by this much. */
const swipe = (page: Page, across: number, down: number) =>
  modal(page).evaluate(
    (element, [x, y]) => {
      const touch = (clientX: number, clientY: number) =>
        new Touch({ identifier: 1, target: element, clientX, clientY })
      element.dispatchEvent(
        new TouchEvent('touchstart', { touches: [touch(200, 300)] }),
      )
      element.dispatchEvent(
        new TouchEvent('touchend', {
          changedTouches: [touch(200 + x, 300 + y)],
        }),
      )
    },
    [across, down],
  )

test('arrows go round the pictures of the gallery', async ({ page }) => {
  test.slow()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?PagePrincipale')
  const tag = await uploadPicture(page)
  const picture = (name: string) =>
    `{{col size="4"}}\n{{attach file="${tag}" desc="${name}" caption="${name}" size="small"}}\n{{end elem="col"}}`
  await setPageContent(
    page,
    'TestPictureGallery',
    `{{grid}}\n${['Un', 'Deux', 'Trois'].map(picture).join('\n')}\n{{end elem="grid"}}\n\n{{attach file="${tag}" caption="Ailleurs" size="small"}}`,
  )
  const title = modal(page).locator('.yw-modal__title')

  await page.locator('.page a.modalbox img').nth(1).click()
  await expect(title).toHaveText('Deux')
  await modal(page).getByRole('button', { name: 'Suivant' }).click()
  await expect(title).toHaveText('Trois')
  await expect(modal(page).getByRole('img', { name: 'Trois' })).toBeVisible()
  await modal(page).getByRole('button', { name: 'Suivant' }).click()
  await expect(title).toHaveText('Un')
  await page.keyboard.press('ArrowLeft')
  await expect(title).toHaveText('Trois')
  await swipe(page, -120, 10)
  await expect(title).toHaveText('Un')
  await swipe(page, 120, 10)
  await expect(title).toHaveText('Trois')
  await swipe(page, 60, 200)
  await swipe(page, 20, 0)
  await expect(title).toHaveText('Trois')
  await page.keyboard.press('Escape')
  await expect(modal(page)).toBeHidden()

  await setPageContent(
    page,
    'TestPictureAlone',
    `{{attach file="${tag}" caption="Seule" size="small"}}`,
  )
  await page.locator('.page a.modalbox img').click()
  await expect(title).toHaveText('Seule')
  await expect(modal(page).locator('.yw-modal__turn')).toHaveCount(0)
})
