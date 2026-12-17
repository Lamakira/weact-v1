import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AdminProducerData } from '@/features/admin/services/adminProducersApi'
import AdminProducerDetailPage from '../AdminProducerDetailPage.vue'

const mockFetchProducer = vi.fn()
const mockUpdateProducer = vi.fn()
const mockToggleActive = vi.fn()
const mockDeleteProducer = vi.fn()
const mockToastSuccess = vi.fn()
const mockToastError = vi.fn()
const mockToastWarning = vi.fn()
const mockToastInfo = vi.fn()

let producerRef = ref<AdminProducerData | null>(null)
let isLoadingRef = ref(false)
let errorRef = ref<string | null>(null)

vi.mock('@/features/admin/composables/useAdminProducers', () => ({
  useAdminProducers: () => ({
    producer: producerRef,
    isLoading: isLoadingRef,
    error: errorRef,
    fetchProducer: mockFetchProducer,
    updateProducer: mockUpdateProducer,
    toggleActive: mockToggleActive,
    deleteProducer: mockDeleteProducer,
  }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    success: mockToastSuccess,
    error: mockToastError,
    warning: mockToastWarning,
    info: mockToastInfo,
  }),
}))

function makeProducer(overrides: Partial<AdminProducerData> = {}): AdminProducerData {
  return {
    id: 1,
    type: 'particulier',
    agency_name: null,
    first_name: 'Jean',
    last_name: 'Dupont',
    display_name: 'Jean Dupont',
    bio: 'Bio test',
    profile_photo_url: null,
    thumbnail_url: null,
    agency_logo_url: null,
    agency_logo_thumbnail_url: null,
    average_rating: 4.2,
    ratings_count: 8,
    missions_count: 3,
    missions: [],
    created_at: '2026-04-05T12:00:00Z',
    updated_at: '2026-04-05T12:00:00Z',
    email: 'jean@example.com',
    is_active: true,
    ...overrides,
  }
}

async function mountPage(producer: AdminProducerData) {
  producerRef.value = producer
  isLoadingRef.value = false
  errorRef.value = null

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/producers', name: 'admin-producers-list', component: { template: '<div>List</div>' } },
      { path: '/admin/producers/:id', name: 'admin-producer-detail', component: AdminProducerDetailPage },
    ],
  })

  await router.push('/admin/producers/1')
  await router.isReady()

  const wrapper = mount(AdminProducerDetailPage, {
    global: {
      plugins: [router],
      stubs: {
        ConfirmModal: {
          name: 'ConfirmModal',
          props: ['isOpen', 'title', 'message', 'confirmText', 'variant'],
          emits: ['confirm', 'cancel'],
          template: '<div><slot /></div>',
        },
      },
    },
  })

  await flushPromises()

  return { wrapper, router }
}

