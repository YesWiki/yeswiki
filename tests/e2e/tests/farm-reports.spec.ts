import { expect, Page, test } from '@playwright/test'
import { createEntry, createForm } from '../helpers/bazar'
import { resetEnv } from '../helpers/db'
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
