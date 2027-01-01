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

  assert.equal(banner.createVideoSlide(slide, 0, new EventTarget()), button)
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
  assert.equal(
    iframe.src,
    'https://www.youtube-nocookie.com/embed/example?autoplay=1&controls=1',
    'the only YouTube host the CSP allows',
  )
  assert.equal(iframe.referrerPolicy, 'strict-origin-when-cross-origin')
  assert.deepEqual(button.replaceWith.mock.calls[0].arguments, [iframe])
  assert.equal(iframe.focus.mock.callCount(), 1)
  assert.equal(banner.carouselInstance.pause.mock.callCount(), 1)
})

test('the featured video keeps the query of its address and still autoplays', (t) => {
  const iframe = { focus() {}, style: {} }
  const button = {
    setAttribute() {},
    appendChild() {},
    addEventListener: t.mock.fn(),
    replaceWith() {},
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
  t.mock.method(banner, 'createSlideImage', () => ({}))
  banner.createVideoSlide(
    { videoUrl: 'https://www.youtube.com/embed/example?si=abc123&start=30' },
    0,
    new EventTarget(),
  )
  button.addEventListener.mock.calls[0].arguments[1]()

  assert.equal(
    iframe.src,
    'https://www.youtube-nocookie.com/embed/example?si=abc123&start=30&autoplay=1&controls=1',
  )
})

for (const prefersReducedMotion of [false, true]) {
  const mode = prefersReducedMotion ? ' with reduced motion' : ''
  test(`opening a featured video lets the slideshow resume with one press${mode}`, (t) => {
    const elements = []
    const makeElement = () => ({
      style: {},
      attributes: new Map(),
      listeners: new Map(),
      appendChild() {},
      replaceWith() {},
      focus() {},
      setAttribute(name, value) {
        this.attributes.set(name, value)
      },
      addEventListener(name, handler) {
        this.listeners.set(name, handler)
      },
    })
    const container = {
      ...makeElement(),
      dataset: {
        transPause: 'Pause slideshow',
        transPlay: 'Play slideshow',
        transPlayVideo: 'Play video',
        transSlideOf: 'Slide %current% of %total%',
      },
    }
    globalThis.document = {
      getElementById: () => container,
      createElement() {
        const element = makeElement()
        elements.push(element)
        return element
      },
    }
    globalThis.window = { matchMedia: () => ({ matches: prefersReducedMotion }) }
    t.after(() => {
      delete globalThis.document
      delete globalThis.window
    })

    const banner = new FeaturedBanner('featured-slider')
    t.mock.method(banner, 'createSlideImage', () => ({}))
    const pause = t.mock.fn()
    const cycle = t.mock.fn()
    const Carousel = t.mock.fn(function (_element, options) {
      this.pause = pause
      this.cycle = cycle
      this.options = options
    })

    banner.renderCarousel([{ videoUrl: 'https://www.youtube.com/embed/example' }, {}], Carousel)
    const carousel = elements.find(({ id }) => id === 'feature-slider')
    const toggle = elements.find(({ className }) => className === 'featured-banner__pause-btn')
    const video = elements.find(({ className }) => className === 'featured-video-slide')
    const startupCycles = prefersReducedMotion ? 0 : 1
    assert.equal(carousel.attributes.has('data-bs-ride'), false)
    assert.equal(banner.carouselInstance.options.ride, false)
    assert.equal(cycle.mock.callCount(), startupCycles)
    assert.equal(
      toggle.attributes.get('aria-label'),
      prefersReducedMotion ? 'Play slideshow' : 'Pause slideshow',
    )

    video.listeners.get('click')()
    assert.equal(pause.mock.callCount(), 1)
    assert.equal(toggle.attributes.get('aria-label'), 'Play slideshow')
    assert.match(toggle.innerHTML, /<path /)

    toggle.listeners.get('click')()
    assert.equal(cycle.mock.callCount(), startupCycles + 1)
    assert.equal(toggle.attributes.get('aria-label'), 'Pause slideshow')
    assert.match(toggle.innerHTML, /<rect /)
    assert.equal(banner.carouselInstance.options.interval, 5000)
  })
}

test('leaving a featured video stops playback and restores the play button', (t) => {
  const players = []
  const button = {
    setAttribute() {},
    appendChild() {},
    addEventListener: t.mock.fn(),
    replaceWith: t.mock.fn(),
  }
  globalThis.document = {
    getElementById: () => ({ dataset: { transPlayVideo: 'Play video' } }),
    createElement(tag) {
      if (tag === 'button') return button
      if (tag === 'iframe') {
        const iframe = { focus() {}, style: {}, replaceWith: t.mock.fn() }
        players.push(iframe)
        return iframe
      }
      return { setAttribute() {} }
    },
  }
  t.after(() => delete globalThis.document)

  const banner = new FeaturedBanner('featured-slider')
  t.mock.method(banner, 'createSlideImage', () => ({}))
  const carousel = new EventTarget()
  banner.createVideoSlide({ videoUrl: 'https://www.youtube.com/embed/example' }, 0, carousel)
  const activate = button.addEventListener.mock.calls[0].arguments[1]
  const leave = (from) =>
    carousel.dispatchEvent(Object.assign(new Event('slid.bs.carousel'), { from }))

  activate()
  assert.deepEqual(button.replaceWith.mock.calls[0].arguments, [players[0]])
  leave(1)
  assert.equal(players[0].replaceWith.mock.callCount(), 0)

  leave(0)
  assert.deepEqual(players[0].replaceWith.mock.calls[0]?.arguments, [button])

  activate()
  assert.deepEqual(button.replaceWith.mock.calls[1].arguments, [players[1]])
  leave(0)
  assert.equal(players[0].replaceWith.mock.callCount(), 1)
  assert.deepEqual(players[1].replaceWith.mock.calls[0].arguments, [button])
})
