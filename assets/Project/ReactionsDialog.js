export const REACTION_TYPES_BY_TAB = {
  'thumbs-up': 'thumbs_up',
  smile: 'smile',
  love: 'love',
  wow: 'wow',
}

export const API_TYPE_BY_TAB = {
  all: null,
  ...REACTION_TYPES_BY_TAB,
}

export function mapReactionEntries(entries) {
  return (entries || []).map((entry) => ({
    user: {
      id: entry.user?.id || '',
      name: entry.user?.username || '',
    },
    types: entry.types || [],
  }))
}

export function buildReactionsPageUrl(baseUrl, apiType, cursor, limit = 100) {
  const params = new URLSearchParams({ limit: String(limit) })
  if (apiType) {
    params.set('type', apiType)
  }
  if (cursor) {
    params.set('cursor', cursor)
  }
  const separator = baseUrl.includes('?') ? '&' : '?'
  return `${baseUrl}${separator}${params.toString()}`
}

export function createReactionTabStates(firstPageData, mappedEntries) {
  const hasMoreAll = Boolean(firstPageData?.has_more)
  return {
    all: {
      cursor: firstPageData?.next_cursor || null,
      hasMore: hasMoreAll,
      loaded: true,
      loading: false,
      count: mappedEntries.length,
    },
    'thumbs-up': {
      cursor: null,
      hasMore: hasMoreAll,
      loaded: !hasMoreAll,
      loading: false,
      count: hasMoreAll ? 0 : mappedEntries.filter((x) => x.types.includes('thumbs_up')).length,
    },
    smile: {
      cursor: null,
      hasMore: hasMoreAll,
      loaded: !hasMoreAll,
      loading: false,
      count: hasMoreAll ? 0 : mappedEntries.filter((x) => x.types.includes('smile')).length,
    },
    love: {
      cursor: null,
      hasMore: hasMoreAll,
      loaded: !hasMoreAll,
      loading: false,
      count: hasMoreAll ? 0 : mappedEntries.filter((x) => x.types.includes('love')).length,
    },
    wow: {
      cursor: null,
      hasMore: hasMoreAll,
      loaded: !hasMoreAll,
      loading: false,
      count: hasMoreAll ? 0 : mappedEntries.filter((x) => x.types.includes('wow')).length,
    },
  }
}

export function applyReactionPageResult(state, pageData) {
  const entries = mapReactionEntries(pageData?.data)
  state.loaded = true
  state.hasMore = Boolean(pageData?.has_more)
  state.cursor = pageData?.next_cursor || null
  state.count += entries.length
  return entries
}

export function getTabBadgeText(state) {
  return state.hasMore ? '' : String(state.count)
}

export function shouldHideReactionTab(tabKey, state) {
  return tabKey !== 'all' && !state.hasMore && state.loaded && state.count === 0
}
