import { expect, test } from '@playwright/test'
import { createEntry } from '../helpers/bazar'
import { resetEnv } from '../helpers/db'
import { openEditorWith, saveEditor } from '../helpers/editor'
import { ADMIN_PASSWORD, ADMIN_USERNAME, logout } from '../helpers/login'
import { setWritePermission } from '../helpers/permissions'

test.describe('the edit bar', () => {
  test.beforeAll(() => resetEnv())

  test.beforeEach(async ({ page }) => {
    await logout(page)
    await page.goto('/?user')
    await page.fill(
      '.yw-account-guest__card .login-form input[name="name"]',
      ADMIN_USERNAME,
    )
    await page.fill(
      '.yw-account-guest__card .login-form input[name="password"]',
      ADMIN_PASSWORD,
    )
    await page.click(
      '.yw-account-guest__card .login-form button[type="submit"]',
    )
  })

  test('the foot of the page leads to the rights, where the comments are opened, under who wrote it and when', async ({
    page,
  }) => {
    await openEditorWith(page, 'une page neuve', 'PiedDePage')
    await saveEditor(page)
    await page.goto('/?PiedDePage')

    await expect(page.locator('.yw-page-info .link-acls')).toBeVisible()
    await expect(page.locator('.yw-page-info .link-comments')).toHaveCount(0)

    const edited = (await page
      .locator('.yw-page-info .link-revisions')
      .boundingBox())!
    const created = (await page
      .locator('.yw-page-info .date_creation')
      .boundingBox())!
    expect(created.x - (edited.x + edited.width)).toBeGreaterThan(20)

    const author = (await page
      .locator('.yw-page-info .yw-page-info__author')
      .boundingBox())!
    const rights = (await page
      .locator('.yw-page-info .link-acls')
      .boundingBox())!
    expect(edited.x).toBeGreaterThan(author.x + author.width)
    expect(rights.y).toBeGreaterThanOrEqual(edited.y + edited.height)
  })

  test('the actions float in the corner and the facts stay at the foot', async ({
    page,
  }) => {
    await page.goto('/?PagePrincipale')

    const cluster = page.locator('.yw-page-actions')
    await expect(cluster.locator('.yw-page-actions__edit')).toBeVisible()
    await expect(cluster.locator('.link-deletepage')).toBeHidden()

    await cluster.hover()
    await expect(cluster.locator('.link-deletepage')).toBeVisible()

    const before = await cluster.boundingBox()
    await page.mouse.wheel(0, 600)
    await page.waitForTimeout(200)
    expect((await cluster.boundingBox())?.y).toBe(before?.y)
  })

  /** The button names itself without being hovered, and says where to come back to. */
  test('the edit button keeps its label, and carries where it was clicked', async ({
    page,
  }) => {
    await page.goto('/?PagePrincipale&probe=editbar')

    const edit = page.locator('.yw-page-actions .yw-page-actions__edit')
    await expect(
      edit.locator('span'),
      'the label is there before anyone hovers the cluster',
    ).toBeVisible()
    await expect(edit).toHaveAttribute('href', /incomingurl=/)

    await edit.click()
    await expect(
      page.locator('.yw-page-actions--editing .link-cancel'),
      'leaving the editor goes back to the page the button was clicked on',
    ).toHaveAttribute('href', /probe=editbar/)
  })

  test('editing replaces the reader actions with the editor ones', async ({
    page,
  }) => {
    await page.goto('/?PagePrincipale/edit')

    const cluster = page.locator('.yw-page-actions--editing')
    await expect(cluster).toHaveCount(1)
    await expect(cluster.locator('button[value="Sauver"]')).toBeVisible()
    await expect(page.locator('.yw-page-actions .link-edit')).toHaveCount(0)

    await cluster.hover()
    await expect(cluster.locator('.link-cancel')).toBeVisible()
    await expect(cluster.locator('.link-cancel')).toHaveAttribute('href', /./)
  })

  test('a visitor who cannot edit still reads who made it, with what form and when', async ({
    page,
  }) => {
    await openEditorWith(page, 'une page a lire', 'PageALire')
    await saveEditor(page)
    await setWritePermission(page, 'PageALire', '@admins')
    await logout(page)
    await page.goto('/?PageALire')

    const facts = page.locator('.yw-page-info')
    await expect(facts.locator('.yw-page-info__author')).toContainText(
      `Écrite par ${ADMIN_USERNAME}`,
    )
    await expect(facts.locator('.link-revisions')).toBeVisible()
    await expect(facts.locator('.date_creation')).toBeVisible()
    await expect(page.locator('.link-edit, .link-deletepage')).toHaveCount(0)
    await facts.locator('.yw-page-info__type a').click()
    await expect(page.locator('h1').first()).toBeVisible()
    await expect(page).not.toHaveURL(/PageALire/)
  })

  test('an entry shown in another page wears the same line, and editing it leads back there', async ({
    page,
  }) => {
    await createEntry(page, 4, {
      bf_titre: 'Framasoft',
      bf_url: 'https://framasoft.org',
      bf_type: '3',
    })
    await openEditorWith(page, '{{entrylist id="4"}}', 'ListeDeFiches')
    await saveEditor(page)
    await page.goto('/?ListeDeFiches')
    await page.getByText('Framasoft').first().click()

    const facts = page
      .locator('.yw-entry-list .yw-page-info, .BAZ_cadre_fiche .yw-page-info')
      .first()
    await expect(facts).toContainText(`Écrite par ${ADMIN_USERNAME}`)
    await expect(facts.locator('.date_creation')).toHaveCount(0)
    await expect(facts.locator('.link-see')).toBeVisible()
    await expect(facts.locator('.link-deletepage')).toHaveAttribute(
      'href',
      /incomingurl=.*ListeDeFiches/,
    )
    await facts.locator('.link-edit').click()
    await expect(page.locator('input[name="incomingurl"]').first()).toHaveValue(
      /ListeDeFiches/,
    )

    await logout(page)
    await page.goto('/?ListeDeFiches')
    await page.getByText('Framasoft').first().click()
    await expect(facts).toContainText(`Écrite par ${ADMIN_USERNAME}`)
    await expect(facts.locator('.link-deletepage')).toHaveCount(0)
  })
})
