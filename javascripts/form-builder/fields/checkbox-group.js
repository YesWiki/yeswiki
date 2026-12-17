import {
  selectConf,
  enumEditorSetup,
  entriesDisplayConf,
  entriesDisplayAttributes,
  entriesDisplayEditorSetup,
} from './commons/attributes.js'

export default {
  field: {
    label: _t('BAZ_FORM_EDIT_CHECKBOX_LABEL'),
    name: 'checkbox-group',
    attrs: { type: 'checkbox-group' },
    icon: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-check2-square" viewBox="0 0 16 16"><path d="M3 14.5A1.5 1.5 0 0 1 1.5 13V3A1.5 1.5 0 0 1 3 1.5h8a.5.5 0 0 1 0 1H3a.5.5 0 0 0-.5.5v10a.5.5 0 0 0 .5.5h10a.5.5 0 0 0 .5-.5V8a.5.5 0 0 1 1 0v5a1.5 1.5 0 0 1-1.5 1.5H3z"/><path d="m8.354 10.354 7-7a.5.5 0 0 0-.708-.708L8 9.293 5.354 6.646a.5.5 0 1 0-.708.708l3 3a.5.5 0 0 0 .708 0z"/></svg>',
  },
  defaultIdentifier: 'bf_checkboxes',
  attributes: {
    ...selectConf,
    ...{
      display_method: {
        label: _t('BAZ_FORM_EDIT_FILLING_MODE_LABEL'),
        options: {
          ' ': _t('BAZ_FORM_EDIT_FILLING_MODE_NORMAL'),
          cards: _t('BAZ_FORM_EDIT_FILLING_MODE_CARDS'),
          pills: _t('BAZ_FORM_EDIT_FILLING_MODE_PILLS'),
          tags: _t('BAZ_FORM_EDIT_FILLING_MODE_TAGS'),
          dragndrop: _t('BAZ_FORM_EDIT_FILLING_MODE_DRAG_AND_DROP'),
        },
      },
      queries: {
        label: _t('BAZ_FORM_EDIT_QUERIES_LABEL'),
        value: '',
        placeholder: `ex. : checkboxfiche6=PageTag ; cf. ${wiki.url('doc')}#/docs/fr/bazar?id=_323-afficher-une-partie-des-donn%C3%A9es-query`,
      },
      order_by: {
        label: _t('BAZ_FORM_EDIT_OPTIONS_ORDER_BY_LABEL'),
        value: '',
        placeholder: _t('BAZ_FORM_EDIT_OPTIONS_ORDER_BY_PLACEHOLDER'),
      },
      order_direction: {
        label: _t('BAZ_FORM_EDIT_OPTIONS_ORDER_DIRECTION_LABEL'),
        options: {
          asc: _t('BAZ_FORM_EDIT_OPTIONS_ORDER_ASC'),
          desc: _t('BAZ_FORM_EDIT_OPTIONS_ORDER_DESC'),
        },
      },
      max_options: {
        label: _t('BAZ_FORM_EDIT_OPTIONS_MAX_LABEL'),
        type: 'number',
        value: '',
        placeholder: _t('BAZ_FORM_EDIT_OPTIONS_MAX_PLACEHOLDER'),
      },
      filter_limit: {
        label: _t('BAZ_FORM_EDIT_OPTIONS_FILTER_LIMIT_LABEL'),
        type: 'number',
        value: '',
        placeholder: _t('BAZ_FORM_EDIT_OPTIONS_FILTER_LIMIT_PLACEHOLDER'),
        description: _t('BAZ_FORM_EDIT_OPTIONS_FILTER_LIMIT_HINT'),
      },
      ...entriesDisplayConf,
    },
  },
  advancedAttributes: [
    'read_access',
    'write_access',
    'suggest_access',
    'queries',
    'order_by',
    'order_direction',
    'max_options',
    'filter_limit',
    ...entriesDisplayAttributes,
  ],
  editorSetup: (api) => {
    enumEditorSetup(api)
    entriesDisplayEditorSetup(api)
  },
}
