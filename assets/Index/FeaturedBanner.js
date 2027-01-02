import { escapeHtml } from '../Components/HtmlEscape.js'
import { createPictureElement } from '../Layout/ImageVariants'

// Keep in sync with banner_mobile_media in templates/Index/IndexPage.html.twig,
// so slide 1 reuses the preloaded SSR image instead of downloading another size.
const BANNER_MOBILE_MEDIA = '(max-width: 480px)'

export class FeaturedBanner {
  constructor(containerId) {
    this.container = document.getElementById(containerId)
  }

  init() {
    if (!this.container) {
      return
    }

    const { baseUrl, flavor } = this.container.dataset

    const params = flavor ? `?flavor=${encodeURIComponent(flavor)}` : ''
    const apiUrl = `${baseUrl}/api/featured-banners${params}`

    const { visitorLocale } = document.getElementById('app-language').dataset

    // Bootstrap is imported here, not statically: a static import downloads alongside the SSR banner
    // image, the page's LCP element, and delays it on slow connections.
    Promise.all([
      fetch(apiUrl, { headers: { 'Accept-Language': visitorLocale } }).then((r) => {
        if (!r.ok) throw new Error(`HTTP ${r.status}`)
        return r.json()
      }),
      import('bootstrap'),
    ])
      .then(([response, { Carousel }]) => {
        const items = Array.isArray(response) ? response : response?.data || []
        if (!Array.isArray(items) || items.length === 0) {
          this.removeSkeleton()
          this.container.style.display = 'none'
          return
        }

        const slides = items.map((item) => {
          let url = item.link_url
          if (url && flavor) {
            url = url.replace('/app/', `/${flavor}/`)
          }
          return {
            url: url || null,
            imageVariants: item.image_variants || null,
            title: item.title || '',
            videoUrl: item.video_url || null,
            youtubeThumbnail: this.extractYouTubeThumbnail(item.video_url),
          }
        })

        this.renderCarousel(slides, Carousel)
      })
      .catch((error) => {
        console.error('Failed to load featured banners', error)
        // The server-rendered first banner is already painted and needs no JS: keep it.
        if (this.container.querySelector('.featured-slider__ssr')) {
          this.keepSsrBanner = true // a detached slide image may still load and call removeSkeleton()
          this.container.querySelector('#feature-slider')?.remove()
          return
        }
        this.removeSkeleton()
        this.container.style.display = 'none'
      })
  }

