import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'
import { normalizeApiResponse } from '../../assets/Api/ResponseHelper.js'

const source = readFileSync(
  new URL('../../assets/controllers/project/browse_controller.js', import.meta.url),
  'utf8',
).replace(/^import .*\n/gm, '')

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
          replaceSnackbar,
          SnackbarDuration: { error: 7000 },
          console: { error() {} },
          async fetch(url) {
            calls.push(new URL(url, 'https://example.test').searchParams.get('cursor'))
            if (calls.length === 1) {
              if (failure === 'network') throw new Error('Offline')
              return new Response('Unavailable', { status: 503 })
            }
            return Response.json({ data: [{ id: 'new-project' }], has_more: false })
          },
        },
      )
      const controller = new BrowseController()
      Object.assign(controller, {
        element: { dataset: { transLoadError: 'Localized load error' } },
        apiBaseUrlValue: '/api',
        [cursor]: 'next-page',
        [hasMore]: true,
        [removeSkeletons]: t.mock.fn(),
        [render]: t.mock.fn(),
        [updateButton]: t.mock.fn(),
      })
      controller._readTranslations()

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
