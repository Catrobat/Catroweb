import assert from 'node:assert/strict'
import { registerHooks } from 'node:module'
import test from 'node:test'

const modules = new Map([
  [
    'bootstrap',
    'export class Modal { static getOrCreateInstance(el) { return { show() { el._shown = true } } } }\nexport class Tab { constructor(el) { this.el = el } show() {} }',
  ],
  ['../Api/ApiHelper', 'export function ApiDeleteFetch() {}; export function ApiFetch() {};'],
  ['@material/web/iconbutton/icon-button.js', ''],
  ['@material/web/menu/menu-item.js', ''],
  ['@material/web/menu/menu.js', ''],
  ['../Api/ProjectApi', 'export default class ProjectApi {}'],
  [
    '../Components/HtmlEscape',
    'export const escapeHtml = (s) => String(s); export const escapeAttr = (s) => String(s);',
  ],
  ['../Components/RedirectButton', 'export function redirect() {}'],
  [
    '../Layout/Snackbar',
    'export const SnackbarDuration = { error: 5000 }; export function showSnackbar() {}',
  ],
])

function makeClassList(initial = []) {
  const set = new Set(initial)
  return {
    add: (c) => set.add(c),
    remove: (c) => set.delete(c),
    contains: (c) => set.has(c),
    toggle: (c, force) => (force ? set.add(c) : set.delete(c)),
  }
}

function makeEl(tag = 'div', id = '') {
  const listeners = new Map()
  const children = []
  const el = {
    tagName: tag.toUpperCase(),
    id,
    className: '',
    textContent: '',
    href: '',
    src: '',
    alt: '',
    type: '',
    disabled: false,
    dataset: {},
    style: {},
    children,
    classList: makeClassList(),
    parentElement: null,
    appendChild(child) {
      child.parentElement = el
      children.push(child)
      return child
    },
    remove() {
      if (el.parentElement) {
        const idx = el.parentElement.children.indexOf(el)
        if (idx >= 0) el.parentElement.children.splice(idx, 1)
      }
    },
    addEventListener(type, fn) {
      if (!listeners.has(type)) listeners.set(type, [])
      listeners.get(type).push(fn)
    },
    async click() {
      globalThis.document.activeElement = el
      el.onclick?.()
      for (const fn of listeners.get('click') || []) {
        await fn({ currentTarget: el, preventDefault() {} })
      }
    },
    focus() {
      globalThis.document.activeElement = el
    },
    set innerHTML(val) {
      if (val === '') children.length = 0
    },
    querySelector(sel) {
      if (sel === 'span') return children.find((c) => c.tagName === 'SPAN') || null
      if (sel === '.js-reactions-load-more') {
        return children.find((c) => c.className.includes('js-reactions-load-more')) || null
      }
      if (sel.startsWith('button#')) {
        const targetId = sel.slice('button#'.length)
        return el._tabs?.find((t) => t.id === targetId) || null
      }
      if (sel.startsWith('#')) {
        const targetId = sel.slice(1)
        return el._panes?.find((p) => p.id === targetId) || null
      }
      return null
    },
    querySelectorAll(sel) {
      if (sel === '#reaction-modal-tab button[data-bs-toggle="tab"]') {
        return el._tabs || []
      }
      return []
    },
  }
  return el
}

function setupDom() {
  const counter = makeEl('button', 'project-like-counter')
  const counterSmall = makeEl('button', 'project-like-counter-small')
  const spinner = makeEl('span', 'project-reactions-spinner')
  const spinnerSmall = makeEl('span', 'project-reactions-spinner-small')
  const modal = makeEl('div', 'project-like-modal')
  modal.dataset.transLoadMore = 'Load More'

  const tabKeys = ['all', 'thumbs-up', 'smile', 'love', 'wow']
  modal._tabs = tabKeys.map((key) => {
    const li = makeEl('li')
    const btn = makeEl('button', `${key}-tab`)
    btn.appendChild(makeEl('span'))
    li.appendChild(btn)
    return btn
  })
  modal._panes = tabKeys.map((key) => makeEl('div', `${key}-tab-content`))

  const byId = new Map([
    ['project-like', {
      querySelector(sel) {
        if (sel === '#project-like-buttons') return makeEl('div', 'project-like-buttons')
        if (sel === '#project-like-detail') return makeEl('div', 'project-like-detail')
        if (sel === '#project-like-counter') return counter
        return null
      },
    }],
    [
      'project-like-small',
      {
        querySelector(sel) {
          if (sel === '#project-like-buttons-small') {
            return makeEl('div', 'project-like-buttons-small')
          }
          if (sel === '#project-like-detail-small') {
            return makeEl('div', 'project-like-detail-small')
          }
          if (sel === '#project-like-counter-small') return counterSmall
          return null
        },
      },
    ],
    ['project-like-counter', counter],
    ['project-like-counter-small', counterSmall],
    ['project-reactions-spinner', spinner],
    ['project-reactions-spinner-small', spinnerSmall],
    ['project-like-modal', modal],
  ])

  globalThis.sessionStorage = { getItem: () => null, removeItem() {} }

  globalThis.document = {
    activeElement: null,
    body: makeEl('body'),
    addEventListener() {},
    createElement: (tag) => makeEl(tag),
    getElementById: (id) => byId.get(id) || null,
    querySelector: (sel) => {
      if (sel === '#reaction-modal-tab li:first-child button') return modal._tabs[0]
      return null
    },
    querySelectorAll: () => [],
  }

  return { counter, modal }
}