  renderCarousel(slides, Carousel) {
    const carouselId = 'feature-slider'
    const { transSlideOf } = this.container.dataset

    const carouselDiv = document.createElement('div')
    carouselDiv.id = carouselId
    carouselDiv.className = 'carousel slide center mb-2 featured-banner'

    // Indicators
    const indicators = document.createElement('div')
    indicators.className = 'carousel-indicators'
    slides.forEach((_, i) => {
      const btn = document.createElement('button')
      btn.type = 'button'
      btn.setAttribute('data-bs-target', `#${carouselId}`)
      btn.setAttribute('data-bs-slide-to', String(i))
      btn.setAttribute(
        'aria-label',
        transSlideOf.replace('%current%', String(i + 1)).replace('%total%', String(slides.length)),
      )
      if (i === 0) {
        btn.className = 'active'
        btn.setAttribute('aria-current', 'true')
      }
      indicators.appendChild(btn)
    })
    carouselDiv.appendChild(indicators)

    // Slides
    const inner = document.createElement('div')
    inner.className = 'carousel-inner'
    slides.forEach((slide, i) => {
      const wrapper = document.createElement('div')
      wrapper.className = i === 0 ? 'carousel-item active' : 'carousel-item'
      if (i > 0) {
        wrapper.style.background = '#fff'
      }

      if (slide.videoUrl) {
        wrapper.appendChild(this.createVideoSlide(slide, i, carouselDiv))
      } else {
        const link = slide.url ? document.createElement('a') : document.createElement('div')
        if (slide.url) link.href = slide.url
        link.appendChild(this.createSlideImage(slide, i))
        wrapper.appendChild(link)
      }

      if (slide.title) {
        const caption = document.createElement('div')
        caption.className = 'carousel-caption d-block'
        const captionTitle = document.createElement('p')
        captionTitle.className = 'featured-banner__caption-title'
        captionTitle.textContent = slide.title
        caption.appendChild(captionTitle)
        wrapper.appendChild(caption)
      }

      inner.appendChild(wrapper)
    })
    carouselDiv.appendChild(inner)

    // Controls
    const prevBtn = document.createElement('button')
    prevBtn.className = 'carousel-control-prev'
    prevBtn.type = 'button'
    prevBtn.setAttribute('data-bs-target', `#${carouselId}`)
    prevBtn.setAttribute('data-bs-slide', 'prev')
    prevBtn.innerHTML =
      '<span class="carousel-control-prev-icon" aria-hidden="true"></span><span class="visually-hidden">Previous</span>'
    carouselDiv.appendChild(prevBtn)

    const nextBtn = document.createElement('button')
    nextBtn.className = 'carousel-control-next'
    nextBtn.type = 'button'
    nextBtn.setAttribute('data-bs-target', `#${carouselId}`)
    nextBtn.setAttribute('data-bs-slide', 'next')
    nextBtn.innerHTML =
      '<span class="carousel-control-next-icon" aria-hidden="true"></span><span class="visually-hidden">Next</span>'
    carouselDiv.appendChild(nextBtn)

    // Stack carousel in same grid cell as skeleton (both grid-area: 1/1)
    carouselDiv.style.gridArea = '1/1'
    this.container.appendChild(carouselDiv)

    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches
    this.carouselInstance = new Carousel(carouselDiv, {
      interval: 5000,
      // Let the Play/Pause control own autoplay, including after manual navigation.
      ride: false,
      // Keep manual pause/play deterministic: Bootstrap's default `pause: 'hover'`
      // can restart cycling on mouseleave/touchend via `_maybeEnableCycle()`.
      pause: false,
    })
    this.isPaused = prefersReducedMotion
    if (!prefersReducedMotion) {
      this.carouselInstance.cycle()
    }
    this.pauseButton = null

    if (slides.length > 1) {
      this.pauseButton = document.createElement('button')
      this.pauseButton.type = 'button'
      this.pauseButton.className = 'featured-banner__pause-btn'
      this.updatePauseButton()
      this.pauseButton.addEventListener('click', () => this.setPaused(!this.isPaused))
      carouselDiv.appendChild(this.pauseButton)
    }
  }

  setPaused(isPaused) {
    this.isPaused = isPaused
    if (isPaused) {
      this.carouselInstance?.pause()
    } else {
      this.carouselInstance?.cycle()
    }
    this.updatePauseButton()
  }

  updatePauseButton() {
    if (!this.pauseButton) return

    const { transPause, transPlay } = this.container.dataset
    const label = this.isPaused ? transPlay : transPause
    const icon = this.isPaused
      ? '<path d="M4 2l10 6-10 6V2z"/>'
      : '<rect x="3" y="2" width="3" height="12" rx="1"/><rect x="10" y="2" width="3" height="12" rx="1"/>'
    this.pauseButton.setAttribute('aria-label', label)
    this.pauseButton.innerHTML =
      `<span class="visually-hidden">${escapeHtml(label)}</span>` +
      `<svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16" fill="currentColor">${icon}</svg>`
  }

