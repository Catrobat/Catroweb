import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    return next(specifier === '../Studio/ImageCompressor' ? `${specifier}.js` : specifier, context)
  },
})
const { readFileAsDataUrl } = await import('../../assets/Components/ImageUploadHelper.js')
hooks.deregister()

test('cancelled file reads reject instead of leaving the upload pending', async (t) => {
  const originalWindow = globalThis.window
  globalThis.window = {
    FileReader: class {
      readAsDataURL() {
        queueMicrotask(() => this.onabort())
      }
    },
  }
  t.after(() => {
    globalThis.window = originalWindow
  })

  await assert.rejects(readFileAsDataUrl(new Blob(['image'])), {
    message: 'Image file reading was cancelled',
  })
})
