import { escapeAttr, escapeHtml } from '../Components/HtmlEscape'
import CATEGORIES from './CodeViewCategories.json'
import {
  bindCodeViewComparison,
  changeBadge,
  changeBefore,
  changeClass,
} from './CodeViewComparison'
import './CodeViewInline.css'
import { bindCodeViewTranslation } from './CodeViewTranslation'

// Catroid's brick categories (its layout styles) as share's cv-block--* classes. The docs' brick reference
// (src/Docs/DocsCatalog.php) reads the same file.
function categoryClass(category) {
  const name = CATEGORIES.aliases[category] || category
  return CATEGORIES.classes.includes(name) ? name : 'unknown'
}

function collectDeclarationTitles(declarations, titles) {
  if (!Array.isArray(declarations)) return
  for (const group of declarations) {
    if (group.scope && group.kind && group.heading && !titles.has(`${group.scope}:${group.kind}`)) {
      titles.set(`${group.scope}:${group.kind}`, group.heading)
    }
  }
}

function collectObjectDeclarationTitles(objects, titles) {
  if (!Array.isArray(objects)) return
  for (const obj of objects) {
    collectDeclarationTitles(obj.declarations, titles)
    if (Array.isArray(obj.children)) collectObjectDeclarationTitles(obj.children, titles)
  }
}

function collectScopeHeadings(data) {
  const titles = new Map()
  collectDeclarationTitles(data.declarations, titles)
  for (const scene of data.scenes || []) {
    collectObjectDeclarationTitles(scene.objects, titles)
  }
  return titles
}

function renderSegment(segment, scopeHeadings) {
  const original = escapeHtml(segment.text || '')
  if (!segment.key) return original
  const scopeAttr = segment.scope ? ` data-cv-scope="${escapeAttr(segment.scope)}"` : ''
  const scopeTitle = segment.scope
    ? scopeHeadings?.get(`${segment.scope}:${segment.kind}`)
    : undefined
  const titleAttr = scopeTitle ? ` title="${escapeAttr(scopeTitle)}"` : ''
  const keyAttr = `data-cv-translation-key="${escapeAttr(segment.key)}"`
  const kindAttr = `data-cv-translation-kind="${escapeAttr(segment.kind)}"`
  return `<span ${keyAttr} ${kindAttr}${scopeAttr}${titleAttr}>${original}</span>`
}

// Declarations: more than this many names start collapsed (project) or cut off behind "+N more" (each group)
const COLLAPSE_ABOVE = 12
const GROUP_PREVIEW = { project: 24, local: 12 }

function renderDeclarationGroups(declarations, scopeHeadings, preview, container) {
  let html = ''
  for (const group of declarations) {
    const items = group.items || []
    if (items.length === 0) continue
    const scope = group.scope || 'project'
    const kind = group.kind || 'variable'
    html +=
      `<div class="cv-decl-group" data-cv-scope="${escapeAttr(scope)}"` +
      ` data-cv-decl-kind="${escapeAttr(kind)}">`
    html +=
      `<div class="cv-decl-group__title">${escapeHtml(group.heading || '')}` +
      ` <span class="cv-decl-group__count">(${items.length})</span></div>`
    html += '<div class="cv-decl-group__items">'
    items.forEach((item, i) => {
      const content = renderSegment({ text: item.name, key: item.key, kind, scope }, scopeHeadings)
      const extra = i >= preview ? ' cv-decl-chip--extra' : ''
      html +=
        `<span class="cv-decl-chip${extra}" role="button" tabindex="0"` +
        ` data-cv-decl-key="${escapeAttr(item.key || '')}" data-cv-scope="${escapeAttr(scope)}"` +
        ` data-cv-decl-kind="${escapeAttr(kind)}">${content}</span>`
    })
    if (items.length > preview) {
      const more = (container.dataset.transDeclMore || '+%count% more').replace(
        '%count%',
        String(items.length - preview),
      )
      html += `<button type="button" class="cv-decl-more">${escapeHtml(more)}</button>`
    }
    html += '</div></div>'
  }
  return html
}

function countItems(declarations, matches) {
  return declarations.filter(matches).reduce((sum, group) => sum + (group.items || []).length, 0)
}

