function showWhatTheChoiceNeeds(form) {
  const duration = form.querySelector('[data-share-link-duration]').value
  const date = form.querySelector('[data-share-link-date]')
  date.hidden = duration !== 'date'
  date.required = duration === 'date'
  const writes = form.querySelector('[data-share-link-type]').value === 'write'
  form.querySelector('[data-share-link-warning]').hidden = !(writes && duration === 'never')
}

if (!window.ywShareLinksListening) {
  window.ywShareLinksListening = true

  document.addEventListener('change', (event) => {
    if (event.target.matches('[data-share-link-duration], [data-share-link-type]')) {
      showWhatTheChoiceNeeds(event.target.form)
    }
  })

  document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-share-link-copy]')
    if (!button) return
    const address = button.parentElement.querySelector('input')
    address.select()
    await navigator.clipboard.writeText(address.value)
    const label = button.textContent
    button.textContent = button.closest('.yw-share-links').dataset.copied
    setTimeout(() => { button.textContent = label }, 2000)
  })
}
