import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { useAdminAuthStore, type AdminUser } from '@/stores/adminAuth'
import { DashboardLayout, type SidebarItem } from '@/components/layout'
import { resetAdminUgcDisputeCount } from '@/features/admin/composables/useAdminUgcDisputeCount'
import AdminLayout from '../AdminLayout.vue'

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

const menu = (wrapper: VueWrapper) => wrapper.findComponent(DashboardLayout).props('sidebarItems') as SidebarItem[]

/** Signalements de fiabilité (#317) : une entrée du menu, avec les écrans UGC, refusée aux éditeurs. */
describe('AdminLayout : entrée Signalements de fiabilité', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    resetAdminUgcDisputeCount()
    http.get.mockResolvedValue({ data: { data: { open: 0 } } })
  })

  it('mène à la liste, juste après les écrans des litiges et suspensions UGC', async () => {
    const items = menu(await openBackOffice('admin'))
    const labels = items.map((item) => item.label)

    expect(items.find((item) => item.label === 'Signalements de fiabilité')?.to).toBe('/admin/ugc/reliability-reports')
    expect(labels.indexOf('Signalements de fiabilité')).toBe(labels.indexOf('Suspensions UGC') + 1)
  })

  it('un éditeur ne la voit pas', async () => {
    const labels = menu(await openBackOffice('editor')).map((item) => item.label)

    expect(labels).not.toContain('Signalements de fiabilité')
  })
})