// The project's declarations: a collapsible card like an object's, closed when it is long, with a filter for big ones
function renderProjectDeclarations(declarations, scopeHeadings, container) {
  if (!Array.isArray(declarations) || declarations.length === 0) return ''
  const variables = countItems(declarations, (group) => (group.kind || 'variable') === 'variable')
  const lists = countItems(declarations, (group) => group.kind === 'list')
  const total = variables + lists
  if (total === 0) return ''
  const expanded = total <= COLLAPSE_ABOVE
  const summary = (container.dataset.transDeclSummary || 'Variables: %variables% · Lists: %lists%')
    .replace('%variables%', String(variables))
    .replace('%lists%', String(lists))
  const multiplayer = countItems(declarations, (group) => group.scope === 'multiplayer')
  const multiplayerSummary =
    multiplayer > 0
      ? ` · ${(container.dataset.transDeclMultiplayer || 'Multiplayer: %count%').replace('%count%', String(multiplayer))}`
      : ''
  const filterLabel = escapeAttr(container.dataset.transDeclFilter || 'Filter variables and lists')
  const filter =
    total > GROUP_PREVIEW.project
      ? '<input type="search" class="form-control form-control-sm cv-decl-filter"' +
        ` placeholder="${filterLabel}" aria-label="${filterLabel}">`
      : ''
  return (
    '<div class="cv-sprite cv-declarations cv-declarations--project">' +
    `<div class="cv-sprite__header" role="button" tabindex="0" aria-expanded="${expanded}">` +
    '<i class="material-icons cv-sprite__icon">data_object</i>' +
    `<span class="cv-sprite__name">${escapeHtml(container.dataset.transDeclTitle || 'Variables and lists')}</span>` +
    `<span class="cv-sprite__badge">${escapeHtml(summary + multiplayerSummary)}</span>` +
    '<i class="material-icons cv-sprite__chevron">expand_more</i>' +
    '</div>' +
    `<div class="cv-sprite__body cv-decl-body${expanded ? '' : ' d-none'}">` +
    filter +
    renderDeclarationGroups(declarations, scopeHeadings, GROUP_PREVIEW.project, container) +
    '</div></div>'
  )
}

function renderLocalDeclarations(declarations, scopeHeadings, container) {
  if (!Array.isArray(declarations) || declarations.length === 0) return ''
  const groups = renderDeclarationGroups(
    declarations,
    scopeHeadings,
    GROUP_PREVIEW.local,
    container,
  )
  return groups ? `<div class="cv-declarations cv-declarations--local">${groups}</div>` : ''
}

// A brick's text as the app shows it: labels, formula fields and drop-down choices
function renderParts(parts, scopeHeadings) {
  if (!Array.isArray(parts)) return ''
  return parts
    .map((part) => {
      const text =
        Array.isArray(part.segments) && part.segments.length > 0
          ? part.segments.map((segment) => renderSegment(segment, scopeHeadings)).join('')
          : escapeHtml(part.text || '')
      if (part.kind === 'formula') return `<span class="cv-field">${text}</span>`
      if (part.kind === 'choice') return `<span class="cv-field cv-field--choice">${text}</span>`
      return text
    })
    .join(' ')
}

function renderBrickList(bricks, scopeHeadings) {
  if (!Array.isArray(bricks) || bricks.length === 0) return ''
  const items = bricks.map((brick) => renderBrick(brick, scopeHeadings)).join('')
  return `<div class="cv-block__children">${items}</div>`
}

function renderBrick(brick, scopeHeadings) {
  const cat = categoryClass(brick.category || 'unknown')
  const commented = brick.commented_out ? ' cv-block--commented' : ''
  const text = renderParts(brick.parts, scopeHeadings) || escapeHtml(brick.type || '')

  // An if's or loop's bricks, then its else / end if / end of loop with theirs
  let sections = ''
  if (Array.isArray(brick.sections)) {
    brick.sections.forEach((section, i) => {
      if (i > 0) {
        const branch = renderParts(section.parts, scopeHeadings)
        sections += `<div class="cv-branch-label">${branch}</div>`
      }
      sections += renderBrickList(section.bricks, scopeHeadings)
    })
  }

  return `<div class="cv-block cv-block--${cat}${commented}${changeClass(brick)}">${changeBadge(brick)}${text}${changeBefore(brick)}${sections}</div>`
}

