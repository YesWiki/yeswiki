/** Which wrappers the editor's blocks sit in, and where the next inserted block goes, worked out on the list of block tags. */

/** Pair each opening tag with its closing one, outermost first, then in document order. */
export function pairRegions(tags, roleOf) {
  const open = []
  const regions = []

  tags.forEach((tag, index) => {
    if (!tag) return
    const { name, role, closes } = roleOf(tag)
    if (role !== 'close') {
      open.push({ name, tag, from: index })
      return
    }
    const opener = open.findLastIndex((candidate) => candidate.name === closes)
    if (opener === -1) return
    regions.push({ ...open[opener], to: index })
    open.splice(opener, 1)
  })

  regions.sort((a, b) => a.from - b.from)
  regions.forEach((region) => {
    region.nested = regions.some(
      (other) =>
        other !== region && other.from < region.from && other.to > region.to,
    )
  })

  return regions
}

/** The region whose opening or closing tag is the block at this index, or null. */
export function regionBoundedAt(regions, index) {
  return (
    regions.find((region) => region.from === index || region.to === index) ??
    null
  )
}

/** The regions holding the block at this index, outermost first. */
export function enclosingRegions(regions, index) {
  return regions.filter((region) => region.from < index && region.to > index)
}

/** A group of columns takes what follows it; any other wrapper takes it inside, at the end. */
export function insertionInto(region) {
  return region.name === 'grid' ? { after: region.to } : { before: region.to }
}

/** Where to insert, given the active block's index or the active region; null means the end of the document. */
export function insertionPoint(regions, active) {
  if (!active) return null
  if (active.region) return insertionInto(active.region)

  const bounded = regionBoundedAt(regions, active.index)

  return bounded ? insertionInto(bounded) : { after: active.index }
}

/** The wrapper one level out from the active block or wrapper, which Escape moves to; null at the top of the page. */
export function regionAbove(regions, active) {
  if (!active) return null
  const own = active.region ?? regionBoundedAt(regions, active.index) ?? null
  const holders = enclosingRegions(regions, own ? own.from : active.index)

  return holders.at(-1) ?? null
}
