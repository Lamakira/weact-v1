import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import UgcPaidOnlyToggle from '../UgcPaidOnlyToggle.vue'
import { faceApi } from '../../services/faceApi'
import type { UgcPreferenceInfo } from '../../ugcPreference'

vi.mock('../../services/faceApi', () => ({
  faceApi: {
    getUgcPreference: vi.fn(),
    updateUgcPreference: vi.fn(),
  },
}))

vi.mock('@/features/auth/services/authApi', () => ({
  getApiErrorMessage: vi.fn(() => 'Votre palier ne donne pas accès aux UGC.'),
}))

const info = (overrides: Partial<UgcPreferenceInfo> = {}): UgcPreferenceInfo => ({
  ugc_paid_only: false,
  min_amount: 5000,
  available: true,
  ...overrides,
})

async function mountToggle(data: UgcPreferenceInfo) {
  vi.mocked(faceApi.getUgcPreference).mockResolvedValue({ data })
  const wrapper = mount(UgcPaidOnlyToggle)
  await flushPromises()
  return wrapper
}

describe('UgcPaidOnlyToggle', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('n\'affiche rien quand le palier ne donne pas accès aux UGC', async () => {
    const wrapper = await mountToggle(info({ available: false }))

    expect(wrapper.find('[data-testid="ugc-paid-only-section"]').exists()).toBe(false)
    expect(wrapper.html()).not.toContain('UGC payants uniquement')
  })

  it('affiche l\'encadré éteint : titre, pastille, interrupteur et textes avec le minimum de l\'API', async () => {
    const wrapper = await mountToggle(info({ min_amount: 7500 }))

    const sw = wrapper.find('[data-testid="ugc-paid-only-switch"]')
    expect(wrapper.text()).toContain('UGC payants uniquement')
    expect(wrapper.find('[data-testid="ugc-paid-only-badge"]').text()).toBe('Produit seul accepté')
    expect(sw.attributes('role')).toBe('switch')
    expect(sw.attributes('aria-checked')).toBe('false')
    expect(sw.attributes('aria-labelledby')).toBe('ugc-paid-only-title')
    expect(wrapper.find('#ugc-paid-only-title').text()).toBe('UGC payants uniquement')
    expect(wrapper.text().replace(/\s/g, ' ')).toContain('une rémunération d\'au moins 7 500 F CFA : il ne pourra plus vous proposer le produit seul.')
    expect(wrapper.text()).toContain('Vos bookings en cours ne changent pas. Vous pouvez toujours postuler à toutes les missions UGC publiques.')
  })

  it('affiche un message et « Réessayer » quand le chargement échoue, sans le confondre avec un palier sans accès', async () => {
    vi.mocked(faceApi.getUgcPreference).mockRejectedValueOnce(new Error('500'))
    const wrapper = mount(UgcPaidOnlyToggle)
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-paid-only-load-error"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-paid-only-switch"]').exists()).toBe(false)

    vi.mocked(faceApi.getUgcPreference).mockResolvedValue({ data: info() })
    await wrapper.get('[data-testid="ugc-paid-only-retry"]').trigger('click')
    await flushPromises()

    expect(faceApi.getUgcPreference).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="ugc-paid-only-load-error"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-paid-only-switch"]').exists()).toBe(true)
  })

  it('bascule au clic et enregistre immédiatement', async () => {
    vi.mocked(faceApi.updateUgcPreference).mockResolvedValue({ data: info({ ugc_paid_only: true }) })
    const wrapper = await mountToggle(info())

    await wrapper.find('[data-testid="ugc-paid-only-switch"]').trigger('click')
    await flushPromises()

    expect(faceApi.updateUgcPreference).toHaveBeenCalledWith(true)
    expect(wrapper.find('[data-testid="ugc-paid-only-switch"]').attributes('aria-checked')).toBe('true')
    expect(wrapper.find('[data-testid="ugc-paid-only-badge"]').text()).toBe('Payants uniquement')
    expect(wrapper.find('[data-testid="ugc-paid-only-error"]').exists()).toBe(false)
  })

  it('revient à l\'état précédent et affiche l\'erreur sous l\'encadré quand l\'enregistrement échoue', async () => {
    vi.mocked(faceApi.updateUgcPreference).mockRejectedValue(new Error('403'))
    const wrapper = await mountToggle(info())

    await wrapper.find('[data-testid="ugc-paid-only-switch"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-paid-only-switch"]').attributes('aria-checked')).toBe('false')
    expect(wrapper.find('[data-testid="ugc-paid-only-badge"]').text()).toBe('Produit seul accepté')
    expect(wrapper.find('[data-testid="ugc-paid-only-error"]').text()).toContain('Votre palier ne donne pas accès aux UGC.')
  })
})
