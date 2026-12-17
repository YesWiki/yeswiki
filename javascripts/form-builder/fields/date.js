import { readConf, writeConf, suggestConf } from './commons/attributes.js'

export default {
  field: {
    label: _t('FORM_BUILDER_DATE_LABEL'),
    name: 'date',
    attrs: { type: 'date' },
    icon: '<svg class="yw-icon" aria-hidden="true"><use href="src/assets/icons.svg#calendar-event"/></svg>',
  },
  defaultIdentifier: 'bf_date_debut_evenement',
  attributes: {
    default: {
      label: _t('BAZ_FORM_EDIT_DATE_TODAY_BUTTON'),
      options: { ' ': _t('NO'), today: _t('YES') },
    },
    entry_mode: {
      label: _t('BAZ_FORM_EDIT_DATE_ENTRY_MODE'),
      options: {
        '': _t('BAZ_FORM_EDIT_DATE_ENTRY_MODE_AUTO'),
        time: _t('BAZ_FORM_EDIT_DATE_ENTRY_MODE_TIME'),
        allday: _t('BAZ_FORM_EDIT_DATE_ENTRY_MODE_ALL_DAY'),
      },
    },
    hint: { label: _t('BAZ_FORM_EDIT_HELP'), value: '' },
    read_access: readConf,
    write_access: writeConf,
    suggest_access: suggestConf,
  },
  advancedAttributes: [
    'read_access',
    'write_access',
    'suggest_access',
    'default',
    'entry_mode',
  ],
}
