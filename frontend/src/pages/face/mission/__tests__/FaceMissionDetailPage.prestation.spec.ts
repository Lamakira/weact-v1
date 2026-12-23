import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { ref } from 'vue'
import FaceMissionDetailPage from '../FaceMissionDetailPage.vue'
import type { Mission, MissionCandidature } from '@/features/mission/types'

/** Fiche d'une mission prestation, avant et juste après la candidature (#334, planche F1). */
const plain = (wrapper: { text: () => string }): string => wrapper.text().replace(/\s+/g, ' ')

const mission = ref<Mission | null>(null)
const candidature = ref<MissionCandidature | null>(null)

vi.mock('@/features/agenda/services/agendaApi', () => ({
  agendaApi: { getAgenda: vi.fn().mockResolvedValue({ data: { unavailable_days: [] } }) },
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))
vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: 'mission-1' }, fullPath: '/face/missions/mission-1', hash: '' }),
  useRouter: () => ({ push: vi.fn(), back: vi.fn(), replace: vi.fn() }),
}))
vi.mock('@/features/face/composables/useSubscriptionStatus', () => ({
  useSubscriptionStatus: () => ({ data: ref(null), tier: ref('pro'), fetchStatus: vi.fn() }),
}))
vi.mock('@/features/mission/composables', () => ({
  useMissionDetail: () => ({
    mission,
    candidature,
    isLoading: ref(false),
    error: ref(null),
    notFound: ref(false),
    ugcPaywall: ref(false),
    ugcPaywallMessage: ref(null),
    ugcSuspended: ref(false),
    fetchMission: vi.fn(),
    setCandidature: vi.fn(),
  }),
}))

function makeMission(overrides: Partial<Mission> = {}): Mission {
  return {
    id: 'mission-1',
    titre: 'Soin visage offert contre 2 vidéos',
    description: 'Nous cherchons 3 Faces pour filmer leur soin.',
    profil_recherche: 'Créatrices beauté',
    budget: 0,
    date_limite_candidature: '2027-01-04',
    nombre_faces_voulu: 3,
    type_mission: 'autre',
    type_mission_label: 'UGC',
    type_mission_autre: null,
    type_compensation: 'product',
    type_compensation_label: 'UGC prestation seule',
    ugc_nature: 'prestation',
    nom_produit: 'Soin visage éclat 60 min',
    valeur_produit: 60000,
    nombre_videos: 2,
    montant_remuneration: null,
    prestation_description: 'Nettoyage, gommage, masque et massage du visage.',
    prestation_location: 'on_site',
    prestation_location_label: 'Sur place',
    validity_starts_on: '2027-01-11',
    validity_ends_on: '2027-02-09',
    lieu: 'Cotonou, Haie Vive',
    genre_voulu: 'tous',
    genre_voulu_label: 'Homme et Femme',
    status: 'published',
    status_label: 'Publiée',
    is_accepting_candidatures: true,
    has_paid_payment: false,
    image_terms: {
      finalite: 'Vidéos de présentation de la prestation (UGC)',
      supports: [{ value: 'social', label: 'Réseaux sociaux' }],
      territoire: { value: 'benin', label: 'Bénin' },
      duree_annees: 2,
      producer_signed_at: '2026-12-20T10:00:00Z',
    },
    producer: { id: 'p-1', slug: 'spa-lumiere', type: 'agency', agency_name: 'Spa Lumière', display_name: 'Spa Lumière', average_rating: null, ratings_count: 0 },
    created_at: '2026-12-22T00:00:00Z',
    updated_at: '2026-12-22T00:00:00Z',
    ...overrides,
  } as Mission
}

async function mountPage() {
  const wrapper = mount(FaceMissionDetailPage, {
    global: {
      plugins: [
        createTestingPinia({
          createSpy: vi.fn,
          initialState: { auth: { user: { id: 'u-1', email: 'a@b.c', email_verified: true, email_verified_at: '2026-01-01', user_type: 'face', userable: { id: 'f-1', sexe: 'femme' } } } },
        }),
      ],
      stubs: { ApplyToMissionModal: true, RatingDisplay: true, RouterLink: { template: '<a><slot /></a>', props: ['to'] } },
    },
  })
  await flushPromises()
  return wrapper
}

describe('FaceMissionDetailPage : mission prestation', () => {
  beforeEach(() => {
    mission.value = makeMission()
    candidature.value = null
  })

  it('montre la prestation, son lieu, sa période, ses livrables et les conditions d’image', async () => {
    const wrapper = await mountPage()
    const text = plain(wrapper)

    expect(wrapper.get('[data-testid="ugc-compensation-tag"]').text()).toBe('Prestation seule')
    expect(text).toContain('Spa Lumière · Producteur vérifié')
    expect(text).toContain('Nettoyage, gommage, masque et massage du visage.')
    expect(text).toContain('Sur place · Cotonou, Haie Vive')
    expect(text).toContain('Du 11 janvier au 9 février 2027')
    expect(text).toContain('1. Vidéo sur place')
    expect(text).toContain('Vidéos de présentation de la prestation (UGC)')
  })

  it('ne parle ni de produit, ni de dotation, ni d’Unboxing', async () => {
    expect(plain(await mountPage())).not.toMatch(/produit\b|dotation|unboxing/i)
  })

  it('dit avant de postuler que la Face vient à ses frais, aux deux emplacements du bouton', async () => {
    const wrapper = await mountPage()

    const notes = wrapper.findAll('[data-testid="apply-note"]').map(plain)
    expect(notes).toEqual([
      'Candidature gratuite. Vous venez sur place à vos frais.',
      'Candidature gratuite. Vous venez sur place à vos frais.',
    ])
  })

  it('à domicile, la Face ne se déplace pas', async () => {
    mission.value = makeMission({ prestation_location: 'at_face_home', prestation_location_label: 'À domicile', lieu: 'Cotonou' })
    const text = plain(await mountPage())

    expect(text).toContain('Candidature gratuite. Le Producteur se déplace chez vous.')
    expect(text).not.toContain('à vos frais')
  })

  it('une mission produit garde ses textes', async () => {
    mission.value = makeMission({ ugc_nature: 'product', type_compensation_label: 'Produit seul', prestation_location: null, prestation_description: null })
    const wrapper = await mountPage()
    const text = plain(wrapper)

    expect(wrapper.find('[data-testid="ugc-mission-prestation"]').exists()).toBe(false)
    expect(text).toContain('Dotation réglée via WeAct')
    expect(text).toContain('Candidature gratuite · Réponse du producteur sous 72 h après la clôture des candidatures')
    expect(text).toContain('1. Vidéo Unboxing')
  })

  it('candidature envoyée : la prestation, sa période et ses livrables restent lisibles', async () => {
    candidature.value = { id: 'c-1', mission_id: 'mission-1', face_id: 'f-1', status: 'pending', status_label: 'En attente', message_motivation: null, created_at: '2026-12-22T10:00:00Z', updated_at: '2026-12-22T10:00:00Z' }
    const wrapper = await mountPage()
    const text = plain(wrapper)

    expect(wrapper.find('[data-testid="face-mission-hub"]').exists()).toBe(true)
    expect(text).toContain('Du 11 janvier au 9 février 2027')
    expect(text).toContain('L’adresse exacte vous est donnée quand vous confirmez votre place.')
    expect(text).toContain('Prestation offerte')
    expect(text).toContain('1. Vidéo sur place')
    expect(text).not.toContain('Unboxing')
  })
})
