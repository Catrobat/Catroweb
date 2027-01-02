import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const modules = new Map([
  ['@hotwired/stimulus', 'export class Controller {}'],
  ['../../Project/ProjectList', 'export class ProjectList {}'],
])
const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (modules.has(specifier)) {
      return {
        url: `data:text/javascript,${encodeURIComponent(modules.get(specifier))}`,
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
const { default: BrickExamplesController } = await import(
  '../../assets/controllers/docs/brick-examples_controller.js'
)
hooks.deregister()

function setup(overrides = {}) {
  const controller = new BrickExamplesController()
  controller.canPlay = true
  controller.playerOriginValue = 'https://player.example.com'
  const iframe = {
    src: '',
    focused: false,
    focus() {
      this.focused = true
    },
  }
  controller.playerTarget = { hidden: true, querySelector: () => iframe, scrollIntoView() {} }
  const event = {
    button: 0,
    target: { closest: () => ({ dataset: { id: 'example/1' } }) },
    defaultPrevented: false,
    preventDefault() {
      this.defaultPrevented = true
    },
    ...overrides,
  }

  return { controller, event, iframe }
}

test('ordinary activation plays the example inline', () => {
  const { controller, event, iframe } = setup()

  controller.play(event)

  assert.equal(event.defaultPrevented, true)
  assert.equal(controller.playerTarget.hidden, false)
  assert.equal(iframe.src, 'https://player.example.com/#example%2F1')
  assert.equal(iframe.focused, true)
})

for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey', 'altKey']) {
  test(`an example link activated with ${modifier} keeps its browser behavior`, () => {
    const { controller, event, iframe } = setup({ [modifier]: true })

    controller.play(event)

    assert.equal(event.defaultPrevented, false)
    assert.equal(controller.playerTarget.hidden, true)
    assert.equal(iframe.src, '')
    assert.equal(iframe.focused, false)
  })
}

test('non-primary clicks and events already handled elsewhere do not open the player', () => {
  for (const overrides of [{ button: 1 }, { defaultPrevented: true }]) {
    const { controller, event, iframe } = setup(overrides)

    controller.play(event)

    assert.equal(controller.playerTarget.hidden, true)
    assert.equal(iframe.src, '')
    assert.equal(iframe.focused, false)
  }
})
