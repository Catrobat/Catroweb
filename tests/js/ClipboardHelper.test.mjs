import assert from 'node:assert/strict'
import test from 'node:test'

import { copyToClipboard, shareOrCopy } from '../../assets/Components/ClipboardHelper.js'

const URL = 'https://share.catrobat.org/app/project/123'

async function withBrowser(navigator, copy, run) {
  const originalNavigator = Object.getOwnPropertyDescriptor(globalThis, 'navigator')
  const originalDocument = Object.getOwnPropertyDescriptor(globalThis, 'document')
  const textareas = []
  const textarea = {
    style: {},
    select() {},
    remove() {
      textareas.splice(textareas.indexOf(this), 1)
    },
  }
  Object.defineProperty(globalThis, 'navigator', { configurable: true, value: navigator })
  globalThis.document = {
    createElement: () => textarea,
    execCommand: copy,
    body: {
      appendChild: (element) => textareas.push(element),
      removeChild: (element) => element.remove(),
    },
  }

  try {
    await run(textareas)
  } finally {
    Object.defineProperty(globalThis, 'navigator', originalNavigator)
    if (originalDocument) {
      Object.defineProperty(globalThis, 'document', originalDocument)
    } else {
      delete globalThis.document
    }
  }
}

test('a refused legacy clipboard copy does not report success', async () => {
  await withBrowser(
    {},
    () => false,
    async (textareas) => {
      let successes = 0
      let failures = 0
      await shareOrCopy(
        URL,
        () => successes++,
        () => failures++,
      )
      assert.equal(successes, 0)
      assert.equal(failures, 1)
      assert.equal(textareas.length, 0)
    },
  )
})

test('a successful legacy copy reports success and removes the temporary textarea', async () => {
  await withBrowser(
    {},
    (command) => {
      assert.equal(command, 'copy')
      return true
    },
    async (textareas) => {
      let successes = 0
      await shareOrCopy(
        URL,
        () => successes++,
        () => assert.fail('Unexpected failure'),
      )
      assert.equal(successes, 1)
      assert.equal(textareas.length, 0)
    },
  )
})

test('a throwing legacy copy reports failure and removes the temporary textarea', async () => {
  await withBrowser(
    {},
    () => {
      throw new DOMException('Copy denied', 'NotAllowedError')
    },
    async (textareas) => {
      let failures = 0
      await shareOrCopy(
        URL,
        () => assert.fail('Unexpected success'),
        () => failures++,
      )
      assert.equal(failures, 1)
      assert.equal(textareas.length, 0)
    },
  )
})

test('the Clipboard API is preferred when available', async () => {
  const copied = []
  await withBrowser(
    { clipboard: { writeText: async (text) => copied.push(text) } },
    () => assert.fail('Unexpected fallback'),
    async () => {
      let successes = 0
      await shareOrCopy(
        URL,
        () => successes++,
        () => assert.fail('Unexpected failure'),
      )
      assert.deepEqual(copied, [URL])
      assert.equal(successes, 1)
    },
  )
})

test('a rejected Clipboard API falls back to the legacy copy result', async () => {
  const navigator = {
    clipboard: {
      writeText: async () => {
        throw new Error('denied')
      },
    },
  }
  await withBrowser(
    navigator,
    () => false,
    async (textareas) => {
      let failures = 0
      await shareOrCopy(
        URL,
        () => assert.fail('Unexpected success'),
        () => failures++,
      )
      assert.equal(failures, 1)
      assert.equal(textareas.length, 0)
    },
  )
})

test('a cancelled native share does not copy anything or report failure', async () => {
  const navigator = {
    share: async () => {
      throw new DOMException('Cancelled', 'AbortError')
    },
  }
  await withBrowser(
    navigator,
    () => assert.fail('Unexpected copy'),
    async () => {
      await shareOrCopy(
        URL,
        () => assert.fail('Unexpected success'),
        () => assert.fail('Unexpected failure'),
      )
    },
  )
})

test('a failed native share falls back to copying the link', async () => {
  const navigator = {
    share: async () => {
      throw new Error('Sharing unavailable')
    },
  }
  await withBrowser(
    navigator,
    () => true,
    async () => {
      let successes = 0
      await shareOrCopy(
        URL,
        () => successes++,
        () => assert.fail('Unexpected failure'),
      )
      assert.equal(successes, 1)
    },
  )
})

test('a rejected Clipboard API can still copy through the legacy fallback', async () => {
  const navigator = {
    clipboard: {
      writeText: async () => {
        throw new Error('denied')
      },
    },
  }
  await withBrowser(
    navigator,
    () => true,
    async (textareas) => {
      let successes = 0
      await shareOrCopy(
        URL,
        () => successes++,
        () => assert.fail('Unexpected failure'),
      )
      assert.equal(successes, 1)
      assert.equal(textareas.length, 0)
    },
  )
})

test('a successful native share does not copy or notify', async () => {
  const shared = []
  await withBrowser(
    { share: async (data) => shared.push(data) },
    () => assert.fail('Unexpected copy'),
    async () => {
      await shareOrCopy(
        URL,
        () => assert.fail('Unexpected success'),
        () => assert.fail('Unexpected failure'),
      )
      assert.deepEqual(shared, [{ url: URL }])
    },
  )
})

test('the legacy copy uses the given container and gives the focus back', async () => {
  const children = []
  const modal = {
    appendChild(element) {
      children.push(element)
      element.remove = () => children.splice(children.indexOf(element), 1)
    },
  }
  let copied = []
  let focused = 0

  await withBrowser(
    {},
    () => {
      copied = children.map((element) => element.value)
      return true
    },
    async (textareas) => {
      globalThis.document.activeElement = { focus: () => focused++ }

      assert.equal(await copyToClipboard(URL, modal), true)
      assert.deepEqual(copied, [URL])
      assert.equal(children.length, 0)
      assert.equal(textareas.length, 0)
      assert.equal(focused, 1)
    },
  )
})

test('a removed previous element cannot turn a successful copy into a failure', async () => {
  await withBrowser(
    {},
    () => true,
    async (textareas) => {
      globalThis.document.activeElement = {
        focus() {
          throw new Error('Element was removed')
        },
      }
      assert.equal(await copyToClipboard(URL), true)
      assert.equal(textareas.length, 0)
    },
  )
})
