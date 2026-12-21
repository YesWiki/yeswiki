export function mapFieldsConf(callback) {
  return Object.fromEntries(
    Object.entries(window.formBuilderFields)
      .map(([name, conf]) => [name, callback(conf)])
      .filter(([_name, conf]) => !!conf),
  )
}

/** Gives each select of a duplicated field the value chosen in the original, which cloning the DOM loses. */
export function copySelectValues($source, $clone) {
  const $cloneSelects = $clone.find('select')
  $source.find('select').each(function (index) {
    $cloneSelects.eq(index).val($(this).val())
  })
}

/** Removes the buttons and markers whose event handlers were not cloned, so the field can be set up again. */
export function resetClonedField($clone) {
  $clone
    .find('.show-advanced-attributes-btn, .edit-list-btn, .add-list-btn')
    .remove()
  $clone.find('.initialized').removeClass('initialized')
}

export function adjustDefaultAcls(field) {
  if (!Object.prototype.hasOwnProperty.call(field, 'read')) {
    field.read = [' * '] // everyone by default
  }
  if (!Object.prototype.hasOwnProperty.call(field, 'write')) {
    field.write =
      field.type === 'champs_mail'
        ? [' % '] // owner and @admins by default for e-mail
        : [' * '] // everyone by default
  }
  if (
    field.type === 'acls' &&
    !Object.prototype.hasOwnProperty.call(field, 'comment')
  ) {
    field.comment = ['comments-closed'] // comments-closed by default
  }
  if (field.type === 'champs_mail' && !('seeEmailAcls' in field)) {
    field.seeEmailAcls = [' % '] // owner and @admins by default
  }
}

export function addAdvancedAttributesSection($field) {
  if (!$field.attr('type')) return

  const advancedAttributes =
    window.formBuilderFields[$field.attr('type')].advancedAttributes || []
  if (advancedAttributes.length > 0) {
    advancedAttributes.forEach((attr) => {
      $field.find(`.form-elements .${attr}-wrap`).addClass('advanced')
    })
    const $button =
      $(`<button class="btn btn-info show-advanced-attributes-btn" type="button">
      ${_t('BAZ_FORM_ADVANCED_PARAMS')}
    </button>`)
    $button.on('click', () => $field.toggleClass('show-advanced-attributes'))
    $field.find('.form-elements').append($button)
  }
}

export function adjustJqueryBuilderUI($field) {
  // Change names
  $field.find('.form-group.name-wrap label').text(_t('BAZ_FORM_EDIT_UNIQUE_ID'))
  $field.find('.form-group.label-wrap label').text(_t('BAZ_FORM_EDIT_NAME'))
  // Changes icons and icons helpers
  $field
    .find('a[type=remove].formbuilder-icon-cancel')
    .removeClass('formbuilder-icon-cancel')
    .addClass('btn-icon')
    .html('<i class="fa fa-trash"></i>')
  $field
    .find('a[type=copy].formbuilder-icon-copy')
    .attr('title', _t('DUPLICATE'))
  $field
    .find('a[type=edit].formbuilder-icon-pencil')
    .attr('title', _t('BAZ_FORM_EDIT_HIDE'))
}

export function convertToBytes(base64content) {
  const byteCharacters = base64content
  const sliceSize = 512
  let byteNumbers
  let slice
  const byteArrays = new [].constructor()
  for (let offset = 0; offset < byteCharacters.length; offset += sliceSize) {
    slice = byteCharacters.slice(offset, offset + sliceSize)
    byteNumbers = new [].constructor(slice.length)
    for (let idx = 0; idx < slice.length; idx++) {
      byteNumbers[idx] = slice.charCodeAt(idx)
    }
    byteArrays.push(new Uint8Array(byteNumbers))
  }
  return byteArrays
}
