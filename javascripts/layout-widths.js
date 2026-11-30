/** The widths a field or a block can take, and the column layouts a group of columns can take, shared by the form builder and the page editor. */

export const GRID_WIDTHS = {
  12: { short: '1/1', label: () => _t('FORM_BUILDER_WIDTH_12') },
  6: { short: '1/2', label: () => _t('FORM_BUILDER_WIDTH_6') },
  4: { short: '1/3', label: () => _t('FORM_BUILDER_WIDTH_4') },
  8: { short: '2/3', label: () => _t('FORM_BUILDER_WIDTH_8') },
  3: { short: '1/4', label: () => _t('FORM_BUILDER_WIDTH_3') },
  9: { short: '3/4', label: () => _t('FORM_BUILDER_WIDTH_9') },
}

export const QUICK_WIDTHS = ['12', '6', '4', '8']

export const COLUMN_LAYOUTS = {
  '6-6': {
    spans: [6, 6],
    short: '1/2+1/2',
    label: () => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_6_6'),
  },
  '4-8': {
    spans: [4, 8],
    short: '1/3+2/3',
    label: () => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_4_8'),
  },
  '8-4': {
    spans: [8, 4],
    short: '2/3+1/3',
    label: () => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_8_4'),
  },
  '4-4-4': {
    spans: [4, 4, 4],
    short: '1/3×3',
    label: () => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_4_4_4'),
  },
  '3-9': {
    spans: [3, 9],
    label: () => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_3_9'),
  },
  '9-3': {
    spans: [9, 3],
    label: () => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_9_3'),
  },
  '3-3-3-3': {
    spans: [3, 3, 3, 3],
    short: '1/4×4',
    label: () => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_3_3_3_3'),
  },
}

/** The layout these column sizes make, or null when they make none of them. */
export function layoutOfSizes(sizes) {
  const wanted = sizes.join('-')

  return Object.keys(COLUMN_LAYOUTS).includes(wanted) ? wanted : null
}
