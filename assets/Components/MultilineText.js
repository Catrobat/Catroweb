/**
 * Shows plain text with its line breaks: the innerText setter turns them into <br>, while textContent
 * leaves newlines, which the page renders as spaces. Nothing is parsed as HTML. A missing text is shown
 * as empty, not as "undefined".
 */
export function setMultilineText(element, text) {
  // biome-ignore lint/performance/useDomNodeTextContent: the rule is about reading, innerText is only written here
  element.innerText = text ?? ''
}
