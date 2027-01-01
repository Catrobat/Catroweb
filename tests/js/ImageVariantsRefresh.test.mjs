import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const hooks = registerHooks({
  resolve(specifier, context, next) {
    return {
      ...next(specifier === '../Components/HtmlEscape' ? `${specifier}.js` : specifier, context),
      format: 'module',
    }
  },
})
globalThis.document = { createElement: () => ({}) }
const { refreshPictureUrls, updatePictureSources } = await import(
  '../../assets/Layout/ImageVariants.js'
)
delete globalThis.document
hooks.deregister()

test('refreshes all responsive candidates without duplicating cache parameters', () => {
  const attributes = new Map([['srcset', '/a.avif?t=1&x=old 1x, /b.avif?t=2 2x']])
  const source = {
    getAttribute: (key) => attributes.get(key),
    setAttribute: (key, value) => attributes.set(key, value),
  }
  const image = {
    getAttribute: () => '/a.webp?t=1#preview',
    parentElement: { tagName: 'PICTURE', querySelectorAll: () => [source] },
  }
  refreshPictureUrls(image, 123)
  assert.equal(image.src, '/a.webp?t=1&x=123#preview')
  assert.equal(attributes.get('srcset'), '/a.avif?t=1&x=123 1x, /b.avif?t=2&x=123 2x')
  refreshPictureUrls(image, 456)
  assert.equal(attributes.get('srcset'), '/a.avif?t=1&x=456 1x, /b.avif?t=2&x=456 2x')
})

test('refreshes a standalone image', () => {
  const image = { getAttribute: () => '/image.webp', parentElement: null }
  refreshPictureUrls(image, 123)
  assert.equal(image.src, '/image.webp?x=123')
})

test('uploaded preview replaces placeholder and existing screenshot sources', () => {
  const preview = 'data:image/png;base64,dXBsb2Fk'
  for (const original of [
    '/images/default/screenshot-detail@1x.webp',
    '/screenshots/project.webp',
  ]) {
    const sources = ['image/avif', 'image/webp'].map((type) => ({
      type,
      remove() {
        sources.splice(sources.indexOf(this), 1)
      },
    }))
    const image = {
      src: original,
      parentElement: { tagName: 'PICTURE', querySelectorAll: () => [...sources] },
    }
    updatePictureSources(image, null, 'detail', preview)
    assert.equal(image.src, preview)
    assert.equal(sources.length, 0)
  }
})
