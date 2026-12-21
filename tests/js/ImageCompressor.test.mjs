import assert from 'node:assert/strict'
import test from 'node:test'

import { compressImageIfNeeded } from '../../assets/Studio/ImageCompressor.js'

function withCanvas(t, canvas, { imageEvent = 'load', width = 2400, height = 1200 } = {}) {
  let image
  globalThis.Image = class {
    constructor() {
      image = this
      this.width = width
      this.height = height
    }
  }
  globalThis.document = { createElement: () => canvas }
  t.after(() => {
    delete globalThis.Image
    delete globalThis.document
  })

  const createUrl = t.mock.method(URL, 'createObjectURL', () => 'blob:original')
  const revokeUrl = t.mock.method(URL, 'revokeObjectURL', () => {})
  const file = new File([new Uint8Array(1048577)], 'cover.png', { type: 'image/png' })
  const result = compressImageIfNeeded(file)
  assert.equal(createUrl.mock.callCount(), 1)

  // Image events fire after the promise executor has returned.
  assert.doesNotThrow(() => image[`on${imageEvent}`]())
  return result.finally(() => {
    assert.equal(revokeUrl.mock.callCount(), 1)
    assert.deepEqual(revokeUrl.mock.calls[0].arguments, ['blob:original'])
  })
}

test('compression rejects when a canvas context is unavailable', async (t) => {
  const result = withCanvas(t, { getContext: () => null })
  await assert.rejects(result, { message: 'Canvas context unavailable' })
})

test('compression rejects when drawing the image throws', async (t) => {
  const error = new Error('Unable to draw image')
  const result = withCanvas(t, {
    getContext: () => ({
      drawImage() {
        throw error
      },
    }),
  })
  await assert.rejects(result, error)
})

test('compression rejects when encoding the canvas throws', async (t) => {
  const error = new Error('Unable to encode image')
  const result = withCanvas(t, {
    getContext: () => ({ drawImage() {} }),
    toBlob() {
      throw error
    },
  })
  await assert.rejects(result, error)
})

test('compression rejects when the image cannot be loaded', async (t) => {
  await assert.rejects(withCanvas(t, null, { imageEvent: 'error' }), {
    message: 'Failed to load image for compression',
  })
})

test('compression rejects when the canvas produces no image', async (t) => {
  const result = withCanvas(t, {
    getContext: () => ({ drawImage() {} }),
    toBlob(callback) {
      callback(null)
    },
  })
  await assert.rejects(result, { message: 'Canvas compression failed' })
})

test('compression still resizes and encodes a valid image', async (t) => {
  const drawImage = t.mock.fn()
  const canvas = {
    getContext: () => ({ drawImage }),
    toBlob(callback, type) {
      callback(new Blob(['compressed'], { type }))
    },
  }
  const { file, wasCompressed } = await withCanvas(t, canvas)
  assert.equal(wasCompressed, true)
  assert.equal(file.name, 'cover.jpg')
  assert.equal(file.type, 'image/jpeg')
  assert.equal(canvas.width, 1200)
  assert.equal(canvas.height, 600)
  assert.deepEqual(drawImage.mock.calls[0].arguments.slice(1), [0, 0, 1200, 600])
})

for (const [width, height, expectedWidth, expectedHeight] of [
  [26410, 11, 1200, 1],
  [11, 26410, 1, 1200],
]) {
  test(`compression retains at least one pixel when resizing ${width}x${height} images`, async (t) => {
    const drawImage = t.mock.fn()
    const canvas = {
      getContext: () => ({ drawImage }),
      toBlob(callback, type) {
        callback(this.width && this.height ? new Blob(['compressed'], { type }) : null)
      },
    }
    const result = await withCanvas(t, canvas, { width, height })
    assert.equal(result.wasCompressed, true)
    assert.equal(canvas.width, expectedWidth)
    assert.equal(canvas.height, expectedHeight)
    assert.deepEqual(drawImage.mock.calls[0].arguments.slice(1), [
      0,
      0,
      expectedWidth,
      expectedHeight,
    ])
  })
}
