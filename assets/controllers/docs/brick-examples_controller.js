import { Controller } from '@hotwired/stimulus'
import { ProjectList } from '../../Project/ProjectList'

/**
 * Community projects that use a brick (templates/Docs/BrickExamples.html.twig). Ordinary activation plays
 * the project inline when available. The card remains a regular link for browser shortcuts.
 * The page entry registers it: app.register('docs--brick-examples', BrickExamplesController)
 */
export default class extends Controller {
  static values = { url: String, theme: String, playerOrigin: String }
  static targets = ['list', 'player']

  connect() {
    new ProjectList(
      this.listTarget,
      'brick_examples',
      this.urlValue,
      'downloads',
      this.themeValue,
      10,
    )
    this.canPlay =
      this.playerOriginValue !== '' && document.createElement('canvas').getContext('webgl') !== null
  }

  play(event) {
    if (
      !this.canPlay ||
      event.defaultPrevented ||
      event.button !== 0 ||
      event.ctrlKey ||
      event.metaKey ||
      event.shiftKey ||
      event.altKey
    ) {
      return
    }

    const card = event.target.closest('.project-list__project')
    if (!card?.dataset.id) return
    event.preventDefault()
    this.playerTarget.hidden = false
    this.playerTarget.querySelector('iframe').src =
      `${this.playerOriginValue}/#${encodeURIComponent(card.dataset.id)}`
    this.playerTarget.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
  }
}
