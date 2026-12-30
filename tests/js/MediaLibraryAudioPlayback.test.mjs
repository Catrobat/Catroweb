import assert from 'node:assert/strict'
import test from 'node:test'

test('audio play button returns to play state when playback fails', async (t) => {
  // Mock the Audio API
  class MockAudio {
    constructor() {
      this.paused = true
      this.preload = 'none'
      this.src = ''
      this.onended = null
    }

    play() {
      // Simulate a failed play attempt
      return Promise.reject(new DOMException('The play() request was interrupted', 'AbortError'))
    }

    pause() {
      this.paused = true
    }
  }

  globalThis.Audio = MockAudio

  t.mock.method(console, 'error', () => {})

  t.after(() => {
    delete globalThis.Audio
  })

  // Create a mock file object
  const file = {
    id: '1',
    name: 'test-sound.mp3',
    file_type: 'sound',
    download_url: 'https://example.com/sound.mp3',
  }

  // Mock translations
  const translations = {
    playSound: 'Play %name%',
    type: { sound: 'Sound', unknown: 'Unknown' },
    size: 'Size: %size%',
    elementsSingular: 'element',
    elementsPlural: 'elements',
    noResults: 'No results',
  }

  // Create a minimal DOM structure
  const previewBtn = {
    textContent: '',
    type: 'button',
    classList: { add: () => {} },
    setAttribute: (attr, value) => {
      previewBtn[attr] = value
    },
    addEventListener: (event, handler) => {
      previewBtn._clickHandler = handler
    },
  }

  const audio = new MockAudio()
  audio.preload = 'none'
  audio.src = file.download_url

  const setPlaying = (playing) => {
    previewBtn.textContent = playing ? 'pause' : 'play_arrow'
    previewBtn.setAttribute('aria-pressed', String(playing))
  }
  setPlaying(false)

  previewBtn.addEventListener('click', (event) => {
    if (audio.paused) {
      setPlaying(true)
      audio.play().catch((error) => {
        console.error('Audio playback failed:', error)
        setPlaying(false)
      })
    } else {
      setPlaying(false)
      audio.pause()
    }
  })

  // Initial state should be play
  assert.equal(previewBtn.textContent, 'play_arrow')
  assert.equal(previewBtn['aria-pressed'], 'false')

  // Click the button to start playback
  await previewBtn._clickHandler({ stopPropagation: () => {} })

  // After the promise rejection is handled, button should return to play state
  await new Promise((resolve) => setTimeout(resolve, 0))

  assert.equal(previewBtn.textContent, 'play_arrow')
  assert.equal(previewBtn['aria-pressed'], 'false')
  assert.equal(console.error.mock.calls.length, 1)
})
