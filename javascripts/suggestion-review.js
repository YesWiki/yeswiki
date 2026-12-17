// The review screen of a suggestion: correcting a text ticks its field, so that the correction is published.
document.querySelectorAll('[data-suggestion-field]').forEach((field) => {
  const keep = field.querySelector('input[name="review_keep[]"]')
  if (!keep) return
  ;['input', 'change'].forEach((type) =>
    field.addEventListener(type, (event) => {
      if (event.target !== keep) keep.checked = true
    }),
  )
})
