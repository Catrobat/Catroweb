import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    if (specifier === '../Layout/Snackbar') {
      return {
        url: 'data:text/javascript,export const SnackbarDuration = {}; export function replaceSnackbar() {}',
        shortCircuit: true,
      }
    }
    if (specifier === '../Layout/ImageVariants') {
      return {
        url: 'data:text/javascript,export function createPictureElement() {}',
        shortCircuit: true,
      }
    }
    if (specifier === '../Layout/TopBar') {
      return {
        url: 'data:text/javascript,export function showTopBarDefault() {} export function showTopBarDownload() {}',
        shortCircuit: true,
      }
    }
    if (specifier.startsWith('.') && !specifier.endsWith('.js')) {
      return next(`${specifier}.js`, context)
    }
    return next(specifier, context)
  },
})

const { toggleAudioPreview } = await import('../../assets/MediaLibrary/MediaLib.js')
hooks.deregister()

test('toggleAudioPreview resets playing state, calls load(), and retries on second click when audio.play() rejects', async () => {
  const states = []
  let errorCount = 0
  let playCalls = 0
  let loadCalls = 0

  const audio = {
    paused: true,
    load() {
      loadCalls += 1
      this.paused = true
    },
    play() {
      playCalls += 1
      this.paused = false
      return playCalls === 1 ? Promise.reject(new Error('Network error')) : Promise.resolve()
    },
    pause() {
      this.paused = true
    },
  }

  toggleAudioPreview(
    audio,
    (playing) => states.push(playing),
    () => {
      errorCount += 1
    },
  )

  await new Promise((resolve) => setTimeout(resolve, 10))
  assert.deepEqual(states, [true, false])
  assert.equal(loadCalls, 1)
  assert.equal(errorCount, 1)

  toggleAudioPreview(
    audio,
    (playing) => states.push(playing),
    () => {
      errorCount += 1
    },
  )

  await new Promise((resolve) => setTimeout(resolve, 10))
  assert.equal(playCalls, 2)
  assert.deepEqual(states, [true, false, true])
  assert.equal(errorCount, 1)
})

test('toggleAudioPreview ignores AbortError when playback is cancelled', async () => {
  const states = []
  let errorCalled = false

  const abortError = new Error('Aborted')
  abortError.name = 'AbortError'

  const audio = {
    paused: true,
    play: () => Promise.reject(abortError),
    pause() {},
  }

  toggleAudioPreview(
    audio,
    (playing) => states.push(playing),
    () => {
      errorCalled = true
    },
  )

  await new Promise((resolve) => setTimeout(resolve, 10))
  assert.deepEqual(states, [true])
  assert.equal(errorCalled, false)
})
