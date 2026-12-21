import { expect, Page, test } from '@playwright/test'
import { createEntry, createForm } from '../helpers/bazar'
import { resetEnv } from '../helpers/db'
import { openEditorWith, saveEditor } from '../helpers/editor'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'

/** What the testers of the ectoplasme farm reported in December 2026, replayed as they met it. */

const FORM = 900

const setUpReports = async (page: Page): Promise<string> => {
  createForm(String(FORM), 'Rapports', [
    { type: 'texte', name: 'bf_titre', label: 'Titre' },
    { type: 'texte', name: 'bf_ok', label: 'Ca a fonctionné ?' },
    { type: 'conditionschecking', condition: 'bf_ok == Non' },
    { type: 'texte', name: 'bf_quoi', label: 'Quoi ?', required: '1' },
    { type: 'labelhtml', form_text: '</div>' },
    { type: 'reactions', name: 'reactions', ids: 'cas,top', labels: 'Cas,Top' },
  ])
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)

  return createEntry(page, FORM, {
    bf_titre: 'Un rapport',
    bf_ok: 'Non',
    bf_quoi: 'ce que j’ai fait',
    reactions: 'oui',
  })
}

/** Follows an address through htmx, as a link of the wiki does. */
const followBoosted = async (page: Page, query: string) => {
  await page.evaluate((to) => {
    const link = document.createElement('a')
    link.href = to
    link.id = 'boosted-link'
    link.textContent = to
    document.querySelector('#yw-main')!.prepend(link)
    Object.assign(window, { keptDocument: true })
    ;(window as any).htmx.process(link)
  }, query)
  await page.locator('#boosted-link').click()
  await expect(page.locator('#boosted-link')).toHaveCount(0)
  expect(await page.evaluate(() => (window as any).keptDocument)).toBe(true)
}

test.beforeEach(() => resetEnv())

test('a conditional block shows on a form reached by a link', async ({
  page,
}) => {
  const tag = await setUpReports(page)
  const what = page.locator('input[name="bf_quoi"]')
  await page.goto(`/?${tag}`)

  await followBoosted(page, `?${tag}/edit`)
  await expect(what, 'the answer already given shows it').toBeVisible()
  await expect(what).toHaveValue('ce que j’ai fait')

  await followBoosted(page, `?BazaR&view=saisir&action=saisir_fiche&id=${FORM}`)
  await expect(what).toBeHidden()
  await page.locator('input[name="bf_ok"]').fill('Non')
  await expect(what).toBeVisible()
  await page.locator('input[name="bf_ok"]').fill('Oui')
  await expect(what).toBeHidden()
})

test('reacting to an entry stays on the entry', async ({ page }) => {
  const tag = await setUpReports(page)
  await page.goto('/?PagePrincipale')
  await followBoosted(page, `?${tag}`)

  const first = page.locator('.link-reaction').first()
  const answer = page.waitForResponse((response) =>
    response.url().includes('api/reactions'),
  )
  await first.click()
  expect((await answer).request().method()).toBe('POST')
  await expect(first).toHaveClass(/user-reaction/)
  await expect(first.locator('.reaction-numbers')).toHaveText('1')
  await page.waitForTimeout(500)
  await expect(page.locator('#yw-main')).toContainText('Un rapport')

  await page.goto('/?PagePrincipale')
  await followBoosted(page, `?${tag}`)
  await expect(page.locator('.max-reaction')).toHaveText('0')
})

test('an admin deletes a reaction from the list of reactions', async ({
  page,
}) => {
  const tag = await setUpReports(page)
  await page.goto(`/?${tag}`)
  const first = page.locator('.link-reaction').first()
  await first.click()
  await expect(first).toHaveClass(/user-reaction/)

  await page.goto('/?admin/reactions')
  const remove = page.locator('.btn-delete-reaction:not(.btn-delete-all)')
  await expect(remove).toHaveCount(1)
  await remove.click()
  await page.locator('dialog[open] .yw-btn--danger').click()
  await expect(remove).toHaveCount(0)

  await page.goto(`/?${tag}`)
  await expect(first.locator('.reaction-numbers')).toHaveText('0')
})

