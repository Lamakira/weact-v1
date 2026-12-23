import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { ref } from 'vue'
import FaceMissionDetailPage from '../FaceMissionDetailPage.vue'
import type { Mission, MissionCandidature } from '@/features/mission/types'
import type { Shipment } from '@/components/ugc'
import apiClient from '@/services/apiClient'

/**
 * Litiges d'une place de mission prestation, côté Face (#340, maquette R2) : elle signale une prestation non
 * assurée, ou lit la fausse confirmation signalée par le Producteur. Période du 11 janvier au 9 février 2027.
 */
const { toast } = vi.hoisted(() => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))
vi.mock('@/features/auth/services/authApi', async (original) => ({
  ...(await original<typeof import('@/features/auth/services/authApi')>()),
  authApi: { resendVerificationEmail: vi.fn() },
}))
vi.mock('@/services/apiClient', async (original) => ({
  ...(await original<typeof import('@/services/apiClient')>()),
  default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  getCsrfCookie: vi.fn(),
}))
vi.mock('@/features/notification/components/PushMomentCard.vue', () => ({ default: { template: '<i />' } }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: 'm-1' }, hash: '', fullPath: '/face/missions/m-1' }),
  useRouter: () => ({ push: vi.fn(), back: vi.fn(), replace: vi.fn() }),
  RouterLink: { props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('@/features/face/composables/useSubscriptionStatus', () => ({
  useSubscriptionStatus: () => ({ data: ref(null), tier: ref('pro'), fetchStatus: vi.fn() }),
}))

const mission = ref<Mission | null>(null)
const candidature = ref<MissionCandidature | null>(null)
const fetchMission = vi.fn()
vi.mock('@/features/mission/composables', () => ({
  useMissionDetail: () => ({
    mission, candidature, isLoading: ref(false), error: ref(null), notFound: ref(false), ugcPaywall: ref(false),
    ugcPaywallMessage: ref(null), ugcSuspended: ref(false), fetchMission,
    setCandidature: (value: MissionCandidature) => { candidature.value = value },
  }),
}))

const PRODUCT_WORDS = /expédi|colis|Produit|réception|Unboxing|transporteur/i

function makeMission(overrides: Partial<Mission> = {}): Mission {
  return {
    id: 'm-1',
    titre: 'Soin visage offert contre 2 vidéos',
    description: 'Venez vivre le soin et filmez votre passage.',
    date_tournage: null,
    budget: 0,
    type_mission: 'ugc',
    type_compensation: 'product',
    nom_produit: 'Soin visage éclat 60 min',
    valeur_produit: 60000,
    nombre_videos: 2,
    montant_remuneration: null,
    genre_voulu: 'tous',
    genre_voulu_label: 'Homme et Femme',
    lieu: 'Cotonou, Haie Vive',
    status: 'published',
    ugc_nature: 'prestation',
    prestation_location: 'on_site',
    prestation_location_label: 'Sur place',
    validity_starts_on: '2027-01-11',
    validity_ends_on: '2027-02-09',
    producer: {
      id: 'p-1', slug: 'spa', type: 'agency', agency_name: 'Spa Lumière', display_name: 'Spa Lumière',
      profile_photo_url: null, thumbnail_url: null, average_rating: null, ratings_count: 0,
    },
    ...overrides,
  } as unknown as Mission
}

function makeCandidature(overrides: Partial<MissionCandidature> = {}): MissionCandidature {
  return {
    id: 'c-1',
    mission_id: 'm-1',
    face_id: 'f-1',
    status: 'accepted',
    status_label: 'Acceptée',
    reconfirm_deadline: '2027-01-07T08:40:00Z',
    conversation_id: 'conv-1',
    message_motivation: null,
    created_at: '2027-01-02T00:00:00Z',
    updated_at: '2027-01-02T00:00:00Z',
    renounce: { until: '2027-02-02', without_penalty: true },
    ...overrides,
  }
}

const waitingShipment = {
  id: 's-1', transporteur: null, numero_suivi: null, note_envoi: null, tunnel_status: 'awaiting_visit',
  tunnel_status_label: 'En attente de passage', shipped_at: null, recu_le: null, unboxing_deadline_at: null,
  avis_deadline_at: null, destinataire: null, created_at: '2027-01-05T10:00:00Z',
} as unknown as Shipment

const waiting = (overrides: Partial<MissionCandidature> = {}): MissionCandidature => makeCandidature({
  status: 'confirmed',
  status_label: 'Confirmée',
  reconfirm_deadline: null,
  shipment: waitingShipment,
  prestation_address: 'Rue 12.104, Haie Vive, Cotonou',
  ...overrides,
})

function mountPage() {
  return mount(FaceMissionDetailPage, {
    attachTo: document.body,
    global: {
      plugins: [createTestingPinia({
        initialState: {
          auth: { user: { id: 1, email: 'a@test.com', email_verified: true, userable_type: 'Face', userable: { sexe: 'femme' } }, token: 't' },
        },
        stubActions: false,
      })],
      stubs: { RatingDisplay: true, ApplyToMissionModal: true, RouterLink: { template: '<a><slot /></a>', props: ['to'] } },
    },
  })
}

type Wrapper = ReturnType<typeof mountPage>
const plain = (text: string): string => text.replace(/[\u00a0\u202f]/g, ' ').replace(/\s+/g, ' ')
/** Texte lu à l'écran : deux blocs voisins ne se collent pas. */
function textOf(wrapper: Wrapper, id: string): string {
  const walker = document.createTreeWalker(wrapper.get(`[data-testid="${id}"]`).element, NodeFilter.SHOW_TEXT)
  const parts: string[] = []
  while (walker.nextNode()) parts.push(plain(walker.currentNode.textContent ?? '').trim())
  return parts.filter(Boolean).join(' ')
}
const has = (wrapper: Wrapper, id: string): boolean => wrapper.find(`[data-testid="${id}"]`).exists()

const visitedShipment = {
  ...waitingShipment, tunnel_status: 'received', tunnel_status_label: 'Passage confirmé',
  recu_le: '2027-01-14T10:20:00Z', unboxing_deadline_at: '2027-01-17T10:20:00Z',
} as unknown as Shipment

let wrapper: Wrapper
const open = (): Wrapper => (wrapper = mountPage())

type Json = Record<string, unknown>
const DEADLINE = '2027-02-11T23:00:00+00:00'
const right = (allowed: boolean, blocked_reason: string | null = null) => ({ allowed, deadline_at: DEADLINE, blocked_reason })
const context = (overrides: Json = {}) => ({
  contest: null,
  report: { allowed: false, available_at: null, blocked_reason: 'no_product' },
  damage: { allowed: false, deadline_at: null, blocked_reason: 'no_product' },
  false_visit: null,
  not_provided: right(true),
  disputes: [],
  is_suspended: false,
  ...overrides,
})
const disputeOf = (overrides: Json = {}) => ({
  id: 'd-1', type: 'prestation_not_provided', type_label: 'Prestation non assurée', status: 'open', status_label: 'Litige ouvert',
  opened_by: 'face', is_author: true, reason: 'producer_unreachable',
  reason_label: 'Le Producteur ne répond plus pour fixer un créneau', message: 'Trois créneaux proposés, sans réponse.',
  opened_at: '2027-01-14T10:00:00+00:00', withdrawn_at: null, resolved_at: null, outcome: null, admin_note: null,
  amounts: null, place: null, withdrawal_closes_booking: false, ...overrides,
})
const reported = (overrides: Json = {}) => context({ not_provided: right(false, 'already_used'), disputes: [disputeOf(overrides)] })
const place = (dispute: Json, overrides: Partial<MissionCandidature> = {}) =>
  waiting({ ugc_dispute: dispute as unknown as MissionCandidature['ugc_dispute'], ...overrides })
const body = (): string => plain(document.body.textContent ?? '')
const press = (id: string): void => (document.querySelector(`[data-testid="${id}"]`) as HTMLButtonElement).click()

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2027-01-14T10:00:00Z'))
  vi.clearAllMocks()
  mission.value = makeMission()
  candidature.value = waiting()
})
afterEach(() => {
  wrapper.unmount()
  vi.useRealTimers()
})

