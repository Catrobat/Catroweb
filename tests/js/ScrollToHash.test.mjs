import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../assets/Layout/Base.js', import.meta.url), 'utf8').match(
  /^function initScrollToHash\(\) \{.*?^\}/ms,
)[0]

function setup(t, hash = '#late-target') {
  let tick
  let load
  const lookup = t.mock.fn(() => null)
  const scroll = t.mock.fn()
  const clear = t.mock.fn()
  const window = {
    location: { hash },
    addEventListener: (_type, callback) => {
      load = callback
    },
    setInterval: (callback) => {
      tick = callback
      return 42
    },
    clearInterval: clear,
    scrollTo: scroll,
  }
  runInNewContext(`${source}\ninitScrollToHash()`, {
    window,
    document: { getElementById: lookup },
  })
  load()
  return { window, tick, lookup, scroll, clear }
}

for (const hash of ['', '#different-target']) {
  test(`a pending initial hash scroll stops when navigation changes the hash to ${JSON.stringify(hash)}`, (t) => {
    const { window, tick, lookup, scroll, clear } = setup(t)
    tick()
    lookup.mock.mockImplementation(() => ({ offsetTop: 400 }))
    window.location.hash = hash
    tick()
    assert.equal(scroll.mock.callCount(), 0)
    assert.equal(lookup.mock.callCount(), 1)
    assert.equal(clear.mock.calls[0].arguments[0], 42)
  })
}

test('an unchanged hash still scrolls once its target becomes available', (t) => {
  const { tick, lookup, scroll, clear } = setup(t, '#123:target')
  tick()
  lookup.mock.mockImplementation(() => ({ offsetTop: 400 }))
  tick()
  assert.equal(lookup.mock.calls[1].arguments[0], '123:target')
  assert.deepEqual(Array.from(scroll.mock.calls[0].arguments), [0, 400])
  assert.equal(clear.mock.calls[0].arguments[0], 42)
})

test('an absent target still stops at the existing polling limit', (t) => {
  const { tick, scroll, clear } = setup(t)
  for (let i = 0; i < 102; i++) tick()
  assert.equal(scroll.mock.callCount(), 0)
  assert.equal(clear.mock.callCount(), 1)
})

test('an empty initial hash does not start polling', (t) => {
  const { tick } = setup(t, '')
  assert.equal(tick, undefined)
})
