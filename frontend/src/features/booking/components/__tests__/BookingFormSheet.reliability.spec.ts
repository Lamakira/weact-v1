import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { nextTick } from 'vue'
import BookingFormSheet from '../BookingFormSheet.vue'
import { setSelectValue } from '@/components/ui/__tests__/selectTestUtils'

/**
 * Sanctions de fiabilité (#318, maquette P6) dans le formulaire de booking : un Producteur bloqué
 * voit le refus dès qu'il choisit l'UGC, et le refus du serveur s'affiche au même endroit. Un
 * booking cash n'est jamais concerné.
 */

const BLOCKED = "Vous ne pouvez plus proposer d'UGC : 2 écarts de valeur ont été prouvés en 12 mois. Vous pourrez de nouveau en proposer le 4 mars 2027. Vos deals en cours continuent normalement."
const UNPAID = "Vous ne pouvez plus proposer d'UGC tant que le complément de commission de 3 500 F CFA n'est pas payé. Vos deals en cours continuent normalement."

// Le composable expose `error` et `errorCode` : le test les pose comme le ferait une 422.
const { createBookingMock, failure } = vi.hoisted(() => ({
  createBookingMock: vi.fn(),
  failure: { set: (_message: string | null, _code: string | null): void => {} },
}))
vi.mock('../../composables/useBookingCreate', async () => {
  const { ref: vueRef } = await import('vue')
  const error = vueRef<string | null>(null)
  const code = vueRef<string | null>(null)
  failure.set = (message, value) => {
    error.value = message
    code.value = value
  }
  return {
    useBookingCreate: () => ({
      createBooking: createBookingMock,
      isSubmitting: vueRef(false),
      error,
      errorCode: code,
      validationErrors: vueRef(null),
    }),
  }
})

const { getStandingMock } = vi.hoisted(() => ({ getStandingMock: vi.fn() }))
vi.mock('@/features/producer/services/ugcReliabilityApi', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ugcReliabilityApi: { getStanding: getStandingMock, paySupplement: vi.fn(), getSupplementStatus: vi.fn() },
}))
vi.mock('@/features/agenda/services/agendaApi', () => ({
  agendaApi: { getAgenda: vi.fn(), updateUnavailableDays: vi.fn(), getFaceAvailability: vi.fn().mockResolvedValue({ data: [] }) },
}))
vi.mock('@/lib/analytics', () => ({ captureAnalyticsEvent: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { userable_type: 'Producer' } }) }))

global.URL.createObjectURL = vi.fn(() => 'blob:mock-url')
global.URL.revokeObjectURL = vi.fn()

const FACE_UUID = '550e8400-e29b-41d4-a716-446655440000'

const standing = (overrides: Record<string, unknown> = {}) => ({
  can_create: true,
  refusal: null,
  gaps_in_window: 0,
  warning: null,
  blocked_until: null,
  supplements: [],
  ...overrides,
})

const mountForm = () =>
  mount(BookingFormSheet, {
    props: { isOpen: true, faceId: FACE_UUID, faceName: 'Jane Doe', tarifHoraire: 5000, tarifJournalier: 30000 },
    global: { stubs: { Teleport: { template: '<slot />' }, RouterLink: { template: '<a><slot /></a>' } } },
    attachTo: document.body,
  })

/** Remplit un UGC produit seul valide (nom, valeur, une photo). */
async function fillValidUgc(wrapper: ReturnType<typeof mountForm>): Promise<void> {
  await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
  await wrapper.find('#valeur_produit').setValue('45000')
  const input = wrapper.find('[data-testid="product-photos-input"]')
  const file = new File(['x'], 'produit.jpg', { type: 'image/jpeg' })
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

const read = (text: string): string => text.replace(/\s+/g, ' ').trim()

beforeEach(() => {
  createBookingMock.mockReset()
  getStandingMock.mockReset()
  failure.set(null, null)
})

describe('BookingFormSheet — sanctions de fiabilité', () => {
  it('Producteur bloqué : le refus s’affiche dès le choix de l’UGC ; l’envoi reste actif et y ramène le focus', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, refusal: BLOCKED }))
    const wrapper = mountForm()
    expect(getStandingMock).not.toHaveBeenCalled()

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    expect(getStandingMock).toHaveBeenCalledTimes(1)
    const notice = wrapper.get('[data-testid="ugc-creation-blocked"]')
    expect(read(notice.text())).toBe(`${read(BLOCKED)} Ouvrir le tableau de bord`)

    await fillValidUgc(wrapper)
    const submit = wrapper.get('[data-testid="submit-booking"]')
    expect(submit.attributes('disabled')).toBeUndefined()

    await wrapper.find('form').trigger('submit')
    await settle()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(wrapper.get('[data-testid="ugc-creation-blocked"]').element)
  })

  it('un booking cash n’est jamais concerné', async () => {
    getStandingMock.mockResolvedValue(standing({ can_create: false, refusal: BLOCKED }))
    const wrapper = mountForm()
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    await setSelectValue(wrapper, '#type_contenu', 'Publicité')
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-creation-blocked"]').exists()).toBe(false)
  })

  it('rien ne bloque : pas de refus', async () => {
    getStandingMock.mockResolvedValue(standing())
    const wrapper = mountForm()
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-creation-blocked"]').exists()).toBe(false)
  })

  it('envoi refusé sans champ fautif : focus sur la bannière d’erreur', async () => {
    getStandingMock.mockResolvedValue(standing())
    createBookingMock.mockImplementation(async () => {
      failure.set('Une erreur est survenue', null)
      return { success: false, message: 'Une erreur est survenue' }
    })
    const wrapper = mountForm()
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await fillValidUgc(wrapper)

    await wrapper.find('form').trigger('submit')
    await settle()

    expect(document.activeElement).toBe(wrapper.get('[data-testid="api-error"]').element)
  })

  it('le refus du serveur à l’envoi s’affiche au même endroit, sans message générique', async () => {
    getStandingMock.mockResolvedValue(standing())
    createBookingMock.mockImplementation(async () => {
      failure.set('Les données fournies ne sont pas valides', 'UGC_CREATION_BLOCKED')
      return { success: false, errors: { ugc: [UNPAID] }, message: 'Les données fournies ne sont pas valides', errorCode: 'UGC_CREATION_BLOCKED' }
    })
    const wrapper = mountForm()
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await fillValidUgc(wrapper)

    await wrapper.find('form').trigger('submit')
    await settle()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    expect(read(wrapper.get('[data-testid="ugc-creation-blocked"]').text())).toContain(read(UNPAID))
    expect(document.activeElement).toBe(wrapper.get('[data-testid="ugc-creation-blocked"]').element)
    expect(wrapper.find('[data-testid="api-error"]').exists()).toBe(false)

    // Témoin : toute autre erreur garde le message générique.
    failure.set('Les données fournies ne sont pas valides', 'VALIDATION_ERROR')
    await nextTick()
    expect(wrapper.find('[data-testid="api-error"]').exists()).toBe(true)
  })
})
