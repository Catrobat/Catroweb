import assert from 'node:assert/strict'
import test from 'node:test'

import {
  compressImageIfNeeded,
  isAllowedCoverType,
  isAllowedImageType,
} from '../../assets/Studio/ImageCompressor.js'

test('a cover without a known type is left to the server, other uploads still need a type', () => {
  // Browsers derive the type from the file extension, so it is empty for a file without one.
  assert.equal(isAllowedCoverType({ type: '' }), true)
  assert.equal(isAllowedCoverType({ type: 'image/jpeg' }), true)
  assert.equal(isAllowedCoverType({ type: 'image/svg+xml' }), false)
  assert.equal(isAllowedCoverType({ type: 'text/plain' }), false)
  assert.equal(isAllowedImageType({ type: '' }), false)
})

// The CSP does not allow blob: images, so compression must never create a blob: URL.
function withCanvas(
  t,
  canvas,
  { decodeError = null, width = 2400, height = 1200, bitmapClose = t.mock.fn() } = {},
) {
  const file = new File([new Uint8Array(1048577)], 'cover.png', { type: 'image/png' })
  const createBitmap = t.mock.fn(async () => {
    if (decodeError) throw decodeError
    return { width, height, close: bitmapClose }
  })
  globalThis.createImageBitmap = createBitmap
  globalThis.document = { createElement: () => canvas }
  t.after(() => {
    delete globalThis.createImageBitmap
    delete globalThis.document
  })

  const createUrl = t.mock.method(URL, 'createObjectURL', () => 'blob:original')

  return compressImageIfNeeded(file).finally(() => {
    assert.equal(createUrl.mock.callCount(), 0)
    assert.equal(createBitmap.mock.callCount(), 1)
    assert.equal(createBitmap.mock.calls[0].arguments[0], file)
    if (!decodeError) assert.equal(bitmapClose.mock.callCount(), 1)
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
      fillRect() {},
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
    getContext: () => ({ fillRect() {}, drawImage() {} }),
    toBlob() {
      throw error
    },
  })
  await assert.rejects(result, error)
})

test('compression rejects when the image cannot be loaded', async (t) => {
  await assert.rejects(withCanvas(t, null, { decodeError: new Error('decode failed') }), {
    message: 'Failed to load image for compression',
  })
})

test('compression rejects when the canvas produces no image', async (t) => {
  const result = withCanvas(t, {
    getContext: () => ({ fillRect() {}, drawImage() {} }),
    toBlob(callback) {
      callback(null)
    },
  })
  await assert.rejects(result, { message: 'Canvas compression failed' })
})

test('compression still resizes and encodes a valid image', async (t) => {
  const drawImage = t.mock.fn()
  const canvas = {
    getContext: () => ({ fillRect() {}, drawImage }),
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

// JPEG has no alpha channel: without a background the transparent areas are encoded as black.
test('compression draws the image on a white background', async (t) => {
  const calls = []
  const context = {
    fillRect(...args) {
      calls.push(['fillRect', this.fillStyle, ...args])
    },
    drawImage() {
      calls.push(['drawImage'])
    },
  }
  const canvas = {
    getContext: () => context,
    toBlob(callback, type) {
      callback(new Blob(['compressed'], { type }))
    },
  }
  await withCanvas(t, canvas)
  assert.deepEqual(calls, [['fillRect', '#fff', 0, 0, 1200, 600], ['drawImage']])
})

test('large recompressed photos reduce JPEG quality until they fit the upload limit', async (t) => {
  const bitmapClose = t.mock.fn()
  const qualities = []
  const canvas = {
    getContext: () => ({ fillRect() {}, drawImage() {} }),
    toBlob(callback, type, quality) {
      assert.equal(bitmapClose.mock.callCount(), 1)
      qualities.push(quality)
      const size = quality > 0.65 ? 1_100_000 : 900_000
      callback(new Blob([new Uint8Array(size)], { type }))
    },
  }
  const result = await withCanvas(t, canvas, { bitmapClose })
  assert.equal(result.file.size, 900_000)
  assert.deepEqual(qualities, [0.85, 0.75, 0.65])
})

test('stops at the minimum JPEG quality when the image still exceeds the limit', async (t) => {
  const bitmapClose = t.mock.fn()
  const qualities = []
  const canvas = {
    getContext: () => ({ fillRect() {}, drawImage() {} }),
    toBlob(callback, type, quality) {
      assert.equal(bitmapClose.mock.callCount(), 1)
      qualities.push(quality)
      callback(new Blob([new Uint8Array(1_100_000)], { type }))
    },
  }
  const result = await withCanvas(t, canvas, { bitmapClose })
  assert.equal(result.file.size, 1_100_000)
  assert.equal(qualities.at(-1), 0.5)
})

for (const [width, height, expectedWidth, expectedHeight] of [
  [26410, 11, 1200, 1],
  [11, 26410, 1, 1200],
]) {
  test(`compression retains at least one pixel when resizing ${width}x${height} images`, async (t) => {
    const drawImage = t.mock.fn()
    const canvas = {
      getContext: () => ({ fillRect() {}, drawImage }),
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
