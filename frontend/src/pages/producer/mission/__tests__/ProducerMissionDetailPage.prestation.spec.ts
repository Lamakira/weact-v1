import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import ProducerMissionDetailPage from '../ProducerMissionDetailPage.vue'
import { missionApi } from '@/features/mission/services/missionApi'
import type { Mission } from '@/features/mission/types'

/** Page d'une mission prestation (#341, maquette P2). */
vi.mock('vue-router', () => ({
  useRoute: () => ({ hash: '', params: { id: 'm1' }, query: {} }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn().mockResolvedValue(undefined) }),
  RouterLink: defineComponent({ props: { to: { type: [String, Object], required: true } }, setup: (_, { slots }) => () => h('a', slots.default?.()) }),
}))
vi.mock('@/features/candidature/components', () => ({
  ProducerCandidaturesSection: defineComponent({ name: 'SectionStub', props: { isPrestation: Boolean }, setup: () => () => h('div') }),
}))
vi.mock('@/features/mission/composables/useMissionPayment', () => ({ useMissionPayment: () => ({ startPolling: vi.fn(), stopPolling: vi.fn() }) }))
vi.mock('@/features/mission/services/missionApi', () => ({
  missionApi: { getMission: vi.fn(), getPaymentStatus: vi.fn(), getCommissionStatus: vi.fn(), confirmSelection: vi.fn(), cancelSelection: vi.fn() },
}))

function mission(overrides: Record<string, unknown> = {}): Mission {
  return {
    id: 'm1', titre: 'Soin visage offert contre 2 vidéos', description: 'd', profil_recherche: 'p', budget: 0, date_limite_candidature: '2027-01-04', date_tournage: null,
    nombre_faces_voulu: 3, type_mission: 'ugc', type_mission_label: 'UGC', genre_voulu: 'tous', genre_voulu_label: 'Tous', lieu: 'Haie Vive, Cotonou',
    status: 'closed', status_label: 'Clôturée', is_accepting_candidatures: false, type_compensation: 'product', ugc_nature: 'prestation',
    nom_produit: 'Soin visage éclat 60 min', valeur_produit: 60000, commission_ugc: 3000, commission_paid_at: '2026-12-24T10:00:00Z', commission_refund: null,
    validity_starts_on: '2027-01-11', validity_ends_on: '2027-02-09', can_add_places: true, price_proofs: [],
    created_at: '2026-12-23T10:00:00Z', updated_at: '2026-12-23T10:00:00Z',
    summary: {
      step: 'tunnel', candidatures: { pending: 0, accepted: 0, confirmed: 2, in_progress: 0, completed: 0, rejected: 0, cancelled: 1, expired: 0 },
      selection: { faces_wanted: 3, faces_selected: 2, faces_confirmed: 2, freed_places: 0 },
      payment: { status: null, expires_at: null, paid_at: null, montant_total_producteur: null }, attendance: null,
      ugc_deliverables: { to_review: 0, validated: 0, retouche_requested: 0 }, ugc_shipments_to_send: 0, prestation_places: { filled: 2, closed: 1 },
      completion_blocker: null, faces_to_rate: 0, all_places_refunded: false, can_edit: false,
    },
    ...overrides,
  } as unknown as Mission
}

async function page(value: Mission) {
  vi.mocked(missionApi.getMission).mockResolvedValue({ data: value, message: 'ok' })
  const wrapper = mount(ProducerMissionDetailPage)
  await flushPromises()
  return wrapper
}
const norm = (text: string) => text.replace(/\s+/g, ' ').trim()

beforeEach(() => {
  setActivePinia(createPinia())
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-20T10:00:00Z') })
  vi.mocked(missionApi.getPaymentStatus).mockResolvedValue({ data: { has_payment: false, is_trackable: false, mission_status: 'closed' } } as never)
})
afterEach(() => {
  vi.useRealTimers()
})

describe('ProducerMissionDetailPage : mission prestation', () => {
  it('formule, lieu, résumé et mot sur la période', async () => {
    const wrapper = await page(mission())

    expect(wrapper.get('[data-testid="mission-prestation-pill"]').text()).toBe('UGC prestation seule')
    expect(wrapper.get('header').text()).toContain('Haie Vive, Cotonou')
    const summary = wrapper.get('[data-testid="prestation-mission-summary"]')
    expect(summary.findAll('dd').map((value) => norm(value.text()))).toEqual([
      'Du 11 janvier au 9 février 2027', '4 janvier 2027', '2 sur 3 pourvues, 1 fermée', '3 000 F CFA payés',
    ])
    expect(norm(wrapper.get('[data-testid="prestation-period-intro"]').text())).toBe(
      'La période de validité a commencé Les Faces passent jusqu\'au 9 février. Vous êtes prévenu à chaque passage confirmé.',
    )
    // Le nombre de places est déjà dans le résumé, et rien n'est expédié.
    expect(wrapper.find('[data-testid="mission-places-line"]').exists()).toBe(false)
    expect(wrapper.text()).not.toMatch(/le produit|envoi/i)
    expect(wrapper.text()).toContain('Les passages sont en cours')
  })

  it('période finie : plus de passages en cours, les vidéos restent attendues', async () => {
    vi.setSystemTime(new Date('2027-02-09T23:00:00Z'))
    const wrapper = await page(mission())

    expect(wrapper.text()).toContain('Les Faces venues finissent de livrer leurs vidéos.')
    expect(wrapper.text()).not.toContain('Les passages sont en cours')
  })

  it('avant la période : la suite annonce le premier jour, pas des passages en cours', async () => {
    vi.setSystemTime(new Date('2027-01-10T22:59:59Z'))
    const before = await page(mission())
    expect(before.text()).toContain('Les passages commencent le 11 janvier')
    expect(before.text()).not.toContain('Les passages sont en cours')

    vi.setSystemTime(new Date('2027-01-10T23:00:00Z'))
    expect((await page(mission())).text()).toContain('Les passages sont en cours')
  })

  it('mission produit : écran inchangé', async () => {
    const wrapper = await page(mission({ ugc_nature: 'product', validity_starts_on: null, validity_ends_on: null }))

    for (const id of ['mission-prestation-pill', 'prestation-mission-summary', 'prestation-period-intro']) {
      expect(wrapper.find(`[data-testid="${id}"]`).exists()).toBe(false)
    }
    expect(wrapper.find('[data-testid="mission-places-line"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Les Faces reçoivent le produit puis déposent leurs vidéos.')
  })
})
