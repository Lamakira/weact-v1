import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import UgcDeliverableReviewInbox from '../UgcDeliverableReviewInbox.vue'
import type { DeliverableReviewItem } from '@/components/ugc'

// Signalement « produit abîmé » ouvert (#314) : l'inbox dit pourquoi, sans aucun bouton de décision.
const itemsRef = ref<DeliverableReviewItem[]>([])
const mockFetchPending = vi.fn()

vi.mock('@/composables/useUgcDeliverableReview', () => ({
  useUgcDeliverableReview: () => ({
    items: itemsRef,
    isLoading: ref(false),
    isSubmitting: ref(false),
    error: ref<string | null>(null),
    errorCode: ref<string | null>(null),
    fetchPending: mockFetchPending,
    validate: vi.fn(),
    reject: vi.fn(),
    requestRetouche: vi.fn(),
  }),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))

const MESSAGE = 'Un signalement est en cours\u00A0: la décision sur cette vidéo attend celle de l\'administrateur.'

function item(overrides: Partial<DeliverableReviewItem> = {}): DeliverableReviewItem {
  return {
    id: 'd1',
    kind: 'avis',
    kind_label: 'Avis',
    validation_status: 'in_review',
    validation_status_label: 'En cours de validation',
    review_note: null,
    submitted_at: '2026-12-19T04:00:00+00:00',
    chrono_started_at: '2026-12-18T10:00:00+00:00',
    deadline_at: '2026-12-25T10:00:00+00:00',
    review_due_at: null,
    duree_seconds: 42,
    owner_type: 'booking',
    owner_id: 'booking-1',
    mission_id: null,
    validation_block: { reason: 'product_damaged', title: 'Décision en attente du litige', message: MESSAGE },
    review_paused: true,
    face_name: 'Aïcha Dossou',
    product_name: 'Coffret karité',
    video_url: 'http://localhost/video?signature=abc',
    thumbnail_url: null,
    ...overrides,
  }
}

async function mountInbox(current: DeliverableReviewItem) {
  mockFetchPending.mockImplementation(async () => {
    itemsRef.value = [current]
  })
  const wrapper = mount(UgcDeliverableReviewInbox, { global: { stubs: { RouterLink: RouterLinkStub } } })
  await flushPromises()
  return wrapper
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  itemsRef.value = []
})

describe('UgcDeliverableReviewInbox, produit abîmé signalé', () => {
  it('délais arrêtés : la raison, et ni Valider, ni retouche, ni rejet', async () => {
    const wrapper = await mountInbox(item())

    const block = wrapper.get('[data-testid="ugc-review-validation-block"]').text().replace(/\s+/g, ' ')
    expect(block).toContain('Décision en attente du litige')
    expect(block).toContain('Un signalement est en cours : la décision sur cette vidéo attend celle de l\'administrateur.')
    for (const id of ['ugc-review-validate', 'ugc-review-retouche', 'ugc-review-reject', 'ugc-review-note']) {
      expect(wrapper.find(`[data-testid="${id}"]`).exists()).toBe(false)
    }
  })

  it('hors pause : les trois décisions restent proposées', async () => {
    const wrapper = await mountInbox(item({ validation_block: null, review_paused: false, review_due_at: '2026-12-21T04:00:00+00:00' }))

    for (const id of ['ugc-review-validate', 'ugc-review-retouche', 'ugc-review-reject']) {
      expect(wrapper.find(`[data-testid="${id}"]`).exists()).toBe(true)
    }
  })

  it('« SLA : 48 h » seulement si un délai court', async () => {
    const paused = await mountInbox(item())
    expect(paused.text()).not.toContain('48 h')
    paused.unmount()

    const running = await mountInbox(item({ validation_block: null, review_paused: false, review_due_at: '2026-12-21T04:00:00+00:00' }))
    expect(running.text()).toContain('SLA : 48 h')
  })
})
