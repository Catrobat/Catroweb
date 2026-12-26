import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/ImageVariants') {
      return {
        url: 'data:text/javascript,export function createPictureElement() {}',
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier, context)
  },
})
const { FeaturedBanner } = await import('../../assets/Index/FeaturedBanner.js')
hooks.deregister()

test('the featured video has a native play button and focuses the named player', (t) => {
  const image = {}
  const iframe = { focus: t.mock.fn(), style: {} }
  const button = {
    setAttribute: t.mock.fn(),
    appendChild: t.mock.fn(),
    addEventListener: t.mock.fn(),
    replaceWith: t.mock.fn(),
  }
  globalThis.document = {
    getElementById: () => ({ dataset: { transPlayVideo: 'Play video' } }),
    createElement(tag) {
      if (tag === 'button') return button
      if (tag === 'iframe') return iframe
      return { setAttribute() {} }
    },
  }
  t.after(() => delete globalThis.document)

  const banner = new FeaturedBanner('featured-slider')
  t.mock.method(banner, 'createSlideImage', () => image)
  banner.carouselInstance = { pause: t.mock.fn() }
  const slide = { title: 'Learn to draw', videoUrl: 'https://www.youtube.com/embed/example' }

  assert.equal(banner.createVideoSlide(slide, 0), button)
  assert.equal(button.type, 'button')
  assert.deepEqual(button.setAttribute.mock.calls[0].arguments, [
    'aria-label',
    'Play video: Learn to draw',
  ])
  assert.deepEqual(button.appendChild.mock.calls[0].arguments, [image])

  const [event, activate] = button.addEventListener.mock.calls[0].arguments
  assert.equal(event, 'click')
  activate()
  assert.equal(iframe.title, slide.title)
  assert.equal(iframe.src, `${slide.videoUrl}?autoplay=1&controls=1`)
  assert.deepEqual(button.replaceWith.mock.calls[0].arguments, [iframe])
  assert.equal(iframe.focus.mock.callCount(), 1)
  assert.equal(banner.carouselInstance.pause.mock.callCount(), 1)
})
