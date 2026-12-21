import { test, expect, Page } from '@playwright/test'
import { resetEnv } from '../helpers/db'
import { attachConsole, watchConsole } from '../helpers/console'
import { ADMIN_PASSWORD, ADMIN_USERNAME, login } from '../helpers/login'
import { editorReady, editorText, openEditorWith } from '../helpers/editor'
import { components, toolbarButton } from '../helpers/wysiwyg'

test.beforeEach(async () => {
  resetEnv()
})

/** Pointing a list at a form. */

const PANEL = '#actions-builder-panel'
const SETTINGS = `${PANEL} .action-parameters-container`

/** The form picker, wherever in the panel the component put it. */
const formPicker = (page: Page) =>
  page.locator(`${PANEL} .yw-form-group.form-list`)

/** The forms it currently names -- it takes several, so this is a list. */
const pickedForms = async (page: Page) =>
  formPicker(page)
    .locator('label:has(input:checked)')
    .evaluateAll((labels) => labels.map((label) => label.textContent.trim()))

/** Add one to the selection, by the name a webmaster knows it by. */
const pickForm = async (page: Page, label: string) => {
  await formPicker(page).getByRole('checkbox', { name: label }).check()
}

/** One of the selects made of the chosen form's fields. */
/** Types into the palette's search until the narrowed list is the one shown, whenever the palette finishes loading. */
const searchPalette = async (page: Page, query: string) => {
  await expect(async () => {
    const search = page.locator(`${PANEL} input[type="text"]`).first()
    await search.fill('')
    await search.fill(query)
    await expect(
      page.locator(`${PANEL} [data-ab-component="section"]`),
    ).toHaveCount(0, { timeout: 2000 })
  }).toPass()
}

const fieldSelect = (page: Page) =>
  page.locator(`${PANEL} .yw-form-group.form-field select`).first()

test("a list offers this wiki's forms, and writes the one picked", async ({
  page,
}, testInfo) => {
  const watcher = watchConsole(page)
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?PagePrincipale/edit')
  await editorReady(page)

  await toolbarButton(page, 'yw-component').click()
  await expect(page.locator(PANEL)).toBeVisible()
  await searchPalette(page, 'Cartes')
  await page
    .locator(`${PANEL} .actions-builder-panel__component`)
    .first()
    .click()
  await expect(page.locator(SETTINGS)).toBeVisible()

  const offered = formPicker(page).locator('label')
  await expect(
    offered,
    'the seeded wiki has forms, and the picker lists them',
  ).not.toHaveCount(0)
  await expect(offered.first()).not.toHaveText(/^\s*$/)

  await pickForm(page, 'Agenda')
  await expect
    .poll(() => editorText(page), {
      message: 'the form is written into the tag',
    })
    .toContain('{{entrylist id="2" template="card"}}')

  await pickForm(page, 'Annuaire')
  await expect
    .poll(() => editorText(page), { message: 'both forms are written' })
    .toContain('id="1,2"')
  expect(
    await pickedForms(page),
    'and what it says is what it shows, in one order',
  ).toEqual(['Annuaire', 'Agenda'])

  await attachConsole(watcher, testInfo)
  expect(watcher.errors(), 'the browser reported errors').toEqual([])
})

/** ...and the fields of that form are what every other setting is made of. */
test('reopening a list shows its form, and the fields to map', async ({
  page,
}, testInfo) => {
  const watcher = watchConsole(page)
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(
    page,
    '{{entrylist id="2" template="card" displayfields="title=bf_nom"}}',
  )
  await components(page).first().click()
  await expect(page.locator(SETTINGS)).toBeVisible()

  await expect
    .poll(() => pickedForms(page), {
      message: 'the rail opens on the form the tag names',
    })
    .toEqual(['Agenda'])
  await expect
    .poll(() => fieldSelect(page).locator('option').count(), {
      message: "and offers that form's fields",
    })
    .toBeGreaterThan(1)

  await page
    .locator(`${PANEL} .yw-form-group.number input:visible`)
    .first()
    .fill('4')
  await expect
    .poll(() => editorText(page), { message: 'the mapping is still there' })
    .toContain('displayfields="title=bf_nom"')

  await attachConsole(watcher, testInfo)
  expect(watcher.errors(), 'the browser reported errors').toEqual([])
})

/** A Presentation writes whichever source it is pointed at, and only a form has a form to pick: the picker belongs to the `entrylist` source rather than to the card. */
test('picking a feed as the source takes the form picker away', async ({
  page,
}, testInfo) => {
  const watcher = watchConsole(page)
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, '{{entrylist id="2" template="card"}}')
  await components(page).first().click()
  await expect(page.locator(SETTINGS)).toBeVisible()
  await expect(formPicker(page)).toBeVisible()

  await page
    .locator(`${PANEL} .yw-form-group.list select`)
    .first()
    .selectOption('syndication')

  await expect(formPicker(page)).toBeHidden()
  await expect
    .poll(() => editorText(page), {
      message: 'and the tag follows the source',
    })
    .toContain('{{syndication template="card"}}')

  await page
    .locator(`${PANEL} .yw-form-group.number:visible input`)
    .last()
    .fill('180')
  await expect
    .poll(() => editorText(page), { message: 'the feed can be told to cut it' })
    .toContain('maxchars="180"')

  await attachConsole(watcher, testInfo)
  expect(watcher.errors(), 'the browser reported errors').toEqual([])
})

