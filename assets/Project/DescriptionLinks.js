import { setMultilineText } from '../Components/MultilineText.js'

// A link runs up to the next space, quote or angle bracket. Chinese, Japanese, Korean and Thai text can follow a
// link without a space, so their letters and punctuation end it too, as do emoji.
const URL_PATTERN =
  /(?:https?|ftp):\/\/[^\s<>"`\p{sc=Han}\p{sc=Hira}\p{sc=Kana}\p{sc=Hang}\p{sc=Thai}\p{Extended_Pictographic}\u3000-\u303f\uff00-\uff65]+/gu

const TRAILING_PUNCTUATION = /[.,;:!?'*…“”‘’«»،؛؟।]/
const OPENING_BRACKETS = { ')': '(', ']': '[', '}': '{' }

// Punctuation at the end, and a bracket the link did not open, belong to the sentence around the link
function trimUrl(url) {
  // How many more of each bracket the link closes than it opens, counted once to stay fast on long input
  const unopened = {}
  for (const [closing, opening] of Object.entries(OPENING_BRACKETS)) {
    unopened[closing] = url.split(closing).length - url.split(opening).length
  }

  let end = url.length
  while (end > 0) {
    const last = url[end - 1]
    if (unopened[last] > 0) {
      unopened[last]--
    } else if (!TRAILING_PUNCTUATION.test(last)) {
      break
    }
    end--
  }
  return url.slice(0, end)
}

export function findLinks(text) {
  return Array.from(text.matchAll(URL_PATTERN), (match) => ({
    start: match.index,
    url: trimUrl(match[0]),
  }))
}

// Makes the links in the text of the element clickable
export function createLinks(element, text) {
  const links = findLinks(text)
  // No link: keep the text as it is. Replacing server-rendered text would count as a new, later LCP paint.
  if (links.length === 0) {
    return
  }

  const fragment = document.createDocumentFragment()
  let lastIndex = 0

  for (const { start, url } of links) {
    if (start > lastIndex) {
      appendLines(fragment, text.slice(lastIndex, start))
    }
    const a = document.createElement('a')
    try {
      const parsed = new URL(url)
      if (['http:', 'https:', 'ftp:'].includes(parsed.protocol)) {
        a.href = parsed.href
      }
    } catch {
      // invalid URL — leave href empty so link is inert
    }
    a.target = '_blank'
    a.rel = 'noopener noreferrer'
    a.textContent = url
    fragment.appendChild(a)
    lastIndex = start + url.length
  }

  if (lastIndex < text.length) {
    appendLines(fragment, text.slice(lastIndex))
  }

  element.textContent = ''
  element.appendChild(fragment)
}

// The page would render the line breaks of the text as spaces, so put the <br>s back
function appendLines(fragment, text) {
  text.split(/\r\n?|\n/).forEach((line, i) => {
    if (i > 0) {
      fragment.appendChild(document.createElement('br'))
    }
    fragment.appendChild(document.createTextNode(line))
  })
}

export function setDescriptionText(element, text) {
  setMultilineText(element, text)
  createLinks(element, text ?? '')
}
