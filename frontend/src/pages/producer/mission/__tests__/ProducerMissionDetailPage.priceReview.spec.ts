import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { AxiosError, type AxiosResponse } from 'axios'
import { createPinia, setActivePinia } from 'pinia'
import ProducerMissionDetailPage from '../ProducerMissionDetailPage.vue'
import { missionApi } from '@/features/mission/services/missionApi'
import type { Mission, MissionSummary } from '@/features/mission/types'

/** Mission UGC sans preuve de prix retenue par l'admin (#316, maquette P2), vue par son Producteur. */
const toastSuccessSpy = vi.hoisted(() => vi.fn())
const http = vi.hoisted(() => ({ post: vi.fn() }))
const routeState = vi.hoisted(() => ({
  query: {} as Record<string, unknown>,
  replace: vi.fn().mockResolvedValue(undefined),
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ hash: '', params: { id: 'mission-uuid-under-test' }, query: routeState.query }),
  useRouter: () => ({ push: vi.fn(), replace: routeState.replace }),
  RouterLink: defineComponent({ props: { to: { type: [String, Object], required: true } }, setup: (_, { slots }) => () => h('a', slots.default?.()) }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ error: vi.fn(), success: toastSuccessSpy, warning: vi.fn(), info: vi.fn(), clear: vi.fn(), toast: {} }),
}))

vi.mock('@/services/apiClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/apiClient')>()),
  default: http,
  getCsrfCookie: vi.fn().mockResolvedValue(undefined),
}))

vi.mock('@/features/candidature/components', () => ({
  ProducerCandidaturesSection: defineComponent({
    name: 'ProducerCandidaturesSectionStub',
    props: { missionId: { type: String, required: true } },
    setup: () => () => h('div', { 'data-testid': 'candidatures-section-stub' }),
  }),
}))

vi.mock('@/features/mission/composables/useMissionPayment', () => ({
  useMissionPayment: () => ({ startPolling: vi.fn(), stopPolling: vi.fn() }),
}))

vi.mock('@/features/mission/services/missionApi', () => ({
  missionApi: {
    getMission: vi.fn(),
    getPaymentStatus: vi.fn(),
    getCommissionStatus: vi.fn(),
    confirmSelection: vi.fn(),
    cancelSelection: vi.fn(),
  },
}))

function summary(step: MissionSummary['step']): MissionSummary {
  return {
    step,
    candidatures: { pending: 0, accepted: 0, confirmed: 0, in_progress: 0, completed: 0, rejected: 0, cancelled: 0, expired: 0 },
    selection: { faces_wanted: 3, faces_selected: 0, faces_confirmed: 0, freed_places: 0 },
    payment: { status: null, expires_at: null, paid_at: null, montant_total_producteur: null },
    attendance: null,
    ugc_deliverables: null,
    ugc_shipments_to_send: 0,
    completion_blocker: null,
    faces_to_rate: 0,
    all_places_refunded: false,
    can_edit: false,
  }
}

function ugcMission(overrides: Partial<Mission> = {}): Mission {
  return {
    id: 'mission-uuid-under-test',
    titre: 'Unboxing du coffret Karité',
    description: 'Nous cherchons des Faces pour un unboxing et un avis.',
    profil_recherche: 'Faces lifestyle',
    budget: 0,
    date_limite_candidature: '2027-01-15',
    date_tournage: null,
    nombre_faces_voulu: 3,
    type_mission: 'ugc',
    type_mission_label: 'UGC',
    genre_voulu: 'femme',
    genre_voulu_label: 'Femme',
    lieu: null,
    status: 'pending_payment',
    status_label: 'En attente de paiement',
    display_status: 'commission_due',
    display_status_label: 'Commission à régler',
    is_accepting_candidatures: false,
    type_compensation: 'product',
    nom_produit: 'Coffret Karité',
    valeur_produit: 35000,
    commission_ugc: 2500,
    can_delete: true,
    price_proof_required: true,
    price_proofs: [],
    price_review_status: 'pending',
    price_review_note: null,
    summary: summary('commission'),
    created_at: '2026-12-18T10:00:00Z',
    updated_at: '2026-12-18T10:00:00Z',
    ...overrides,
  } as unknown as Mission
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  routeState.query = {}
  vi.mocked(missionApi.getPaymentStatus).mockResolvedValue({ data: { has_payment: false, is_trackable: false, mission_status: 'pending_payment' } } as never)
})

