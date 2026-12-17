import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { ref } from 'vue'
import { useAdminAuthStore, type AdminUser } from '@/stores/adminAuth'

const ctx = vi.hoisted(() => ({
  getStatus: vi.fn(),
  pushRefresh: vi.fn(),
  pushEnable: vi.fn(),
  pushDisable: vi.fn(),
  toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() },
  hash: '',
}))

vi.mock('@/features/admin/services/adminAlertsApi', () => ({
  adminAlertsApi: { getStatus: () => ctx.getStatus() },
}))
vi.mock('@/features/admin/composables/useAdminTwoFactor', () => ({
  useAdminTwoFactor: () => ({
    status: ref(null),
    recoveryCodes: ref([]),
    isLoading: ref(false),
    fetchStatus: vi.fn().mockResolvedValue({ success: true }),
    regenerateRecoveryCodes: vi.fn(),
    disable: vi.fn(),
    clearRecoveryCodes: vi.fn(),
  }),
}))
const pushStatus = ref('disabled')
vi.mock('@/features/admin/push/adminPush', () => ({
  useAdminPush: () => ({
    status: pushStatus,
    isBusy: ref(false),
    refresh: ctx.pushRefresh,
    enable: ctx.pushEnable,
    disable: ctx.pushDisable,
  }),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ctx.toast }))
vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
  useRoute: () => ({ hash: ctx.hash }),
}))

import AdminSecurityPage from '../AdminSecurityPage.vue'
import { resetAdminAlertsState } from '@/features/admin/composables/useAdminAlerts'

const OK = {
  mail: { state: 'ok', started_at: null, last_failure_at: null, failure_count: 0, last_error: null },
  push: { public_key: 'key', devices_count: 1 },
}
const OUTAGE = {
  mail: {
    state: 'outage',
    started_at: new Date(2026, 11, 11, 21, 12).toISOString(),
    last_failure_at: new Date(2026, 11, 12, 8, 5).toISOString(),
    failure_count: 3,
    last_error: '550 5.7.1 Sender address rejected: domain not verified for this account',
  },
  push: { public_key: 'key', devices_count: 0 },
}

async function mountPage(role: AdminUser['role'] = 'admin') {
  const pinia = createTestingPinia({ createSpy: vi.fn, stubActions: false })
  const store = useAdminAuthStore(pinia)
  store.admin = { id: 'a1', name: 'Admin', email: 'admin@weact.test', role }
  store.token = 't'
  const wrapper = mount(AdminSecurityPage, {
    global: { plugins: [pinia], stubs: { AdminRecoveryCodes: true, FloatingField: true } },
  })
  await flushPromises()
  return wrapper
}

