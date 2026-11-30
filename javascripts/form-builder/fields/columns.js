import { COLUMN_LAYOUTS } from '../../layout-widths.js'

export { COLUMN_LAYOUTS }

export const COLUMN_MARKERS = ['columns', 'columnchange', 'columnsend']

export default {
  field: {
    label: _t('BAZ_FORM_EDIT_COLUMNS'),
    name: 'columns',
    attrs: { type: 'columns' },
    icon: '<svg class="yw-icon" aria-hidden="true"><use href="src/assets/icons.svg#columns"/></svg>',
  },
  set: {
    label: _t('BAZ_FORM_EDIT_COLUMNS'),
    name: 'columns',
    icon: '<svg class="yw-icon" aria-hidden="true"><use href="src/assets/icons.svg#columns"/></svg>',
    fields: [
      {
        type: 'columns',
        layout: '6-6',
      },
      {
        type: 'columnchange',
      },
      {
        type: 'columnsend',
      },
    ],
  },
  attributes: {
    layout: {
      label: _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_LABEL'),
      options: Object.fromEntries(
        Object.entries(COLUMN_LAYOUTS).map(([key, { label }]) => [
          key,
          label(),
        ]),
      ),
    },
  },
  disabledAttributes: [
    'required',
    'default',
    'name',
    'label',
    'width',
    'new_row',
  ],
  editorHint: _t('BAZ_FORM_COLUMNS_HINT'),
}
