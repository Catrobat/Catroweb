import assert from 'node:assert/strict'
import test from 'node:test'
import {
  applyReactionPageResult,
  buildReactionsPageUrl,
  createReactionTabStates,
  getTabBadgeText,
  shouldHideReactionTab,
} from '../../assets/Project/ReactionsDialog.js'

function makeEntries(count, types = ['thumbs_up']) {
  return Array.from({ length: count }, (_, idx) => ({
    user: { id: `u-${idx}`, username: `user_${idx}` },
    types,
  }))
}

test('preserves exact counts and hides empty tabs when <= 100 users fit on first page', () => {
  const firstPage = {
    data: [...makeEntries(3, ['thumbs_up']), ...makeEntries(1, ['love'])],
    has_more: false,
    next_cursor: null,
  }
  const states = createReactionTabStates(
    firstPage,
    firstPage.data.map((e) => ({ user: { id: e.user.id, name: e.user.username }, types: e.types })),
  )

  assert.equal(getTabBadgeText(states.all), '4')
  assert.equal(getTabBadgeText(states['thumbs-up']), '3')
  assert.equal(getTabBadgeText(states.love), '1')
  assert.equal(shouldHideReactionTab('wow', states.wow), true)
  assert.equal(shouldHideReactionTab('smile', states.smile), true)
  assert.equal(shouldHideReactionTab('all', states.all), false)
})

test('clears partial counts when has_more is true and updates exact count when final page arrives', () => {
  const firstPage = {
    data: makeEntries(100, ['thumbs_up']),
    has_more: true,
    next_cursor: 'cursor-100',
  }
  const states = createReactionTabStates(
    firstPage,
    firstPage.data.map((e) => ({ user: { id: e.user.id, name: e.user.username }, types: e.types })),
  )

  assert.equal(getTabBadgeText(states.all), '')
  assert.equal(getTabBadgeText(states['thumbs-up']), '')
  assert.equal(shouldHideReactionTab('wow', states.wow), false)

  applyReactionPageResult(states.all, {
    data: makeEntries(1, ['wow']),
    has_more: false,
    next_cursor: null,
  })
  assert.equal(getTabBadgeText(states.all), '101')
})

test('hides a lazy type tab if it resolves with zero users and updates count when non-empty', () => {
  const firstPage = {
    data: makeEntries(100, ['thumbs_up']),
    has_more: true,
    next_cursor: 'cursor-100',
  }
  const states = createReactionTabStates(
    firstPage,
    firstPage.data.map((e) => ({ user: { id: e.user.id, name: e.user.username }, types: e.types })),
  )

  applyReactionPageResult(states.smile, { data: [], has_more: false, next_cursor: null })
  assert.equal(shouldHideReactionTab('smile', states.smile), true)
  assert.equal(getTabBadgeText(states.smile), '0')

  applyReactionPageResult(states.wow, {
    data: makeEntries(2, ['wow']),
    has_more: false,
    next_cursor: null,
  })
  assert.equal(shouldHideReactionTab('wow', states.wow), false)
  assert.equal(getTabBadgeText(states.wow), '2')
})

test('buildReactionsPageUrl appends limit, type, and cursor cleanly', () => {
  assert.equal(
    buildReactionsPageUrl('/api/projects/1/reactions/users', 'wow', 'c1', 100),
    '/api/projects/1/reactions/users?limit=100&type=wow&cursor=c1',
  )
  assert.equal(
    buildReactionsPageUrl('/api/projects/1/reactions/users?foo=bar', null, null, 100),
    '/api/projects/1/reactions/users?foo=bar&limit=100',
  )
})
