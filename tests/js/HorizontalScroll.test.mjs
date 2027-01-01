import assert from 'node:assert/strict'
import test from 'node:test'

import {
  getHorizontalScrollPosition,
  scrollTowardsEnd,
} from '../../assets/Components/HorizontalScroll.js'

// A list of 1000px in a 400px wide container; scrollLeft as browsers report it for each direction
function list(t, direction, scrollLeft) {
  globalThis.getComputedStyle = () => ({ direction })
  t.after(() => delete globalThis.getComputedStyle)
  return { scrollWidth: 1000, clientWidth: 400, scrollLeft }
}

test('left-to-right: scrollLeft counts from the start on the left', (t) => {
  const position = getHorizontalScrollPosition(list(t, 'ltr', 0))
  assert.deepEqual(position, {
    rtl: false,
    max: 600,
    left: 0,
    right: 600,
    start: 0,
    end: 600,
    progress: 0,
  })
  const end = getHorizontalScrollPosition(list(t, 'ltr', 600))
  assert.equal(end.end, 0)
  assert.equal(end.progress, 1)
})

test('right-to-left: scrollLeft is 0 at the start on the right and negative towards the end', (t) => {
  const start = getHorizontalScrollPosition(list(t, 'rtl', 0))
  assert.equal(start.rtl, true)
  assert.equal(start.start, 0)
  assert.equal(start.end, 600)
  assert.equal(start.left, 600)
  assert.equal(start.right, 0)
  assert.equal(start.progress, 0)

  const middle = getHorizontalScrollPosition(list(t, 'rtl', -480))
  assert.equal(middle.progress, 0.8)
  assert.equal(middle.end, 120)

  const end = getHorizontalScrollPosition(list(t, 'rtl', -600))
  assert.equal(end.end, 0)
  assert.equal(end.left, 0)
  assert.equal(end.progress, 1)
})

test('a list that does not overflow is at both ends, and sub-pixel overshoot is clamped', (t) => {
  globalThis.getComputedStyle = () => ({ direction: 'rtl' })
  t.after(() => delete globalThis.getComputedStyle)
  const short = getHorizontalScrollPosition({ scrollWidth: 300, clientWidth: 400, scrollLeft: 0 })
  assert.equal(short.progress, 0)
  assert.equal(short.end, 0)

  assert.equal(getHorizontalScrollPosition(list(t, 'rtl', -600.4)).end, 0)
})

test('scrollTowardsEnd scrolls to the right, or to the left in right-to-left languages', (t) => {
  const ltr = list(t, 'ltr', 100)
  scrollTowardsEnd(ltr, 50)
  assert.equal(ltr.scrollLeft, 150)

  const rtl = list(t, 'rtl', -100)
  scrollTowardsEnd(rtl, 50)
  assert.equal(rtl.scrollLeft, -150)
})
