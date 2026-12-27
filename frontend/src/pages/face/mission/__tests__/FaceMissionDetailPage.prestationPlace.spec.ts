import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { ref } from 'vue'
import FaceMissionDetailPage from '../FaceMissionDetailPage.vue'
import { candidatureApi } from '@/features/candidature/services/candidatureApi'
import type { Mission, MissionCandidature } from '@/features/mission/types'
import type { Shipment } from '@/components/ugc'

/**
 * Place d'une mission prestation vue par la Face (#335, maquettes F2 et F3) : avant de confirmer, puis en
 * attente de passage. Période du 11 janvier au 9 février 2027, dernier jour pour renoncer le 2 février.
 */
const { toast, fetchMission } = vi.hoisted(() => ({
  fetchMission: vi.fn(),
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))
vi.mock('@/features/auth/services/authApi', () => ({ authApi: { resendVerificationEmail: vi.fn() } }))
vi.mock('@/features/candidature/services/candidatureApi', () => ({ candidatureApi: { reconfirmCandidature: vi.fn(), renouncePlace: vi.fn() } }))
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
vi.mock('@/features/mission/composables', () => ({
  useMissionDetail: () => ({
    mission, candidature, isLoading: ref(false), error: ref(null), notFound: ref(false), ugcPaywall: ref(false),
    ugcPaywallMessage: ref(null), ugcSuspended: ref(false), fetchMission, setCandidature: vi.fn(),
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

function mountPage(attachTo?: Element) {
  return mount(FaceMissionDetailPage, {
    attachTo,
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

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2027-01-05T10:00:00Z'))
  vi.clearAllMocks()
  mission.value = makeMission()
  candidature.value = makeCandidature()
})
afterEach(() => vi.useRealTimers())

describe('Face retenue sur une mission prestation (F2)', () => {
  it('lit le lieu, la période, la valeur et la date de renoncement avant de confirmer', () => {
    const wrapper = mountPage()
    const card = textOf(wrapper, 'prestation-confirm-card')

    expect(card).toContain('Votre candidature est acceptée')
    expect(card).toContain('Sans réponse avant l’échéance, la place est proposée à une autre Face.')
    expect(textOf(wrapper, 'prestation-confirm-deadline')).toBe('Avant le 7 janvier à 09:40')
    expect(textOf(wrapper, 'prestation-place')).toBe('Sur place · Cotonou, Haie Vive')
    expect(textOf(wrapper, 'prestation-place-period')).toBe('Du 11 janvier au 9 février 2027')
    expect(card).toContain('60 000 F CFA')
    expect(textOf(wrapper, 'prestation-renounce-until')).toBe(
      'Vous pouvez renoncer sans sanction jusqu’au 2 février. Après cette date, ne pas venir est une absence : votre accès aux missions UGC est suspendu 7 jours.',
    )
    expect(has(wrapper, 'prestation-renounce-late')).toBe(false)
    expect(textOf(wrapper, 'hub-pill')).toBe('À reconfirmer')
  })

  it('ne parle ni d’un produit ni d’un colis, et dit une seule fois ce qui suit', () => {
    const wrapper = mountPage()

    expect(wrapper.text()).not.toMatch(PRODUCT_WORDS)
    expect(textOf(wrapper, 'hub-money')).toBe('Prestation offerte : Soin visage éclat 60 min')
    expect(has(wrapper, 'hub-next')).toBe(false)
  })

  it('après la date de renoncement : l’avertissement est là avant la confirmation', () => {
    vi.setSystemTime(new Date('2027-02-03T10:00:00Z'))
    candidature.value = makeCandidature({
      reconfirm_deadline: '2027-02-05T08:40:00Z',
      renounce: { until: '2027-02-02', without_penalty: false },
    })
    const wrapper = mountPage()

    expect(textOf(wrapper, 'prestation-confirm-card')).toContain('Il vous reste peu de temps : la période se termine le 9 février.')
    expect(textOf(wrapper, 'prestation-renounce-late')).toBe(
      'Plus de renoncement sans sanction La date pour renoncer sans sanction était le 2 février. Si vous confirmez et ne venez pas avant le 9 février, votre accès aux missions UGC est suspendu 7 jours.',
    )
    expect(has(wrapper, 'prestation-renounce-until')).toBe(false)
    expect(textOf(wrapper, 'hub-action-desktop')).toContain('Confirmer ma place')
  })

  it('période finie : plus de confirmation proposée', () => {
    vi.setSystemTime(new Date('2027-02-09T23:00:00Z')) // minuit au Bénin, le 10
    const wrapper = mountPage()

    expect(has(wrapper, 'prestation-confirm-card')).toBe(false)
    expect(textOf(wrapper, 'hub-next-headline')).toBe('La période de validité est terminée')
    expect(textOf(wrapper, 'hub-action-desktop')).toBe('Voir d’autres missions')
  })

  it('à domicile : aucune adresse exacte n’est annoncée', () => {
    mission.value = makeMission({ prestation_location: 'at_face_home', prestation_location_label: 'À domicile', lieu: null as never })
    const card = textOf(mountPage(), 'prestation-confirm-card')

    expect(card).toContain('Lieu À domicile')
    expect(card).not.toContain('adresse exacte')
  })

  it('confirmer : le message du serveur, sans envoi de produit', async () => {
    vi.mocked(candidatureApi.reconfirmCandidature).mockResolvedValue({
      data: {}, message: 'Place confirmée. Fixez votre créneau dans la conversation.',
    } as never)
    const wrapper = mountPage()

    await wrapper.get('[data-testid="hub-action-desktop"]').trigger('click')
    await flushPromises()

    expect(candidatureApi.reconfirmCandidature).toHaveBeenCalledWith('c-1', undefined)
    expect(toast.success).toHaveBeenCalledExactlyOnceWith('Place confirmée. Fixez votre créneau dans la conversation.')
  })

  it('confirmer échoue sans message : la phrase parle de la place', async () => {
    vi.mocked(candidatureApi.reconfirmCandidature).mockRejectedValue(new Error(''))
    const wrapper = mountPage()

    await wrapper.get('[data-testid="hub-action-desktop"]').trigger('click')
    await flushPromises()

    expect(String(toast.error.mock.calls[0]?.[0])).not.toMatch(/reconfirm/i)
  })

  it('contrat à signer : la fenêtre parle de la prestation et du passage', async () => {
    mission.value = makeMission({
      image_terms: {
        finalite: 'Vidéos de présentation de la prestation (UGC)', supports: [], duree_annees: 1,
        territoire: { value: 'benin', label: 'Bénin' }, producer_signed_at: '2027-01-02T00:00:00Z', producer_signed_name: 'Spa',
      },
    } as never)
    const wrapper = mountPage()
    expect(plain(wrapper.get('[data-testid="mission-image-terms-note"]').text())).toContain('pour confirmer votre place.')
    expect(wrapper.text()).not.toContain('votre participation')
    await wrapper.get('[data-testid="hub-action-desktop"]').trigger('click')
    await flushPromises()

    const dialog = plain(document.querySelector('[data-testid="image-contract-dialog"]')?.textContent ?? '')
    expect(dialog).toContain('Prestation offerte : Soin visage éclat 60 min (valeur 60 000 F CFA)')
    expect(dialog).toContain("Pas d'exploitation de votre image avant la confirmation de votre passage.")
    wrapper.unmount()
  })

  it('Face mineure : sans le code du parent, c’est la place qui ne se confirme pas', () => {
    mission.value = makeMission({
      image_terms: {
        finalite: 'Vidéos de présentation de la prestation (UGC)', supports: [], duree_annees: 1, requires_guardian: true,
        territoire: { value: 'benin', label: 'Bénin' }, producer_signed_at: '2027-01-02T00:00:00Z', producer_signed_name: 'Spa',
      },
    } as never)

    expect(plain(mountPage().text())).toContain('Sans ce code, votre place ne peut pas être confirmée.')
  })
})

describe('place prestation en attente de passage (F3)', () => {
  beforeEach(() => {
    candidature.value = waiting()
  })

  it('l’adresse exacte, la période et la date de renoncement ; le passage s’ouvre le premier jour, renoncer est possible', () => {
    const wrapper = mountPage()
    const card = wrapper.get('[data-testid="prestation-waiting-card"]')

    expect(textOf(wrapper, 'hub-pill')).toBe('En attente de passage')
    expect(textOf(wrapper, 'prestation-waiting-card')).toBe(
      'Confirmez votre passage sur place Fixez votre créneau avec Spa Lumière dans la conversation, puis venez pendant la période. '
      + 'Avant le 9 février Adresse Rue 12.104, Haie Vive, Cotonou Période de validité Du 11 janvier au 9 février 2027 '
      + 'Valeur 60 000 F CFA Vous pourrez confirmer votre passage à partir du 11 janvier. Confirmer mon passage '
      + 'Vous ne pouvez plus venir ? Renoncez sans sanction jusqu’au 2 février. Renoncer à ma place',
    )
    expect(card.findAll('button').map((button) => [button.text(), button.attributes('disabled') !== undefined])).toEqual([
      ['Confirmer mon passage', true],
      ['Renoncer à ma place', false],
    ])
    expect(has(wrapper, 'ugc-face-tracking-card')).toBe(false)
    expect(textOf(wrapper, 'hub-action-desktop')).toContain('Ouvrir le chat')
    expect(wrapper.text()).not.toMatch(PRODUCT_WORDS)
  })

  it('date de renoncement passée : ce que risque la Face', () => {
    candidature.value = waiting({ renounce: { until: '2027-02-02', without_penalty: false } })
    const wrapper = mountPage()

    expect(has(wrapper, 'prestation-renounce-btn')).toBe(false)
    expect(textOf(wrapper, 'prestation-renounce')).toBe(
      'Vous ne pouvez plus renoncer La date pour renoncer sans sanction était le 2 février. Si vous ne venez pas avant le 9 février, votre accès aux missions UGC est suspendu 7 jours.',
    )
  })

  it('renoncer : la place est fermée et la page relit la mission sans se recharger (#337)', async () => {
    vi.mocked(candidatureApi.renouncePlace).mockResolvedValue({ message: 'Vous avez renoncé à votre place.' })
    const wrapper = mountPage(document.body)
    await wrapper.get('[data-testid="prestation-renounce-btn"]').trigger('click')
    const dialog = document.querySelector('[role="dialog"]')
    expect(plain(dialog?.querySelector('h2')?.textContent ?? '')).toBe('Renoncer à votre place ?')
    expect(plain(dialog?.querySelector('[data-testid="place-dialog-subtitle"]')?.textContent ?? '').trim()).toBe('Soin visage éclat 60 min · Spa Lumière')
    fetchMission.mockClear()
    fetchMission.mockImplementationOnce(async () => {
      candidature.value = waiting({ status: 'cancelled', status_label: 'Annulée', prestation_address: undefined, renounce: undefined })
    })

    dialog?.querySelector<HTMLButtonElement>('[data-testid="place-dialog-confirm"]')?.click()
    await flushPromises()

    expect(candidatureApi.renouncePlace).toHaveBeenCalledExactlyOnceWith('c-1')
    expect(fetchMission).toHaveBeenCalledExactlyOnceWith('m-1', { silent: true })
    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(has(wrapper, 'prestation-waiting-card')).toBe(false)
    expect(textOf(wrapper, 'hub-pill')).toBe('Annulée')
    expect(document.activeElement?.tagName).toBe('H1')
    wrapper.unmount()
  })

  it('période finie : plus rien à fixer ni à quoi renoncer', () => {
    vi.setSystemTime(new Date('2027-02-09T23:00:00Z'))
    const wrapper = mountPage()

    expect(textOf(wrapper, 'prestation-waiting-card')).toContain('La période de validité est terminée')
    expect(has(wrapper, 'prestation-waiting-until')).toBe(false)
    expect(has(wrapper, 'prestation-renounce')).toBe(false)
  })

  it('place libérée : ni carte ni adresse', () => {
    candidature.value = waiting({ status: 'cancelled', status_label: 'Annulée', prestation_address: undefined, renounce: undefined })
    const wrapper = mountPage()

    expect(has(wrapper, 'prestation-waiting-card')).toBe(false)
    expect(textOf(wrapper, 'hub-pill')).toBe('Annulée')
    expect(has(wrapper, 'ugc-face-tracking-card')).toBe(false)
    expect(wrapper.text()).not.toMatch(PRODUCT_WORDS)
  })
})

describe('Place prestation fermée (#330)', () => {
  const closed = (place_closed: MissionCandidature['place_closed'], overrides: Partial<MissionCandidature> = {}) =>
    waiting({ status: 'cancelled', status_label: 'Annulée', prestation_address: undefined, renounce: undefined, place_closed, ...overrides })

  it('dit pourquoi, avec les mots du serveur, et la frise garde l’étape atteinte', () => {
    candidature.value = closed({
      title: 'Votre place est fermée',
      text: 'Vous n\'avez pas confirmé de passage chez Spa Lumière avant le 9 février, fin de la période de validité.',
    })
    const wrapper = mountPage()

    expect(textOf(wrapper, 'hub-pill')).toBe('Place fermée')
    expect(plain(wrapper.text())).toContain('Vous n\'avez pas confirmé de passage chez Spa Lumière avant le 9 février')
    expect(wrapper.text()).not.toContain('Cette candidature n’est plus active')
    expect(wrapper.text()).not.toContain('s’ouvre quand votre place est payée')
    expect(textOf(wrapper, 'hub-steps')).toContain('Passage')
  })

  it('« Producteur vérifié » sans parler d’une dotation, au Brief comme avant de postuler', () => {
    candidature.value = waiting()
    const text = mountPage().text()

    expect(text).toContain('Producteur vérifié')
    expect(text).not.toMatch(/dotation/i)
  })
})

it('période à cheval sur deux ans : les deux années', () => {
  mission.value = makeMission({ validity_starts_on: '2026-12-24' })

  expect(textOf(mountPage(), 'prestation-place-period')).toBe('Du 24 décembre 2026 au 9 février 2027')
})
