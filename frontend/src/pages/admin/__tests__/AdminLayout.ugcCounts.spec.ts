import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { useAdminAuthStore, type AdminUser } from '@/stores/adminAuth'
import { DashboardLayout, type SidebarItem } from '@/components/layout'
import { resetAdminUgcDisputeCount } from '@/features/admin/composables/useAdminUgcDisputeCount'
import { resetAdminPriceReviewCount, useAdminPriceReviewCount } from '@/features/admin/composables/useAdminPriceReviewCount'
import {
  resetAdminReliabilityReportCount,
  useAdminReliabilityReportCount,
} from '@/features/admin/composables/useAdminReliabilityReportCount'
import AdminLayout from '../AdminLayout.vue'

/** Compteurs du menu « Demandes à vérifier » et « Signalements de fiabilité » : comme « Litiges UGC ». */
const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('@/features/admin/services/adminApiClient', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  default: http,
  getCsrfCookie: vi.fn(),
}))
vi.mock('@/features/admin/composables/useAdminAuth', () => ({
  useAdminAuth: () => ({ logout: vi.fn(), isLoading: { value: false } }),
}))

async function openBackOffice(role: AdminUser['role']): Promise<VueWrapper> {
  const pinia = createTestingPinia({ createSpy: vi.fn, stubActions: false })
  const store = useAdminAuthStore(pinia)
  store.admin = { id: 'admin-uuid-1', name: 'Admin Test', email: 'admin@weact.test', role }
  store.token = 'token-123'
  const wrapper = mount(AdminLayout, {
    global: { plugins: [pinia], stubs: { DashboardLayout: true, RouterView: true } },
  })
  await flushPromises()
  return wrapper
}

const badge = (wrapper: VueWrapper, label: string) =>
  (wrapper.findComponent(DashboardLayout).props('sidebarItems') as SidebarItem[]).find((item) => item.label === label)?.badge

const OPEN: Record<string, number> = {
  '/admin/ugc/disputes/count': 3,
  '/admin/ugc/price-reviews/count': 5,
  '/admin/ugc/reliability-reports/count': 7,
}

beforeEach(() => {
  vi.clearAllMocks()
  resetAdminUgcDisputeCount()
  resetAdminPriceReviewCount()
  resetAdminReliabilityReportCount()
  http.get.mockImplementation((url: string) => Promise.resolve({ data: { data: { open: OPEN[url] } } }))
})

describe.each([
  { label: 'Demandes à vérifier', url: '/admin/ugc/price-reviews/count', useCount: useAdminPriceReviewCount, open: 5 },
  { label: 'Signalements de fiabilité', url: '/admin/ugc/reliability-reports/count', useCount: useAdminReliabilityReportCount, open: 7 },
])('compteur « $label »', ({ label, url, useCount, open }) => {
  it("se charge à l'ouverture du back-office et s'affiche dans le menu", async () => {
    const wrapper = await openBackOffice('admin')

    expect(http.get.mock.calls.filter(([called]) => called === url)).toHaveLength(1)
    expect(badge(wrapper, label)).toBe(open)
    expect(badge(wrapper, 'Litiges UGC')).toBe(3)
  })

  it('suit le nombre donné par la page, même si la réponse du menu arrive après', async () => {
    let answer: (value: unknown) => void = () => {}
    http.get.mockImplementation((called: string) =>
      called === url ? new Promise((resolve) => { answer = resolve }) : Promise.resolve({ data: { data: { open: OPEN[called] } } }))
    const wrapper = await openBackOffice('admin')

    useCount().set(1)
    answer({ data: { data: { open } } })
    await flushPromises()

    expect(badge(wrapper, label)).toBe(1)
    expect(badge(wrapper, 'Litiges UGC')).toBe(3)
  })

  it("un échec n'affiche aucun badge et laisse les autres compteurs", async () => {
    http.get.mockImplementation((called: string) =>
      called === url ? Promise.reject(new Error('Network Error')) : Promise.resolve({ data: { data: { open: OPEN[called] } } }))
    const wrapper = await openBackOffice('superadmin')

    expect(badge(wrapper, label)).toBeUndefined()
    expect(badge(wrapper, 'Litiges UGC')).toBe(3)
  })
})

it('éditeur : aucun compteur demandé', async () => {
  await openBackOffice('editor')

  expect(http.get).not.toHaveBeenCalled()
})
