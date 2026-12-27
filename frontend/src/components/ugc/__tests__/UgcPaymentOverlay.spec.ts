import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import UgcPaymentOverlay from '../UgcPaymentOverlay.vue'
import { bookingApi } from '@/features/booking/services/bookingApi'
import { missionApi } from '@/features/mission/services/missionApi'
import { redirectToCheckout } from '@/lib/redirectToCheckout'
import type { BookingResponse } from '@/features/booking/types'
import type { MissionResponse } from '@/features/mission/types'

vi.mock('@/features/booking/services/bookingApi', () => ({
  bookingApi: { payCommission: vi.fn(), checkCommissionStatus: vi.fn() },
}))
vi.mock('@/lib/redirectToCheckout', () => ({ redirectToCheckout: vi.fn() }))
vi.mock('@/features/mission/services/missionApi', () => ({
  missionApi: { payCommission: vi.fn(), getCommissionStatus: vi.fn() },
}))

const bookingCheckout = (): BookingResponse & { checkout_url: string } =>
  ({ data: { id: 'b1' }, checkout_url: 'https://fedapay.test/x' }) as unknown as BookingResponse & {
    checkout_url: string
  }
const missionCheckout = (): MissionResponse & { checkout_url: string } =>
  ({ data: { id: 'm1' }, checkout_url: 'https://fedapay.test/y' }) as unknown as MissionResponse & {
    checkout_url: string
  }
type OverlayProps = {
  modelValue?: boolean
  kind?: 'booking' | 'mission'
  ownerId?: string
  amount?: number
  hasPay?: boolean
}

function mountOverlay(props: OverlayProps = {}) {
  return mount(UgcPaymentOverlay, {
    props: {
      modelValue: true,
      kind: 'booking',
      ownerId: 'b1',
      amount: 4500,
      ...props,
    },
    global: { stubs: { teleport: true } },
  })
}

describe('UgcPaymentOverlay', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.stubGlobal('open', vi.fn())
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('renders the booking select step with the règlement title, amount, escrow copy and 3 pay tiles', () => {
    const wrapper = mountOverlay({ amount: 4500, hasPay: true })
    expect(wrapper.text()).toContain('Paiement du règlement')
    expect(wrapper.text().replace(/\s/g, ' ')).toContain('4 500 F CFA')
    expect(wrapper.text()).toContain('séquestrée par WeAct')
    expect(wrapper.findAll('[data-testid="pay-tile"]')).toHaveLength(3)
    expect(wrapper.text()).toContain('Payer via FedaPay')
  })

  it('parle de la commission seule pour un booking sans rémunération', () => {
    const wrapper = mountOverlay()
    expect(wrapper.find('h2').text()).toBe('Paiement de la commission')
    expect(wrapper.text()).toContain(
      'Paiement sécurisé par FedaPay. WeAct ne facture que sa commission, créditée sur votre portefeuille WeAct si la Face refuse.',
    )
    expect(wrapper.text()).not.toContain('séquestrée')
  })

  it('renders the mission select step with the commission title and commission copy (unchanged)', () => {
    const wrapper = mountOverlay({ kind: 'mission', ownerId: 'm1', amount: 4500 })
    expect(wrapper.text()).toContain('Paiement de la commission')
    expect(wrapper.text()).toContain(
      'La commission est créditée sur votre portefeuille WeAct si aucune Face ne confirme avant la date limite.',
    )
    expect(wrapper.text()).not.toContain('encaissée')
  })

  it("mission prestation : la commission est rendue si aucune Face ne vient, pas si aucune ne confirme", () => {
    const wrapper = mountOverlay({ kind: 'mission', ownerId: 'm1', amount: 3000, prestation: true })
    expect(wrapper.text().replace(/\s/g, ' ')).toContain(
      "Paiement sécurisé par FedaPay. WeAct garde la commission dès qu'une Face est venue. Si aucune Face ne vient, les 3 000 F CFA vous sont rendus en crédit sur votre portefeuille WeAct.",
    )
    expect(wrapper.text()).not.toContain('confirme')
  })

  it('pays by redirecting the same tab to FedaPay and shows « Redirection vers FedaPay… » (booking)', async () => {
    vi.mocked(bookingApi.payCommission).mockResolvedValue(bookingCheckout())

    const wrapper = mountOverlay({ kind: 'booking', ownerId: 'b1' })
    await wrapper.find('[data-testid="ugc-pay-button"]').trigger('click')
    await flushPromises()

    expect(bookingApi.payCommission).toHaveBeenCalledWith('b1')
    expect(redirectToCheckout).toHaveBeenCalledWith('https://fedapay.test/x', { type: 'commission_booking' })
    expect(window.open).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Redirection vers FedaPay')
    expect(wrapper.text()).not.toContain('onglet')
  })

  it('pays a mission commission through the mission API then redirects', async () => {
    vi.mocked(missionApi.payCommission).mockResolvedValue(missionCheckout())

    const wrapper = mountOverlay({ kind: 'mission', ownerId: 'm1' })
    await wrapper.find('[data-testid="ugc-pay-button"]').trigger('click')
    await flushPromises()

    expect(missionApi.payCommission).toHaveBeenCalledWith('m1')
    expect(redirectToCheckout).toHaveBeenCalledWith('https://fedapay.test/y', { type: 'commission_mission' })
  })

  it('shows the failed step with a retry button when initiation throws', async () => {
    vi.mocked(bookingApi.payCommission).mockRejectedValue(new Error('boom'))

    const wrapper = mountOverlay()
    await wrapper.find('[data-testid="ugc-pay-button"]').trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Paiement échoué')
    expect(wrapper.find('[data-testid="ugc-retry-button"]').exists()).toBe(true)
  })

  it('renders nothing when modelValue is false', () => {
    const wrapper = mountOverlay({ modelValue: false })
    expect(wrapper.find('[data-testid="ugc-payment-overlay"]').exists()).toBe(false)
  })
})
