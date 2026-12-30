const MAX_FILE_SIZE = 1048576 // 1MB
const MAX_DIMENSION = 1200
const JPEG_QUALITY = 0.85
const MIN_JPEG_QUALITY = 0.5
const JPEG_QUALITY_STEP = 0.1
const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp']

/**
 * Validates file type against allowed MIME types.
 *
 * @param {File} file
 * @returns {boolean}
 */
export function isAllowedImageType(file) {
  return ALLOWED_MIME_TYPES.includes(file.type)
}

/**
 * Like isAllowedImageType(), but leaves a file of unknown type to the server, which checks the content.
 * Browsers derive the type from the file extension, so it is empty for a file without one.
 *
 * @param {File} file
 * @returns {boolean}
 */
export function isAllowedCoverType(file) {
  return file.type === '' || isAllowedImageType(file)
}

/**
 * Returns whether the file exceeds the maximum upload size.
 *
 * @param {File} file
 * @returns {boolean}
 */
export function exceedsMaxSize(file) {
  return file.size > MAX_FILE_SIZE
}

/**
 * Compresses an image file using Canvas API if it exceeds the size limit.
 * Returns the original file if it is already within limits or is a GIF.
 *
 * @param {File} file - The image file to potentially compress
 * @returns {Promise<{file: File, wasCompressed: boolean}>}
 */
export async function compressImageIfNeeded(file) {
  if (file.size <= MAX_FILE_SIZE) {
    return { file, wasCompressed: false }
  }

  // GIFs cannot be meaningfully compressed via Canvas (loses animation)
  if (file.type === 'image/gif') {
    return { file, wasCompressed: false }
  }

  const compressed = await compressImage(file)
  return { file: compressed, wasCompressed: true }
}

/**
 * Compresses an image by resizing and converting to JPEG via Canvas API.
 *
 * @param {File} file
 * @returns {Promise<File>}
 */
async function compressImage(file) {
  // Decode via createImageBitmap instead of an <img> with a blob: URL: the
  // Content-Security-Policy (img-src) does not allow blob: images. Bitmaps are
  // created with the EXIF orientation applied (the default), so portrait photos stay upright.
  let bitmap
  try {
    bitmap = await createImageBitmap(file)
  } catch {
    throw new Error('Failed to load image for compression')
  }

  const canvas = document.createElement('canvas')
  try {
    let { width, height } = bitmap
    if (width > MAX_DIMENSION || height > MAX_DIMENSION) {
      const ratio = Math.min(MAX_DIMENSION / width, MAX_DIMENSION / height)
      width = Math.max(1, Math.round(width * ratio))
      height = Math.max(1, Math.round(height * ratio))
    }
    canvas.width = width
    canvas.height = height
    const ctx = canvas.getContext('2d')
    if (!ctx) throw new Error('Canvas context unavailable')
    // JPEG has no alpha channel: transparent areas would be encoded as black.
    ctx.fillStyle = '#fff'
    ctx.fillRect(0, 0, width, height)
    ctx.drawImage(bitmap, 0, 0, width, height)
  } finally {
    bitmap.close?.()
  }

  const compressedName = file.name.replace(/\.[^.]+$/, '.jpg')
  let quality = JPEG_QUALITY
  while (true) {
    const blob = await new Promise((resolve) => {
      canvas.toBlob(resolve, 'image/jpeg', quality)
    })
    if (!blob) throw new Error('Canvas compression failed')
    const compressed = new File([blob], compressedName, { type: 'image/jpeg' })
    if (!exceedsMaxSize(compressed) || quality === MIN_JPEG_QUALITY) return compressed
    quality = Math.max(MIN_JPEG_QUALITY, quality - JPEG_QUALITY_STEP)
  }
}
