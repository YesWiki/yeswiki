export function recursivelyCalculateRelations(node, parentChain = []) {
  const allParents = [...parentChain]
  const descendants = []

  // Recursively calculate relations for children
  if (node.children && node.children.length > 0) {
    node.children.forEach((child) => {
      const childNode = recursivelyCalculateRelations(child, [
        node,
        ...allParents,
      ])
      descendants.push(child, ...childNode.descendants)
    })
  }

  node.parent = allParents[0]
  node.parents = allParents
  node.descendants = descendants
  return node
}

// deepGet({ comment: { label: 'foo' }}, 'comment.label') => 'foo'
export function deepGet(obj, path) {
  if (obj === undefined) return undefined
  if (typeof path === 'string') return deepGet(obj, path.split('.'))
  if (path.length === 0) return obj
  return deepGet(obj[path[0]], path.slice(1))
}

/** Text made safe to insert as HTML or inside a quoted attribute. */
export function escapeHtml(text) {
  return String(text ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
}

/** Field types whose value is purified on save, so it may be inserted as HTML. */
export const HTML_FIELD_TYPES = ['text', 'textelong', 'titre']

/** A field value as HTML: kept for the purified types, escaped for any other. */
export function fieldValueHtml(type, value) {
  return HTML_FIELD_TYPES.includes(type) ? value : escapeHtml(value)
}

/** A URL field value as a link when it is an http(s) URL, as escaped text otherwise. */
export function linkHtml(url) {
  if (!url) return ''
  return /^https?:\/\//i.test(url)
    ? `<a href="${escapeHtml(url)}" class="newtab">${escapeHtml(url)}</a>`
    : escapeHtml(url)
}