/** ...and everything else a list can be told, which is the Source's half of a Presentation. */
test('a card list can be filtered, limited and sorted', async ({
  page,
}, testInfo) => {
  const watcher = watchConsole(page)
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, '{{entrylist id="2" template="card"}}')
  await components(page).first().click()
  await expect(page.locator(SETTINGS)).toBeVisible()

  await page
    .locator(`${PANEL} .yw-form-group.number:visible input`)
    .last()
    .fill('3')
  await expect.poll(() => editorText(page)).toContain('nb="3"')

  await expect(page.locator(`${PANEL} .advanced-params`)).toHaveCount(0)
  await page
    .locator(`${PANEL} .yw-form-group.list:visible select`)
    .filter({ has: page.locator('option[value="desc"]') })
    .first()
    .selectOption('desc')
  await expect.poll(() => editorText(page)).toContain('order="desc"')

  const query = page.locator(`${PANEL} .query`)
  await expect(query).toBeVisible()
  await query
    .locator('.query-group--root > .query-group__actions .btn-info')
    .click()
  const condition = query.locator('.query-builder__condition').first()
  await condition.locator('select').first().selectOption('bf_titre')
  await condition.locator('input[type="text"]').first().fill('Bordeaux')
  await expect
    .poll(() => editorText(page), { message: 'the condition is written' })
    .toContain('query="bf_titre=Bordeaux"')

  await attachConsole(watcher, testInfo)
  expect(watcher.errors(), 'the browser reported errors').toEqual([])
})

/** A condition is a row, and it has to read as one. */
test('the filter rows line up, with one remove button per row', async ({
  page,
}) => {
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(
    page,
    '{{entrylist id="2" template="card" query="bf_titre=Bordeaux|bf_ville!=Lyon"}}',
  )
  await components(page).first().click()
  await expect(page.locator(SETTINGS)).toBeVisible()

  const rows = page.locator(`${PANEL} .query .query-builder__condition`)
  await expect(rows, 'one row per condition').toHaveCount(2)
  await expect(
    page.locator(`${PANEL} .query .query-group__connector`),
    'two conditions are joined by a connector',
  ).toHaveValue('AND')

  const geometry = await rows.evaluateAll((elements) =>
    elements.map((row) => {
      const box = (el: Element) => el.getBoundingClientRect()
      const middle = (el: Element) => {
        const rect = box(el)
        return rect.top + rect.height / 2
      }
      const field = row.querySelector('.query-builder__field')!
      const operator = row.querySelector('.query-builder__operator')!
      const values = row.querySelector('.query-builder__value')!
      const remove = row.querySelector('.query-builder__remove')!

      return {
        field: { ...box(field).toJSON(), middle: middle(field) },
        operator: { ...box(operator).toJSON(), middle: middle(operator) },
        values: { ...box(values).toJSON(), middle: middle(values) },
        remove: { ...box(remove).toJSON(), middle: middle(remove) },
        removeButtons: row.querySelectorAll('.query-builder__remove').length,
      }
    }),
  )

  for (const row of geometry) {
    expect(row.removeButtons, 'one remove button per row').toBe(1)
    for (const control of [row.operator, row.values, row.remove]) {
      expect(
        Math.abs(control.middle - row.field.middle),
        'the whole condition sits on one line',
      ).toBeLessThan(4)
    }
    expect(row.operator.left, 'the operator follows the field').toBeGreaterThan(
      row.field.left,
    )
    expect(row.values.left, 'the value follows the operator').toBeGreaterThan(
      row.operator.left,
    )
    expect(
      row.remove.left,
      'and the button closes the row',
    ).toBeGreaterThanOrEqual(row.values.right)
    expect(
      row.operator.width,
      'the operator is narrower than the field',
    ).toBeLessThan(row.field.width)
  }

  expect(Math.round(geometry[0].field.width)).toBe(
    Math.round(geometry[1].field.width),
  )
})

