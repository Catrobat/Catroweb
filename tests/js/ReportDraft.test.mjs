import assert from 'node:assert/strict'
import test from 'node:test'

import { readReportDraft } from '../../assets/Moderation/ReportDraft.js'

const EMPTY = { category: '', note: '' }

function storageWith(value) {
  return { getItem: () => value }
}

test('returns the saved category and note', () => {
  const storage = storageWith(JSON.stringify({ category: 'spam', note: 'looks fishy' }))
  assert.deepEqual(readReportDraft(storage, 'k'), { category: 'spam', note: 'looks fishy' })
})

test('returns an empty draft when nothing was saved', () => {
  assert.deepEqual(readReportDraft(storageWith(null), 'k'), EMPTY)
})

test('returns an empty draft for malformed JSON', () => {
  assert.deepEqual(readReportDraft(storageWith('{not json'), 'k'), EMPTY)
})

test('returns an empty draft when the saved value is not an object', () => {
  for (const value of ['null', '42', '"text"', '[1,2]']) {
    assert.deepEqual(readReportDraft(storageWith(value), 'k'), EMPTY)
  }
})

test('drops fields that are not strings', () => {
  const storage = storageWith(JSON.stringify({ category: 5, note: { a: 1 } }))
  assert.deepEqual(readReportDraft(storage, 'k'), { category: '', note: '' })
})

test('returns an empty draft when the storage cannot be read', () => {
  const storage = {
    getItem: () => {
      throw new DOMException('denied', 'SecurityError')
    },
  }
  assert.deepEqual(readReportDraft(storage, 'k'), EMPTY)
})
