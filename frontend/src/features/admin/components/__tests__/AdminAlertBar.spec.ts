import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'

const ctx = vi.hoisted(() => ({
  routerPush: vi.fn(),
  enable: vi.fn(),
  refresh: vi.fn(),
  start: vi.fn(),
  stop: vi.fn(),
  support: 'supported' as string,
  toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() },
}))

const state = {
  mail: ref<Record<string, unknown> | null>(null),
  devicesCount: ref(1),
  publicKey: ref<string | null>('key'),
  isLoaded: ref(false),
}

vi.mock('vue-router', () => ({ useRouter: () => ({ push: ctx.routerPush }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ctx.toast }))
vi.mock('@/features/admin/composables/useAdminAlerts', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/features/admin/composables/useAdminAlerts')>()
  return {
    ...actual,
    useAdminAlerts: () => ({
      ...state,
      refresh: ctx.refresh,
      start: ctx.start,
      stop: ctx.stop,
    }),
  }
})
vi.mock('@/features/admin/push/adminPush', () => ({
  useAdminPush: () => ({ enable: ctx.enable }),
}))
vi.mock('@/features/notification/push/pushClient', () => ({
  getPushSupport: () => ctx.support,
}))

import AdminAlertBar from '../AdminAlertBar.vue'

function outage(count: number) {
  return {
    state: 'outage',
    started_at: new Date(2026, 11, 11, 21, 12).toISOString(),
    last_failure_at: null,
    failure_count: count,
    last_error: 'SMTP 550',
  }
}

async function mountBar() {
  window.matchMedia = vi.fn().mockImplementation((query: string) => ({
    matches: false,
    media: query,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
  })) as unknown as typeof window.matchMedia
  const wrapper = mount(AdminAlertBar)
  await flushPromises()
  return wrapper
}

const content = (w: Awaited<ReturnType<typeof mountBar>>) => w.get('[data-testid="account-alert-content"]').text()
const action = (w: Awaited<ReturnType<typeof mountBar>>) => w.get('[data-testid="account-alert-action"]')

describe('AdminAlertBar', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    ctx.support = 'supported'
    state.mail.value = { state: 'ok', started_at: null, last_failure_at: null, failure_count: 0, last_error: null }
    state.devicesCount.value = 1
    state.publicKey.value = 'key'
    state.isLoaded.value = true
    ctx.refresh.mockResolvedValue(undefined)
  })

  it('démarre le sondage au montage et l\'arrête au démontage', async () => {
    const wrapper = await mountBar()
    expect(ctx.start).toHaveBeenCalledOnce()
    wrapper.unmount()
    expect(ctx.stop).toHaveBeenCalledOnce()
  })

  it('ne rend rien quand tout va bien', async () => {
    const wrapper = await mountBar()
    expect(wrapper.find('[data-testid="account-alert-bar"]').exists()).toBe(false)
  })

  it('panne : message au pluriel, date formatée, ton danger et libellé de région', async () => {
    state.mail.value = outage(3)
    const wrapper = await mountBar()

    expect(wrapper.get('[role="region"]').attributes('aria-label')).toBe("Alertes d'administration")
    expect(wrapper.get('[data-testid="account-alert-bar"]').attributes('data-tone')).toBe('danger')
    expect(content(wrapper)).toContain("Envoi d'e-mails en panne.")
    expect(content(wrapper)).toContain(
      "Depuis le 11 déc. à 21:12, 3 tentatives refusées par le serveur d'envoi.",
    )
    expect(action(wrapper).text()).toBe('Voir le détail')
  })

  it('panne : singulier pour un seul refus', async () => {
    state.mail.value = outage(1)
    const wrapper = await mountBar()
    expect(content(wrapper)).toContain("Depuis le 11 déc. à 21:12, 1 tentative refusée par le serveur d'envoi.")
  })

  it('« Voir le détail » mène à la carte Alertes de la page Sécurité', async () => {
    state.mail.value = outage(2)
    const wrapper = await mountBar()
    await action(wrapper).trigger('click')
    expect(ctx.routerPush).toHaveBeenCalledWith({ name: 'admin-security', hash: '#alertes' })
  })

  describe('alertes inactives', () => {
    beforeEach(() => {
      state.devicesCount.value = 0
    })

    it('s\'affiche quand aucun appareil n\'est abonné', async () => {
      const wrapper = await mountBar()
      expect(wrapper.get('[data-testid="account-alert-bar"]').attributes('data-tone')).toBe('warn')
      expect(content(wrapper)).toContain('Alertes inactives.')
      expect(content(wrapper)).toContain('Aucun de vos appareils ne sera prévenu en cas de panne.')
      expect(action(wrapper).text()).toBe('Activer ici')
    })

    it('ne s\'affiche pas avant le chargement de l\'état', async () => {
      state.isLoaded.value = false
      const wrapper = await mountBar()
      expect(wrapper.find('[data-testid="account-alert-bar"]').exists()).toBe(false)
    })

    it('ne s\'affiche pas quand un appareil est déjà abonné', async () => {
      state.devicesCount.value = 2
      const wrapper = await mountBar()
      expect(wrapper.find('[data-testid="account-alert-bar"]').exists()).toBe(false)
    })

    it('ne s\'affiche pas sans clé publique côté serveur', async () => {
      state.publicKey.value = null
      const wrapper = await mountBar()
      expect(wrapper.find('[data-testid="account-alert-bar"]').exists()).toBe(false)
    })

    it('ne s\'affiche pas sur un navigateur sans push', async () => {
      ctx.support = 'unsupported'
      const wrapper = await mountBar()
      expect(wrapper.find('[data-testid="account-alert-bar"]').exists()).toBe(false)
    })

    it('« Activer ici » réussi : toast et rafraîchissement de l\'état', async () => {
      ctx.enable.mockResolvedValue('enabled')
      const wrapper = await mountBar()
      await action(wrapper).trigger('click')
      await flushPromises()

      expect(ctx.enable).toHaveBeenCalledOnce()
      expect(ctx.toast.success).toHaveBeenCalledWith('Alertes activées sur cet appareil')
      expect(ctx.refresh).toHaveBeenCalled()
      expect(ctx.routerPush).not.toHaveBeenCalled()
    })

    it.each(['denied', 'unavailable'])('« Activer ici » %s : renvoie vers la carte Alertes', async (result) => {
      ctx.enable.mockResolvedValue(result)
      const wrapper = await mountBar()
      await action(wrapper).trigger('click')
      await flushPromises()

      expect(ctx.routerPush).toHaveBeenCalledWith({ name: 'admin-security', hash: '#alertes' })
      expect(ctx.toast.success).not.toHaveBeenCalled()
    })

    it('« Activer ici » en erreur : toast d\'erreur', async () => {
      ctx.enable.mockResolvedValue('error')
      const wrapper = await mountBar()
      await action(wrapper).trigger('click')
      await flushPromises()

      expect(ctx.toast.error).toHaveBeenCalledWith("Impossible d'activer les alertes. Réessayez dans un instant.")
      expect(ctx.routerPush).not.toHaveBeenCalled()
    })

    it('la panne passe avant les alertes inactives', async () => {
      state.mail.value = outage(4)
      const wrapper = await mountBar()

      expect(content(wrapper)).toContain("Envoi d'e-mails en panne.")
      expect(wrapper.findAll('[data-testid="account-alert-dot"]')).toHaveLength(2)
      expect(wrapper.get('[data-testid="account-alert-count"]').text()).toBe('1/2')
    })
  })
})