/** The card's own settings, in the order they are read in: what the list is pointed at, what each zone of a card shows, what the card looks like, then which entries to take. */
test('the card settings are laid out in pairs, with nothing hidden', async ({
  page,
}, testInfo) => {
  const watcher = watchConsole(page)
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, '{{entrylist id="2" template="card"}}')
  await components(page).first().click()
  await expect(page.locator(SETTINGS)).toBeVisible()

  const rows = await page.evaluate(() => {
    const byTop: Record<number, string[]> = {}
    document
      .querySelectorAll(
        '#actions-builder-panel .config-cell label:not(.ab-choice), #actions-builder-panel .config-cell legend, #actions-builder-panel .multi-input-container.field-mapping > * label',
      )
      .forEach((label) => {
        const box = (label as HTMLElement).getBoundingClientRect()
        if (box.height === 0) return
        const top = Math.round(box.top / 10)
        byTop[top] = byTop[top] || []
        const text = (label.textContent || '').trim()
        if (text && !byTop[top].includes(text)) byTop[top].push(text)
      })
    return Object.keys(byTop)
      .map(Number)
      .sort((a, b) => a - b)
      .map((top) => byTop[top].join(' | '))
  })

  expect(rows.slice(0, 10)).toEqual([
    'Ce qui est listé | Choisissez un formulaire',
    'Zone de titre | Zone de sous titre',
    'Zone visuelle | Zone de texte',
    'Zone flottante | Zone de pied de bloc',
    "Bouton d'action | Zone de date",
    'Lors du clic, afficher la fiche',
    "Colonnes | Cadrage de l'image",
    'Nombre de fiches par page | Limitation',
    'Trier sur le champ | Ordre',
    'Ordre des fiches | Barre de recherche',
  ])

  await attachConsole(watcher, testInfo)
  expect(watcher.errors(), 'the browser reported errors').toEqual([])
})

/** The seventh zone of a card: a button, which is off unless the list asks for one. */
test('a card can carry a button to the entry', async ({ page }, testInfo) => {
  const watcher = watchConsole(page)
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, '{{entrylist id="2" template="card"}}')
  await components(page).first().click()
  await expect(page.locator(SETTINGS)).toBeVisible()

  const cta = page
    .locator(`${PANEL} .multi-input-container.field-mapping .yw-form-group`)
    .filter({ hasText: "Bouton d'action" })
    .locator('select')
  await expect(cta, 'no button until one is asked for').toHaveValue('')
  await cta.selectOption('edit')

  await expect
    .poll(() => editorText(page), {
      message: 'the choice rides in displayfields',
    })
    .toContain('cta=edit')

  await attachConsole(watcher, testInfo)
  expect(watcher.errors(), 'the browser reported errors').toEqual([])
})

/** Where a list opens its entries belongs to the `entrylist` source, so a feed does not offer it. */
test('a list of cards can be told to open its entries in a pop-up', async ({
  page,
}, testInfo) => {
  const watcher = watchConsole(page)
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, '{{entrylist id="2" template="card"}}')
  await components(page).first().click()
  await expect(page.locator(SETTINGS)).toBeVisible()

  const opening = page
    .locator(`${PANEL} .yw-form-group`, {
      hasText: 'Lors du clic, afficher la fiche',
    })
    .locator('select')
  await expect(opening).toBeVisible()
  await opening.selectOption('modal')
  await expect
    .poll(() => editorText(page), {
      message: 'the choice is written into the tag',
    })
    .toContain('entrydisplay="modal"')

  await page
    .locator(`${PANEL} .yw-form-group.list select`)
    .first()
    .selectOption('syndication')
  await expect(opening).toBeHidden()

  await attachConsole(watcher, testInfo)
  expect(watcher.errors(), 'the browser reported errors').toEqual([])
})

test('the form picker at the bottom of the rail shows every form in the rail itself', async ({
  page,
}) => {
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await page.goto('/?PagePrincipale/edit')
  await editorReady(page)

  await toolbarButton(page, 'yw-component').click()
  await searchPalette(page, 'création')
  await page
    .locator(`${PANEL} .actions-builder-panel__component`)
    .first()
    .click()
  await expect(page.locator(SETTINGS)).toBeVisible()

  const last = formPicker(page).locator('label').last()
  await last.scrollIntoViewIfNeeded()
  await expect(last).toBeInViewport({ ratio: 1 })
})

test('a setting changed the instant the panel shows is not lost', async ({
  page,
}) => {
  await login(page, ADMIN_USERNAME, ADMIN_PASSWORD)
  await openEditorWith(page, '{{entrylist id="2" template="card"}}')
  await page.evaluate((panel) => {
    const seen = new MutationObserver(() => {
      const nb = [
        ...document.querySelectorAll<HTMLInputElement>(
          `${panel} .yw-form-group.number input[name="v[nb]"]`,
        ),
      ].at(-1)
      if (!nb) return
      seen.disconnect()
      nb.value = '3'
      nb.dispatchEvent(new Event('input', { bubbles: true }))
      nb.dispatchEvent(new Event('change', { bubbles: true }))
    })
    seen.observe(document.querySelector(panel), {
      childList: true,
      subtree: true,
    })
  }, PANEL)
  await components(page).first().click()
  await expect.poll(() => editorText(page)).toContain('nb="3"')
})
