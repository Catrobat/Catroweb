import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '@hotwired/stimulus') {
      return {
        url: 'data:text/javascript,export class Controller {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(
      specifier === '../../Components/LinkActivation' ? `${specifier}.js` : specifier,
      context,
    )
  },
})
const { default: DocsController } = await import('../../assets/controllers/docs/docs_controller.js')
hooks.deregister()

function setup(t, overrides) {
  const controller = new DocsController()
  controller.playerOriginValue = 'https://player.example.com'
  const iframe = { focus: t.mock.fn() }
  const preview = {
    querySelector: () => ({ textContent: 'Example project' }),
    replaceWith: t.mock.fn(),
  }
  const link = {
    dataset: { docsProjectId: 'project/1', youtubeId: 'video_id' },
    closest: () => preview,
    replaceWith: t.mock.fn(),
  }
  globalThis.document = {
    createElement(tag) {
      if (tag === 'canvas') return { getContext: () => ({}) }
      if (tag === 'iframe') return iframe
      return { append() {} }
    },
  }
  t.after(() => delete globalThis.document)

  const event = {
    target: { closest: () => link },
    button: 0,
    preventDefault: t.mock.fn(),
    ...overrides,
  }
  return { controller, event, iframe, preview, link }
}

test('modified tutorial preview activations leave project and video links alone', (t) => {
  for (const modifier of ['metaKey', 'ctrlKey']) {
    const { controller, event, iframe, preview, link } = setup(t, { [modifier]: true })

    controller.playProject(event)
    controller.playVideo(event)

    assert.equal(event.preventDefault.mock.callCount(), 0)
    assert.equal(preview.replaceWith.mock.callCount(), 0)
    assert.equal(link.replaceWith.mock.callCount(), 0)
    assert.equal(iframe.src, undefined)
  }
})

test('ordinary tutorial project activation still opens and focuses the player', (t) => {
  const { controller, event, iframe, preview } = setup(t)

  controller.playProject(event)

  assert.equal(event.preventDefault.mock.callCount(), 1)
  assert.equal(iframe.src, 'https://player.example.com/#project%2F1')
  assert.equal(preview.replaceWith.mock.callCount(), 1)
  assert.equal(iframe.focus.mock.callCount(), 1)
})

test('ordinary tutorial video activation still replaces the link with the embed', (t) => {
  const { controller, event, iframe, link } = setup(t)

  controller.playVideo(event)

  assert.equal(event.preventDefault.mock.callCount(), 1)
  assert.equal(iframe.src, 'https://www.youtube-nocookie.com/embed/video_id?autoplay=1')
  assert.equal(link.replaceWith.mock.callCount(), 1)
  assert.equal(iframe.focus.mock.callCount(), 1)
})
