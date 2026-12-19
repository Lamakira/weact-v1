import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import ProducerUgcLibraryPage from '../ProducerUgcLibraryPage.vue'
import type { DeliverableAssetItem, WithdrawnDeliverableItem } from '@/components/ugc'

/** Vidéo devenue illisible pendant que la page est ouverte : retirée par un litige, lien expiré ou panne (C4). */
const mockListValidated = vi.fn()
vi.mock('@/features/producer/services/producerApi', () => ({
  producerApi: { listValidatedDeliverables: () => mockListValidated() },
}))
const toastError = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: toastError }) }))

const NOTICE = "Le litige sur « Coffret karité » a clos le deal. La vidéo Avis d'Aïcha Dossou vous est retirée."

const asset = (id: string, signature = 'ancienne'): DeliverableAssetItem => ({
  id,
  kind: 'avis',
  kind_label: 'Avis',
  validation_status: 'validated',
  validation_status_label: 'Validée',
  validated_at: '2026-12-08T10:00:00+00:00',
  duree_seconds: 42,
  owner_type: 'booking',
  owner_id: 'booking-1',
  face_name: 'Aïcha Dossou',
  product_name: 'Coffret karité',
  video_url: `http://localhost/video/${id}?signature=${signature}`,
  thumbnail_url: null,
  download_url: `http://localhost/download/${id}?signature=${signature}`,
})

const withdrawn: WithdrawnDeliverableItem = {
  id: 'a1',
  kind_label: 'Avis',
  face_name: 'Aïcha Dossou',
  product_name: 'Coffret karité',
  withdrawn_at: '2026-12-18T10:00:00+00:00',
  notice: NOTICE,
}

const fetchMock = vi.fn()
let downloaded: string[]
let wrapper: VueWrapper

/** Réponse du serveur à la vérification du lien, par signature. */
function links(answers: Record<string, number | 'réseau'>): void {
  fetchMock.mockImplementation((url: string) => {
    const status = answers[new URL(url).searchParams.get('signature')!]
    return typeof status === 'number' ? Promise.resolve({ ok: status < 400, status }) : Promise.reject(new TypeError('réseau'))
  })
}

async function openPage(items: DeliverableAssetItem[] = [asset('a1'), asset('a2')]): Promise<void> {
  mockListValidated.mockResolvedValue({ data: items, withdrawn: [] })
  wrapper = mount(ProducerUgcLibraryPage, { attachTo: document.body })
  await flushPromises()
}

async function download(index = 0): Promise<void> {
  await wrapper.findAll('[data-testid="ugc-library-download"]')[index]!.trigger('click')
  await flushPromises()
}

const failure = () => wrapper.find('[data-testid="ugc-library-failure"]')

beforeEach(() => {
  vi.clearAllMocks()
  downloaded = []
  vi.stubGlobal('fetch', fetchMock)
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
    downloaded.push(this.href)
  })
})