describe('signaler une prestation non assurée (R2)', () => {
  it('le formulaire part vers la candidature, puis le litige passe en tête', async () => {
    candidature.value = place(context())
    vi.mocked(apiClient.post).mockResolvedValue({ data: { data: reported(), message: 'Votre signalement est envoyé.' } })
    open()

    expect(textOf(wrapper, 'prestation-waiting-card')).toContain('Signaler une prestation non assurée')
    await wrapper.get('[data-testid="ugc-not-provided-btn"]').trigger('click')
    const form = plain(document.querySelector('[data-testid="ugc-not-provided-dialog"]')?.textContent ?? '')
    expect(form).toContain('Soin visage éclat 60 min · Spa Lumière')
    expect(form).toContain('Que s’est-il passé ?')
    expect(form).toContain('Seul l\'administrateur lit ce message ; Spa Lumière verra le motif.')
    expect(form).toContain('Un administrateur vérifie avec vous et Spa Lumière, puis tranche.')
    expect(form).toContain('Possible jusqu\'au 11 février')

    press('ugc-dispute-form-reason-producer_unreachable')
    const message = document.querySelector('[data-testid="ugc-dispute-form-message"]') as HTMLTextAreaElement
    message.value = 'Trois créneaux proposés, sans réponse.'
    message.dispatchEvent(new Event('input'))
    await flushPromises()
    fetchMission.mockClear()
    press('ugc-not-provided-submit')
    await flushPromises()

    expect(apiClient.post).toHaveBeenCalledExactlyOnceWith('/face/candidatures/c-1/disputes/not-provided', {
      reason: 'producer_unreachable', message: 'Trois créneaux proposés, sans réponse.',
    })
    expect(toast.success).toHaveBeenCalledExactlyOnceWith('Votre signalement est envoyé.')
    // Relue : la date de renoncement disparaît avec le litige.
    expect(fetchMission).toHaveBeenCalledExactlyOnceWith('m-1', { silent: true })
    expect(textOf(wrapper, 'ugc-dispute-card')).toContain('Un administrateur examine votre signalement')
    expect(wrapper.get('[data-testid="ugc-dispute-card"]').element.contains(document.activeElement)).toBe(true)
  })

  it('signalement ouvert : le passage ne se confirme plus, sur la page comme dans la barre du téléphone', () => {
    candidature.value = place(reported(), { renounce: undefined })
    open()

    expect(textOf(wrapper, 'hub-pill')).toBe('Prestation non assurée signalée')
    expect(wrapper.get('[data-testid="confirm-visit-btn"]').attributes('disabled')).toBeDefined()
    expect(textOf(wrapper, 'ugc-visit-blocked')).toContain('retirez-le pour confirmer votre passage')
    expect(textOf(wrapper, 'hub-action-mobile')).toBe('Ouvrir le chat')
    expect(has(wrapper, 'ugc-not-provided-btn')).toBe(false)
    expect(wrapper.text()).not.toMatch(PRODUCT_WORDS)
  })

  it('période finie : le signalement reste possible jusqu’à la date de l’API', () => {
    vi.setSystemTime(new Date('2027-02-10T09:00:00Z'))
    candidature.value = place(context())
    open()

    const card = textOf(wrapper, 'prestation-waiting-card')
    expect(card).toContain('Si Spa Lumière n\'a pas assuré la prestation, vous pouvez le signaler jusqu\'au 11 février')
    expect(card).toContain('Sinon, la place sera close et votre accès à l\'UGC suspendu 7 jours.')
    expect(has(wrapper, 'ugc-not-provided-btn')).toBe(true)
    expect(has(wrapper, 'confirm-visit-btn')).toBe(false)
    expect(wrapper.text()).not.toMatch(/booking/i)
  })

  it('48 h après la période : plus rien à signaler, la clôture est annoncée', () => {
    vi.setSystemTime(new Date('2027-02-11T23:00:00Z'))
    candidature.value = place(context({ not_provided: right(false, 'window_expired') }))
    open()

    expect(textOf(wrapper, 'prestation-waiting-card')).toContain('La place va être close et votre accès à l\'UGC suspendu 7 jours.')
    expect(has(wrapper, 'ugc-not-provided-btn')).toBe(false)
  })

  it('retirer après la période : la fenêtre annonce la place close et la suspension', async () => {
    vi.setSystemTime(new Date('2027-02-10T09:00:00Z'))
    candidature.value = place(reported({ withdrawal_closes_booking: true }))
    open()

    expect(textOf(wrapper, 'prestation-waiting-card')).toContain('Votre signalement est ouvert : attendez la décision de l\'administrateur.')
    await wrapper.get('[data-testid="ugc-withdraw-btn"]').trigger('click')
    expect(body()).toContain('si vous retirez votre signalement, la place sera close et votre accès à l\'UGC suspendu 7 jours.')
    expect(body()).not.toMatch(/booking/i)
  })
})

