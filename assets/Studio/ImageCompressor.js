const MAX_FILE_SIZE = 1048576 // 1MB
const MAX_DIMENSION = 1200
const JPEG_QUALITY = 0.85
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
  const img = new Image()
  const url = URL.createObjectURL(file)

  try {
    await new Promise((resolve, reject) => {
      img.onload = resolve
      img.onerror = () => reject(new Error('Failed to load image for compression'))
      img.src = url
    })
  } finally {
    URL.revokeObjectURL(url)
  }

  let { width, height } = img

  // Scale down if either dimension exceeds the max
  if (width > MAX_DIMENSION || height > MAX_DIMENSION) {
    const ratio = Math.min(MAX_DIMENSION / width, MAX_DIMENSION / height)
    width = Math.max(1, Math.round(width * ratio))
    height = Math.max(1, Math.round(height * ratio))
  }

  const canvas = document.createElement('canvas')
  canvas.width = width
  canvas.height = height

  const ctx = canvas.getContext('2d')
  if (!ctx) throw new Error('Canvas context unavailable')
  ctx.drawImage(img, 0, 0, width, height)

  const blob = await new Promise((resolve) => {
    canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY)
  })
  if (!blob) throw new Error('Canvas compression failed')

  const compressedName = file.name.replace(/\.[^.]+$/, '.jpg')
  return new File([blob], compressedName, { type: 'image/jpeg' })
}
