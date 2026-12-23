import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AdminMissionData } from '@/features/admin/services/adminMissionsApi'
import AdminMissionDetailPage from '../AdminMissionDetailPage.vue'

const mockFetchMission = vi.fn()

let missionRef = ref<AdminMissionData | null>(null)
let isLoadingRef = ref(false)
let errorRef = ref<string | null>(null)

vi.mock('@/features/admin/composables/useAdminMissions', () => ({
  useAdminMissions: () => ({
    mission: missionRef,
    isLoading: isLoadingRef,
    error: errorRef,
    fetchMission: mockFetchMission,
  }),
}))

function makeMission(overrides: Partial<AdminMissionData> = {}): AdminMissionData {
  return {
    id: 1,
    titre: 'Pub TV Savon',
    description: 'Une publicité pour du savon',
    date_tournage: '2026-03-01T00:00:00.000Z',
    profil_recherche: 'Jeune femme dynamique',
    budget: 150000,
    date_limite_candidature: '2026-02-20T00:00:00.000Z',
    nombre_faces_voulu: 3,
    type_mission: 'publicite',
    type_mission_label: 'Publicité',
    type_mission_autre: null,
    genre_voulu: 'femme',
    genre_voulu_label: 'Femme',
    lieu: 'Cotonou, Bénin',
    duree: '2 journées (16h)',
    status: 'published',
    status_label: 'Publiée',
    is_accepting_candidatures: true,
    candidatures_count: 5,
    producer: {
      id: 10,
      type: 'agency',
      agency_name: 'Studio Lumière',
      first_name: 'Jean',
      last_name: 'Dupont',
      display_name: 'Studio Lumière',
      profile_photo_url: null,
      thumbnail_url: null,
    },
    created_at: '2026-01-15T00:00:00.000Z',
    updated_at: '2026-01-15T00:00:00.000Z',
    ...overrides,
  }
}

async function mountPage(mission: AdminMissionData) {
  missionRef.value = mission
  isLoadingRef.value = false
  errorRef.value = null

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/missions', name: 'admin-missions-list', component: { template: '<div>List</div>' } },
      { path: '/admin/producers/:id', name: 'admin-producer-detail', component: { template: '<div>Producer</div>' } },
      { path: '/admin/ugc/price-reviews', name: 'admin-ugc-price-reviews', component: { template: '<div>Demandes</div>' } },
      { path: '/admin/missions/:id', name: 'admin-mission-detail', component: AdminMissionDetailPage },
    ],
  })

  await router.push('/admin/missions/1')
  await router.isReady()

  const wrapper = mount(AdminMissionDetailPage, {
    global: {
      plugins: [router],
    },
  })

  await flushPromises()

  return wrapper
}

describe('AdminMissionDetailPage', () => {
  beforeEach(() => {
    missionRef = ref<AdminMissionData | null>(null)
    isLoadingRef = ref(false)
    errorRef = ref<string | null>(null)
    mockFetchMission.mockReset()
  })

  it('normalizes legacy mission duration labels with the max prefix', async () => {
    const wrapper = await mountPage(makeMission())

    expect(wrapper.text()).toContain('2 journées (max 16h)')
  })

  it('mission à vérifier ou refusée : le badge le dit, à la place de « En attente de paiement »', async () => {
    const held = { type_mission: 'ugc', status: 'pending_payment', status_label: 'En attente de paiement' }
    const pending = await mountPage(makeMission({ ...held, price_review_status: 'pending' }))
    expect(pending.get('[data-testid="admin-price-review-badge"]').attributes('href')).toBe('/admin/ugc/price-reviews')
    expect(pending.text()).toContain('À vérifier')
    expect(pending.text()).not.toContain('En attente de paiement')

    const refused = await mountPage(makeMission({ ...held, status: 'draft', price_review_status: 'refused', price_review_note: 'Prix introuvable.' }))
    expect(refused.get('[data-testid="admin-price-review-badge"]').text()).toBe('Refusée')
    expect(refused.get('[data-testid="admin-price-review-note"]').text()).toContain('Prix introuvable.')
  })

  it('mission prestation (#341) : nature, formule, lieu exact et période, sans tournage ni durée', async () => {
    const wrapper = await mountPage(makeMission({
      type_mission: 'ugc', type_mission_label: 'UGC', ugc_nature: 'prestation', type_compensation: 'product', budget: 0, date_tournage: null,
      duree: null, nom_produit: 'Soin visage éclat 60 min', valeur_produit: 60000, lieu: 'Haie Vive, Cotonou',
      prestation_description: 'Nettoyage, gommage et massage.', prestation_location_label: 'Sur place',
      prestation_address: 'Rue 12.104, Haie Vive, Cotonou', validity_starts_on: '2027-01-11', validity_ends_on: '2027-02-09',
    }))
    const block = wrapper.get('[data-testid="admin-mission-prestation"]')

    expect(block.text()).toContain('Nettoyage, gommage et massage.')
    expect(block.findAll('dd').map((value) => value.text().replace(/\s/g, ' '))).toEqual([
      'Prestation', 'Soin visage éclat 60 min', '60 000 F CFA', 'UGC prestation seule', 'Sur place · Rue 12.104, Haie Vive, Cotonou', 'Du 11 janvier au 9 février 2027',
    ])
    expect(wrapper.text()).not.toMatch(/Date de tournage|Durée|Budget/)
  })

  it('autre mission : aucun bloc prestation', async () => {
    const wrapper = await mountPage(makeMission())

    expect(wrapper.find('[data-testid="admin-mission-prestation"]').exists()).toBe(false)
    expect(wrapper.text()).toMatch(/Date de tournage/)
  })
})
