/* Who belongs to a group: the filter over the names and the count of those checked. */
ywInitEach('[data-yw-group-members]', (form) => {
  const filter = form.querySelector('[data-yw-group-filter]')
  const names = [...form.querySelectorAll('.yw-groups__choice')]

  filter.addEventListener('input', () => {
    const asked = filter.value.trim().toLowerCase()
    names.forEach((name) => {
      name.hidden = !name.textContent.toLowerCase().includes(asked)
    })
    form.querySelectorAll('fieldset').forEach((set) => {
      set.hidden = !set.querySelector('.yw-groups__choice:not([hidden])')
    })
    form.querySelector('[data-yw-group-no-match]').hidden = names.some(
      (name) => !name.hidden,
    )
  })
  filter.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') event.preventDefault()
  })

  form.addEventListener('change', () => {
    form.querySelector('[data-yw-group-count]').textContent =
      form.querySelectorAll('.yw-groups__choice :checked').length
  })
})
