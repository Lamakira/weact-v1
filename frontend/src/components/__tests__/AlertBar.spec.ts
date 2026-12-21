import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount } from '@vue/test-utils'
import { BellOff } from 'lucide-vue-next'
import AlertBar from '../AlertBar.vue'
import type { AccountAlert } from '../accountAlerts'

function alert(overrides: Partial<AccountAlert> = {}): AccountAlert {
  return {
    id: 'mail-outage',
    tone: 'danger',
    title: 'Titre.',
    message: 'Message.',
    actionLabel: 'Agir',
    onAction: vi.fn(),
    ...overrides,
  }
}

describe('AlertBar', () => {
  beforeEach(() => {
    window.matchMedia = vi.fn().mockImplementation((query: string) => ({
      matches: false,
      media: query,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    })) as unknown as typeof window.matchMedia
  })

  it('ne rend rien sans alerte', () => {
    const wrapper = mount(AlertBar, { props: { alerts: [], ariaLabel: 'Alertes' } })
    expect(wrapper.find('[data-testid="account-alert-bar"]').exists()).toBe(false)
  })

  it('rend les alertes données avec le libellé de région et l\'action', async () => {
    const onAction = vi.fn()
    const wrapper = mount(AlertBar, {
      props: { alerts: [alert({ onAction })], ariaLabel: "Alertes d'administration" },
    })

    expect(wrapper.get('[role="region"]').attributes('aria-label')).toBe("Alertes d'administration")
    expect(wrapper.get('[data-testid="account-alert-content"]').text()).toContain('Titre.')
    await wrapper.get('[data-testid="account-alert-action"]').trigger('click')
    expect(onAction).toHaveBeenCalledOnce()
  })

  it('utilise l\'icône fournie par l\'alerte', () => {
    const wrapper = mount(AlertBar, {
      props: { alerts: [alert({ tone: 'warn', icon: BellOff })], ariaLabel: 'Alertes' },
    })
    expect(wrapper.findComponent(BellOff).exists()).toBe(true)
  })
})