function renderScript(script, scopeHeadings) {
  const cat = categoryClass(script.category || 'event')
  const commented = script.commented_out ? ' cv-block--commented' : ''
  const text = renderParts(script.parts, scopeHeadings) || escapeHtml(script.type || '')
  const children = renderBrickList(script.bricks, scopeHeadings)

  return (
    `<div class="cv-block cv-block--${cat}${commented}${changeClass(script)}">` +
    `${changeBadge(script)}<strong>${text}</strong>${changeBefore(script)}${children}</div>`
  )
}

function renderScriptsTab(scripts, scopeHeadings) {
  if (!Array.isArray(scripts) || scripts.length === 0) {
    return '<div class="cv-status"><span>--</span></div>'
  }

  let html = ''
  for (let i = 0; i < scripts.length; i++) {
    html += renderScript(scripts[i], scopeHeadings)
  }
  return html
}

function renderAssetTab(assets, renderItem) {
  if (!Array.isArray(assets) || assets.length === 0) {
    return '<div class="cv-status"><span>--</span></div>'
  }

  let html = '<ul class="cv-asset-list">'
  for (let i = 0; i < assets.length; i++) {
    html += renderItem(assets[i])
  }
  html += '</ul>'
  return html
}

function renderLookItem(look) {
  const name = escapeHtml(look.name || '')
  const url = look.url || ''
  const thumb = url
    ? `<img class="cv-asset-thumb" src="${escapeHtml(url)}" alt="${name}" loading="lazy">`
    : '<i class="material-icons">image</i>'
  return `<li class="cv-asset-item">${thumb}<span>${name}</span>${changeBadge(look)}</li>`
}

function renderSoundItem(sound) {
  const name = escapeHtml(sound.name || '')
  const url = sound.url || ''
  const player = url
    ? `<audio class="cv-asset-audio" preload="none" controls src="${escapeHtml(url)}"></audio>`
    : ''
  return (
    '<li class="cv-asset-item">' +
    '<i class="material-icons">music_note</i>' +
    '<span>' +
    name +
    '</span>' +
    changeBadge(sound) +
    player +
    '</li>'
  )
}

function arrayLen(arr) {
  return Array.isArray(arr) ? arr.length : 0
}

// Without what a comparison shows as removed
function presentCount(arr) {
  return arrayLen(arr?.filter((item) => item.change?.kind !== 'removed'))
}

// A comparison opens the objects to look at: the new and changed ones
function isOpenInComparison(obj) {
  return ['added', 'changed'].includes(obj.change?.kind)
}

function getSpriteThumbUrl(obj) {
  if (Array.isArray(obj.looks) && obj.looks.length > 0 && obj.looks[0].url) {
    return obj.looks[0].url
  }
  return ''
}

// An object's own badge says it changed; the tab's says where, as only one tab is open
function assetTabLabel(label, assets) {
  return assets.some((asset) => asset.change)
    ? label + changeBadge({ change: { kind: 'changed' } })
    : label
}

function renderSpriteTabs(tabs, spriteId) {
  const buttons = tabs.map(({ name, label }, index) => {
    const id = `${spriteId}-${name}`
    const selected = index === 0
    return (
      `<button type="button" class="cv-tab${selected ? ' cv-tab--active' : ''}" data-tab="${name}"` +
      ` role="tab" id="${id}-tab" aria-controls="${id}-panel" aria-selected="${selected}" tabindex="${selected ? 0 : -1}">` +
      `${label}</button>`
    )
  })
  const panels = tabs.map(({ name, content }, index) => {
    const id = `${spriteId}-${name}`
    return (
      `<div class="cv-tab-panel${index === 0 ? ' cv-tab-panel--active' : ''}" data-tab-panel="${name}"` +
      ` role="tabpanel" id="${id}-panel" aria-labelledby="${id}-tab" tabindex="0">${content}</div>`
    )
  })
  return (
    `<div class="cv-tabs" role="tablist" aria-labelledby="${spriteId}-name">${buttons.join('')}</div>` +
    panels.join('')
  )
}

