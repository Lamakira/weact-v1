import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ProducerUgcLibraryPage from '../ProducerUgcLibraryPage.vue'
import type { DeliverableAssetItem, WithdrawnDeliverableItem } from '@/components/ugc'

// Vidéo retirée au Producteur par un litige qui a clos le deal (#313, maquette P5).
const mockListValidated = vi.fn()
vi.mock('@/features/producer/services/producerApi', () => ({
  producerApi: {
    listValidatedDeliverables: () => mockListValidated(),
  },
}))

const NOTICE =
  "Le litige sur « Coffret karité » a clos le deal. La vidéo Avis d'Aïcha Dossou vous est retirée\u00A0: "
  + "ne l'utilisez plus et supprimez toute copie que vous avez téléchargée."

const withdrawn: WithdrawnDeliverableItem = {
  id: 'w1',
  kind_label: 'Avis',
  face_name: 'Aïcha Dossou',
  product_name: 'Coffret karité',
  withdrawn_at: '2026-12-18T10:00:00+00:00',
  notice: NOTICE,
}

const available: DeliverableAssetItem = {
  id: 'a1',
  kind: 'unboxing',
  kind_label: 'Unboxing',
  validation_status: 'validated',
  validation_status_label: 'Validée',
  validated_at: '2026-12-08T10:00:00+00:00',
  duree_seconds: 42,
  owner_type: 'booking',
  owner_id: 'booking-uuid-1',
  face_name: 'Aïcha Dossou',
  product_name: 'Coffret karité',
  video_url: 'http://localhost/video?signature=abc',
  thumbnail_url: null,
  download_url: 'http://localhost/download?signature=xyz',
}

describe('ProducerUgcLibraryPage, vidéo retirée', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it("annonce le retrait et montre la vidéo « plus disponible », sans lecture ni téléchargement", async () => {
    mockListValidated.mockResolvedValue({ data: [available], withdrawn: [withdrawn] })
    const wrapper = mount(ProducerUgcLibraryPage)
    await flushPromises()

    const notice = wrapper.get('[data-testid="ugc-library-withdrawn-notice"]')
    expect(notice.text()).toContain('Vidéo retirée')
    expect(notice.text()).toContain(NOTICE)

    const card = wrapper.get('[data-testid="ugc-library-withdrawn-card"]')
    expect(card.text()).toContain('Plus disponible')
    expect(card.text()).toContain('Retirée le 18 décembre 2026 après un litige')
    expect(card.text()).toContain('Aïcha Dossou')
    expect(card.find('video').exists()).toBe(false)
    expect(card.find('[data-testid="ugc-library-download"]').exists()).toBe(false)
    expect(card.find('[data-testid="ugc-library-preview"]').exists()).toBe(false)

    // La vidéo encore disponible garde sa carte et son téléchargement.
    expect(wrapper.findAll('[data-testid="ugc-library-card"]')).toHaveLength(1)
    expect(wrapper.findAll('[data-testid="ugc-library-download"]')).toHaveLength(1)
  })

  it("garde l'avis et la carte quand la vidéo retirée était la seule, sans l'état vide", async () => {
    mockListValidated.mockResolvedValue({ data: [], withdrawn: [withdrawn] })
    const wrapper = mount(ProducerUgcLibraryPage)
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-library-empty"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-library-withdrawn-notice"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-library-withdrawn-card"]').exists()).toBe(true)
  })

  it("dit le retrait d'un deal une seule fois, même si plusieurs vidéos sont retirées", async () => {
    mockListValidated.mockResolvedValue({
      data: [],
      withdrawn: [withdrawn, { ...withdrawn, id: 'w2', kind_label: 'Unboxing' }],
    })
    const wrapper = mount(ProducerUgcLibraryPage)
    await flushPromises()

    expect(wrapper.findAll('[data-testid="ugc-library-withdrawn-notice"]')).toHaveLength(1)
    expect(wrapper.findAll('[data-testid="ugc-library-withdrawn-card"]')).toHaveLength(2)
  })
})
