import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { setImmediate } from 'node:timers/promises'
import { runInNewContext } from 'node:vm'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const read = (path) =>
  readFileSync(new URL(`../../assets/${path}`, import.meta.url), 'utf8')
    .replace(/^import .*$/gm, '')
    .replace(/^export /gm, '')

function makeButton(properties = {}) {
  return {
    disabled: false,
    dataset: {},
    style: {},
    addEventListener() {},
    ...properties,
  }
}

function makeFetch() {
  const requests = []
  const fetch = (url, options = {}) => {
    const { promise, resolve, reject } = Promise.withResolvers()
    requests.push({ url, method: options.method ?? 'GET', resolve, reject })
    return promise
  }
  return { fetch, requests }
}

async function makeProfilePage({ ownerId, targetId, action, fromHeader, isFollowingOwner }) {
  let click
  const followHeaderBtn = makeButton({
    dataset: { userId: ownerId, userName: 'UserB' },
    style: { display: isFollowingOwner ? 'none' : 'block' },
  })
  const followsHeaderBtn = makeButton({
    dataset: { userId: ownerId, userName: 'UserB' },
    style: { display: isFollowingOwner ? 'block' : 'none' },
  })
  const button = fromHeader
    ? action === 'follow'
      ? followHeaderBtn
      : followsHeaderBtn
    : makeButton({
        dataset: { userId: targetId, userName: 'UserC' },
        isConnected: true,
      })
  const buttonSelector = fromHeader
    ? action === 'follow'
      ? '.profile-follow.follow-btn'
      : '.profile-follows.unfollow-btn'
    : `.${action}-btn`
  const containerSelector = fromHeader ? '.profile' : '.tab-content'
  const overview = {
    dataset: { userId: ownerId, userRole: 'user', unfollowButton: 'Unfollow %username%' },
  }
  const list = {
    after() {},
    classList: { toggle() {} },
    insertAdjacentHTML() {},
    replaceChildren() {},
    querySelectorAll: () => [],
  }
  const { fetch, requests } = makeFetch()
  runInNewContext(
    read('User/FollowerOverview.js').replaceAll("await import('sweetalert2')", 'sweetalert'),
    {
      sweetalert: {
        default: {
          fire: () => Promise.resolve({ value: true }),
        },
      },
      escapeHtml: (text) => text,
      withDisabledButton,
      fetch,
      console,
      AbortController,
      URLSearchParams,
      window: { location: {} },
      document: {
        addEventListener: (_type, listener) => listener(),
        createElement: () => makeButton({ setAttribute() {}, append() {} }),
        getElementById: (id) => (id.includes('count') ? null : list),
        querySelector: (selector) =>
          ({
            '.js-follower-overview': overview,
            '.profile-follow': followHeaderBtn,
            '.profile-follows': followsHeaderBtn,
            [containerSelector]: {
              addEventListener: (_type, listener) => {
                click = () =>
                  listener({
                    target: { closest: (name) => (name === buttonSelector ? button : null) },
                    preventDefault() {},
                    stopImmediatePropagation() {},
                  })
              },
            },
          })[selector] ?? null,
      },
    },
  )

  const page = () => Response.json({ data: [], total_followers: 0, total_following: 0 })
  for (const request of requests.splice(0)) request.resolve(page())
  await setImmediate()

  return { click, followHeaderBtn, followsHeaderBtn, requests, page }
}

test('following a row user on another profile leaves header buttons unchanged', async () => {
  const { click, followHeaderBtn, followsHeaderBtn, requests, page } = await makeProfilePage({
    ownerId: '2',
    targetId: '3',
    action: 'follow',
    fromHeader: false,
    isFollowingOwner: false,
  })

  click()
  assert.equal(requests.length, 1)
  assert.equal(requests[0].method, 'POST')
  assert.match(requests[0].url, /\/api\/users\/3\/follow$/)

  requests.shift().resolve(new Response(null, { status: 204 }))
  await setImmediate()
  for (const request of requests.splice(0)) request.resolve(page())
  await setImmediate()

  assert.equal(followHeaderBtn.style.display, 'block')
  assert.equal(followsHeaderBtn.style.display, 'none')
})

test('unfollowing a row user on another profile leaves header buttons unchanged', async () => {
  const { click, followHeaderBtn, followsHeaderBtn, requests, page } = await makeProfilePage({
    ownerId: '2',
    targetId: '3',
    action: 'unfollow',
    fromHeader: false,
    isFollowingOwner: true,
  })

  click()
  await setImmediate()
  assert.equal(requests.length, 1)
  assert.equal(requests[0].method, 'DELETE')
  assert.match(requests[0].url, /\/api\/users\/3\/unfollow$/)

  requests.shift().resolve(new Response(null, { status: 204 }))
  await setImmediate()
  for (const request of requests.splice(0)) request.resolve(page())
  await setImmediate()

  assert.equal(followHeaderBtn.style.display, 'none')
  assert.equal(followsHeaderBtn.style.display, 'block')
})

test('following the profile owner from the header switches header buttons to Following', async () => {
  const { click, followHeaderBtn, followsHeaderBtn, requests, page } = await makeProfilePage({
    ownerId: '2',
    targetId: '2',
    action: 'follow',
    fromHeader: true,
    isFollowingOwner: false,
  })

  click()
  assert.equal(requests.length, 1)
  assert.equal(requests[0].method, 'POST')
  assert.match(requests[0].url, /\/api\/users\/2\/follow$/)

  requests.shift().resolve(new Response(null, { status: 204 }))
  await setImmediate()
  for (const request of requests.splice(0)) request.resolve(page())
  await setImmediate()

  assert.equal(followHeaderBtn.style.display, 'none')
  assert.equal(followsHeaderBtn.style.display, 'block')
})

test('unfollowing the profile owner from the header switches header buttons to Follow', async () => {
  const { click, followHeaderBtn, followsHeaderBtn, requests, page } = await makeProfilePage({
    ownerId: '2',
    targetId: '2',
    action: 'unfollow',
    fromHeader: true,
    isFollowingOwner: true,
  })

  click()
  await setImmediate()
  assert.equal(requests.length, 1)
  assert.equal(requests[0].method, 'DELETE')
  assert.match(requests[0].url, /\/api\/users\/2\/unfollow$/)

  requests.shift().resolve(new Response(null, { status: 204 }))
  await setImmediate()
  for (const request of requests.splice(0)) request.resolve(page())
  await setImmediate()

  assert.equal(followHeaderBtn.style.display, 'block')
  assert.equal(followsHeaderBtn.style.display, 'none')
})
