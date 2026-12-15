import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import ProducerUgcValidationPage from '../ProducerUgcValidationPage.vue'
import { producerApi } from '@/features/producer/services/producerApi'
import type { Deliverable, DeliverableReviewItem } from '@/components/ugc'

/**
 * Litige UGC (#268) : page entière, API simulée. L'API dit quelle vidéo est bloquée et
 * pourquoi ; la page l'affiche.
 */
vi.mock('@/features/producer/services/producerApi', () => ({
  producerApi: {
    listDeliverablesToReview: vi.fn(),
    validateDeliverable: vi.fn(),
    rejectDeliverable: vi.fn(),
    requestDeliverableRetouche: vi.fn(),
  },
}))

const mockToastError = vi.fn()
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: mockToastError }),
}))

const REASON =
  "Valider cette vidéo verserait 36 000 F CFA à Aïcha. Attendez la décision de l'administrateur, ou retirez votre contestation."

const BLOCK = { reason: 'reception_contested', title: 'Validation en attente du litige', message: REASON }

function makeVideo(overrides: Partial<DeliverableReviewItem> = {}): DeliverableReviewItem {
  return {
    id: 'avis-1',
    kind: 'avis',
    kind_label: 'Avis',
    validation_status: 'in_review',
    validation_status_label: 'En cours de validation',
    review_note: null,
    submitted_at: '2026-06-14T10:00:00+00:00',
    chrono_started_at: '2026-06-13T10:00:00+00:00',
    deadline_at: '2026-06-20T10:00:00+00:00',
    review_due_at: '2026-06-16T10:00:00+00:00',
    duree_seconds: 42,
    owner_type: 'booking',
    owner_id: 'booking-1',
    mission_id: null,
    validation_block: null,
    face_name: 'Aïcha Dossou',
    product_name: 'Coffret karité',
    video_url: 'http://localhost/video?signature=abc',
    thumbnail_url: null,
    ...overrides,
  }
}

function apiReturns(...lists: DeliverableReviewItem[][]): void {
  const list = vi.mocked(producerApi.listDeliverablesToReview)
  lists.forEach((data) => list.mockResolvedValueOnce({ data }))
}

async function mountPage() {
  const page = { template: '<div />' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: page },
      { path: '/producer/bookings/:id', name: 'producer-booking-detail', component: page },
      { path: '/producer/missions/:id', name: 'producer-mission-detail', component: page },
    ],
  })
  const wrapper = mount(ProducerUgcValidationPage, {
    attachTo: document.body,
    global: { plugins: [router], stubs: { ChronoBadge: true } },
  })
  await flushPromises()
  return wrapper
}

const validateButton = '[data-testid="ugc-review-validate"]'
const blockPanel = '[data-testid="ugc-review-validation-block"]'

describe('ProducerUgcValidationPage : réception contestée', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    document.body.innerHTML = ''
  })

  it('explains why the video cannot be validated, and links the reason to the button', async () => {
    apiReturns([makeVideo({ validation_block: BLOCK })])
    const wrapper = await mountPage()

    expect(wrapper.get(blockPanel).text()).toContain('Validation en attente du litige')
    expect(wrapper.get(blockPanel).text()).toContain(REASON)

    const button = wrapper.get(validateButton)
    expect(button.attributes('aria-disabled')).toBe('true')
    const description = document.getElementById(button.attributes('aria-describedby')!)
    expect(description?.textContent).toContain(REASON)

    await button.trigger('click')
    await flushPromises()
    expect(producerApi.validateDeliverable).not.toHaveBeenCalled()
  })

  it('links to the dispute on the booking page', async () => {
    apiReturns([makeVideo({ validation_block: BLOCK })])
    const wrapper = await mountPage()

    const link = wrapper.get(`${blockPanel} a`)
    expect(link.text()).toBe('Voir le litige')
    expect(link.attributes('href')).toBe('/producer/bookings/booking-1#litige-ugc')
  })

  it('links to the dispute of this candidature in the candidatures tab of the mission', async () => {
    apiReturns([
      makeVideo({ owner_type: 'candidature', owner_id: 'cand-1', mission_id: 'mission-1', validation_block: BLOCK }),
    ])
    const wrapper = await mountPage()

    expect(wrapper.get(`${blockPanel} a`).attributes('href')).toBe(
      '/producer/missions/mission-1?tab=candidatures#litige-ugc-cand-1',
    )
  })

  it.each([
    ['ugc-review-retouche', 'requestDeliverableRetouche'],
    ['ugc-review-reject', 'rejectDeliverable'],
  ] as const)('keeps %s available', async (testid, method) => {
    apiReturns([makeVideo({ validation_block: BLOCK })], [])
    vi.mocked(producerApi[method]).mockResolvedValue({ data: { id: 'avis-1' } as Deliverable })
    const wrapper = await mountPage()

    await wrapper.get('#ugc-review-note').setValue('Montrez le coffret fermé.')
    const button = wrapper.get(`[data-testid="${testid}"]`)
    expect(button.attributes('disabled')).toBeUndefined()
    expect(button.attributes('aria-disabled')).toBeUndefined()
    await button.trigger('click')
    await flushPromises()

    expect(producerApi[method]).toHaveBeenCalledWith('avis-1', 'Montrez le coffret fermé.')
  })

  it('does not block a video without dispute', async () => {
    apiReturns([makeVideo()])
    const wrapper = await mountPage()

    expect(wrapper.find(blockPanel).exists()).toBe(false)
    expect(wrapper.get(validateButton).attributes('aria-disabled')).toBeUndefined()
    expect(wrapper.get(validateButton).attributes('aria-describedby')).toBeUndefined()
  })

  it('shows the reason on the same video when the dispute was opened in the meantime', async () => {
    const other = makeVideo({ id: 'avis-0', face_name: 'Bénédicte Koffi' })
    apiReturns([other, makeVideo()], [other, makeVideo({ validation_block: BLOCK })])
    vi.mocked(producerApi.validateDeliverable).mockRejectedValue({
      isAxiosError: true,
      response: {
        status: 422,
        data: {
          error: { code: 'INVALID_STATUS', blocked_reason: 'reception_contested', message: `${BLOCK.title}. ${REASON}` },
        },
      },
    })
    const wrapper = await mountPage()
    await wrapper.findAll('[data-testid="ugc-review-item"]')[1]!.trigger('click')
    await wrapper.get('#ugc-review-note').setValue('Le son est faible.')

    await wrapper.get(validateButton).trigger('click')
    await flushPromises()

    expect(mockToastError).toHaveBeenCalledWith(`${BLOCK.title}. ${REASON}`)
    expect(wrapper.get('[data-testid="ugc-review-detail"]').text()).toContain('Aïcha Dossou')
    expect(wrapper.get(blockPanel).text()).toContain(REASON)
    expect(wrapper.get(validateButton).attributes('aria-disabled')).toBe('true')
    expect((wrapper.get('#ugc-review-note').element as HTMLTextAreaElement).value).toBe('Le son est faible.')
  })

  it('moves to the next video when the refused one is no longer to review', async () => {
    const other = makeVideo({ id: 'avis-0', face_name: 'Bénédicte Koffi' })
    apiReturns([makeVideo(), other], [other])
    vi.mocked(producerApi.validateDeliverable).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { error: { code: 'INVALID_STATUS', message: "Ce livrable n'est plus en attente de validation." } } },
    })
    const wrapper = await mountPage()

    await wrapper.get(validateButton).trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="ugc-review-detail"]').text()).toContain('Bénédicte Koffi')
  })
})
