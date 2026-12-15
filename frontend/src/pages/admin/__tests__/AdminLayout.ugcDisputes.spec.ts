import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { useAdminAuthStore, type AdminUser } from '@/stores/adminAuth'
import { DashboardLayout, type SidebarItem } from '@/components/layout'
import { resetAdminUgcDisputeCount, useAdminUgcDisputeCount } from '@/features/admin/composables/useAdminUgcDisputeCount'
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
const entry = (wrapper: VueWrapper) => menu(wrapper).find((item) => item.label === 'Litiges UGC')

describe('AdminLayout : entrée Litiges UGC', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    resetAdminUgcDisputeCount()
  })

  it('charge le nombre de litiges à l\'ouverture du back-office et l\'affiche dans le menu', async () => {
    http.get.mockResolvedValue({ data: { data: { open: 3 } } })
    const wrapper = await openBackOffice('admin')

    expect(http.get).toHaveBeenCalledExactlyOnceWith('/admin/ugc/disputes/count')
    expect(entry(wrapper)).toMatchObject({ to: '/admin/ugc/disputes', badge: 3 })
    const labels = menu(wrapper).map((item) => item.label)
    expect(labels.indexOf('Litiges UGC')).toBe(labels.indexOf('Suspensions UGC') - 1)
  })

  it('suit le nombre connu de la page après une décision', async () => {
    http.get.mockResolvedValue({ data: { data: { open: 3 } } })
    const wrapper = await openBackOffice('admin')

    useAdminUgcDisputeCount().set(2)
    await flushPromises()

    expect(entry(wrapper)?.badge).toBe(2)
  })

  it('un échec n\'affiche aucun badge et garde le menu entier', async () => {
    http.get.mockRejectedValue(new Error('Network Error'))
    const wrapper = await openBackOffice('superadmin')

    expect(entry(wrapper)).toBeDefined()
    expect(entry(wrapper)?.badge).toBeUndefined()
    expect(menu(wrapper).map((item) => item.label)).toContain('Sécurité')
  })

  it('une réponse lente n\'écrase pas le nombre déjà donné par la page', async () => {
    let answer: (value: unknown) => void = () => {}
    http.get.mockReturnValue(new Promise((resolve) => { answer = resolve }))
    const wrapper = await openBackOffice('admin')

    useAdminUgcDisputeCount().set(1)
    answer({ data: { data: { open: 3 } } })
    await flushPromises()

    expect(entry(wrapper)?.badge).toBe(1)
  })

  it('éditeur : ni entrée ni appel', async () => {
    const wrapper = await openBackOffice('editor')

    expect(entry(wrapper)).toBeUndefined()
    expect(http.get).not.toHaveBeenCalled()
  })
})