test('an event can start after the end that was filled in for it', async ({
  page,
}) => {
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?BazaR&view=saisir&action=saisir_fiche&id=2')
  const start = page.locator('#bf_date_debut_evenement')
  const end = page.locator('#bf_date_fin_evenement')
  await end.fill('2026-12-14')
  await end.dispatchEvent('change')

  expect(await start.getAttribute('max')).toBeNull()
  await start.fill('2026-12-24')
  await start.dispatchEvent('change')

  await expect(start).toHaveValue('2026-12-24')
  await expect(end).toHaveValue('2026-12-24')
})

const menuRows = (page: Page) =>
  page.locator('[data-yw-menu-rows="entries"] [data-yw-menu-row]')

const labels = (page: Page) =>
  menuRows(page)
    .locator('.yw-menu-row__label')
    .evaluateAll((fields) =>
      fields.map((field) => (field as HTMLInputElement).value),
    )

test('a menu reached by a link is reordered, indented, emptied and deleted', async ({
  page,
}) => {
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?admin/menus')
  await page.locator('#yw-main a[href*="menu=MenuAgenda"]').click()
  await expect(menuRows(page).first()).toBeVisible()
  const before = await labels(page)
  expect(before.length).toBeGreaterThan(2)

  await menuRows(page).nth(1).locator('[data-yw-menu-move="-1"]').click()
  expect(await labels(page)).toEqual([before[1], before[0], ...before.slice(2)])
  const second = menuRows(page).nth(1)
  await second.locator('[data-yw-menu-indent]').click()
  await expect(second).toHaveClass(/yw-menu-row--child/)
  await second.locator('[data-yw-menu-indent]').click()
  await expect(second).not.toHaveClass(/yw-menu-row--child/)
  await second.locator('[data-yw-menu-remove]').click()
  await expect(menuRows(page)).toHaveCount(before.length - 1)

  await page.goto('/?admin/menus')
  const line = page.locator('tr', { hasText: 'MenuAgenda' })
  const chrome = page.locator('tr', { hasText: 'MenuNavigation' })
  await expect(chrome.getByRole('button', { name: /Supprimer/ })).toHaveCount(0)
  const target = line.locator('input[name="menu"]')
  await target.evaluate((field) => {
    ;(field as HTMLInputElement).value = 'MenuNavigation'
  })
  await line.getByRole('button', { name: /Supprimer/ }).click()
  await page.locator('dialog[open] [data-yw-dialog-confirm]').click()
  await page.waitForLoadState()
  await expect(chrome).toBeVisible()
  await expect(target).toHaveValue('MenuAgenda')

  await line.getByRole('button', { name: /Supprimer/ }).click()
  await page.locator('dialog[open] [data-yw-dialog-confirm]').click()
  await expect(line).toHaveCount(0)
})

test('the hovered entry of a submenu stays inside its frame', async ({
  page,
}) => {
  await page.goto('/?TrombiAnnuaire')
  await page.locator('nav.yw-menu ul').evaluate((list) => {
    list.insertAdjacentHTML(
      'beforeend',
      '<li class="yw-dropdown yw-dropdown--open"><a href="#">Plus</a><ul class="yw-dropdown__menu"><li><a href="#">Dedans</a></li></ul></li>',
    )
  })
  const menu = page.locator('nav.yw-menu .yw-dropdown__menu')
  const frame = (await menu.boundingBox())!
  const entry = (await menu.locator('a').boundingBox())!
  expect(entry.x + entry.width).toBeLessThanOrEqual(frame.x + frame.width)
})

test('the settings of a panel open each time its page is edited, and the accordion keeps its label', async ({
  page,
}) => {
  test.slow()
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(
    page,
    'avant\n\n{{accordion}}\n{{panel title="Titre" type="collapsed"}}\ndedans\n{{end elem="panel"}}\n{{end elem="accordion"}}\n\nfin',
  )
  await saveEditor(page)
  await page.goto('/?PagePrincipale')

  for (const visit of ['first', 'second']) {
    await followBoosted(page, '?PagePrincipale/edit')
    await page
      .locator('.yw-wrapper-layer summary')
      .first()
      .click({ force: true, position: { x: 400, y: 20 } })
    const accordion = page.locator('.yw-active-frame__label')
    await accordion.click({ trial: true })
    await page.locator('.yw-layout-bar__label').click()
    await expect(page.locator('select[name="v[type]"]'), visit).toHaveValue(
      'collapsed',
    )
    await followBoosted(page, '?PagePrincipale')
  }
})
