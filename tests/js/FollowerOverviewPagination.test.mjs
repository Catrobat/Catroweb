import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const source = readFileSync(
  new URL('../../assets/User/FollowerOverview.js', import.meta.url),
  'utf8',
)
  .replace(/^import .*$/gm, '')
  .replace(/^export /gm, '')

function makeList() {
  let html = []
  return {
    after() {},
    classList: { toggle() {} },
    insertAdjacentHTML: (_position, card) => html.push(card),
    replaceChildren: () => {
      html = []
    },
    querySelectorAll: () => [],
    ids: () => html.map((card) => card.match(/follower-item-(\w+)/)?.[1]),
  }
}

const user = (id) => ({ id, username: id })

// The followers list is served in pages of two, the following list stays empty.
async function makePage(followers, { failFirstLoad = false } = {}) {
  const list = makeList()
  const buttons = []
  let click
  let failNext = failFirstLoad
  const errors = []
  const fetch = async (url, options = {}) => {
    if (options.method === 'POST') return new Response(null, { status: 204 })
    const isFollowers = url.includes('/followers')
    if (isFollowers && failNext) {
      failNext = false
      return new Response(null, { status: 503 })
    }
    const start = Number(new URL(url, 'https://share.test').searchParams.get('cursor') ?? 0)
    const data = isFollowers ? followers.slice(start, start + 2) : []
    const hasMore = isFollowers && start + 2 < followers.length
    return Response.json({
      data,
      has_more: hasMore,
      next_cursor: hasMore ? String(start + 2) : null,
    })
  }

  runInNewContext(source, {
    escapeHtml: (text) => text,
    escapeAttr: (text) => text,
    buildPictureHTML: () => '',
    withDisabledButton,
    fetch,
    console: { error() {} },
    showSnackbar: (_selector, message) => errors.push(message),
    SnackbarDuration: { error: 5000 },
    AbortController,
    URLSearchParams,
    window: { location: {} },
    document: {
      addEventListener: (_type, listener) => listener(),
      createElement: () => {
        const button = {
          setAttribute() {},
          append() {},
          addEventListener(_type, listener) {
            this.click = listener
          },
        }
        buttons.push(button)
        return button
      },
      getElementById: (id) =>
        id === 'follower-cards' ? list : id.includes('count') ? null : makeList(),
      querySelector: (selector) =>
        ({
          '.js-follower-overview': {
            dataset: {
              userId: 'owner',
              userRole: 'user',
              loadMore: 'Load more',
              tryAgain: 'Try again',
              somethingWentWrongError: 'Could not load users',
            },
          },
          '.tab-content': {
            addEventListener: (_type, listener) => {
              click = listener
            },
          },
        })[selector] ?? null,
    },
  })
  await setImmediate()

  return {
    list,
    loadMoreButton: buttons[0],
    errors,
    failNextLoad() {
      failNext = true
    },
    async loadMore() {
      buttons[0].click()
      await setImmediate()
    },
    async follow(id) {
      const button = { disabled: false, dataset: { userId: id } }
      click({
        target: { closest: (name) => (name === '.follow-btn' ? button : null) },
        preventDefault() {},
        stopImmediatePropagation() {},
      })
      await setImmediate()
    },
  }
}

test('following someone keeps the users added by "Load more"', async () => {
  const page = await makePage(['a', 'b', 'c', 'd', 'e'].map(user))
  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['a', 'b', 'c', 'd'])

  await page.follow('c')

  assert.deepEqual(page.list.ids(), ['a', 'b', 'c', 'd'])
  assert.equal(page.loadMoreButton.hidden, false)

  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['a', 'b', 'c', 'd', 'e'])
  assert.equal(page.loadMoreButton.hidden, true)
})

test('following someone without "Load more" reloads only the first page', async () => {
  const page = await makePage(['a', 'b', 'c'].map(user))

  await page.follow('a')

  assert.deepEqual(page.list.ids(), ['a', 'b'])
  assert.equal(page.loadMoreButton.hidden, false)
})

test('a failed initial load can be retried without refreshing the page', async () => {
  const page = await makePage(['a', 'b', 'c'].map(user), { failFirstLoad: true })

  assert.deepEqual(page.list.ids(), [])
  assert.deepEqual(page.errors, ['Could not load users'])
  assert.equal(page.loadMoreButton.hidden, false)
  assert.equal(page.loadMoreButton.disabled, false)
  assert.equal(page.loadMoreButton.textContent, 'Try again')

  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['a', 'b'])
  assert.equal(page.loadMoreButton.textContent, 'Load more')
  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['a', 'b', 'c'])
  assert.equal(page.loadMoreButton.hidden, true)
})

test('retrying a failed next page preserves the current page and cursor', async () => {
  const page = await makePage(['a', 'b', 'c'].map(user))
  page.failNextLoad()

  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['a', 'b'])
  assert.equal(page.loadMoreButton.textContent, 'Try again')
  assert.equal(page.loadMoreButton.hidden, false)

  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['a', 'b', 'c'])
  assert.equal(page.loadMoreButton.hidden, true)
})

test('retrying a failed refresh after following reloads existing users before loading more', async () => {
  const followers = ['a', 'b', 'c', 'd', 'e'].map(user)
  const page = await makePage(followers)
  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['a', 'b', 'c', 'd'])

  followers[0] = user('new')
  page.failNextLoad()
  await page.follow('c')
  assert.equal(page.loadMoreButton.textContent, 'Try again')
  assert.deepEqual(page.list.ids(), ['a', 'b', 'c', 'd'])

  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['new', 'b', 'c', 'd'])
  assert.equal(page.loadMoreButton.textContent, 'Load more')
  await page.loadMore()
  assert.deepEqual(page.list.ids(), ['new', 'b', 'c', 'd', 'e'])
})
