const BADGE_CACHE_TTL = 60000 // 60 seconds
const acknowledgments = new Map()

function cacheKey(badgeID) {
  const userId = document.querySelector('.js-user-state')?.dataset.userId
  return userId ? `badge_cache_${userId}_${badgeID}` : null
}

function readEntry(key) {
  try {
    return JSON.parse(localStorage.getItem(key))
  } catch {
    return null
  }
}

function isFresh(timestamp) {
  const age = Date.now() - timestamp
  return Number.isFinite(timestamp) && age >= 0 && age < BADGE_CACHE_TTL
}

// Keep the acknowledgment separate from the count so it survives cache expiration.
function latestAcknowledgment(key) {
  const stored = readEntry(`${key}_ack`)
  const local = acknowledgments.get(key)
  if (
    typeof stored?.id === 'string' &&
    Number.isFinite(stored.timestamp) &&
    (!local ||
      stored.timestamp > local.timestamp ||
      (stored.timestamp === local.timestamp && !local.unpersisted))
  ) {
    acknowledgments.set(key, stored)
    return stored
  }
  return local ?? null
}

export const BadgeCache = {
  get(badgeID) {
    const key = cacheKey(badgeID)
    if (!key) return null
    const cached = readEntry(key)
    const acknowledgment = latestAcknowledgment(key)
    if (acknowledgment && cached?.acknowledgment !== acknowledgment.id) {
      return isFresh(acknowledgment.timestamp) ? 0 : null
    }
    if (
      cached &&
      isFresh(cached.timestamp) &&
      Number.isInteger(cached.count) &&
      cached.count >= 0
    ) {
      return cached.count
    }
    return null
  },
  getAcknowledgment(badgeID) {
    const key = cacheKey(badgeID)
    return key ? (latestAcknowledgment(key)?.id ?? null) : null
  },
  set(badgeID, count, acknowledgment) {
    const key = cacheKey(badgeID)
    if (!key) return
    try {
      localStorage.setItem(key, JSON.stringify({ count, timestamp: Date.now(), acknowledgment }))
    } catch {
      // localStorage full or unavailable; ignore.
    }
  },
  acknowledge(badgeID) {
    const key = cacheKey(badgeID)
    if (!key) return
    const timestamp = Date.now()
    const acknowledgment = { id: `${timestamp}-${Math.random()}`, timestamp }
    try {
      localStorage.setItem(`${key}_ack`, JSON.stringify(acknowledgment))
    } catch {
      // Retain the acknowledgment in this page when storage is unavailable.
      acknowledgment.unpersisted = true
    }
    acknowledgments.set(key, acknowledgment)
    try {
      localStorage.setItem(
        key,
        JSON.stringify({ count: 0, timestamp, acknowledgment: acknowledgment.id }),
      )
    } catch {
      // A failed write may leave the previous count in storage.
      try {
        localStorage.removeItem(key)
      } catch {
        // The in-memory acknowledgment still protects the current page.
      }
    }
  },
}

export function clearSidebarBadge(badgeID) {
  const badge = document.getElementById(badgeID)
  if (badge) {
    badge.innerHTML = ''
    badge.style.display = 'none'
  }
  BadgeCache.acknowledge(badgeID)
}
