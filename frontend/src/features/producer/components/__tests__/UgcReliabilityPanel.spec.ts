import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import UgcReliabilityPanel from '../UgcReliabilityPanel.vue'
import { captureAnalyticsEvent } from '@/lib/analytics'

/** Sanctions de fiabilité sur le tableau de bord du Producteur (#318, maquette P6). */

const { getStandingMock, payMock, statusMock, redirectMock, routeState, replaceMock, toastSuccess } = vi.hoisted(() => ({
  getStandingMock: vi.fn(),
  payMock: vi.fn(),
  statusMock: vi.fn(),
  redirectMock: vi.fn(),
  routeState: { path: '/producer/dashboard', query: {} as Record<string, string> },
  replaceMock: vi.fn(),
  toastSuccess: vi.fn(),
}))

vi.mock('../../services/ugcReliabilityApi', () => ({
  ugcReliabilityApi: { getStanding: getStandingMock, paySupplement: payMock, getSupplementStatus: statusMock },
}))
vi.mock('@/lib/redirectToCheckout', () => ({ redirectToCheckout: redirectMock }))
vi.mock('@/lib/analytics', () => ({ captureAnalyticsEvent: vi.fn() }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: toastSuccess, error: vi.fn(), info: vi.fn() }),
}))
vi.mock('vue-router', () => ({
  useRoute: () => routeState,
  useRouter: () => ({ replace: replaceMock }),
}))

const supplement = {
  id: 'sup-1',
  amount: 3500,
  status: 'pending' as const,
  paid_at: null,
  product_name: 'Sérum Éclat',
  declared_value: 30000,
  actual_value: 120000,
  commission_paid: 2500,
  commission_due: 6000,
  cancelled_by_admin: false,
}

const standing = (overrides: Record<string, unknown> = {}) => ({
  can_create: true,
  refusal: null,
  gaps_in_window: 0,
  warning: null,
  blocked_until: null,
  supplements: [],
  ...overrides,
})

const read = (text: string): string => text.replace(/\s+/g, ' ').trim()

beforeEach(() => {
  vi.clearAllMocks()
  routeState.query = {}
})

