import assert from 'node:assert/strict'
import { test } from 'node:test'
import { escapeAttr, escapeHtml } from '../../assets/Components/HtmlEscape.js'

test('escapes markup and both quote characters', () => {
  assert.equal(
    escapeHtml(`<b title="a" id='b'>&amp;</b>`),
    '&lt;b title=&quot;a&quot; id=&#39;b&#39;&gt;&amp;amp;&lt;/b&gt;',
  )
  assert.equal(escapeAttr('"'), '&quot;')
})

test('missing values become an empty string, numbers are kept', () => {
  assert.equal(escapeHtml(null), '')
  assert.equal(escapeHtml(undefined), '')
  assert.equal(escapeHtml(0), '0')
})
