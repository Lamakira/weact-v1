import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import VideoPlayer from '../VideoPlayer.vue'

const LIGHT = 'https://x/light.mp4'
const HD = 'https://x/original.mp4'

function mountPlayer(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
  return mount(VideoPlayer, {
    props: { src: LIGHT, label: 'Vidéo de test', ...props },
    slots,
  })
}

function setMedia(video: HTMLVideoElement, state: { currentTime: number; paused: boolean }): { played: () => boolean } {
  let isPaused = state.paused
  let wasPlayed = false
  video.currentTime = state.currentTime
  Object.defineProperty(video, 'paused', { configurable: true, get: () => isPaused })
  video.play = () => {
    isPaused = false
    wasPlayed = true
    return Promise.resolve()
  }
  video.pause = () => {
    isPaused = true
  }
  return { played: () => wasPlayed }
}

describe('VideoPlayer', () => {
  it('sans hdSrc : lit src et n’affiche aucun bouton HD', () => {
    const wrapper = mountPlayer()
    expect(wrapper.get('video').attributes('src')).toBe(LIGHT)
    expect(wrapper.find('button').exists()).toBe(false)
  })

  it('avec hdSrc : affiche « Voir en HD », non pressé, et lit encore la version légère', () => {
    const wrapper = mountPlayer({ hdSrc: HD })
    const button = wrapper.get('[data-testid="video-hd-toggle"]')
    expect(button.text()).toContain('Voir en HD')
    expect(button.attributes('type')).toBe('button')
    expect(button.attributes('aria-pressed')).toBeUndefined()
    expect(wrapper.get('video').attributes('src')).toBe(LIGHT)
  })

  it('ne précharge pas l’original avant le clic', () => {
    const wrapper = mountPlayer({ hdSrc: HD })
    expect(wrapper.html()).not.toContain(HD)
  })

  it('au clic : bascule sur hdSrc, libellé changé (sans aria-pressed) ; re-clic revient à src', async () => {
    const wrapper = mountPlayer({ hdSrc: HD })
    const button = wrapper.get('[data-testid="video-hd-toggle"]')

    await button.trigger('click')
    expect(wrapper.get('video').attributes('src')).toBe(HD)
    expect(button.attributes('aria-pressed')).toBeUndefined()
    expect(button.text()).toContain('Revenir en qualité standard')

    await button.trigger('click')
    expect(wrapper.get('video').attributes('src')).toBe(LIGHT)
    expect(button.attributes('aria-pressed')).toBeUndefined()
    expect(button.text()).toContain('Voir en HD')
  })

  it('conserve le temps de lecture et relance la lecture si elle était en cours', async () => {
    const wrapper = mountPlayer({ hdSrc: HD })
    const video = wrapper.get('video').element as HTMLVideoElement
    const media = setMedia(video, { currentTime: 12.5, paused: false })

    await wrapper.get('[data-testid="video-hd-toggle"]').trigger('click')
    video.currentTime = 0 // le navigateur repart de zéro au changement de source
    video.dispatchEvent(new Event('loadedmetadata'))

    expect(video.currentTime).toBe(12.5)
    expect(media.played()).toBe(true)
  })

  it('conserve le temps sans relancer la lecture si elle était en pause', async () => {
    const wrapper = mountPlayer({ hdSrc: HD })
    const video = wrapper.get('video').element as HTMLVideoElement
    const media = setMedia(video, { currentTime: 7, paused: true })

    await wrapper.get('[data-testid="video-hd-toggle"]').trigger('click')
    video.currentTime = 0
    video.dispatchEvent(new Event('loadedmetadata'))

    expect(video.currentTime).toBe(7)
    expect(media.played()).toBe(false)
  })

  it('revient à la qualité standard quand src change (autre vidéo)', async () => {
    const wrapper = mountPlayer({ hdSrc: HD })
    await wrapper.get('[data-testid="video-hd-toggle"]').trigger('click')
    expect(wrapper.get('video').attributes('src')).toBe(HD)

    await wrapper.setProps({ src: 'https://x/other-light.mp4', hdSrc: 'https://x/other.mp4' })
    await nextTick()
    expect(wrapper.get('video').attributes('src')).toBe('https://x/other-light.mp4')
    expect(wrapper.get('[data-testid="video-hd-toggle"]').text()).toContain('Voir en HD')
  })

  describe('ratio de la vidéo (variante dark)', () => {
    function setSize(video: HTMLVideoElement, width: number, height: number): void {
      Object.defineProperty(video, 'videoWidth', { configurable: true, get: () => width })
      Object.defineProperty(video, 'videoHeight', { configurable: true, get: () => height })
    }

    function frameOf(wrapper: ReturnType<typeof mountPlayer>): HTMLElement {
      return wrapper.get('video').element.parentElement as HTMLElement
    }

    function ratioOf(wrapper: ReturnType<typeof mountPlayer>): string {
      return frameOf(wrapper).style.aspectRatio.replace(/\s/g, '')
    }

    it('borne la vidéo à 70 % de la hauteur d’écran, portrait compris, pour garder « Voir en HD » visible', async () => {
      const wrapper = mountPlayer({ hdSrc: HD, variant: 'dark' })
      const video = wrapper.get('video').element as HTMLVideoElement
      expect(video.className).toContain('max-h-[70dvh]')

      setSize(video, 720, 1280)
      video.dispatchEvent(new Event('loadedmetadata'))
      await nextTick()
      expect(frameOf(wrapper).style.getPropertyValue('--video-ratio')).toBe(String(720 / 1280))
      expect(frameOf(wrapper).className).toContain('w-[min(100%,calc(70dvh*var(--video-ratio)))]')
    })

    it('retient le ratio à loadedmetadata et le garde pendant le chargement de l’autre source', async () => {
      const wrapper = mountPlayer({ hdSrc: HD, variant: 'dark' })
      const video = wrapper.get('video').element as HTMLVideoElement
      expect(ratioOf(wrapper)).toBe('')

      setSize(video, 1280, 720)
      video.dispatchEvent(new Event('loadedmetadata'))
      await nextTick()
      expect(ratioOf(wrapper)).toBe('1280/720')

      // Bascule : la nouvelle source n'a pas encore de métadonnées, le cadre garde sa hauteur.
      await wrapper.get('[data-testid="video-hd-toggle"]').trigger('click')
      setSize(video, 0, 0)
      expect(ratioOf(wrapper)).toBe('1280/720')
    })

    it('réinitialise le ratio quand src change d’une vidéo à l’autre', async () => {
      const wrapper = mountPlayer({ hdSrc: HD, variant: 'dark' })
      const video = wrapper.get('video').element as HTMLVideoElement
      setSize(video, 1080, 1920)
      video.dispatchEvent(new Event('loadedmetadata'))
      await nextTick()
      expect(ratioOf(wrapper)).toBe('1080/1920')

      await wrapper.setProps({ src: 'https://x/other-light.mp4', hdSrc: null })
      await nextTick()
      expect(ratioOf(wrapper)).toBe('')
    })

    it('ne force aucun ratio en variante light (cadre déjà en 16/9)', async () => {
      const wrapper = mountPlayer({ hdSrc: HD, variant: 'light' })
      const video = wrapper.get('video').element as HTMLVideoElement
      setSize(video, 1080, 1920)
      video.dispatchEvent(new Event('loadedmetadata'))
      await nextTick()
      expect(ratioOf(wrapper)).toBe('')
    })
  })

  it('rend le slot d’action à côté du bouton HD (variante light)', () => {
    const wrapper = mountPlayer(
      { hdSrc: HD, variant: 'light' },
      { actions: '<button data-testid="slot-action">Supprimer</button>' },
    )
    expect(wrapper.get('[data-testid="slot-action"]').text()).toBe('Supprimer')
    expect(wrapper.find('[data-testid="video-hd-toggle"]').exists()).toBe(true)
  })

  it('variante dark : état de lecture annoncé à côté du bouton', async () => {
    const wrapper = mountPlayer({ hdSrc: HD, variant: 'dark' })
    expect(wrapper.text()).toContain('Lecture légère, adaptée aux données mobiles')
    await wrapper.get('[data-testid="video-hd-toggle"]').trigger('click')
    expect(wrapper.text()).toContain('Original chargé')
  })

  it('porte le libellé accessible sur la vidéo et lance l’autoplay à la demande', () => {
    const wrapper = mountPlayer({ autoplay: true })
    const video = wrapper.get('video')
    expect(video.attributes('aria-label')).toBe('Vidéo de test')
    expect((video.element as HTMLVideoElement).autoplay).toBe(true)
  })
})
