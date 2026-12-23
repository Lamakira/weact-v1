import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { ref } from 'vue'
import FaceMissionDetailPage from '../FaceMissionDetailPage.vue'
import { faceApi } from '@/features/face/services/faceApi'
import type { Mission, MissionCandidature } from '@/features/mission/types'
import { UgcVisitConfirmDialog, type Shipment } from '@/components/ugc'

/**
 * La Face confirme son passage sur une place de mission, puis envoie ses vidéos (#336, maquettes R1 et F3).
 * Période du 11 janvier au 9 février 2027.
 */
const { toast } = vi.hoisted(() => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))
vi.mock('@/features/auth/services/authApi', async (original) => ({
  ...(await original<typeof import('@/features/auth/services/authApi')>()),
  authApi: { resendVerificationEmail: vi.fn() },
}))
vi.mock('@/features/face/services/faceApi', () => ({ faceApi: { confirmVisit: vi.fn(), uploadDeliverable: vi.fn() } }))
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

const refusal = (code: string, message: string) => Object.assign(new Error(message), {
  isAxiosError: true, response: { status: 422, data: { error: { code, message } } },
})

let wrapper: Wrapper
const open = (): Wrapper => (wrapper = mountPage())
const dialog = () => wrapper.findComponent(UgcVisitConfirmDialog)
const photos = [new File(['x'], 'cabine.jpg', { type: 'image/jpeg' })]

async function submitVisit(valueAnswer: 'yes' | 'no' | null = null): Promise<void> {
  await wrapper.get('[data-testid="confirm-visit-btn"]').trigger('click')
  dialog().vm.$emit('submit', { photos, valueAnswer })
  await flushPromises()
}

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

describe('confirmer son passage (F3, R1)', () => {
  it('pendant la période : le bouton est dans la carte et dans la barre du téléphone', async () => {
    open()

    expect(textOf(wrapper, 'prestation-waiting-card')).toContain('3 jours pour envoyer la vidéo sur place')
    expect(wrapper.get('[data-testid="confirm-visit-btn"]').attributes('disabled')).toBeUndefined()
    expect(textOf(wrapper, 'hub-action-desktop')).toContain('Ouvrir le chat')
    expect(textOf(wrapper, 'hub-action-mobile')).toBe('Confirmer mon passage')

    await wrapper.get('[data-testid="hub-action-mobile"]').trigger('click')
    expect(dialog().props()).toMatchObject({
      isOpen: true, subtitle: 'Soin visage éclat 60 min · Spa Lumière', producerName: 'Spa Lumière',
      declaredValue: 60000, asksValue: false,
    })
  })

  it('mission à preuve de prix : la question de valeur est posée', () => {
    mission.value = makeMission({ price_proof_required: true })
    open()

    expect(dialog().props('asksValue')).toBe(true)
  })

  it('avant le premier jour : le bouton est grisé et dit quand il s’ouvre', () => {
    vi.setSystemTime(new Date('2027-01-10T22:59:00Z'))
    open()

    expect(wrapper.get('[data-testid="confirm-visit-btn"]').attributes('disabled')).toBeDefined()
    expect(textOf(wrapper, 'ugc-visit-phase')).toBe('Vous pourrez confirmer votre passage à partir du 11 janvier.')
    expect(textOf(wrapper, 'hub-action-mobile')).toBe('Ouvrir le chat')
  })

  it('période finie : plus de bouton, et rien qui parle d’un booking', () => {
    vi.setSystemTime(new Date('2027-02-09T23:00:00Z'))
    open()

    expect(has(wrapper, 'confirm-visit-btn')).toBe(false)
    expect(textOf(wrapper, 'hub-action-mobile')).toBe('Ouvrir le chat')
    expect(wrapper.text()).not.toMatch(/booking/i)
  })

  it('passage confirmé : le suivi demande la vidéo sur place et reçoit le focus', async () => {
    vi.mocked(faceApi.confirmVisit).mockResolvedValue({ data: visitedShipment } as never)
    open()
    await submitVisit('yes')

    expect(faceApi.confirmVisit).toHaveBeenCalledExactlyOnceWith('s-1', photos, 'yes')
    expect(plain(toast.success.mock.calls[0]?.[0] as string)).toBe('Passage confirmé. Vous avez 3 jours pour envoyer la vidéo sur place.')
    expect(dialog().props('isOpen')).toBe(false)
    expect(has(wrapper, 'prestation-waiting-card')).toBe(false)

    const tracking = wrapper.get('[data-testid="ugc-face-tracking-card"]')
    expect(tracking.element.contains(document.activeElement)).toBe(true)
    expect(textOf(wrapper, 'ugc-face-tracking-card')).toContain('Suivi de la prestation')
    expect(textOf(wrapper, 'ugc-face-tracking-card')).toContain('Passage confirmé le')
    expect(textOf(wrapper, 'hub-actionbar')).toContain('Envoyez votre vidéo sur place')
    expect(wrapper.text()).not.toMatch(PRODUCT_WORDS)
  })

  it('refus du serveur : la fenêtre reste ouverte avec la raison', async () => {
    vi.mocked(faceApi.confirmVisit).mockRejectedValue(refusal('VISIT_TOO_LATE', 'La période de validité est terminée.'))
    open()
    fetchMission.mockClear()
    await submitVisit()

    expect(dialog().props()).toMatchObject({ isOpen: true, failure: 'La période de validité est terminée.' })
    expect(fetchMission).not.toHaveBeenCalled()
  })

  it.each(['ALREADY_VISITED', 'INVALID_STATUS'])('%s : la page est relue', async (code) => {
    vi.mocked(faceApi.confirmVisit).mockRejectedValue(refusal(code, 'Votre passage est déjà confirmé.'))
    open()
    fetchMission.mockClear()
    await submitVisit()

    expect(dialog().props('isOpen')).toBe(false)
    expect(toast.info).toHaveBeenCalledExactlyOnceWith('Votre passage est déjà confirmé.')
    expect(fetchMission).toHaveBeenCalledExactlyOnceWith('m-1', { silent: true })
  })
})

it('vidéo envoyée : le message parle de la vidéo sur place', async () => {
  vi.mocked(faceApi.uploadDeliverable).mockResolvedValue({ data: { id: 'd-1', kind: 'unboxing' } } as never)
  candidature.value = waiting({ shipment: visitedShipment })
  open()
  wrapper.findComponent({ name: 'UgcFaceTrackingCard' }).vm.$emit('upload', new File(['x'], 'v.mp4', { type: 'video/mp4' }))
  await flushPromises()

  expect(plain(toast.success.mock.calls[0]?.[0] as string)).toBe('Vidéo sur place déposée : en attente de validation')
})
