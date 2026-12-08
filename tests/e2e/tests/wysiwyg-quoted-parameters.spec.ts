import { expect, test } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { editorText, openEditorWith } from '../helpers/editor'
import { components } from '../helpers/wysiwyg'

/** A double quote in a parameter is written `&quot;`, and the wysiwyg keeps it, and every other entity, as written. */

const BUTTON =
  '{{button text="Dis &quot;oui&quot; &amp; non" link="https://yeswiki.net/?a=1&amp;b=2"}}'

test.beforeEach(async ({ page }) => {
  resetEnv()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
})

test('opening a page in the wysiwyg leaves the entities of its parameters alone', async ({
  page,
}) => {
  await openEditorWith(page, `avant\n\n${BUTTON}\n\naprès`)
  await expect(components(page)).toHaveCount(1)

  expect(await editorText(page)).toContain(BUTTON)
})

test('a double quote typed in the rail is written as an entity', async ({
  page,
}) => {
  await openEditorWith(
    page,
    '{{button text="Bonjour" link="https://yeswiki.net"}}',
  )
  await components(page).first().click()
  const field = page.locator('#actions-builder-panel input[value="Bonjour"]')
  await expect(field).toBeVisible()

  await field.selectText()
  await field.pressSequentially('Dis "oui"', { delay: 20 })

  await expect
    .poll(() => editorText(page))
    .toContain('text="Dis &quot;oui&quot;"')
})