function renderSpriteCard(obj, expanded, container, scopeHeadings, spriteId) {
  const name = escapeHtml(obj.name || '')
  const scriptCount = arrayLen(obj.scripts)
  const looksCount = arrayLen(obj.looks)
  const soundsCount = arrayLen(obj.sounds)
  const scriptsLabel = escapeHtml(container.dataset.transScripts || 'Scripts')
  const looksLabel = looksCount > 0 ? escapeHtml(container.dataset.transLooks || 'Looks') : ''
  const soundsLabel = soundsCount > 0 ? escapeHtml(container.dataset.transSounds || 'Sounds') : ''

  const parts = [`${presentCount(obj.scripts)} ${scriptsLabel}`]
  if (looksCount > 0) parts.push(`${presentCount(obj.looks)} ${looksLabel}`)
  if (soundsCount > 0) parts.push(`${presentCount(obj.sounds)} ${soundsLabel}`)
  const badge = parts.join(', ')

  const expandedAttr = expanded ? 'true' : 'false'
  const bodyClass = expanded ? '' : ' d-none'
  const hasTabs = looksCount > 0 || soundsCount > 0
  const localDecls = renderLocalDeclarations(obj.declarations, scopeHeadings, container)
  const scriptsContent =
    localDecls +
    (scriptCount > 0 || !localDecls ? renderScriptsTab(obj.scripts, scopeHeadings) : '')

  const thumbUrl = getSpriteThumbUrl(obj)
  const thumbHtml = thumbUrl
    ? `<img class="cv-sprite__thumb" src="${escapeHtml(thumbUrl)}" alt="" loading="lazy">`
    : '<i class="material-icons cv-sprite__icon">category</i>'

  let html =
    '<div class="cv-sprite">' +
    '<div class="cv-sprite__header" role="button" tabindex="0" aria-expanded="' +
    expandedAttr +
    '">' +
    thumbHtml +
    `<span class="cv-sprite__name" id="${spriteId}-name">` +
    name +
    '</span>' +
    changeBadge(obj) +
    '<span class="cv-sprite__badge">' +
    escapeHtml(badge) +
    '</span>' +
    '<i class="material-icons cv-sprite__chevron">expand_more</i>' +
    '</div>' +
    '<div class="cv-sprite__body' +
    bodyClass +
    '">'

  if (hasTabs) {
    const tabs = [{ name: 'scripts', label: scriptsLabel, content: scriptsContent }]
    if (looksCount > 0) {
      tabs.push({
        name: 'looks',
        label: assetTabLabel(looksLabel, obj.looks),
        content: renderAssetTab(obj.looks, renderLookItem),
      })
    }
    if (soundsCount > 0) {
      tabs.push({
        name: 'sounds',
        label: assetTabLabel(soundsLabel, obj.sounds),
        content: renderAssetTab(obj.sounds, renderSoundItem),
      })
    }
    html += renderSpriteTabs(tabs, spriteId)
  } else {
    html += scriptsContent
  }

  html += '</div>'

  // Render group children (nested sprites)
  if (obj.is_group && Array.isArray(obj.children) && obj.children.length > 0) {
    html += '<div class="cv-group">'
    for (let i = 0; i < obj.children.length; i++) {
      const child = obj.children[i]
      html += renderSpriteCard(
        child,
        isOpenInComparison(child),
        container,
        scopeHeadings,
        `${spriteId}-${i}`,
      )
    }
    html += '</div>'
  }

  html += '</div>'
  return html
}

function renderScene(scene, showHeader, container, scopeHeadings, sceneIndex, comparing) {
  const objects = scene.objects || []
  const expanded = comparing ? objects.some((object) => object.change) : sceneIndex === 0
  let html = '<div class="cv-scene">'

  if (showHeader) {
    const expandedAttr = expanded ? 'true' : 'false'
    html +=
      '<div class="cv-scene__header" role="button" tabindex="0" aria-expanded="' +
      expandedAttr +
      '">' +
      '<i class="material-icons">expand_more</i>' +
      '<span>' +
      escapeHtml(scene.name || '') +
      '</span>' +
      '</div>'
  }

  const bodyHidden = showHeader && !expanded ? ' d-none' : ''
  html += `<div class="cv-scene__body${bodyHidden}">`

  for (let i = 0; i < objects.length; i++) {
    html += renderSpriteCard(
      objects[i],
      comparing ? isOpenInComparison(objects[i]) : i === 0,
      container,
      scopeHeadings,
      `cv-sprite-${sceneIndex}-${i}`,
    )
  }

  html += '</div></div>'
  return html
}

