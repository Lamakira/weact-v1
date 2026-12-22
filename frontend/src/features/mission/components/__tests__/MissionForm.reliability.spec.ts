import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { nextTick } from 'vue'
import { createTestingPinia } from '@pinia/testing'
import { createRouter, createWebHistory } from 'vue-router'
import MissionForm from '../MissionForm.vue'
import { setSelectValue } from '@/components/ui/__tests__/selectTestUtils'

/**
 * Sanctions de fiabilité (#318, maquette P6) dans le formulaire de mission : un Producteur bloqué
 * voit le refus dès qu'il choisit l'UGC ; une mission classique n'est jamais concernée.
 */

global.URL.createObjectURL = vi.fn(() => 'blob:mock-url')
global.URL.revokeObjectURL = vi.fn()

const REFUSAL = "Vous ne pouvez plus proposer d'UGC tant que le complément de commission de 3 500 F CFA n'est pas payé. Vos deals en cours continuent normalement."

const { getStandingMock, createMissionMock, failure } = vi.hoisted(() => ({
  getStandingMock: vi.fn(),
  createMissionMock: vi.fn(),
  failure: { set: (_message: string | null, _code: string | null): void => {} },
}))
vi.mock('@/features/producer/services/ugcReliabilityApi', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ugcReliabilityApi: { getStanding: getStandingMock, paySupplement: vi.fn(), getSupplementStatus: vi.fn() },
}))
vi.mock('../../composables/useMissionCreate', async () => {
  const { ref } = await import('vue')
  const error = ref<string | null>(null)
  const errorCode = ref<string | null>(null)
  failure.set = (message, code) => {
    error.value = message
    errorCode.value = code
  }
  return {
    useMissionCreate: () => ({
      createMission: createMissionMock,
      isSubmitting: ref(false),
      error,
      errorCode,
      clearError: vi.fn(),
    }),
  }
})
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
    attachTo: document.body,
  })

/** Remplit une mission UGC produit seul valide (champs visibles en UGC, une photo). */
async function fillValidUgc(wrapper: ReturnType<typeof mountForm>): Promise<void> {
  await wrapper.find('#titre').setValue('Campagne sérum')
  await wrapper.find('#description').setValue('Description détaillée valide')
  await wrapper.find('#profil_recherche').setValue('Profil influenceuse beauté')
  const deadline = new Date()
  deadline.setDate(deadline.getDate() + 30)
  await wrapper.find('#date_limite_candidature').setValue(deadline.toISOString().slice(0, 10))
  await wrapper.find('#nom_produit').setValue('Sérum éclat')
  await wrapper.find('#valeur_produit').setValue('25000')
  const input = wrapper.find('[data-testid="product-photos-input"]')
  const file = new File(['x'], 'produit.jpg', { type: 'image/jpeg' })
  Object.defineProperty(file, 'size', { value: 1024 })
  Object.defineProperty(input.element, 'files', { value: [file], writable: true })
  await input.trigger('change')
  await flushPromises()
}

// La validation vee-validate à l'envoi demande un tour de macrotâche.
async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 10))
  await flushPromises()
  await nextTick()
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

beforeEach(() => {
  getStandingMock.mockReset()
  createMissionMock.mockReset()
  failure.set(null, null)
})

describe('MissionForm — sanctions de fiabilité', () => {
  it('adresse e-mail non vérifiée : focus sur le renvoi de l’e-mail', async () => {
    getStandingMock.mockResolvedValue(standing())
    createMissionMock.mockImplementation(async () => {
      failure.set('Vérifiez votre adresse e-mail', 'EMAIL_NOT_VERIFIED')
      return { success: false, message: 'Vérifiez votre adresse e-mail', errorCode: 'EMAIL_NOT_VERIFIED' }
    })
    const wrapper = mountForm()
    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()
    await fillValidUgc(wrapper)

    await wrapper.find('form').trigger('submit')
    await settle()

    expect(document.activeElement).toBe(wrapper.get('[data-testid="resend-verification-button"]').element)
    wrapper.unmount()
  })

  it('Producteur bloqué : le refus s’affiche au choix de l’UGC ; la publication reste active et y ramène le focus', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, refusal: REFUSAL }))
    const wrapper = mountForm()
    await flushPromises()
    expect(getStandingMock).not.toHaveBeenCalled()

    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()

    expect(getStandingMock).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="ugc-creation-blocked"]').text()).toContain(REFUSAL)

    await fillValidUgc(wrapper)
    expect(wrapper.get('[data-testid="submit-button"]').attributes('disabled')).toBeUndefined()
    await wrapper.find('form').trigger('submit')
    await settle()

    expect(createMissionMock).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(wrapper.get('[data-testid="ugc-creation-blocked"]').element)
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

  it('le refus du serveur à l’envoi s’affiche au-dessus des champs UGC, sans message générique', async () => {
    getStandingMock.mockResolvedValue(standing())
    createMissionMock.mockImplementation(async () => {
      failure.set('Les données fournies ne sont pas valides', 'UGC_CREATION_BLOCKED')
      return { success: false, errors: { ugc: [REFUSAL] }, message: 'Les données fournies ne sont pas valides', errorCode: 'UGC_CREATION_BLOCKED' }
    })
    const wrapper = mountForm()
    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()
    await fillValidUgc(wrapper)

    await wrapper.find('form').trigger('submit')
    await settle()

    expect(createMissionMock).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="ugc-creation-blocked"]').text()).toContain(REFUSAL)
    expect(document.activeElement).toBe(wrapper.get('[data-testid="ugc-creation-blocked"]').element)
    expect(wrapper.find('[data-testid="api-error"]').exists()).toBe(false)

    // Témoin : toute autre erreur garde le message générique.
    failure.set('Les données fournies ne sont pas valides', 'VALIDATION_ERROR')
    await nextTick()
    expect(wrapper.find('[data-testid="api-error"]').exists()).toBe(true)
  })
})
