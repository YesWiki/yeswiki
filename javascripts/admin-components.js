/* Admin > Composants: each category's box ticks or unticks all its components, and shows when only some are ticked. */

/** Show whether all, none or some of a category's components are ticked. */
function reflect(category) {
  const all = category.querySelector('[data-yw-components-all]')
  const items = [...category.querySelectorAll('[data-yw-components-item]')]
  const ticked = items.filter((item) => item.checked).length
  all.checked = ticked === items.length
  all.indeterminate = ticked > 0 && ticked < items.length
}

ywInitEach('[data-yw-components-category]', (category) => {
  reflect(category)
  category.addEventListener('change', (event) => {
    if (event.target.matches('[data-yw-components-all]')) {
      for (const item of category.querySelectorAll(
        '[data-yw-components-item]',
      )) {
        item.checked = event.target.checked
      }
    }
    reflect(category)
  })
})