registerHooks({
  resolve(specifier, context, next) {
    if (modules.has(specifier)) {
      return {
        url: `data:text/javascript,${encodeURIComponent(modules.get(specifier))}`,
        format: 'module',
        shortCircuit: true,
      }
    }
    return next(specifier, context)
  },
})

setupDom()
const { Project } = await import('../../assets/Project/Project.js')

function flushPromises() {
  return new Promise((resolve) => setTimeout(resolve, 0))
}

test('<= 100 users keeps exact counts and adds no Load More button', async () => {
  const { counter, modal } = setupDom()
  globalThis.fetch = async () => ({
    ok: true,
    json: async () => ({
      data: [{ user: { id: 'u1', username: 'Alice' }, types: ['thumbs_up'] }],
      has_more: false,
      next_cursor: null,
    }),
  })

  Project({
    projectId: 'p1',
    apiReactionsUrl: '/api/projects/p1/reactions',
    apiReactionsUsersUrl: '/api/projects/p1/reactions/users',
    profileUrl: '/app/user/USERID',
    wowBlack: '/wow.svg',
  })

  await counter.click()
  await flushPromises()

  assert.equal(modal._tabs[0].querySelector('span').textContent, 1)
  assert.equal(modal._tabs[1].querySelector('span').textContent, 1)
  assert.equal(modal._tabs[4].parentElement.style.display, 'none')
  assert.equal(modal._panes[0].querySelector('.js-reactions-load-more'), null)
})

test('> 100 users paginates All and type tabs and hides empty type tabs', async () => {
  const { counter, modal } = setupDom()
  const requests = []

  globalThis.fetch = async (url) => {
    requests.push(url)
    if (url === '/api/projects/p1/reactions') {
      return {
        ok: true,
        json: async () => ({ total_likes_count: 101, likes_count: [] }),
      }
    }
    if (!url.includes('type=') && !url.includes('cursor=')) {
      return {
        ok: true,
        json: async () => ({
          data: Array.from({ length: 100 }, (_, i) => ({
            user: { id: `u${i}`, username: `User${i}` },
            types: ['thumbs_up'],
          })),
          has_more: true,
          next_cursor: 'c100',
        }),
      }
    }
    if (url.includes('cursor=c100')) {
      return {
        ok: true,
        json: async () => ({
          data: [{ user: { id: 'u100', username: 'WowUser' }, types: ['wow'] }],
          has_more: false,
          next_cursor: null,
        }),
      }
    }
    if (url.includes('type=wow')) {
      return {
        ok: true,
        json: async () => ({
          data: [{ user: { id: 'u100', username: 'WowUser' }, types: ['wow'] }],
          has_more: false,
          next_cursor: null,
        }),
      }
    }
    return {
      ok: true,
      json: async () => ({ data: [], has_more: false, next_cursor: null }),
    }
  }

  Project({
    projectId: 'p1',
    apiReactionsUrl: '/api/projects/p1/reactions',
    apiReactionsUsersUrl: '/api/projects/p1/reactions/users',
    profileUrl: '/app/user/USERID',
    wowBlack: '/wow.svg',
  })

  await counter.click()
  await flushPromises()

  assert.equal(modal._tabs[0].querySelector('span').textContent, '')
  assert.equal(modal._tabs[4].parentElement.style.display, 'block')

  const loadMoreAll = modal._panes[0].querySelector('.js-reactions-load-more')
  assert.ok(loadMoreAll)
  await loadMoreAll.click()
  await flushPromises()

  assert.equal(modal._tabs[0].querySelector('span').textContent, '101')
  assert.equal(modal._panes[0].querySelector('.js-reactions-load-more'), null)

  await modal._tabs[4].click()
  await flushPromises()
  assert.equal(modal._tabs[4].querySelector('span').textContent, '1')

  await modal._tabs[2].click()
  await flushPromises()
  assert.equal(modal._tabs[2].parentElement.style.display, 'none')
  assert.equal(globalThis.document.activeElement, modal._tabs[0])
})
