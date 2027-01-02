import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Studio/StudioDetailPage.js', import.meta.url),
  'utf8',
)
const extract = (name) => source.match(new RegExp(`^function ${name}\\(.*?^\\}`, 'ms'))[0]

// Runs one header render function and returns the HTML it writes
function render(name, args) {
  const container = { style: {}, innerHTML: '' }

  runInNewContext(`${extract(name)}\n${name}(${args})`, {
    escapeHtml: String,
    createModalHtml: () => '',
    document: { getElementById: () => container },
  })

  return container.innerHTML
}

test('the members control is a named button', () => {
  const html = render(
    'renderMembersSection',
    `{ dataset: { transMembersTitle: 'Members' } }, { user_role: 'admin' }, '', '1', true`,
  )

  assert.match(html, /<button type="button"[^>]*--member"/)
  assert.match(html, /<span class="visually-hidden">Members<\/span>/)
})

test('the activity control is a named button', () => {
  const html = render(
    'renderActivitiesSection',
    `{ dataset: { transActivityTitle: 'Activity', transLoadMore: 'Mehr laden', transTryAgain: 'Erneut versuchen' } }, {}, '', '1', true`,
  )

  assert.match(html, /<button type="button"[^>]*--activity"/)
  assert.match(html, /<span class="visually-hidden">Activity<\/span>/)
  assert.match(html, /data-trans-load-more="Mehr laden"/)
  assert.match(html, /data-trans-try-again="Erneut versuchen"/)
})

test('the join requests control is a named button', () => {
  const html = render(
    'renderJoinRequestsSection',
    `{ dataset: { transJoinRequestsTitle: 'Join requests' } }, {}, '', '1'`,
  )

  assert.match(html, /<button type="button"[^>]*--join-requests"/)
  assert.match(html, /<span class="visually-hidden">Join requests<\/span>/)
})
