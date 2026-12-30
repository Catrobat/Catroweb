import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { normalizeApiResponse } from '../../assets/Api/ResponseHelper.js'
import { withDisabledButton } from '../../assets/Components/PendingButton.js'

const source = readFileSync(
  new URL('../../assets/controllers/project/browse_controller.js', import.meta.url),
  'utf8',
).replace(/^import .*\n/gm, '')

function createController(fetch, replaceSnackbar) {
  const BrowseController = runInNewContext(
    `${source.replace('export default class', 'class BrowseController')}\nBrowseController`,
    {
      Controller: class {},
      AcceptLanguage: class {
        get() {
          return 'en'
        }
      },
      URLSearchParams,
      normalizeApiResponse,
      withDisabledButton,
      replaceSnackbar,
      SnackbarDuration: { error: 7000 },
      console: { error() {} },
      fetch,
    },
  )
  const controller = new BrowseController()
  controller.element = { dataset: { transLoadError: 'Localized load error' } }
  controller.apiBaseUrlValue = '/api'
  controller._readTranslations()
  return controller
}

for (const [label, fetchPage, retry, retryTarget, removeSkeletons, render, updateButton, path] of [
  [
    'My Projects',
    '_fetchMyProjects',
    'retryMyProjects',
    'myProjectsRetryTarget',
    '_removeMyProjectsSkeletons',
    '_renderMyProjects',
    '_updateMyProjectsLoadMoreButton',
    '/api/projects/user',
  ],
  [
    'Explore Projects',
    '_fetchExploreProjects',
    'retryExploreProjects',
    'exploreProjectsRetryTarget',
    '_removeExploreSkeletons',
    '_renderExploreProjects',
    '_updateLoadMoreButton',
    '/api/projects',
  ],
]) {
  test(`${label} can retry a failed first page in place`, async (t) => {
    const requests = []
    const retryControl = { hidden: true }
    const button = { disabled: false }
    const controller = createController(async (url) => {
      requests.push(url)
      if (requests.length < 3) return new Response('Unavailable', { status: 503 })
      return Response.json({ data: [{ id: 'first-project' }], has_more: false })
    }, t.mock.fn())
    Object.assign(controller, {
      hasMoreExplore: true,
      [retryTarget]: retryControl,
      [removeSkeletons]: t.mock.fn(),
      [render]: t.mock.fn(),
      [updateButton]: t.mock.fn(),
    })

    await controller[fetchPage]()
    assert.equal(retryControl.hidden, false)
    assert.equal(controller[render].mock.callCount(), 0)

    const event = { currentTarget: button }
    const failedRetry = controller[retry](event)
    assert.equal(button.disabled, true)
    await controller[retry](event)
    await failedRetry
    assert.equal(retryControl.hidden, false)
    assert.equal(button.disabled, false)
    assert.equal(requests.length, 2)

    await controller[retry](event)
    assert.equal(retryControl.hidden, true)
    assert.equal(controller[render].mock.callCount(), 1)
    const endpoint = new URL(requests[0], 'https://example.test')
    assert.equal(endpoint.pathname, path)
    assert.equal(endpoint.searchParams.has('cursor'), false)
    assert.deepEqual(requests, [requests[0], requests[0], requests[0]])
  })
}

for (const hasMore of [true, false]) {
  test(`Explore retries page one after a render failure with has_more=${hasMore}`, async (t) => {
    const requests = []
    const cards = []
    const owned = { id: 'owned' }
    const controller = createController(async (url) => {
      requests.push(new URL(url, 'https://example.test'))
      if (requests.length === 1) {
        return Response.json({
          data: [{ id: 'partial' }, { id: 'owned' }, null],
          has_more: hasMore,
          next_cursor: hasMore ? 'skip-first-page' : null,
        })
      }
      return Response.json({
        data: [{ id: 'first-project' }],
        has_more: true,
        next_cursor: 'second-page',
      })
    }, t.mock.fn())
    Object.assign(controller, {
      tagValue: 'games',
      hasMoreExplore: true,
      exploreCursor: null,
      hasExploreProjectsTarget: true,
      exploreProjectsRetryTarget: { hidden: true },
      exploreProjectsTarget: {
        querySelectorAll: () => [],
        insertAdjacentHTML: (_position, html) => cards.push(html),
        replaceChildren: () => {
          cards.length = 0
        },
      },
      _projectsMap: { owned },
      _buildProjectCard: ({ id }) => `<article>${id}</article>`,
      _bindCardEvents() {},
    })

    await controller._fetchExploreProjects()
    assert.equal(controller.exploreProjectsRetryTarget.hidden, false)
    assert.equal(controller.exploreCursor, null)
    assert.equal(controller.hasMoreExplore, true)
    assert.deepEqual(cards, [])
    assert.deepEqual(controller._projectsMap, { owned })
    assert.equal(controller._projectsMap.owned, owned)

    await controller.retryExploreProjects({ currentTarget: { disabled: false } })
    assert.deepEqual(
      requests.map((request) => request.searchParams.get('cursor')),
      [null, null],
    )
    assert.deepEqual(
      requests.map((request) => request.searchParams.get('tag')),
      ['games', 'games'],
    )
    assert.deepEqual(cards, ['<article>first-project</article>'])
    assert.equal(controller.exploreCursor, 'second-page')
    assert.equal(controller.exploreProjectsRetryTarget.hidden, true)
  })
}

for (const [label, request, cursor, hasMore, busy, removeSkeletons, render, updateButton] of [
  [
    'My Projects',
    'loadMoreMyProjects',
    'myProjectsCursor',
    'hasMoreMyProjects',
    'myProjectsLoading',
    '_removeMyProjectsSkeletons',
    '_renderMyProjects',
    '_updateMyProjectsLoadMoreButton',
  ],
  [
    'Explore Projects',
    'loadMore',
    'exploreCursor',
    'hasMoreExplore',
    'exploreLoading',
    '_removeExploreSkeletons',
    '_renderExploreProjects',
    '_updateLoadMoreButton',
  ],
]) {
  for (const failure of ['HTTP', 'network']) {
    test(`${label} shows the ${failure} error and can retry the same page`, async (t) => {
      const calls = []
      const replaceSnackbar = t.mock.fn()
      const controller = createController(async (url) => {
        calls.push(new URL(url, 'https://example.test').searchParams.get('cursor'))
        if (calls.length === 1) {
          if (failure === 'network') throw new Error('Offline')
          return new Response('Unavailable', { status: 503 })
        }
        return Response.json({ data: [{ id: 'new-project' }], has_more: false })
      }, replaceSnackbar)
      Object.assign(controller, {
        [cursor]: 'next-page',
        [hasMore]: true,
        [removeSkeletons]: t.mock.fn(),
        [render]: t.mock.fn(),
        [updateButton]: t.mock.fn(),
      })

      await controller[request]()
      assert.equal(replaceSnackbar.mock.callCount(), 1)
      assert.deepEqual(
        [...replaceSnackbar.mock.calls[0].arguments],
        ['#share-snackbar', 'Localized load error', 7000],
      )
      assert.equal(controller[busy], false)
      assert.equal(controller[removeSkeletons].mock.callCount(), 1)
      assert.equal(controller[render].mock.callCount(), 0)
      assert.equal(controller[cursor], 'next-page')

      await controller[request]()
      assert.deepEqual(calls, ['next-page', 'next-page'])
      assert.equal(controller[render].mock.callCount(), 1)
      assert.equal(controller[hasMore], false)
      assert.equal(replaceSnackbar.mock.callCount(), 1)
    })
  }
}