describe('UgcReliabilityPanel', () => {
  it('sans sanction : rien n’est affiché', async () => {
    getStandingMock.mockResolvedValue(standing())
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-reliability-panel"]').exists()).toBe(false)
  })

  it('lecture en échec : un message distinct du « rien à signaler », avec « Réessayer »', async () => {
    getStandingMock.mockRejectedValueOnce(new Error('réseau')).mockResolvedValue(standing())
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    const error = wrapper.get('[data-testid="ugc-reliability-error"]')
    expect(error.attributes('role')).toBe('alert')
    expect(read(error.text())).toBe('Impossible de vérifier vos sanctions UGC. Réessayer')

    await wrapper.get('[data-testid="ugc-reliability-retry"]').trigger('click')
    await flushPromises()

    expect(getStandingMock).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="ugc-reliability-panel"]').exists()).toBe(false)
  })

  it('premier écart : l’avertissement nomme le produit, les deux valeurs et la fin de la période', async () => {
    getStandingMock.mockResolvedValue(standing({
      gaps_in_window: 1,
      warning: { product_name: 'Sérum Éclat', declared_value: 30000, actual_value: 120000, counts_until: '2027-12-18T10:00:00+00:00' },
    }))
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    const text = read(wrapper.get('[data-testid="ugc-reliability-warning"]').text())
    expect(text).toContain('Avertissement')
    expect(text).toContain('Sérum Éclat')
    expect(text).toContain('déclaré 30 000 F CFA, valeur réelle 120 000 F CFA')
    expect(text).toContain("Au prochain écart prouvé d'ici le 18 décembre 2027, vous ne pourrez plus proposer d'UGC.")
  })

  it('complément dû : montants et bouton « Payer 3 500 F CFA » qui part vers FedaPay', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, supplements: [supplement] }))
    payMock.mockResolvedValue({ data: supplement, checkout_url: 'https://checkout.fedapay.test/x' })
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    const card = wrapper.get('[data-testid="ugc-reliability-supplement"]')
    const rows = card.findAll('dl > div').map((row) => [read(row.get('dt').text()), read(row.get('dd').text())])
    expect(rows).toEqual([
      ['Commission sur la valeur réelle', '6 000 F CFA'],
      ['Déjà payée', '2 500 F CFA'],
      ['Complément', '3 500 F CFA'],
    ])
    const button = wrapper.get('[data-testid="ugc-reliability-pay"]')
    expect(read(button.text())).toBe('Payer 3 500 F CFA')

    await button.trigger('click')

    // Pendant la requête : même libellé, bouton occupé (pas de second lancement).
    expect(read(button.text())).toBe('Payer 3 500 F CFA')
    expect(button.attributes('aria-busy')).toBe('true')
    expect(button.attributes('disabled')).toBeDefined()
    await flushPromises()

    expect(payMock).toHaveBeenCalledWith('sup-1')
    expect(redirectMock).toHaveBeenCalledWith('https://checkout.fedapay.test/x', { type: 'complement_commission' })
  })

  it('deux compléments : chaque carte nomme son deal, rien quand le nom manque', async () => {
    getStandingMock.mockResolvedValue(standing({
      can_create: false,
      supplements: [supplement, { ...supplement, id: 'sup-2', product_name: 'Soin visage éclat' }, { ...supplement, id: 'sup-3', product_name: null }],
    }))
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    const names = wrapper.findAll('[data-testid="ugc-reliability-supplement"]')
      .map((card) => card.find('[data-testid="ugc-reliability-supplement-deal"]'))
      .map((name) => (name.exists() ? name.text() : null))
    expect(names).toEqual(['Sérum Éclat', 'Soin visage éclat', null])
  })

  it('commission rendue depuis : jamais « Déjà payée », seul le complément reste', async () => {
    getStandingMock.mockResolvedValue(
      standing({ can_create: false, supplements: [{ ...supplement, commission_paid: null, commission_due: null }] }),
    )
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    const card = wrapper.get('[data-testid="ugc-reliability-supplement"]')
    const rows = card.findAll('dl > div').map((row) => [read(row.get('dt').text()), read(row.get('dd').text())])
    expect(rows).toEqual([['Complément', '3 500 F CFA']])
    expect(card.text()).not.toContain('Déjà payée')
    expect(card.text()).not.toContain('vous avez payé')
  })

  it('paiement refusé au lancement : l’erreur s’affiche et le bouton revient', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, supplements: [supplement] }))
    payMock.mockRejectedValue({ response: { data: { message: 'Paiement indisponible.' } } })
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    await wrapper.get('[data-testid="ugc-reliability-pay"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-reliability-pay-error"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="ugc-reliability-pay"]').attributes('disabled')).toBeUndefined()
    expect(redirectMock).not.toHaveBeenCalled()
  })

  it('paiement refusé : l’erreur s’affiche sous le seul complément payé', async () => {
    const other = { ...supplement, id: 'sup-2', amount: 1500 }
    getStandingMock.mockResolvedValue(standing({ can_create: false, supplements: [supplement, other] }))
    payMock.mockRejectedValue({ response: { data: { message: 'Paiement indisponible.' } } })
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    await wrapper.findAll('[data-testid="ugc-reliability-pay"]')[1]!.trigger('click')
    await flushPromises()

    const cards = wrapper.findAll('[data-testid="ugc-reliability-supplement"]')
    expect(cards[0]!.find('[data-testid="ugc-reliability-pay-error"]').exists()).toBe(false)
    expect(cards[1]!.find('[data-testid="ugc-reliability-pay-error"]').exists()).toBe(true)
  })

  it('trois écarts : la carte de blocage dit le nombre réel', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, gaps_in_window: 3, blocked_until: '2027-03-01T11:00:00+00:00' }))
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    expect(wrapper.get('[data-testid="ugc-reliability-blocked"]').text()).toContain(
      '3\u00A0écarts de valeur ont été prouvés en 12\u00A0mois.',
    )
  })

  it('deux écarts : la carte de blocage donne la date de reprise', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, gaps_in_window: 2, blocked_until: '2027-03-01T11:00:00+00:00' }))
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    const text = read(wrapper.get('[data-testid="ugc-reliability-blocked"]').text())
    expect(text).toContain("Vous ne pouvez plus proposer d'UGC")
    expect(text).toContain('Vous pourrez de nouveau en proposer le 1er mars 2027.')
    expect(wrapper.find('[data-testid="ugc-reliability-warning"]').exists()).toBe(false)
  })

  it('retour de FedaPay : le statut est vérifié, le panneau relu et le toast confirme', async () => {
    routeState.query = { payment_return: 'commission_supplement', supplement: 'sup-1' }
    getStandingMock
      .mockResolvedValueOnce(standing({ can_create: false, supplements: [supplement] }))
      .mockResolvedValue(standing())
    statusMock.mockResolvedValue({ data: { ...supplement, status: 'paid' }, payment_status: 'paid' })
    const wrapper = mount(UgcReliabilityPanel)
    await flushPromises()

    expect(statusMock).toHaveBeenCalledWith('sup-1')
    expect(getStandingMock).toHaveBeenCalledTimes(2)
    expect(toastSuccess).toHaveBeenCalledWith('Complément de commission payé.')
    expect(wrapper.find('[data-testid="ugc-reliability-supplement"]').exists()).toBe(false)
  })

  /** Payé puis rendu avec la commission du deal avant la vérification : le paiement est réglé, la vérification s'arrête. */
  it('retour de FedaPay sur un complément déjà rendu : réglé, vérifié une seule fois', async () => {
    vi.useFakeTimers()
    try {
      routeState.query = { payment_return: 'commission_supplement', supplement: 'sup-1' }
      getStandingMock
        .mockResolvedValueOnce(standing({ can_create: false, supplements: [supplement] }))
        .mockResolvedValue(standing())
      statusMock.mockResolvedValue({ data: { ...supplement, status: 'refunded' }, payment_status: 'paid' })
      const wrapper = mount(UgcReliabilityPanel)
      await flushPromises()
      await vi.advanceTimersByTimeAsync(130000)

      expect(statusMock).toHaveBeenCalledTimes(1)
      expect(toastSuccess).toHaveBeenCalledWith('Complément de commission payé.')
      expect(wrapper.find('[data-testid="payment-return-verifying"]').exists()).toBe(false)
    } finally {
      vi.useRealTimers()
    }
  })

  /** Complément annulé (commission du deal rendue) : état final, dit une fois, sans rien proposer à payer. */
  it.each<[string, string, string | undefined, string]>([
    ['encaissé, par un administrateur', 'cancelled_to_refund', 'approved', 'Ce complément a été annulé par un administrateur. Votre paiement a été reçu\u00A0: il vous sera rendu.'],
    ['rien d’encaissé, par un administrateur', 'cancelled', undefined, "Ce complément a été annulé par un administrateur. Vous n'avez rien à payer."],
    ['encaissé', 'cancelled_to_refund', 'approved', 'Ce complément de commission est annulé. Votre paiement a été reçu\u00A0: il vous sera rendu.'],
    ['rien d’encaissé', 'cancelled', undefined, "Ce complément de commission est annulé\u00A0: vous n'avez rien à payer."],
    ['refusé par FedaPay', 'cancelled', 'declined', "Ce complément de commission est annulé\u00A0: vous n'avez rien à payer."],
  ])('retour de FedaPay sur un complément annulé, %s : la vérification s’arrête et le dit', async (name, paymentStatus, hint, message) => {
    vi.useFakeTimers()
    try {
      routeState.query = {
        payment_return: 'commission_supplement',
        supplement: 'sup-1',
        ...(hint === undefined ? {} : { fedapay_status: hint }),
      }
      getStandingMock
        .mockResolvedValueOnce(standing({ can_create: false, supplements: [supplement] }))
        .mockResolvedValue(standing())
      statusMock.mockResolvedValue({ data: { ...supplement, status: 'cancelled', cancelled_by_admin: name.includes('administrateur') }, payment_status: paymentStatus })
      const wrapper = mount(UgcReliabilityPanel)
      await flushPromises()
      await vi.advanceTimersByTimeAsync(130000)

      expect(statusMock).toHaveBeenCalledTimes(1)
      const banner = wrapper.get('[role="status"]')
      expect(banner.text()).toContain(message)
      expect(wrapper.find('[data-testid="payment-return-verifying"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="payment-return-retry"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="ugc-reliability-supplement"]').exists()).toBe(false)
      expect(toastSuccess).not.toHaveBeenCalled()
      expect(captureAnalyticsEvent).not.toHaveBeenCalled()
      expect(replaceMock).toHaveBeenCalledWith({ query: {} })

      await wrapper.get('[data-testid="payment-return-dismiss"]').trigger('click')
      expect(wrapper.find('[role="status"]').exists()).toBe(false)
    } finally {
      vi.useRealTimers()
    }
  })
})
