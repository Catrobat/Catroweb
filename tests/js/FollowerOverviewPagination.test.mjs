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
async function makePage(followers) {
  const list = makeList()
  const buttons = []
  let click
  const fetch = async (url, options = {}) => {
    if (options.method === 'POST') return new Response(null, { status: 204 })
    const isFollowers = url.includes('/followers')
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
    console,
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
          '.js-follower-overview': { dataset: { userId: 'owner', userRole: 'user' } },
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