  createSlideImage(slide, index) {
    const attrs = {
      class: 'carousel-item__image d-block w-100',
      alt: slide.title || '',
      width: 1024,
      height: 600,
      loading: index === 0 ? 'eager' : 'lazy',
    }
    if (index === 0) {
      attrs.fetchpriority = 'high'
    }
    const fallback = slide.youtubeThumbnail || '/images/default/screenshot-detail@2x.avif'
    const el = createPictureElement(slide.imageVariants, 'detail', fallback, attrs, {
      mobileMedia: BANNER_MOBILE_MEDIA,
    })
    if (index === 0) {
      const img = el.tagName === 'IMG' ? el : el.querySelector('img')
      if (img) {
        img.onload = () => this.removeSkeleton()
        img.onerror = () => this.removeSkeleton()
      }
    }
    return el
  }

  createVideoSlide(slide, index, carousel) {
    const container = document.createElement('button')
    container.type = 'button'
    container.className = 'featured-video-slide'
    const playLabel = this.container.dataset.transPlayVideo
    container.setAttribute('aria-label', slide.title ? `${playLabel}: ${slide.title}` : playLabel)

    const img = this.createSlideImage(slide, index)
    container.appendChild(img)

    // Play button overlay
    const playBtn = document.createElement('span')
    playBtn.className = 'featured-video-slide__play'
    playBtn.setAttribute('aria-hidden', 'true')
    playBtn.innerHTML =
      '<svg viewBox="0 0 68 48" width="68" height="48"><path d="M66.52 7.74c-.78-2.93-2.49-5.41-5.42-6.19C55.79.13 34 0 34 0S12.21.13 6.9 1.55C3.97 2.33 2.27 4.81 1.48 7.74.06 13.05 0 24 0 24s.06 10.95 1.48 16.26c.78 2.93 2.49 5.41 5.42 6.19C12.21 47.87 34 48 34 48s21.79-.13 27.1-1.55c2.93-.78 4.64-3.26 5.42-6.19C67.94 34.95 68 24 68 24s-.06-10.95-1.48-16.26z" fill="red"/><path d="M45 24L27 14v20" fill="#fff"/></svg>'
    container.appendChild(playBtn)

    container.addEventListener('click', () => {
      const iframe = document.createElement('iframe')
      // The CSP frame-src allows only the no-cookie host, and YouTube refuses to play without a
      // referrer (error 153), which the site's own Referrer-Policy header withholds.
      const embedUrl = slide.videoUrl.replace(
        /^https:\/\/(www\.)?youtube\.com\//,
        'https://www.youtube-nocookie.com/',
      )
      iframe.referrerPolicy = 'strict-origin-when-cross-origin'
      // YouTube's "Embed" address brings its own query (?si=…, ?start=…): add to it, don't append a second "?".
      const playerUrl = new URL(embedUrl, document.baseURI)
      playerUrl.searchParams.set('autoplay', '1')
      playerUrl.searchParams.set('controls', '1')
      iframe.src = playerUrl.href
      iframe.title = slide.title || playLabel
      iframe.className = 'carousel-item__image d-block w-100'
      iframe.style.aspectRatio = '1024 / 600'
      iframe.style.border = 'none'
      iframe.allow = 'autoplay; encrypted-media'
      iframe.allowFullscreen = true

      container.replaceWith(iframe)
      iframe.focus()

      const stopPlayback = ({ from }) => {
        if (from !== index) return
        iframe.replaceWith(container)
        carousel.removeEventListener('slid.bs.carousel', stopPlayback)
      }
      carousel.addEventListener('slid.bs.carousel', stopPlayback)

      // Pause carousel auto-rotation while video plays
      this.setPaused(true)
    })

    return container
  }

  extractYouTubeThumbnail(videoUrl) {
    if (!videoUrl) return null
    const m = videoUrl.match(/\/embed\/([a-zA-Z0-9_-]+)/)
    return m ? `https://img.youtube.com/vi/${m[1]}/hqdefault.jpg` : null
  }

  removeSkeleton() {
    if (this.keepSsrBanner) return
    this.container
      .querySelectorAll('.featured-slider__skeleton, .featured-slider__ssr')
      .forEach((el) => {
        el.remove()
      })
  }
}