function renderCodeView(data, container) {
  const scenes = data.scenes || []
  if (scenes.length === 0) {
    return (
      '<div class="cv-status">' +
      '<i class="material-icons">info</i>' +
      '<span>' +
      escapeHtml(container.dataset.transEmpty || 'This project has no code.') +
      '</span>' +
      '</div>'
    )
  }

  const scopeHeadings = collectScopeHeadings(data)
  const showSceneHeaders = scenes.length > 1

  // Expand/Collapse All toolbar
  let html =
    '<div class="cv-toolbar">' +
    '<button type="button" class="cv-toolbar__btn" data-cv-expand="all">' +
    '<i class="material-icons">unfold_more</i>' +
    '</button>' +
    '<button type="button" class="cv-toolbar__btn" data-cv-expand="none">' +
    '<i class="material-icons">unfold_less</i>' +
    '</button>' +
    '</div>' +
    '<div class="cv-uses" role="status" hidden>' +
    '<span class="cv-uses__text"></span>' +
    `<button type="button" class="cv-uses__clear">${escapeHtml(container.dataset.transDeclClear || 'Clear')}</button>` +
    '</div>'

  html += renderProjectDeclarations(data.declarations, scopeHeadings, container)

  for (let i = 0; i < scenes.length; i++) {
    html += renderScene(
      scenes[i],
      showSceneHeaders,
      container,
      scopeHeadings,
      i,
      Boolean(data.comparison),
    )
  }
  return html
}

function setExpanded(header, expanded) {
  const body = header.nextElementSibling
  if (!body) return
  header.setAttribute('aria-expanded', String(expanded))
  body.classList.toggle('d-none', !expanded)
}

// Opens the scene, object and Scripts tab around a brick, so a highlighted use can be seen
function reveal(element) {
  const tabPanel = element.closest('.cv-tab-panel')
  if (tabPanel && !tabPanel.classList.contains('cv-tab-panel--active')) {
    tabPanel.parentElement
      .querySelector(`.cv-tab[data-tab="${tabPanel.dataset.tabPanel}"]`)
      ?.click()
  }
  for (const body of [element.closest('.cv-sprite__body'), element.closest('.cv-scene__body')]) {
    const header = body?.previousElementSibling
    if (header?.matches('.cv-sprite__header, .cv-scene__header')) setExpanded(header, true)
  }
}

const useTriggers = new WeakMap()

function clearUses(panel) {
  useTriggers.delete(panel)
  panel.querySelectorAll('.cv-use').forEach((el) => {
    el.classList.remove('cv-use')
  })
  panel.querySelectorAll('.cv-decl-chip--active').forEach((el) => {
    el.classList.remove('cv-decl-chip--active')
  })
  panel.querySelector('.cv-uses').hidden = true
}

// Highlights every brick part that uses a variable or list, opens what contains them and scrolls to the first
function showUses(panel, trigger, container) {
  const key = trigger.dataset.cvDeclKey
  const wasActive = panel.querySelector(
    `.cv-decl-chip--active[data-cv-decl-key="${CSS.escape(key)}"]`,
  )
  clearUses(panel)
  if (wasActive || !key) return
  useTriggers.set(panel, trigger)
  const selector = `[data-cv-translation-key="${CSS.escape(key)}"]`
  const uses = Array.from(panel.querySelectorAll(`.cv-block ${selector}`))
  uses.forEach((use) => {
    use.classList.add('cv-use')
    reveal(use)
  })
  const chips = panel.querySelectorAll(`.cv-decl-chip[data-cv-decl-key="${CSS.escape(key)}"]`)
  chips.forEach((chip) => {
    chip.classList.add('cv-decl-chip--active')
  })
  const name = (chips[0] ?? uses[0])?.textContent.trim() ?? ''
  const status = panel.querySelector('.cv-uses')
  status.querySelector('.cv-uses__text').textContent = (
    container.dataset.transDeclUses || 'Bricks using %name%: %count%'
  )
    .replace('%name%', name)
    .replace('%count%', String(new Set(uses.map((use) => use.closest('.cv-block'))).size))
  status.hidden = false
  uses[0]?.scrollIntoView({ behavior: 'smooth', block: 'center' })
}