describe('AdminSecurityPage - carte Alertes', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    resetAdminAlertsState()
    pushStatus.value = 'disabled'
    ctx.hash = ''
    ctx.getStatus.mockResolvedValue(OK)
    ctx.pushRefresh.mockResolvedValue(undefined)
    ctx.pushDisable.mockResolvedValue(undefined)
  })

  it('porte l\'ancre #alertes, le titre et la bascule de l\'appareil', async () => {
    const wrapper = await mountPage()
    const card = wrapper.get('[data-testid="alerts-card"]')

    expect(card.attributes('id')).toBe('alertes')
    expect(card.get('h2').text()).toBe('Alertes')
    expect(card.get('[data-testid="push-toggle"]').text()).toContain('Alertes sur cet appareil')
    expect(card.get('[data-testid="push-toggle"]').text()).toContain(
      "Une notification dès qu'une panne est détectée, même back-office fermé.",
    )
    expect(card.get('[data-testid="push-toggle-switch"]').attributes('aria-label')).toBe('Alertes sur cet appareil')
    expect(card.get('[data-testid="push-toggle-switch"]').attributes('role')).toBe('switch')
  })

  it('état ok : « Fonctionne »', async () => {
    const wrapper = await mountPage()
    const mail = wrapper.get('[data-testid="alerts-mail-status"]')

    expect(mail.text()).toContain("Envoi d'e-mails")
    expect(wrapper.get('[data-testid="alerts-mail-ok"]').text()).toBe('Fonctionne')
  })

  it('état panne : depuis, dernier refus, nombre, erreur brute non traduite', async () => {
    ctx.getStatus.mockResolvedValue(OUTAGE)
    const wrapper = await mountPage()

    expect(wrapper.get('[data-testid="alerts-mail-outage"]').text()).toBe('En panne depuis le 11 déc. à 21:12')
    expect(wrapper.get('[data-testid="alerts-mail-outage"]').find('svg').exists()).toBe(true)
    expect(wrapper.get('[data-testid="alerts-mail-last-failure"]').text()).toBe(
      'Dernier refus le 12 déc. à 08:05. 3 tentatives refusées.',
    )
    const error = wrapper.get('[data-testid="alerts-mail-error-detail"]')
    expect(error.text()).toBe(OUTAGE.mail.last_error)
    expect(error.attributes('translate')).toBe('no')
    expect(error.classes()).toContain('break-words')
  })

  it('panne avec un seul refus : singulier', async () => {
    ctx.getStatus.mockResolvedValue({ ...OUTAGE, mail: { ...OUTAGE.mail, failure_count: 1 } })
    const wrapper = await mountPage()
    expect(wrapper.get('[data-testid="alerts-mail-last-failure"]').text()).toContain('1 tentative refusée.')
  })

  it('chargement : ligne squelette', async () => {
    ctx.getStatus.mockReturnValue(new Promise(() => undefined))
    const wrapper = await mountPage()
    expect(wrapper.find('[data-testid="alerts-mail-skeleton"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="alerts-mail-ok"]').exists()).toBe(false)
  })

  it('erreur : message et « Réessayer » relance le chargement', async () => {
    ctx.getStatus.mockRejectedValueOnce(new Error('network'))
    const wrapper = await mountPage()

    expect(wrapper.get('[data-testid="alerts-mail-load-error"]').text()).toContain(
      "Impossible de charger l'état des alertes.",
    )
    const pushRefreshesBefore = ctx.pushRefresh.mock.calls.length
    await wrapper.get('[data-testid="alerts-mail-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="alerts-mail-ok"]').text()).toBe('Fonctionne')
    // La bascule, masquée par le même échec, est relancée aussi.
    expect(ctx.pushRefresh.mock.calls.length).toBeGreaterThan(pushRefreshesBefore)
  })

  it('activer la bascule : toast d\'alerte et état des alertes rafraîchi', async () => {
    ctx.pushEnable.mockImplementation(async () => {
      pushStatus.value = 'enabled'
      return 'enabled'
    })
    const wrapper = await mountPage()
    const callsBefore = ctx.getStatus.mock.calls.length

    await wrapper.get('[data-testid="push-toggle-switch"]').trigger('click')
    await flushPromises()

    expect(ctx.toast.success).toHaveBeenCalledWith('Alertes activées sur cet appareil')
    expect(ctx.getStatus.mock.calls.length).toBeGreaterThan(callsBefore)
  })

  it('désactiver la bascule : toast dédié', async () => {
    pushStatus.value = 'enabled'
    const wrapper = await mountPage()

    await wrapper.get('[data-testid="push-toggle-switch"]').trigger('click')
    await flushPromises()

    expect(ctx.toast.info).toHaveBeenCalledWith('Alertes désactivées sur cet appareil')
  })

  it('masquée pour un éditeur, sans aucun appel d\'état ni de push', async () => {
    const wrapper = await mountPage('editor')

    expect(wrapper.find('[data-testid="alerts-card"]').exists()).toBe(false)
    expect(ctx.getStatus).not.toHaveBeenCalled()
    expect(ctx.pushRefresh).not.toHaveBeenCalled()
  })
})
