import { escapeHtml } from '../Components/HtmlEscape'

export class MaintenanceHandler {
  constructor() {
    const container = document.getElementById('maintenance-container')
    if (!container) return

    const url = container.dataset.maintenanceUrl
    const closeUrlTemplate = container.dataset.closeUrlTemplate
    if (!url) return

    this.container = container
    this.closeUrlTemplate = closeUrlTemplate
    this.closeLabel = container.dataset.transClose
    this.expandLabel = container.dataset.transExpand
    this.fetchAndRender(url)
  }

  async fetchAndRender(url) {
    try {
      const response = await fetch(url, { credentials: 'same-origin' })
      if (!response.ok) return

      const items = await response.json()
      if (!Array.isArray(items) || items.length === 0) return

      items.forEach((item) => {
        this.renderBanner(item)
      })
    } catch (e) {
      console.error('Failed to load maintenance info:', e)
    }
  }

  renderBanner(item) {
    const el = document.createElement('div')
    el.className = 'maintenance'
    el.id = `viewID_${item.id}`

    const icon = escapeHtml(item.icon || 'info')
    const featureName = item.feature_name ? escapeHtml(item.feature_name) : ''
    const startDate = item.maintenance_start || ''
    const endDate = item.maintenance_end || ''
    const additionalInfo = item.additional_info || ''
    const closeUrl = this.closeUrlTemplate.replace('__ID__', item.id)

    let message = escapeHtml(item.message || '')
    if (featureName) {
      message = message.replace(
        'featureName',
        () => `<span class="maintenance-feature-name bold-text">${featureName}</span>`,
      )
    }
    if (startDate) {
      message = message.replace(
        'maintenanceStart',
        () => `<span class="maintenanceStart-start-date bold-text">${escapeHtml(startDate)}</span>`,
      )
    }
    if (endDate) {
      message = message.replace(
        'maintenanceEnd',
        () => `<span class="maintenanceStart-end-date bold-text">${escapeHtml(endDate)}</span>`,
      )
    }

    let expandHtml = ''
    let additionalHtml = ''
    if (additionalInfo) {
      expandHtml =
        '<button type="button" class="expand-button" data-id="' +
        item.id +
        '" aria-expanded="false" aria-controls="additional-info-' +
        item.id +
        '" aria-label="' +
        escapeHtml(this.expandLabel || '') +
        '">' +
        '<i class="material-icons" aria-hidden="true">arrow_drop_down</i></button>'
      additionalHtml =
        '<div class="additional-info-section" id="additional-info-' +
        item.id +
        '" style="display:none;">' +
        '<span>' +
        escapeHtml(additionalInfo) +
        '</span></div>'
    }

    el.innerHTML =
      '<div class="maintenance-content">' +
      '<div class="maintenance-text">' +
      '<div class="maintenance-icon"><i class="material-icons md-48">' +
      icon +
      '</i></div>' +
      '<span>' +
      message +
      '</span>' +
      expandHtml +
      '</div>' +
      additionalHtml +
      '</div>' +
      '<button type="button" class="close-button" data-maintenance-id="' +
      item.id +
      '" aria-label="' +
      escapeHtml(this.closeLabel || '') +
      '">' +
      '<i class="material-icons md-48" aria-hidden="true">close</i></button>'

    const closeBtn = el.querySelector('.close-button')
    if (closeBtn) {
      closeBtn.addEventListener('click', () => {
        el.style.display = 'none'
        this.sendCloseEvent(item.id, closeUrl, el)
      })
    }

    const expandBtn = el.querySelector('.expand-button')
    if (expandBtn) {
      expandBtn.addEventListener('click', () => {
        const section = el.querySelector('.additional-info-section')
        if (section) {
          const visible = section.style.display === 'block'
          section.style.display = visible ? 'none' : 'block'
          expandBtn.classList.toggle('expanded')
          expandBtn.setAttribute('aria-expanded', String(!visible))
        }
      })
    }

    this.container.appendChild(el)
  }

  sendCloseEvent(viewId, url, el) {
    const formData = new FormData()
    formData.append('viewId', viewId)

    const showAgain = (error) => {
      el.style.display = ''
      console.error('Failed to close maintenance banner:', error)
    }

    fetch(url, { method: 'POST', credentials: 'same-origin', body: formData })
      .then((response) => {
        if (!response.ok) showAgain(response.status)
      })
      .catch(showAgain)
  }
}
