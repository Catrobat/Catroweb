// What a remix changed compared with its original. Both code trees come in the viewer's language, so bricks that read
// the same are the same; translation keys and file URLs differ between projects and are never compared.

// The largest table of two brick lists that is kept at once (2 bytes per pair); longer lists are split first
const MAX_TABLE_SIZE = 16_000_000

function partText(part) {
  return part.segments?.length > 0
    ? part.segments.map((segment) => segment.text ?? '').join('')
    : (part.text ?? '')
}

function brickText(brick) {
  return (brick.parts ?? []).map(partText).join(' ')
}

// The length of the longest common subsequence of a and every beginning of b, without keeping a whole table
function commonLengths(a, b) {
  let previous = new Uint32Array(b.length + 1)
  let current = new Uint32Array(b.length + 1)
  for (const key of a) {
    for (let j = 0; j < b.length; j++) {
      current[j + 1] = key === b[j] ? previous[j] + 1 : Math.max(previous[j + 1], current[j])
    }
    ;[previous, current] = [current, previous]
  }
  return previous
}

// Where to cut b so that aligning its parts with the halves of a finds as much as aligning them whole
function splitPosition(firstHalf, secondHalf, b) {
  const before = commonLengths(firstHalf, b)
  const after = commonLengths([...secondHalf].reverse(), [...b].reverse())
  let best = 0
  for (let j = 1; j <= b.length; j++) {
    if (before[j] + after[b.length - j] > before[best] + after[b.length - best]) best = j
  }
  return best
}

// The longest common subsequence of two lists of keys, as pairs of positions
function align(a, b) {
  let start = 0
  while (start < a.length && start < b.length && a[start] === b[start]) start++
  let endA = a.length
  let endB = b.length
  while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) {
    endA--
    endB--
  }

  const pairs = Array.from({ length: start }, (_, i) => [i, i])
  const rows = endA - start
  const width = endB - start + 1
  if (rows > 1 && rows * width > MAX_TABLE_SIZE) {
    const half = start + Math.floor(rows / 2)
    const firstHalf = a.slice(start, half)
    const secondHalf = a.slice(half, endA)
    const middle = b.slice(start, endB)
    const split = splitPosition(firstHalf, secondHalf, middle)
    for (const [i, j] of align(firstHalf, middle.slice(0, split))) {
      pairs.push([start + i, start + j])
    }
    for (const [i, j] of align(secondHalf, middle.slice(split))) {
      pairs.push([half + i, start + split + j])
    }
  } else if (rows > 0 && width > 1) {
    const lengths = new Uint16Array((rows + 1) * width)
    for (let i = rows - 1; i >= 0; i--) {
      for (let j = width - 2; j >= 0; j--) {
        lengths[i * width + j] =
          a[start + i] === b[start + j]
            ? lengths[(i + 1) * width + j + 1] + 1
            : Math.max(lengths[(i + 1) * width + j], lengths[i * width + j + 1])
      }
    }
    let i = 0
    let j = 0
    while (i < rows && j < width - 1) {
      if (a[start + i] === b[start + j]) pairs.push([start + i++, start + j++])
      else if (lengths[(i + 1) * width + j] >= lengths[i * width + j + 1]) i++
      else j++
    }
  }
  for (let i = 0; i < a.length - endA; i++) pairs.push([endA + i, endB + i])
  return pairs
}

// Without translation keys: they belong to the original, not to the project whose code is shown and translated
function withoutKeys(brick) {
  return {
    ...brick,
    parts: (brick.parts ?? []).map((part) => ({ kind: part.kind, text: partText(part) })),
    bricks: brick.bricks?.map(withoutKeys),
    sections: brick.sections?.map(withoutKeys),
  }
}

// Calls merge(item, original) for each item, with the original of the same name if there is one, and returns the
// results and the originals that are left
function mergeByName(items, originals, merge) {
  const byName = new Map(originals.map(({ name }) => [name, []]))
  for (const original of originals) byName.get(original.name).push(original)
  const merged = items.map((item) => merge(item, byName.get(item.name)?.shift()))
  return [merged, [...byName.values()].flat()]
}

/**
 * Returns the code with a `change` ({ kind: 'added' | 'changed' | 'removed', before?: string }) on each object, script,
 * brick, look and sound that differs from the original, what was removed put in, and the number of objects of each kind.
 */