describe('ProducerMissionDetailPage : mission retenue par l’admin (#316)', () => {
  it('en attente : ni commission ni tunnel, l’état et les actions de la maquette', async () => {
    routeState.query = { pay: 'mission-uuid-under-test' }
    vi.mocked(missionApi.getMission).mockResolvedValue({ data: ugcMission(), message: 'ok' })

    const wrapper = mount(ProducerMissionDetailPage)
    await flushPromises()

    expect(wrapper.get('[data-testid="mission-status-pill"]').text()).toBe('À vérifier par l’admin')
    const notice = wrapper.get('[data-testid="mission-price-review"]')
    expect(notice.text()).toContain('Les Faces ne voient votre mission qu’après.')
    expect(notice.find('[data-testid="price-review-add-proof"]').exists()).toBe(true)
    expect(notice.get('[data-testid="price-review-cancel"]').text()).toBe('Annuler la demande')
    expect(wrapper.find('[data-action="pay-commission"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="mission-payment-pending-banner"]').exists()).toBe(false)
    // ?pay n'ouvre pas le tunnel de commission tant que l'admin n'a pas validé.
    expect(wrapper.findComponent({ name: 'UgcPaymentOverlay' }).props('modelValue')).toBe(false)
  })

  it('refusée, ouverte depuis la liste avec « Corriger et renvoyer » : fenêtre remplie, envoi vers la mission', async () => {
    routeState.query = { price_review: 'resubmit' }
    const refused = ugcMission({
      status: 'draft',
      type_compensation: 'hybrid',
      price_review_status: 'refused',
      price_review_note: 'La valeur ne correspond pas aux tarifs publiés.',
      summary: summary('draft'),
    } as Partial<Mission>)
    vi.mocked(missionApi.getMission).mockResolvedValueOnce({ data: refused, message: 'ok' })

    const wrapper = mount(ProducerMissionDetailPage)
    await flushPromises()

    expect(wrapper.get('[data-testid="mission-status-pill"]').text()).toBe('Refusée')
    expect(wrapper.get('[data-testid="price-review-note"]').text()).toContain('La valeur ne correspond pas aux tarifs publiés.')
    expect(routeState.replace).toHaveBeenCalledWith({ query: {} })
    const value = document.body.querySelector<HTMLInputElement>('[data-testid="price-review-value"]')!
    expect(value.value).toBe('35000')

    value.value = '30000'
    value.dispatchEvent(new Event('input'))
    http.post.mockResolvedValue({ data: { data: ugcMission({ status: 'published', price_review_status: null } as Partial<Mission>) } })
    vi.mocked(missionApi.getMission).mockResolvedValueOnce({
      data: ugcMission({ status: 'published', type_compensation: 'hybrid', price_review_status: null, summary: summary('recruiting') } as Partial<Mission>),
      message: 'ok',
    })
    document.body.querySelector<HTMLButtonElement>('[data-testid="price-review-submit"]')!.click()
    await flushPromises()

    expect(http.post).toHaveBeenCalledTimes(1)
    const [url, body] = http.post.mock.calls[0]!
    expect(url).toBe('/producer/missions/mission-uuid-under-test/price-review/resubmit')
    expect((body as FormData).get('valeur_produit')).toBe('30000')
    expect(toastSuccessSpy).toHaveBeenCalledWith('Mission renvoyée.')
    expect(wrapper.find('[data-testid="mission-price-review"]').exists()).toBe(false)
  })

  it('renvoi refusé par le serveur (#318, nouveaux UGC bloqués) : la fenêtre reste ouverte et affiche le refus', async () => {
    routeState.query = { price_review: 'resubmit' }
    const refused = ugcMission({
      status: 'draft',
      type_compensation: 'hybrid',
      price_review_status: 'refused',
      price_review_note: 'La valeur ne correspond pas aux tarifs publiés.',
      summary: summary('draft'),
    } as Partial<Mission>)
    vi.mocked(missionApi.getMission).mockResolvedValue({ data: refused, message: 'ok' })
    const refusal = 'Vous ne pouvez plus proposer d\u2019UGC tant que le complément de commission de 4 000 F CFA n\u2019est pas payé. Vos deals en cours continuent normalement.'
    http.post.mockRejectedValue(
      new AxiosError('Request failed with status code 422', 'ERR_BAD_REQUEST', undefined, undefined, {
        status: 422,
        data: {
          error: { code: 'UGC_CREATION_BLOCKED', message: 'Les données fournies ne sont pas valides', details: { ugc: [refusal] } },
          errors: { ugc: [refusal] },
          message: 'Les données fournies ne sont pas valides',
        },
      } as AxiosResponse),
    )

    const wrapper = mount(ProducerMissionDetailPage)
    await flushPromises()
    document.body.querySelector<HTMLButtonElement>('[data-testid="price-review-submit"]')!.click()
    await flushPromises()

    expect(http.post).toHaveBeenCalledTimes(1)
    expect(document.body.querySelector('[data-testid="price-review-resubmit-dialog"]')).not.toBeNull()
    expect(document.body.querySelector('[data-testid="price-review-failure"]')?.textContent).toContain(refusal)
    expect(toastSuccessSpy).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="mission-status-pill"]').text()).toBe('Refusée')
    wrapper.unmount()
  })

  it('renvoi refusé pour la description : l’erreur est sous le champ, pas en bas de la fenêtre', async () => {
    routeState.query = { price_review: 'resubmit' }
    vi.mocked(missionApi.getMission).mockResolvedValue({ data: ugcMission({ price_review_status: 'refused' } as Partial<Mission>), message: 'ok' })
    http.post.mockRejectedValue(
      new AxiosError('Request failed with status code 422', 'ERR_BAD_REQUEST', undefined, undefined, {
        status: 422,
        data: { errors: { description: ['La description est obligatoire.'] }, message: 'La description est obligatoire.' },
      } as AxiosResponse),
    )

    const wrapper = mount(ProducerMissionDetailPage)
    await flushPromises()
    document.body.querySelector<HTMLButtonElement>('[data-testid="price-review-submit"]')!.click()
    await flushPromises()

    expect(document.body.querySelector('#price-review-description-error')?.textContent).toContain('La description est obligatoire.')
    expect(document.body.querySelector('[data-testid="price-review-failure"]')).toBeNull()
    wrapper.unmount()
  })

  it('mission prestation : la description de la prestation se corrige, et son refus est sous son champ', async () => {
    routeState.query = { price_review: 'resubmit' }
    vi.mocked(missionApi.getMission).mockResolvedValue({
      data: ugcMission({ price_review_status: 'refused', ugc_nature: 'prestation', prestation_description: 'Soin complet.' } as Partial<Mission>),
      message: 'ok',
    })
    const refusal = 'Pour votre sécurité, ne partagez pas de coordonnées.'
    http.post.mockRejectedValue(
      new AxiosError('Request failed with status code 422', 'ERR_BAD_REQUEST', undefined, undefined, {
        status: 422,
        data: { errors: { prestation_description: [refusal] }, message: refusal },
      } as AxiosResponse),
    )

    const wrapper = mount(ProducerMissionDetailPage)
    await flushPromises()
    const field = document.body.querySelector<HTMLTextAreaElement>('#price-review-prestation-description')!
    expect(field.value).toBe('Soin complet.')
    field.value = 'Soin, 01 97 00 00 01'
    field.dispatchEvent(new Event('input'))
    document.body.querySelector<HTMLButtonElement>('[data-testid="price-review-submit"]')!.click()
    await flushPromises()

    const body = http.post.mock.calls[0]![1] as FormData
    expect(body.get('prestation_description')).toBe('Soin, 01 97 00 00 01')
    expect(body.has('description')).toBe(false)
    expect(document.body.querySelector('#price-review-prestation-description-error')?.textContent).toContain(refusal)
    expect(document.body.querySelector('[data-testid="price-review-failure"]')).toBeNull()
    wrapper.unmount()
  })

  it.each(['pending', 'refused'] as const)('clôturée pendant la vérification (%s) : ni bloc, ni action, ni fenêtre de renvoi', async (review) => {
    routeState.query = { price_review: 'resubmit' }
    vi.mocked(missionApi.getMission).mockResolvedValue({
      data: ugcMission({ status: 'closed', status_label: 'Clôturée', display_status: 'closed', display_status_label: 'Clôturée', can_reopen: false, price_review_status: review, summary: summary('closed') } as Partial<Mission>),
      message: 'ok',
    })
    const wrapper = mount(ProducerMissionDetailPage)
    await flushPromises()

    expect(wrapper.get('[data-testid="mission-status-pill"]').text()).toBe('Clôturée')
    expect(wrapper.find('[data-testid="mission-price-review"]').exists()).toBe(false)
    expect(document.body.querySelector('[data-testid="price-review-resubmit-dialog"]')).toBeNull()
    expect(wrapper.text()).toContain('Mission clôturée avant sa publication')
    wrapper.unmount()
  })
})