function filterDeclarations(input) {
  const query = input.value.trim().toLocaleLowerCase()
  const section = input.closest('.cv-declarations')
  section.classList.toggle('cv-declarations--filtering', query !== '')
  section.querySelectorAll('.cv-decl-group').forEach((group) => {
    let visible = 0
    group.querySelectorAll('.cv-decl-chip').forEach((chip) => {
      const match = query === '' || chip.textContent.toLocaleLowerCase().includes(query)
      chip.classList.toggle('cv-decl-chip--hidden', !match)
      if (match) visible++
    })
    group.hidden = visible === 0
  })
}

function activateSpriteTab(tab) {
  const tabList = tab.parentElement
  tabList.querySelectorAll('.cv-tab').forEach((candidate) => {
    const selected = candidate === tab
    candidate.classList.toggle('cv-tab--active', selected)
    candidate.setAttribute('aria-selected', String(selected))
    candidate.tabIndex = selected ? 0 : -1
  })
  const panelId = tab.getAttribute('aria-controls')
  tabList.parentElement.querySelectorAll(':scope > .cv-tab-panel').forEach((panel) => {
    panel.classList.toggle('cv-tab-panel--active', panel.id === panelId)
  })
}

function handleSpriteTabKeys(event, tab) {
  if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return

  const tabList = tab.parentElement
  const tabs = Array.from(tabList.querySelectorAll('.cv-tab'))
  let nextTab
  switch (event.key) {
    case 'Home':
      nextTab = tabs[0]
      break
    case 'End':
      nextTab = tabs.at(-1)
      break
    case 'ArrowLeft':
    case 'ArrowRight': {
      const rtl = getComputedStyle(tabList).direction === 'rtl'
      const step = (event.key === 'ArrowRight') !== rtl ? 1 : -1
      nextTab = tabs[(tabs.indexOf(tab) + step + tabs.length) % tabs.length]
      break
    }
    default:
      return
  }
  event.preventDefault()
  activateSpriteTab(nextTab)
  nextTab.focus()
}

function handleToggle(e, reload) {
  // Expand/Collapse All
  const expandBtn = e.target.closest('[data-cv-expand]')
  if (expandBtn) {
    const panel = expandBtn.closest('.code-view-panel')
    if (!panel) return
    const expandAll = expandBtn.dataset.cvExpand === 'all'
    panel.querySelectorAll('.cv-sprite__header, .cv-scene__header').forEach((h) => {
      setExpanded(h, expandAll)
    })
    return
  }

  const container = document.getElementById('code-view-inline')
  const panel = e.currentTarget

  const more = e.target.closest('.cv-decl-more')
  if (more) {
    const group = more.closest('.cv-decl-group')
    group.classList.add('cv-decl-group--all')
    group.querySelector('.cv-decl-chip--extra')?.focus()
    more.remove()
    return
  }

  if (e.target.closest('.cv-uses__clear')) {
    const trigger = useTriggers.get(panel)
    clearUses(panel)
    trigger?.focus()
    if (document.activeElement !== trigger) document.getElementById('code-view-toggle').focus()
    return
  }

  // A declared name: highlight where it is used (names in bricks keep their click for the translation tooltip)
  const chip = e.target.closest('.cv-decl-chip')
  if (chip) {
    showUses(panel, chip, container)
    return
  }

  const tab = e.target.closest('.cv-tab')
  if (tab) {
    activateSpriteTab(tab)
    return
  }

  // Sprite header toggle
  const spriteHeader = e.target.closest('.cv-sprite__header')
  if (spriteHeader) {
    const body = spriteHeader.nextElementSibling
    if (!body) return
    const isExpanded = spriteHeader.getAttribute('aria-expanded') === 'true'
    spriteHeader.setAttribute('aria-expanded', String(!isExpanded))
    body.classList.toggle('d-none')
    return
  }

  // Scene header toggle
  const sceneHeader = e.target.closest('.cv-scene__header')
  if (sceneHeader) {
    const body = sceneHeader.nextElementSibling
    if (!body) return
    const isExpanded = sceneHeader.getAttribute('aria-expanded') === 'true'
    sceneHeader.setAttribute('aria-expanded', String(!isExpanded))
    body.classList.toggle('d-none')
    return
  }

  const retryButton = e.target.closest('.cv-retry-btn')
  if (retryButton) {
    if (document.activeElement !== retryButton) return reload()

    // Loading replaces the retry button. Keep focus on the control outside the panel.
    const toggleButton = document.getElementById('code-view-toggle')
    toggleButton.focus()
    return reload().then((loaded) => {
      if (
        !loaded &&
        document.activeElement === toggleButton &&
        !panel.classList.contains('d-none')
      ) {
        panel.querySelector('.cv-retry-btn')?.focus()
      }
    })
  }
}

