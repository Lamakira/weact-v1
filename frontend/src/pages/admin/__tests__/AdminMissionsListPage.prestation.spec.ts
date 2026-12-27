import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { AdminMissionData } from '@/features/admin/services/adminMissionsApi'
import AdminMissionsListPage from '../AdminMissionsListPage.vue'

/** Liste admin des missions : une prestation montre sa nature et sa période, et se filtre (#341). */
const http = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('@/features/admin/services/adminApiClient', () => ({ default: http, getCsrfCookie: vi.fn() }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/composables/useRefreshOnReturn', () => ({ useRefreshOnReturn: vi.fn() }))

function mission(overrides: Partial<AdminMissionData>): AdminMissionData {
  return {
    id: 'm-1', titre: 'Soin visage', type_mission: 'ugc', type_mission_label: 'UGC', status: 'published', status_label: 'Publiée', lieu: 'Cotonou',
    candidatures_count: 1, date_tournage: null, producer: null, created_at: '2026-12-23T10:00:00Z', updated_at: '2026-12-23T10:00:00Z', ...overrides,
  } as AdminMissionData
}

beforeEach(() => {
  http.get.mockReset()
  http.get.mockResolvedValue({
    data: {
      data: [
        mission({ ugc_nature: 'prestation', validity_starts_on: '2027-01-11', validity_ends_on: '2027-02-09' }),
        mission({ id: 'm-2', ugc_nature: 'product' }),
      ],
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 2 },
    },
  })
})

describe('AdminMissionsListPage', () => {
  it('nature et période d’une prestation, une mission produit inchangée', async () => {
    const page = mount(AdminMissionsListPage)
    await flushPromises()
    const types = page.findAll('tbody tr').map((row) => row.findAll('td')[3]!.text().replace(/\s+/g, ' '))

    expect(types).toEqual(['UGC · Prestation Du 11 janv. au 9 févr.', 'UGC'])
  })

  it('les filtres « UGC » et « En attente de paiement » interrogent l’API', async () => {
    const page = mount(AdminMissionsListPage)
    await flushPromises()
    const [status, type] = page.findAll('select')

    await status!.setValue('pending_payment')
    await type!.setValue('ugc')
    await flushPromises()

    expect(http.get).toHaveBeenLastCalledWith('/admin/missions', { params: { page: 1, status: 'pending_payment', type_mission: 'ugc' } })
  })
})
