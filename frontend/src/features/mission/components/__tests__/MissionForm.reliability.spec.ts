import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { createRouter, createWebHistory } from 'vue-router'
import MissionForm from '../MissionForm.vue'
import { setSelectValue } from '@/components/ui/__tests__/selectTestUtils'

/**
 * Sanctions de fiabilité (#318, maquette P6) dans le formulaire de mission : un Producteur bloqué
 * voit le refus dès qu'il choisit l'UGC ; une mission classique n'est jamais concernée.
 */

const REFUSAL = "Vous ne pouvez plus proposer d'UGC tant que le complément de commission de 3 500 F CFA n'est pas payé. Vos deals en cours continuent normalement."

const { getStandingMock } = vi.hoisted(() => ({ getStandingMock: vi.fn() }))
vi.mock('@/features/producer/services/ugcReliabilityApi', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ugcReliabilityApi: { getStanding: getStandingMock, paySupplement: vi.fn(), getSupplementStatus: vi.fn() },
}))
vi.mock('../../composables/useMissionCreate', () => ({
  useMissionCreate: () => ({
    createMission: vi.fn(),
    isSubmitting: { value: false },
    error: { value: null },
    errorCode: { value: null },
  }),
}))
vi.mock('@/features/auth/services/authApi', () => ({ authApi: { resendVerificationEmail: vi.fn() } }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', component: { template: '<div />' } },
    { path: '/producer/dashboard', name: 'producer-dashboard', component: { template: '<div />' } },
  ],
})

const mountForm = (mode: 'create' | 'edit' = 'create') =>
  mount(MissionForm, {
    props: { mode, initialValues: {} },
    global: { plugins: [router, createTestingPinia({ createSpy: vi.fn })], stubs: { NotificationBell: true } },
  })

const standing = (overrides: Record<string, unknown> = {}) => ({
  can_create: true,
  refusal: null,
  gaps_in_window: 0,
  warning: null,
  blocked_until: null,
  supplements: [],
  ...overrides,
})

beforeEach(() => {
  getStandingMock.mockReset()
})

describe('MissionForm — sanctions de fiabilité', () => {
  it('Producteur bloqué : le refus s’affiche au choix de l’UGC et la publication est désactivée', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, refusal: REFUSAL }))
    const wrapper = mountForm()
    await flushPromises()
    expect(getStandingMock).not.toHaveBeenCalled()

    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()

    expect(getStandingMock).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="ugc-creation-blocked"]').text()).toContain(REFUSAL)
    expect(wrapper.get('[data-testid="submit-button"]').attributes('disabled')).toBeDefined()
  })

  it('une mission classique n’est jamais concernée', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, refusal: REFUSAL }))
    const wrapper = mountForm()
    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()
    await setSelectValue(wrapper, '#type_mission', 'publicite')
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-creation-blocked"]').exists()).toBe(false)
  })
})
