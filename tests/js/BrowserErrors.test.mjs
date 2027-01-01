import assert from 'node:assert/strict'
import { test } from 'node:test'

import { REVOKE_DELAY_MS, saveBlob } from '../../assets/Components/SaveBlob.js'
import { isInjectedScriptError } from '../../assets/Layout/InjectedScriptError.js'
import { ignoreRepeatedPopoverCalls } from '../../assets/Layout/PopoverCompat.js'

test('saveBlob keeps the blob URL alive after the click', (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] })
  const revoked = []
  const link = { style: {}, click: () => {}, remove: () => {} }
  t.mock.method(URL, 'createObjectURL', () => 'blob:x')
  t.mock.method(URL, 'revokeObjectURL', (url) => revoked.push(url))
  globalThis.document = { createElement: () => link, body: { appendChild: () => {} } }
  t.after(() => delete globalThis.document)

  saveBlob({}, 'a.txt')

  assert.equal(link.download, 'a.txt')
  assert.deepEqual(revoked, [])
  t.mock.timers.tick(REVOKE_DELAY_MS)
  assert.deepEqual(revoked, ['blob:x'])
})

test('repeated popover calls do nothing', () => {
  let calls = 0
  const proto = {
    open: false,
    matches() {
      return this.open
    },
    showPopover() {
      if (this.open) throw new Error('InvalidStateError')
      this.open = true
      calls++
    },
    hidePopover() {
      if (!this.open) throw new Error('InvalidStateError')
      this.open = false
      calls++
    },
  }
  ignoreRepeatedPopoverCalls(proto)

  proto.showPopover()
  proto.showPopover()
  proto.hidePopover()
  proto.hidePopover()

  assert.equal(calls, 2)
})

test('browsers without popover support are left alone', () => {
  const proto = {}
  ignoreRepeatedPopoverCalls(proto)
  assert.equal(proto.showPopover, undefined)
})

test('only parse errors of scripts that are not ours are dropped', () => {
  const event = (errorClass, errorMessage, file) => ({
    errors: [{ errorClass, errorMessage, stacktrace: [{ file }] }],
  })
  const message = "Failed to execute 'appendChild' on 'Node': Unexpected identifier 'as'"

  assert.equal(isInjectedScriptError(event('SyntaxError', message, 'global code')), true)
  assert.equal(
    isInjectedScriptError(event('SyntaxError', message, 'https://example.org/build/js/a.js')),
    false,
  )
  assert.equal(isInjectedScriptError(event('TypeError', message, 'global code')), false)
  assert.equal(
    isInjectedScriptError(event('SyntaxError', 'Unexpected token', 'global code')),
    false,
  )
})