export function compareCode(code, original) {
  // Equal bricks get the same number, so comparing nested ones stays cheap
  const numbers = new Map()
  const signatures = new WeakMap()
  function signature(brick) {
    if (!signatures.has(brick)) {
      const content = JSON.stringify([
        ownKey(brick),
        brick.bricks?.map(signature),
        brick.sections?.map((section) => [brickText(section), section.bricks?.map(signature)]),
      ])
      if (!numbers.has(content)) numbers.set(content, numbers.size)
      signatures.set(brick, numbers.get(content))
    }
    return signatures.get(brick)
  }

  function ownKey(brick) {
    return JSON.stringify([brick.type, Boolean(brick.commented_out), brickText(brick)])
  }

  function mergeBrick(brick, before) {
    if (signature(brick) === signature(before)) return brick
    const merged = {
      ...brick,
      bricks: brick.bricks && mergeBricks(brick.bricks, before.bricks ?? []),
      sections: brick.sections?.map((section, i) => ({
        ...section,
        bricks: mergeBricks(section.bricks ?? [], before.sections?.[i]?.bricks ?? []),
      })),
    }
    if (ownKey(brick) !== ownKey(before)) {
      merged.change = { kind: 'changed' }
      if (brickText(brick) !== brickText(before)) merged.change.before = brickText(before)
    }
    return merged
  }

  // Pairs equal bricks (or scripts) first, then between those the ones with the same text (a loop with other bricks in
  // it), then the ones of the same type (another value). What is left was removed or added.
  const PAIR_BY = [signature, ownKey, (brick) => brick.type]
  function mergeBricks(bricks, originals, level = 0) {
    if (level === PAIR_BY.length || bricks.length === 0 || originals.length === 0) {
      return [
        ...originals.map((brick) => ({ ...withoutKeys(brick), change: { kind: 'removed' } })),
        ...bricks.map((brick) => ({ ...brick, change: { kind: 'added' } })),
      ]
    }
    const merged = []
    let next = 0
    let nextOriginal = 0
    for (const [i, j] of align(bricks.map(PAIR_BY[level]), originals.map(PAIR_BY[level]))) {
      merged.push(
        ...mergeBricks(bricks.slice(next, i), originals.slice(nextOriginal, j), level + 1),
        mergeBrick(bricks[i], originals[j]),
      )
      next = i + 1
      nextOriginal = j + 1
    }
    merged.push(...mergeBricks(bricks.slice(next), originals.slice(nextOriginal), level + 1))
    return merged
  }

  function mergeAssets(assets, originals) {
    const fileName = (asset) => asset.url?.split('/').pop()
    const [merged, removed] = mergeByName(assets ?? [], originals ?? [], (asset, before) => {
      if (before && fileName(asset) === fileName(before)) return asset
      return { ...asset, change: { kind: before ? 'changed' : 'added' } }
    })
    return [...merged, ...removed.map((asset) => ({ ...asset, change: { kind: 'removed' } }))]
  }

  const counts = { added: 0, changed: 0, removed: 0 }
  function marked(object, kind) {
    counts[kind]++
    return { ...object, change: { kind } }
  }

  function removedObject(object) {
    return {
      ...marked(object, 'removed'),
      declarations: [],
      scripts: object.scripts?.map(withoutKeys),
      children: object.children?.map(removedObject),
    }
  }

  function mergeObject(object, before) {
    if (!before) {
      const children = object.children?.map((child) => mergeObject(child))
      return marked({ ...object, children }, 'added')
    }
    const merged = {
      ...object,
      scripts: mergeBricks(object.scripts ?? [], before.scripts ?? []),
      looks: mergeAssets(object.looks, before.looks),
      sounds: mergeAssets(object.sounds, before.sounds),
      children: object.children && mergeObjects(object.children, before.children),
    }
    const isChanged =
      merged.scripts.length !== (object.scripts ?? []).length ||
      merged.scripts.some((script, i) => script !== object.scripts[i]) ||
      [...merged.looks, ...merged.sounds, ...(merged.children ?? [])].some((item) => item.change)
    return isChanged ? marked(merged, 'changed') : merged
  }

  function mergeObjects(objects, originals) {
    const [merged, removed] = mergeByName(objects ?? [], originals ?? [], mergeObject)
    return [...merged, ...removed.map(removedObject)]
  }

  function mergeScene(scene, before) {
    return { ...scene, objects: mergeObjects(scene.objects, before?.objects) }
  }

  const scenes = code.scenes ?? []
  const originalScenes = original.scenes ?? []
  // The only scene is the same one, whatever it is called
  if (scenes.length === 1 && originalScenes.length === 1) {
    return { ...code, scenes: [mergeScene(scenes[0], originalScenes[0])], comparison: counts }
  }
  const [merged, removed] = mergeByName(scenes, originalScenes, mergeScene)
  const removedScenes = removed.map((scene) => mergeScene({ ...scene, objects: [] }, scene))
  return { ...code, scenes: [...merged, ...removedScenes], comparison: counts }
}