describe('décisions et fausse confirmation, lues par la Face', () => {
  const visited = (dispute: Json, overrides: Partial<MissionCandidature> = {}) =>
    place(dispute, { shipment: visitedShipment, ...overrides })
  const falseVisit = (overrides: Json = {}) => context({
    not_provided: right(false, 'visit_confirmed'),
    disputes: [disputeOf({
      type: 'false_visit_confirmation', type_label: 'Fausse confirmation de passage', opened_by: 'producer', is_author: false,
      reason: 'face_did_not_come', reason_label: 'La Face n’est pas venue', message: undefined, ...overrides,
    })],
  })

  it('fausse confirmation signalée : la vidéo sur place reste à envoyer dans les délais', () => {
    candidature.value = visited(falseVisit())
    open()

    const card = textOf(wrapper, 'ugc-dispute-card')
    expect(card).toContain('Spa Lumière signale une fausse confirmation de passage')
    expect(card).toContain('Vos délais continuent.')
    expect(textOf(wrapper, 'hub-actionbar')).toContain('Envoyez votre vidéo sur place')
    expect(has(wrapper, 'ugc-withdraw-btn')).toBe(false)
    expect(wrapper.text()).not.toMatch(PRODUCT_WORDS)
  })

  it.each([
    ['mission payante', 36000, 'La place est close. Les 36 000 F CFA prévus ne vous seront pas versés.'],
    ['prestation seule', null, 'La place est close. Vous n\'avez plus de vidéo à envoyer.'],
  ])('fausse confirmation tranchée pour le Producteur, %s', (_name, net, text) => {
    candidature.value = visited(
      falseVisit({ status: 'resolved', status_label: 'Tranché', outcome: 'favor_producer', resolved_at: '2027-01-14T11:00:00Z' }),
      { status: 'cancelled', montant_face_recoit: net, shipment: { ...visitedShipment, tunnel_status: 'closed_by_dispute', tunnel_status_label: 'Clos par litige' } },
    )
    open()

    expect(textOf(wrapper, 'ugc-dispute-text')).toBe(text)
    expect(wrapper.text()).not.toMatch(/booking/i)
  })

  it.each([
    [true, 'Votre compte UGC est suspendu.'],
    [false, 'Aucune vidéo n’est attendue pour le moment.'],
  ])('place suspendue, compte suspendu : %s, la page dit ce qu’il en est', (is_suspended, text) => {
    candidature.value = visited(
      context({ not_provided: right(false, 'visit_confirmed'), is_suspended }),
      { shipment: { ...visitedShipment, tunnel_status: 'suspended', tunnel_status_label: 'Suspendu' } as unknown as Shipment },
    )
    open()

    expect(plain(wrapper.text())).toContain('Deal suspendu')
    expect(plain(wrapper.text())).toContain(text)
    expect(wrapper.text()).not.toMatch(/booking/i)
  })

  it('prestation non assurée tranchée pour elle : place close, compte pas suspendu', () => {
    candidature.value = place(
      reported({ status: 'resolved', status_label: 'Tranché', outcome: 'favor_face', resolved_at: '2027-01-14T11:00:00Z' }),
      { status: 'cancelled', shipment: { ...waitingShipment, tunnel_status: 'closed_by_dispute', tunnel_status_label: 'Clos par litige' } as unknown as Shipment },
    )
    open()

    expect(textOf(wrapper, 'ugc-dispute-text')).toBe('La place est close. Vous n\'avez pas de vidéo à envoyer et votre compte n\'est pas suspendu.')
  })
})
