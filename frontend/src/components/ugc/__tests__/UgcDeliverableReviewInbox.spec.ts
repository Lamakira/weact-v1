import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { setActivePinia, createPinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'
import UgcDeliverableReviewInbox from '../UgcDeliverableReviewInbox.vue'
import { useUgcValidationCountStore } from '@/stores/ugcValidationCount'
import type { Deliverable, DeliverableReviewItem } from '@/components/ugc'

const itemsRef = ref<DeliverableReviewItem[]>([])
const mockFetchPending = vi.fn()
const mockValidate = vi.fn()
const reviewFactory = vi.fn()

vi.mock('@/composables/useUgcDeliverableReview', () => ({
  useUgcDeliverableReview: (missionId?: string) => {
    reviewFactory(missionId)
    return {
      items: itemsRef,
      isLoading: ref(false),
      isSubmitting: ref(false),
      error: ref<string | null>(null),
      errorCode: ref<string | null>(null),
      fetchPending: mockFetchPending,
      validate: mockValidate,
      reject: vi.fn(),
      requestRetouche: vi.fn(),
    }
  },
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn() }),
}))

function makeItem(overrides: Partial<DeliverableReviewItem> = {}): DeliverableReviewItem {
  return {
    id: 'd1',
    kind: 'unboxing',
    kind_label: 'Unboxing',
    validation_status: 'in_review',
    validation_status_label: 'En cours de validation',
    review_note: null,
    submitted_at: '2026-06-14T10:00:00+00:00',
    chrono_started_at: '2026-06-13T10:00:00+00:00',
    deadline_at: '2026-06-20T10:00:00+00:00',
    review_due_at: '2026-06-16T10:00:00+00:00',
    duree_seconds: 42,
    owner_type: 'candidature',
    owner_id: 'cand-uuid-1',
    mission_id: 'mission-uuid-1',
    validation_block: null,
    face_name: 'Aïcha Bello',
    product_name: 'Tenue Shade Fit',
    video_url: 'http://localhost/video?signature=abc',
    thumbnail_url: 'http://localhost/thumb?signature=def',
    ...overrides,
  }
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  itemsRef.value = []
  mockFetchPending.mockImplementation(async () => {
    itemsRef.value = [makeItem()]
  })
})

describe('UgcDeliverableReviewInbox — filtrage par mission (onglet Livrables)', () => {
  it('passe l’uuid de la mission au composable', async () => {
    mount(UgcDeliverableReviewInbox, { props: { missionId: 'mission-uuid', compact: true } })
    await flushPromises()

    expect(reviewFactory).toHaveBeenCalledWith('mission-uuid')
  })

  it('ne re-synchronise pas le compteur global « à valider » avec une liste filtrée', async () => {
    const store = useUgcValidationCountStore()
    store.setCount(7)
    mount(UgcDeliverableReviewInbox, { props: { missionId: 'mission-uuid', compact: true } })
    await flushPromises()

    expect(itemsRef.value).toHaveLength(1)
    expect(store.count).toBe(7)
  })

  it('sans mission (page globale) : le compteur est bien re-synchronisé', async () => {
    const store = useUgcValidationCountStore()
    store.setCount(7)
    mount(UgcDeliverableReviewInbox)
    await flushPromises()

    expect(reviewFactory).toHaveBeenCalledWith(undefined)
    expect(store.count).toBe(1)
  })

  it('après une décision réussie : recharge la liste et prévient le parent (changed)', async () => {
    mockValidate.mockResolvedValue({ id: 'd1' } as Deliverable)
    const wrapper = mount(UgcDeliverableReviewInbox, { props: { missionId: 'mission-uuid', compact: true } })
    await flushPromises()

    await wrapper.get('[data-testid="ugc-review-validate"]').trigger('click')
    await flushPromises()

    expect(mockValidate).toHaveBeenCalledWith('d1')
    expect(mockFetchPending).toHaveBeenCalledTimes(2)
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('mode compact : volets empilés (une colonne)', async () => {
    const wrapper = mount(UgcDeliverableReviewInbox, { props: { missionId: 'mission-uuid', compact: true } })
    await flushPromises()

    expect(wrapper.get('[data-testid="ugc-review-list"]').element.parentElement!.className).toContain('grid-cols-1')
  })
})

describe('UgcDeliverableReviewInbox — argent déjà rendu au Producteur', () => {
  async function mountWith(item: DeliverableReviewItem) {
    mockFetchPending.mockImplementation(async () => {
      itemsRef.value = [item]
    })
    const wrapper = mount(UgcDeliverableReviewInbox, { global: { stubs: { RouterLink: true } } })
    await flushPromises()
    return wrapper
  }

  it('face_pay_returned : texte neutre au-dessus de « Valider », relié au bouton, sans parler de suspension', async () => {
    const wrapper = await mountWith(makeItem({ face_pay_returned: true }))

    const note = wrapper.get('[data-testid="ugc-review-unpaid"]')
    expect(note.text()).toBe(
      'L\'argent de ce deal vous a déjà été rendu : valider cette vidéo ne verse rien à la Face.',
    )
    expect(note.classes()).toContain('text-gray-600')
    expect(wrapper.get('[data-testid="ugc-review-validate"]').attributes('aria-describedby')).toBe(note.attributes('id'))
    expect(wrapper.text().toLowerCase()).not.toContain('suspen')
  })

  it('face_pay_returned avec une raison de blocage : le bouton est relié aux deux', async () => {
    const wrapper = await mountWith(
      makeItem({
        face_pay_returned: true,
        validation_block: { reason: 'dispute_open', title: 'Litige en cours', message: 'Validation impossible.' },
      }),
    )

    expect(wrapper.get('[data-testid="ugc-review-validate"]').attributes('aria-describedby')).toBe(
      'ugc-validation-block-reason ugc-review-unpaid',
    )
  })

  it('face_pay_returned faux ou absent : rien ne change', async () => {
    for (const value of [false, undefined]) {
      const wrapper = await mountWith(makeItem({ face_pay_returned: value }))
      expect(wrapper.find('[data-testid="ugc-review-unpaid"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="ugc-review-validate"]').attributes('aria-describedby')).toBeUndefined()
    }
  })
})

describe('UgcDeliverableReviewInbox, brief selon la nature du deal', () => {
  const brief = async (overrides: Partial<DeliverableReviewItem>) => {
    mockFetchPending.mockImplementation(async () => {
      itemsRef.value = [makeItem(overrides)]
    })
    const wrapper = mount(UgcDeliverableReviewInbox)
    await flushPromises()
    return wrapper.get('[data-testid="ugc-review-brief"]').text()
  }

  it('prestation : ni déballage, ni produit', async () => {
    const text = await brief({ owner_type: 'booking', nature: 'prestation', kind_label: 'Sur place', product_name: 'Soin visage éclat' })
    expect(text).toBe('Vidéo sur place 30-60 s · format vertical · mise en avant du lieu et de la prestation.')
  })

  it('produit : texte inchangé', async () => {
    expect(await brief({ nature: 'product' })).toContain('Déballage 30-60 s')
  })
})
