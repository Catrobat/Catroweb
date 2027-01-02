import assert from 'node:assert/strict'
import { test } from 'node:test'
import { findLinks, setDescriptionText } from '../../assets/Project/DescriptionLinks.js'

const urls = (text) => findLinks(text).map((link) => link.url)

test('a link keeps its port, commas, brackets and non-English letters', () => {
  for (const url of [
    'http://localhost:8080/app',
    'https://www.google.com/maps/@47.07,15.44,17z',
    'https://en.wikipedia.org/wiki/Scratch_(programming_language)',
    'https://de.wikipedia.org/wiki/Über',
    'https://example.com/a!b?list[]=1&t=1:20#x$y*z',
    'ftp://example.com/file.zip',
  ]) {
    assert.deepEqual(findLinks(`see ${url} now`), [{ start: 4, url }])
  }
})

test('punctuation and brackets around a link are not part of it', () => {
  for (const text of [
    'see https://catrobat.org.',
    'really, https://catrobat.org?!',
    '(see https://catrobat.org).',
    '[https://catrobat.org], then',
    "'https://catrobat.org'",
    '"https://catrobat.org"',
    '<https://catrobat.org>',
    '„https://catrobat.org“',
    'https://catrobat.org… ok',
  ]) {
    assert.deepEqual(urls(text), ['https://catrobat.org'], text)
  }
  assert.deepEqual(urls('(https://en.wikipedia.org/wiki/A_(b))'), [
    'https://en.wikipedia.org/wiki/A_(b)',
  ])
  assert.deepEqual(urls(`https://catrobat.org${')'.repeat(100_000)}`), ['https://catrobat.org'])
})

test('text written right after a link without a space is not part of it', () => {
  for (const after of ['。', '，然后', '这个网站', 'です', '에서', 'ครับ', '！', '😀']) {
    assert.deepEqual(urls(`https://catrobat.org${after}`), ['https://catrobat.org'], after)
  }
})

test('every link is found, on any line, and plain text has none', () => {
  assert.deepEqual(urls('https://a.example\nhttps://b.example, done'), [
    'https://a.example',
    'https://b.example',
  ])
  assert.deepEqual(findLinks('no link here: catrobat.org'), [])
})

test('a translated description gets clickable links and keeps its line breaks', (t) => {
  globalThis.document = {
    createDocumentFragment: () => {
      const nodes = []
      return { nodes, appendChild: (node) => nodes.push(node) }
    },
    createElement: (tag) => ({ tag }),
    createTextNode: (text) => text,
  }
  t.after(() => delete globalThis.document)
  const element = {
    appendChild(fragment) {
      this.nodes = fragment.nodes
    },
  }

  setDescriptionText(element, '<b>Infos</b>:\rhttps://example.com/hilfe.')

  assert.equal(element.textContent, '')
  const [before, lineBreak, after, link, end] = element.nodes
  assert.deepEqual([before, lineBreak, after, end], ['<b>Infos</b>:', { tag: 'br' }, '', '.'])
  assert.equal(link.href, 'https://example.com/hilfe')
  assert.equal(link.textContent, 'https://example.com/hilfe')
  assert.equal(link.rel, 'noopener noreferrer')
})