afterEach(() => {
  wrapper.unmount()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('télécharger', () => {
  it('vérifie le lien, puis télécharge, sans relire la liste', async () => {
    links({ ancienne: 200 })
    await openPage()
    await download()

    expect(fetchMock).toHaveBeenCalledExactlyOnceWith('http://localhost/download/a1?signature=ancienne', { method: 'HEAD' })
    expect(downloaded).toEqual(['http://localhost/download/a1?signature=ancienne'])
    expect(mockListValidated).toHaveBeenCalledTimes(1)
  })

  it("vidéo retirée : aucune navigation, l'avis apparaît et prend le focus, le reste de la page demeure", async () => {
    links({ ancienne: 410 })
    await openPage()
    mockListValidated.mockResolvedValue({ data: [asset('a2')], withdrawn: [withdrawn] })
    await download()

    expect(downloaded).toEqual([])
    const notice = wrapper.get('[data-testid="ugc-library-withdrawn-notice"]')
    expect(notice.text()).toContain(NOTICE)
    expect(document.activeElement).toBe(notice.element)
    expect(wrapper.findAll('[data-testid="ugc-library-card"]')).toHaveLength(1)
  })

  it('la relecture ne remplace pas la page par un chargement', async () => {
    links({ ancienne: 410 })
    await openPage()
    mockListValidated.mockReturnValue(new Promise(() => {}))
    await download()

    expect(wrapper.find('[data-testid="ugc-library-loading"]').exists()).toBe(false)
    const button = wrapper.get('[data-testid="ugc-library-download"]')
    expect(button.attributes('aria-busy')).toBe('true')
  })

  it('lien expiré (page ouverte depuis longtemps) : télécharge avec le lien neuf', async () => {
    links({ ancienne: 403, neuve: 200 })
    await openPage()
    mockListValidated.mockResolvedValue({ data: [asset('a1', 'neuve'), asset('a2', 'neuve')], withdrawn: [] })
    await download()

    expect(downloaded).toEqual(['http://localhost/download/a1?signature=neuve'])
    expect(failure().exists()).toBe(false)
  })

  it('vérification du lien bloquée par le navigateur : la liste relue fait foi, la vidéo se télécharge', async () => {
    links({ ancienne: 'réseau', neuve: 'réseau' })
    await openPage()
    mockListValidated.mockResolvedValue({ data: [asset('a1', 'neuve')], withdrawn: [] })
    await download()

    expect(downloaded).toEqual(['http://localhost/download/a1?signature=neuve'])
    expect(failure().exists()).toBe(false)
  })

  it('autre panne : un message sous la vidéo concernée, rien ne s’ouvre, et on peut réessayer', async () => {
    links({ ancienne: 404 })
    await openPage()
    await download(1)

    expect(downloaded).toEqual([])
    expect(failure().attributes('role')).toBe('alert')
    expect(failure().text()).toBe('Cette vidéo ne peut pas être téléchargée pour le moment. Réessayez plus tard.')
    expect(wrapper.findAll('[data-testid="ugc-library-card"]')[1]!.find('[data-testid="ugc-library-failure"]').exists()).toBe(true)

    links({ ancienne: 200 })
    await download(1)
    expect(failure().exists()).toBe(false)
    expect(downloaded).toHaveLength(1)
  })

  it('sans connexion : le dit, sans parler de retrait', async () => {
    links({ ancienne: 'réseau' })
    await openPage()
    mockListValidated.mockRejectedValue(new Error('réseau'))
    await download()

    expect(failure().text()).toBe("Le téléchargement n'a pas commencé. Vérifiez votre connexion, puis réessayez.")
    expect(wrapper.findAll('[data-testid="ugc-library-card"]')).toHaveLength(2)
  })

  it('vidéo disparue sans avis : le dit', async () => {
    links({ ancienne: 404 })
    await openPage()
    mockListValidated.mockResolvedValue({ data: [asset('a2')], withdrawn: [] })
    await download()

    expect(toastError).toHaveBeenCalledWith("Cette vidéo n'est plus disponible.")
    expect(document.activeElement).toBe(wrapper.get('h1').element)
  })
})

describe('lire', () => {
  async function playAndFail(index = 0): Promise<void> {
    await wrapper.findAll('[data-testid="ugc-library-preview"]')[index]!.trigger('click')
    await wrapper.get('[data-testid="ugc-library-video"]').trigger('error')
    await flushPromises()
  }

  it("vidéo retirée : le lecteur laisse place à l'avis", async () => {
    links({ ancienne: 410 })
    await openPage()
    mockListValidated.mockResolvedValue({ data: [asset('a2')], withdrawn: [withdrawn] })
    await playAndFail()

    expect(wrapper.find('[data-testid="ugc-library-video"]').exists()).toBe(false)
    expect(document.activeElement).toBe(wrapper.get('[data-testid="ugc-library-withdrawn-notice"]').element)
  })

  it('lien expiré : la lecture reprend avec le lien neuf', async () => {
    links({ ancienne: 403, neuve: 200 })
    await openPage()
    mockListValidated.mockResolvedValue({ data: [asset('a1', 'neuve')], withdrawn: [] })
    await playAndFail()

    expect(wrapper.get('[data-testid="ugc-library-video"]').attributes('src')).toBe('http://localhost/video/a1?signature=neuve')
    expect(failure().exists()).toBe(false)
  })

  it('vidéo illisible malgré un lien bon : un message, une seule relecture', async () => {
    links({ ancienne: 200 })
    await openPage()
    await playAndFail()
    await wrapper.get('[data-testid="ugc-library-video"]').trigger('error')
    await flushPromises()

    expect(failure().text()).toBe('Cette vidéo ne peut pas être lue pour le moment. Réessayez plus tard.')
    expect(wrapper.find('[data-testid="ugc-library-video"]').exists()).toBe(false)
    expect(mockListValidated).toHaveBeenCalledTimes(2)
  })

  it("le téléchargement en échec d'une autre vidéo n'interrompt pas la lecture", async () => {
    links({ ancienne: 403, neuve: 404 })
    await openPage()
    await wrapper.findAll('[data-testid="ugc-library-preview"]')[1]!.trigger('click')
    mockListValidated.mockResolvedValue({ data: [asset('a1', 'neuve'), asset('a2', 'neuve')], withdrawn: [] })
    await download(0)

    expect(wrapper.get('[data-testid="ugc-library-video"]').attributes('src')).toBe('http://localhost/video/a2?signature=ancienne')
  })
})
