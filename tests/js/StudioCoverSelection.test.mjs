import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { runInNewContext } from 'node:vm'

import { compressImageIfNeeded, exceedsMaxSize } from '../../assets/Studio/ImageCompressor.js'

function loadCreatePage(globals) {
  const handlers = {}
  const elements = Object.fromEntries(
    [
      'top-app-bar__btn-save',
      'studio-create-form',
      'studio-file-compressed',
      'studio-file-input',
      'studio-file-name',
      'studio-preview-image',
      'studio-delete-button',
    ].map((id) => [
      id,
      {
        dataset: {},
        style: {},
        textContent: '',
        classList: { add() {}, remove() {} },
        addEventListener: (event, fn) => {
          handlers[`${id}:${event}`] = fn
        },
      },
    ]),
  )
  const source = readFileSync(
    new URL('../../assets/Studio/CreatePage.js', import.meta.url),
    'utf8',
  ).replace(/^import .*$/gm, '')
  runInNewContext(source, {
    document: {
      addEventListener: (_, fn) => fn(),
      getElementById: (id) => elements[id],
    },
    isAllowedCoverType: () => true,
    ...globals,
  })

  return { elements, handlers }
}

test('a stale cover compression cannot replace a newer selection or a reset', async () => {
  const pending = new Map()
  const previews = []
  const { elements, handlers } = loadCreatePage({
    exceedsMaxSize: () => false,
    compressImageIfNeeded: (file) => new Promise((resolve) => pending.set(file.name, resolve)),
    FileReader: class {
      readAsDataURL(file) {
        previews.push(() => this.onload({ target: { result: file.name } }))
      }
    },
  })
  const change = handlers['studio-file-input:change']
  const first = change({ target: { files: [{ name: 'first' }] } })
  const second = change({ target: { files: [{ name: 'second' }] } })
  let prevented = false
  handlers['top-app-bar__btn-save:click']({
    preventDefault() {
      prevented = true
    },
  })
  assert.equal(prevented, true)
  pending.get('second')({ file: { name: 'second' }, wasCompressed: false })
  await second
  pending.get('first')({ file: { name: 'first' }, wasCompressed: false })
  await first
  previews[0]()
  assert.equal(elements['studio-preview-image'].src, 'second')
  assert.equal(previews.length, 1)

  const third = change({ target: { files: [{ name: 'third' }] } })
  handlers['studio-delete-button:click']()
  pending.get('third')({ file: { name: 'third' }, wasCompressed: false })
  await third
  assert.equal(elements['studio-preview-image'].style.display, 'none')
  assert.equal(previews.length, 1)
})

test('a GIF over 1 MB, which is never compressed, is refused as too large', async () => {
  let previews = 0
  const { elements, handlers } = loadCreatePage({
    compressImageIfNeeded,
    exceedsMaxSize,
    FileReader: class {
      readAsDataURL() {
        previews++
      }
    },
  })
  elements['studio-create-form'].dataset.transCompressing = 'compressing'
  elements['studio-create-form'].dataset.transFileTooLarge = 'too large'

  await handlers['studio-file-input:change']({
    target: { files: [{ name: 'big.gif', type: 'image/gif', size: 1048577 }] },
  })

  assert.equal(elements['studio-file-name'].textContent, 'too large')
  assert.equal(previews, 0)
})
