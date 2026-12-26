// Horizontal lists in right-to-left languages start at the right edge: browsers report scrollLeft as 0 there and
// negative values while scrolling towards the end (the left edge). These helpers hide that difference.

export function isRtl(element) {
  return globalThis.getComputedStyle?.(element).direction === 'rtl'
}

/**
 * Where a horizontal scroll container is, independent of the writing direction.
 *
 * - `left` / `right`: distance in px to the physical left / right edge of the content
 * - `start` / `end`: distance in px to the start / end of the content (the right / left edge in RTL)
 * - `progress`: how far the list is scrolled from its start to its end, from 0 to 1
 */
export function getHorizontalScrollPosition(element) {
  const max = Math.max(element.scrollWidth - element.clientWidth, 0)
  const rtl = isRtl(element)
  const left = Math.min(Math.max(rtl ? element.scrollLeft + max : element.scrollLeft, 0), max)
  const right = max - left
  const [start, end] = rtl ? [right, left] : [left, right]

  return { rtl, max, left, right, start, end, progress: max > 0 ? start / max : 0 }
}

/** Scroll by a number of px towards the end of the list: to the right, or to the left in RTL. */
export function scrollTowardsEnd(element, amount) {
  element.scrollLeft += isRtl(element) ? -amount : amount
}
