import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { useAdminAuthStore, type AdminUser } from '@/stores/adminAuth'
import AdminLayout from '../AdminLayout.vue'

const getStatus = vi.hoisted(() => vi.fn())

vi.mock('@/features/admin/services/adminUgcDisputesApi', () => ({
  adminUgcDisputesApi: { getOpenCount: () => Promise.resolve(0) },
}))
vi.mock('@/features/admin/services/adminUgcPriceReviewsApi', () => ({
  adminUgcPriceReviewsApi: { getOpenCount: () => Promise.resolve(0) },
}))
vi.mock('@/features/admin/services/adminReliabilityReportsApi', () => ({
  adminReliabilityReportsApi: { getOpenCount: () => Promise.resolve(0) },
}))
vi.mock('@/features/admin/composables/useAdminAuth', () => ({
  useAdminAuth: () => ({ logout: vi.fn(), isLoading: { value: false } }),
}))
vi.mock('@/features/admin/services/adminAlertsApi', () => ({
  adminAlertsApi: { getStatus: () => getStatus() },
}))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))

// Le stub rend le slot `alerts` : sans lui, « pas de barre » passerait à vide.
const DashboardLayoutStub = {
  template: '<div><div data-testid="alerts-slot"><slot name="alerts" /></div><slot /></div>',
}

function mountLayout(role: AdminUser['role']) {
  const pinia = createTestingPinia({ createSpy: vi.fn, stubActions: false })
  const store = useAdminAuthStore(pinia)
  store.admin = { id: 'admin-uuid-1', name: 'Admin Test', email: 'admin@weact.test', role }
  store.token = 'token-123'

  return mount(AdminLayout, {
    global: {
      plugins: [pinia],
      stubs: { DashboardLayout: DashboardLayoutStub, KeepAliveRouterView: true, AlertBar: true },
    },
  })
}

describe('AdminLayout - barre d\'alertes d\'administration', () => {
  beforeEach(async () => {
    vi.clearAllMocks()
    const { resetAdminAlertsState } = await import('@/features/admin/composables/useAdminAlerts')
    resetAdminAlertsState()
    getStatus.mockResolvedValue({
      mail: { state: 'ok', started_at: null, last_failure_at: null, failure_count: 0, last_error: null },
      push: { public_key: 'key', devices_count: 1 },
    })
  })

  it('monte la barre et charge l\'état des alertes pour un admin', async () => {
    const wrapper = mountLayout('admin')
    await flushPromises()

    expect(wrapper.findComponent({ name: 'AdminAlertBar' }).exists()).toBe(true)
    expect(getStatus).toHaveBeenCalled()
    wrapper.unmount()
  })

  it('aucune barre ni appel d\'état pour un éditeur', async () => {
    const wrapper = mountLayout('editor')
    await flushPromises()

    expect(wrapper.findComponent({ name: 'AdminAlertBar' }).exists()).toBe(false)
    expect(wrapper.get('[data-testid="alerts-slot"]').text()).toBe('')
    expect(getStatus).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})
