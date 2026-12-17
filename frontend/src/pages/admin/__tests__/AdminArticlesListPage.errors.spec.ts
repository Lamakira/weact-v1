import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import AdminArticlesListPage from '../AdminArticlesListPage.vue'

const toggleStatus = vi.fn()
const deleteArticle = vi.fn()

vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn() }) }))
vi.mock('@/composables/useRefreshOnReturn', () => ({ useRefreshOnReturn: vi.fn() }))
vi.mock('@/features/admin/composables/useAdminArticles', () => ({
  useAdminArticles: () => ({
    articles: ref([]),
    pagination: ref(null),
    isLoading: ref(false),
    error: ref(null),
    fetchArticles: vi.fn(),
    toggleStatus,
    deleteArticle,
  }),
}))

interface Page {
  handleToggleStatus: (id: string, status: string) => Promise<void>
  openDeleteModal: (id: string, title: string) => void
  confirmDelete: () => Promise<void>
}

function openPage() {
  const wrapper = mount(AdminArticlesListPage, { global: { stubs: { ConfirmModal: true } } })
  return { wrapper, page: wrapper.vm as unknown as Page }
}

describe('AdminArticlesListPage : une action qui échoue se dit', () => {
  beforeEach(() => vi.clearAllMocks())

  it('affiche la raison du serveur, puis l’efface à l’essai suivant', async () => {
    const { wrapper, page } = openPage()
    toggleStatus.mockResolvedValueOnce({ success: false, message: 'Ajoutez une image avant de publier.' })
    await page.handleToggleStatus('1', 'draft')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe('Ajoutez une image avant de publier.')

    toggleStatus.mockResolvedValueOnce({ success: true })
    await page.handleToggleStatus('1', 'draft')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
  })

  it.each([
    ['draft', "L'article n'a pas pu être publié. Réessayez."],
    ['published', "L'article n'a pas pu être dépublié. Réessayez."],
  ])('sans raison du serveur, dit ce qui a échoué (%s)', async (status, expected) => {
    const { wrapper, page } = openPage()
    toggleStatus.mockResolvedValue({ success: false })
    await page.handleToggleStatus('1', status)
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe(expected)
  })

  it('suppression refusée', async () => {
    const { wrapper, page } = openPage()
    deleteArticle.mockResolvedValue({ success: false })
    page.openDeleteModal('1', 'Guide')
    await page.confirmDelete()
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe("L'article n'a pas pu être supprimé. Réessayez.")
  })
})
