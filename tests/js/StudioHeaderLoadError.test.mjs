import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
  new URL('../../assets/Studio/StudioDetailPage.js', import.meta.url),
  'utf8',
).replace(/^import .*$/gm, '')

for (const [failure, fetch] of [
  ['returns an HTTP error', async () => new Response(null, { status: 503 })],
  [
    'loses its connection',
    async () => {
      throw new TypeError('Failed to fetch')
    },
  ],
]) {
  test(`the studio header reports a request that ${failure}`, async (t) => {
    const removeSkeleton = t.mock.fn()
    const removeLoadingClass = t.mock.fn()
    const header = {
      dataset: { studioId: '42', baseUrl: '/app', transError: 'Unable to load the studio' },
      classList: { remove: removeLoadingClass },
      querySelectorAll: (selector) =>
        selector === '.js-studio-header-skeleton' ? [{ remove: removeSkeleton }] : [],
    }
    const listeners = []
    const showSnackbar = t.mock.fn()
    runInNewContext(source, {
      app: { register() {} },
      ActivityListController: null,
      CommentController: null,
      JoinRequestsController: null,
      MemberListController: null,
      ProjectListController: null,
      console: { error() {} },
      document: {
        addEventListener(type, callback) {
          if (type === 'DOMContentLoaded') listeners.push(callback)
        },
        getElementById: (id) => (id === 'studio-header' ? header : null),
      },
      fetch,
      SnackbarDuration: { error: 5000 },
      showSnackbar,
    })

    await Promise.all(listeners.map((load) => load()))
    assert.deepEqual(
      [...removeLoadingClass.mock.calls[0].arguments],
      ['studio-detail__header--loading'],
    )
    assert.equal(removeSkeleton.mock.callCount(), 1)
    assert.deepEqual(
      showSnackbar.mock.calls.map(({ arguments: args }) => [...args]),
      [['#share-snackbar', 'Unable to load the studio', 5000]],
    )
  })
}
