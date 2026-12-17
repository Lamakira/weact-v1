import { beforeEach, describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import type { Component } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import ConfirmModal from '@/components/ui/ConfirmModal.vue'
import AdminFaceDetailPage from '../AdminFaceDetailPage.vue'
import AdminProducerDetailPage from '../AdminProducerDetailPage.vue'

const api = vi.hoisted(() => ({
  get: vi.fn(),
  update: vi.fn(),
  toggle: vi.fn(),
  remove: vi.fn(),
  success: vi.fn(),
  warning: vi.fn(),
}))

vi.mock('@/features/admin/services/adminFacesApi', () => ({
  adminFacesApi: { getFace: api.get, updateFace: api.update, toggleActive: api.toggle, deleteFace: api.remove },
}))
vi.mock('@/features/admin/services/adminProducersApi', () => ({
  adminProducersApi: {
    getProducer: api.get,
    updateProducer: api.update,
    toggleActive: api.toggle,
    deleteProducer: api.remove,
  },
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: api.success, warning: api.warning, error: vi.fn(), info: vi.fn() }),
}))

const face = {
  id: 'uuid-1', nom: 'Dossou', prenom: 'Awa', username: 'awa', bio: null, ville: null, pays: null,
  categories: [], niches: [], photos: [], videos: [], experiences: [], is_available: true, is_exclusive: false,
  is_active: true, email: 'awa@example.com', anonymized_at: null,
}
const producer = {
  id: 'uuid-1', type: 'particulier', agency_name: null, first_name: 'Awa', last_name: 'Dossou', display_name: 'Awa Dossou',
  bio: null, missions: [], is_active: true, email: 'awa@example.com', anonymized_at: null,
}

const pages: Array<[string, Component, Record<string, unknown>, string]> = [
  ['Face', AdminFaceDetailPage, face, 'nom'],
  ['Producteur', AdminProducerDetailPage, producer, 'first_name'],
]

const BANNER = '[data-testid="delete-error"]'
const refusal = (status: number, data: unknown) => ({ isAxiosError: true, response: { status, data } })

async function open(page: Component): Promise<VueWrapper> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/:id', name: 'detail', component: { template: '<div />' } },
      { path: '/faces', name: 'admin-faces-list', component: { template: '<div />' } },
      { path: '/producers', name: 'admin-producers-list', component: { template: '<div />' } },
    ],
  })
  await router.push('/uuid-1')
  const wrapper = mount(page, {
    global: { plugins: [router], stubs: { AdminFaceSubscriptionSection: true, VideoPlayer: true, ConfirmModal: true } },
  })
  await flushPromises()
  return wrapper
}

const actions: Array<[string, typeof api.toggle, (wrapper: VueWrapper) => Promise<void>]> = [
  ['activer ou désactiver', api.toggle, async (wrapper) => confirmModal(wrapper, 0)],
  ['supprimer', api.remove, async (wrapper) => confirmModal(wrapper, 1)],
  [
    'modifier',
    api.update,
    async (wrapper) => {
      await wrapper.get('[data-testid="edit-button"]').trigger('click')
      await wrapper.get('[data-testid="save-button"]').trigger('click')
      await flushPromises()
    },
  ],
]

async function confirmModal(wrapper: VueWrapper, index: number): Promise<void> {
  wrapper.findAllComponents(ConfirmModal)[index].vm.$emit('confirm')
  await flushPromises()
}

describe.each(pages)('fiche %s : une action qui échoue le dit', (_name, page, account, field) => {
  beforeEach(() => {
    vi.resetAllMocks()
    api.get.mockResolvedValue({ data: { ...account } })
  })

  describe.each(actions)('%s', (_action, request, act) => {
    it('affiche la raison du serveur, sans recharger la fiche', async () => {
      request.mockRejectedValue(
        refusal(422, { error: { code: 'no_user_account', message: "Ce profil n'a pas de compte utilisateur." } }),
      )
      const wrapper = await open(page)

      await act(wrapper)

      expect(wrapper.get(BANNER).text()).toBe("Ce profil n'a pas de compte utilisateur.")
      expect(wrapper.get(BANNER).attributes('role')).toBe('alert')
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(api.success).not.toHaveBeenCalled()
    })

    it.each([
      ['429', refusal(429, {})],
      ['500', refusal(500, {})],
      ['réseau', { isAxiosError: true, code: 'ERR_NETWORK' }],
    ])('affiche un message clair sans raison du serveur (%s)', async (_case, error) => {
      request.mockRejectedValue(error)
      const wrapper = await open(page)

      await act(wrapper)

      expect(wrapper.get(BANNER).text().length).toBeGreaterThan(20)
    })

    it('recharge la fiche d\'un compte supprimé entre-temps, et garde la raison', async () => {
      request.mockRejectedValue(
        refusal(422, { error: { code: 'account_deleted', message: 'Ce compte a été supprimé. Il ne peut plus être modifié.' } }),
      )
      const wrapper = await open(page)
      api.get.mockResolvedValue({ data: { ...account, anonymized_at: '2026-12-17T10:00:00Z' } })

      await act(wrapper)

      expect(wrapper.get(BANNER).text()).toContain('Ce compte a été supprimé.')
      expect(wrapper.find('[data-testid="account-deleted"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="save-button"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="edit-button"]').exists()).toBe(false)
    })

    it('retire le message quand l\'action suivante réussit', async () => {
      request.mockRejectedValueOnce(refusal(500, {}))
      request.mockResolvedValueOnce({ data: { ...account }, message: 'Fait', warning: null })
      const wrapper = await open(page)
      await act(wrapper)

      if (request === api.update) {
        await wrapper.get('[data-testid="save-button"]').trigger('click')
        await flushPromises()
      } else {
        await act(wrapper)
      }

      expect(wrapper.find(BANNER).exists()).toBe(false)
    })
  })

  it('laisse une erreur de champ sous son champ, et montre en haut celle qui n\'a pas de champ', async () => {
    const invalid = (errors: Record<string, string[]>) =>
      refusal(422, { error: { code: 'VALIDATION_ERROR', message: 'Les données fournies ne sont pas valides', details: errors } })
    api.update.mockRejectedValueOnce(invalid({ [field]: ['Trop long.'] }))
    const wrapper = await open(page)
    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Trop long.')
    expect(wrapper.find(BANNER).exists()).toBe(false)

    api.update.mockRejectedValueOnce(invalid({ champ_inconnu: ['Valeur refusée.'] }))
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()
    expect(wrapper.get(BANNER).text()).toBe('Valeur refusée.')
  })

  it('prévient qu\'il reste des fichiers après une suppression', async () => {
    api.remove.mockResolvedValue({ message: 'Compte supprimé', warning: "Certains fichiers n'ont pas pu être effacés." })
    const wrapper = await open(page)

    await confirmModal(wrapper, 1)

    expect(api.warning).toHaveBeenCalledWith("Certains fichiers n'ont pas pu être effacés.", { duration: 7000 })
  })
})

it('les deux fiches passent par le bandeau partagé', () => {
  for (const page of ['AdminFaceDetailPage', 'AdminProducerDetailPage']) {
    const source = readFileSync(resolve(__dirname, `../${page}.vue`), 'utf8')
    expect(source).toContain('<AdminAccountError :message="accountError" />')
    expect(source).not.toContain('data-testid="delete-error"')
  }
})