function bindToggleEvents(panel, reload) {
  panel.addEventListener('click', (e) => handleToggle(e, reload))
  panel.addEventListener('input', (e) => {
    if (e.target.matches('.cv-decl-filter')) filterDeclarations(e.target)
  })
  panel.addEventListener('keydown', (e) => {
    const tab = e.target.closest('.cv-tab')
    if (tab) {
      handleSpriteTabKeys(e, tab)
      return
    }
    if (e.key === 'Enter' || e.key === ' ') {
      const header = e.target.closest('.cv-sprite__header, .cv-scene__header, .cv-decl-chip')
      if (header) {
        e.preventDefault()
        handleToggle(e, reload)
      }
    }
  })
}

async function loadCodeView(url, container, panel, reload) {
  panel.innerHTML =
    '<div class="cv-status">' +
    '<div class="cv-spinner"></div>' +
    '<span>' +
    escapeHtml(container.dataset.transLoading || 'Loading code view...') +
    '</span>' +
    '</div>'

  let response
  try {
    response = await window.fetch(url, { credentials: 'same-origin' })
  } catch (e) {
    console.error('Failed to load code view', e)
  }

  // 422: this project's code cannot be shown (e.g. its code.xml is broken); trying again would not help
  if (response && response.status === 422) {
    panel.innerHTML =
      '<div class="cv-status cv-status--unavailable">' +
      '<i class="material-icons">code_off</i>' +
      '<span>' +
      escapeHtml(container.dataset.transUnavailable || "This project's code can't be shown.") +
      '</span>' +
      '</div>'
    return true
  }

  if (response?.ok) {
    try {
      const code = await response.json()
      const exportKey = response.headers.get('X-Code-Export-Key')
      let restoreTranslation
      // Shows the code, or the code with what differs from an original (compareCode)
      const show = (view) => {
        panel.innerHTML = renderCodeView(view, container)
        if (restoreTranslation) restoreTranslation()
        else restoreTranslation = bindCodeViewTranslation(container, panel, exportKey, reload)
        bindCodeViewComparison(container, panel, code, view.comparison, show)
      }
      show(code)
      return true
    } catch (e) {
      console.error('Failed to show code view', e)
    }
  }

  panel.innerHTML =
    '<div class="cv-status">' +
    '<i class="material-icons">warning</i>' +
    '<span>' +
    escapeHtml(container.dataset.transError || 'Could not load code view.') +
    '</span>' +
    '<button type="button" class="cv-retry-btn">' +
    escapeHtml(container.dataset.transRetry || 'Try again') +
    '</button>' +
    '</div>'
  return false
}

document.addEventListener('DOMContentLoaded', () => {
  const container = document.getElementById('code-view-inline')
  if (!container) return

  const toggleBtn = document.getElementById('code-view-toggle')
  const panel = document.getElementById('code-view-panel')
  const codeUrl = container.dataset.codeUrl
  let loaded = false
  let pendingLoad = null

  // Opening, retrying and refreshing after a stale translation share one load and its result.
  function reload() {
    pendingLoad ??= loadCodeView(codeUrl, container, panel, reload)
      .then((result) => {
        loaded = result
        return result
      })
      .finally(() => {
        pendingLoad = null
      })
    return pendingLoad
  }

  bindToggleEvents(panel, reload)

  toggleBtn.addEventListener('click', async () => {
    const isHidden = panel.classList.contains('d-none')

    if (isHidden) {
      panel.classList.remove('d-none')
      toggleBtn.setAttribute('aria-expanded', 'true')
      if (!loaded && codeUrl) {
        await reload()
      }
    } else {
      panel.classList.add('d-none')
      toggleBtn.setAttribute('aria-expanded', 'false')
    }
  })
})