describe('AdminProducerDetailPage', () => {
  beforeEach(() => {
    producerRef = ref<AdminProducerData | null>(null)
    isLoadingRef = ref(false)
    errorRef = ref<string | null>(null)
    mockFetchProducer.mockReset()
    mockUpdateProducer.mockReset()
    mockToggleActive.mockReset()
    mockDeleteProducer.mockReset()
    mockToastSuccess.mockReset()
    mockToastError.mockReset()
    mockToastWarning.mockReset()
    mockToastInfo.mockReset()
  })

  it('displays email with mailto link when producer has email', async () => {
    const { wrapper } = await mountPage(makeProducer({ email: 'jean@example.com' }))

    const section = wrapper.get('[data-testid="identity-section"]')
    const emailLink = section.find('a[href="mailto:jean@example.com"]')

    expect(emailLink.exists()).toBe(true)
    expect(emailLink.text()).toBe('jean@example.com')
  })

  it('displays dash when producer has no email', async () => {
    const { wrapper } = await mountPage(makeProducer({ email: undefined }))

    const section = wrapper.get('[data-testid="identity-section"]')
    const emailLink = section.find('a[href^="mailto:"]')

    expect(emailLink.exists()).toBe(false)

    const emailDts = section.findAll('dt').filter((dt) => dt.text().includes('Email'))
    expect(emailDts.length).toBe(1)
    const dd = emailDts[0].element.parentElement!.querySelector('dd')!
    expect(dd.textContent?.trim()).toBe('—')
  })

  it('shows the WhatsApp number as a digits-only wa.me link', async () => {
    const { wrapper } = await mountPage(makeProducer({ whatsapp_number: '+229 01 97 12 34 56' }))

    const link = wrapper.get('[data-testid="identity-section"] [data-testid="whatsapp-link"]')

    expect(link.attributes('href')).toBe('https://wa.me/2290197123456')
    expect(link.text()).toBe('+229 01 97 12 34 56')
    expect(wrapper.find('[data-testid="whatsapp-missing"]').exists()).toBe(false)
  })

  it('shows a dash and no link when the producer has no WhatsApp number', async () => {
    const { wrapper } = await mountPage(makeProducer({ whatsapp_number: null }))

    expect(wrapper.find('[data-testid="whatsapp-link"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="whatsapp-missing"]').text()).toBe('—')
  })

  it('shows no link when the number holds no digit', async () => {
    const { wrapper } = await mountPage(makeProducer({ whatsapp_number: '+ - ()' }))

    expect(wrapper.find('[data-testid="whatsapp-link"]').exists()).toBe(false)
  })

  it('keeps email visible after a successful save', async () => {
    mockUpdateProducer.mockImplementation(async () => {
      producerRef.value = makeProducer({
        first_name: 'Jeanne',
        display_name: 'Jeanne Dupont',
        email: 'jean@example.com',
      })

      return {
        success: true,
        message: 'Profil Producteur mis à jour avec succès',
      }
    })

    const { wrapper } = await mountPage(makeProducer({ email: 'jean@example.com' }))

    await wrapper.get('[data-testid="edit-button"]').trigger('click')
    await wrapper.get('[data-testid="edit-first-name"]').setValue('Jeanne')
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    const section = wrapper.get('[data-testid="identity-section"]')
    const emailLink = section.find('a[href="mailto:jean@example.com"]')

    expect(emailLink.exists()).toBe(true)
    expect(section.text()).toContain('Jeanne')
  })

  describe('suppression du compte', () => {
    const message =
      'Les informations personnelles de Awa Test seront effacées et la connexion à ce compte sera impossible. Ses paiements restent dans la comptabilité, sans son nom. Cette action est irréversible.'

    async function confirmDeletion() {
      const { wrapper, router } = await mountPage(makeProducer({ display_name: 'Awa Test' }))
      await wrapper.get('[data-testid="delete-button"]').trigger('click')
      const modal = wrapper.findAllComponents({ name: 'ConfirmModal' }).find((m) => m.props('variant') === 'danger')!
      return { wrapper, router, modal }
    }

    it('shows what is erased and what stays before deleting', async () => {
      const { modal } = await confirmDeletion()

      expect(modal.props()).toMatchObject({
        isOpen: true,
        title: 'Supprimer ce compte\u00A0?',
        message,
        confirmText: 'Supprimer le compte',
      })
      expect(mockDeleteProducer).not.toHaveBeenCalled()
    })

    it('goes back to the list once the account is deleted', async () => {
      mockDeleteProducer.mockResolvedValue({ success: true, message: 'Compte supprimé' })
      const { router, modal } = await confirmDeletion()

      modal.vm.$emit('confirm')
      await flushPromises()

      expect(mockToastSuccess).toHaveBeenCalledWith('Compte supprimé')
      expect(router.currentRoute.value.name).toBe('admin-producers-list')
    })

    it('keeps the reason given by the server on screen when the deletion is refused', async () => {
      const reason = 'Un litige UGC est ouvert sur un deal de ce compte\u00A0: tranchez-le avant de supprimer le profil.'
      mockDeleteProducer.mockResolvedValue({ success: false, message: reason })
      const { wrapper, router, modal } = await confirmDeletion()

      modal.vm.$emit('confirm')
      await flushPromises()

      expect(wrapper.get('[data-testid="delete-error"]').element.textContent).toContain(reason)
      expect(wrapper.get('[data-testid="delete-error"]').attributes('role')).toBe('alert')
      expect(wrapper.get('[data-testid="delete-button"]').attributes('disabled')).toBeUndefined()
      expect(router.currentRoute.value.name).toBe('admin-producer-detail')
      expect(mockToastSuccess).not.toHaveBeenCalled()
    })
  })

  describe('compte déjà supprimé', () => {
    const actions = ['toggle-active-button', 'edit-button', 'delete-button']

    it('says the account is deleted instead of offering to change it', async () => {
      const { wrapper } = await mountPage(makeProducer({ anonymized_at: '2026-12-01T10:00:00Z', is_active: true }))

      expect(wrapper.get('[data-testid="account-deleted"]').text()).toBe('Compte supprimé')
      for (const action of [...actions, 'status-badge']) {
        expect(wrapper.find(`[data-testid="${action}"]`).exists()).toBe(false)
      }
    })

    it('keeps the actions on an account that is not deleted', async () => {
      const { wrapper } = await mountPage(makeProducer({ anonymized_at: null, is_active: false }))

      expect(wrapper.find('[data-testid="account-deleted"]').exists()).toBe(false)
      for (const action of [...actions, 'status-badge']) {
        expect(wrapper.find(`[data-testid="${action}"]`).exists()).toBe(true)
      }
    })
  })
})
