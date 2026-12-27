import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref, nextTick } from 'vue'
import BookingFormSheet from '../BookingFormSheet.vue'
import { calculatePricingPreview } from '@/features/booking/types'
import { addDaysIso, bookingMinStartDateIso } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import { captureAnalyticsEvent } from '@/lib/analytics'
import { getSelectOptions, setSelectValue } from '@/components/ui/__tests__/selectTestUtils'

// #318 : le formulaire lit les sanctions de fiabilité au choix de l'UGC ; aucune ici.
vi.mock('@/features/producer/services/ugcReliabilityApi', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ugcReliabilityApi: {
    getStanding: vi.fn().mockResolvedValue({ can_create: true, refusal: null, gaps_in_window: 0, warning: null, blocked_until: null, supplements: [] }),
    paySupplement: vi.fn(),
    getSupplementStatus: vi.fn(),
  },
}))

// Hoisted so the UGC submission tests can drive the resolved value.
// The 3 existing describe blocks never call createBooking, so this is inert for them.
const { createBookingMock } = vi.hoisted(() => ({ createBookingMock: vi.fn() }))

vi.mock('../../composables/useBookingCreate', () => ({
  useBookingCreate: () => ({
    createBooking: createBookingMock,
    isSubmitting: ref(false),
    error: ref(null),
    validationErrors: ref(null),
  }),
}))

// Disponibilité de la Face : aucun jour indisponible par défaut, les tests dédiés la pilotent.
const { getFaceAvailabilityMock } = vi.hoisted(() => ({ getFaceAvailabilityMock: vi.fn() }))
vi.mock('@/features/agenda/services/agendaApi', () => ({
  agendaApi: { getAgenda: vi.fn(), updateUnavailableDays: vi.fn(), getFaceAvailability: getFaceAvailabilityMock },
}))

vi.mock('@/lib/analytics', () => ({ captureAnalyticsEvent: vi.fn() }))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    success: vi.fn(),
    error: vi.fn(),
  }),
}))

// Le formulaire lit le drapeau `image_contracts_enabled` du store : absent, comportement historique.
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { userable_type: 'Producer' } }),
}))

// ProductPhotosUpload crée des préviews via URL.createObjectURL (absent de jsdom).
global.URL.createObjectURL = vi.fn(() => 'blob:mock-url')
global.URL.revokeObjectURL = vi.fn()

function makeImageFile(name = 'produit.jpg'): File {
  const file = new File(['x'], name, { type: 'image/jpeg' })
  Object.defineProperty(file, 'size', { value: 1024 })
  return file
}

/** Joint une photo produit valide via l'uploader (calque ProductPhotosUpload.spec). */
async function attachProductPhoto(wrapper: ReturnType<typeof mountForm>): Promise<void> {
  const input = wrapper.find('[data-testid="product-photos-input"]')
  Object.defineProperty(input.element, 'files', { value: [makeImageFile()], writable: true })
  await input.trigger('change')
  await flushPromises()
}

const mountForm = (propsOverride: Record<string, unknown> = {}, attachTo?: HTMLElement) =>
  mount(BookingFormSheet, {
    attachTo,
    props: {
      isOpen: true,
      faceId: '1',
      faceName: 'Jane Doe',
      tarifHoraire: 5000,
      tarifJournalier: 30000,
      ...propsOverride,
    },
    global: {
      stubs: {
        Teleport: { template: '<slot />' },
      },
    },
  })

describe('BookingFormSheet — bornes des dates', () => {
  beforeEach(() => {
    createBookingMock.mockReset()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('date_debut min = aujourd\'hui (heure du Bénin), à 10 h comme à 18 h', () => {
    // 20/10 09:00 UTC = 10:00 à Porto-Novo (UTC+1).
    vi.useFakeTimers({ now: new Date('2026-10-20T09:00:00Z'), toFake: ['Date'] })
    expect(mountForm().find('input#date_debut').attributes('min')).toBe('2026-10-20')
    // 20/10 17:00 UTC = 18:00 à Porto-Novo.
    vi.setSystemTime(new Date('2026-10-20T17:00:00Z'))
    expect(mountForm().find('input#date_debut').attributes('min')).toBe('2026-10-20')
  })

  describe('encart de demande de dernière minute', () => {
    beforeEach(() => {
      // 20/10 14:00 UTC = 15:00 à Porto-Novo.
      vi.useFakeTimers({ now: new Date('2026-10-20T14:00:00Z'), toFake: ['Date'] })
    })

    it('apparaît pour un tournage aujourd\'hui : 2 h pour payer', async () => {
      const wrapper = mountForm()
      await wrapper.find('input#date_debut').setValue('2026-10-20')
      const notice = wrapper.find('[data-testid="booking-short-notice"]')
      expect(notice.exists()).toBe(true)
      expect(notice.text()).toContain('aujourd\'hui à 17:00')
      expect(notice.text()).toContain('2 h pour payer')
    })

    it('apparaît pour un tournage demain : jusqu\'à 08 h le jour du tournage', async () => {
      const wrapper = mountForm()
      await wrapper.find('input#date_debut').setValue('2026-10-21')
      const notice = wrapper.find('[data-testid="booking-short-notice"]')
      expect(notice.exists()).toBe(true)
      expect(notice.text()).toContain('demain à 08:00')
      expect(notice.text()).toContain('08 h')
    })

    it('n\'apparaît pas pour un tournage dans 5 jours', async () => {
      const wrapper = mountForm()
      await wrapper.find('input#date_debut').setValue('2026-10-25')
      expect(wrapper.find('[data-testid="booking-short-notice"]').exists()).toBe(false)
    })

    it('n\'apparaît pas pour un UGC', async () => {
      const wrapper = mountForm()
      await wrapper.find('input#date_debut').setValue('2026-10-20')
      expect(wrapper.find('[data-testid="booking-short-notice"]').exists()).toBe(true)
      await setSelectValue(wrapper, '#type_contenu', 'UGC')
      expect(wrapper.find('[data-testid="booking-short-notice"]').exists()).toBe(false)
    })
  })

  it('date_fin min = date de début minimale tant que date_debut est vide, puis = date_debut', async () => {
    const wrapper = mountForm()
    expect(wrapper.find('input#date_fin').attributes('min')).toBe(bookingMinStartDateIso())

    const target = addDaysIso(bookingMinStartDateIso(), 5)
    await wrapper.find('input#date_debut').setValue(target)
    await nextTick()
    expect(wrapper.find('input#date_fin').attributes('min')).toBe(target)
  })

  it('affiche sous le champ date_debut l\'erreur serveur', async () => {
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { date_debut: ['Cette date n\'est pas valide. Choisissez une date ultérieure.'] },
    })
    // Heure fixée (11 h à Porto-Novo) : la date minimale ne dépend plus de l'horloge réelle.
    vi.useFakeTimers({ now: new Date('2026-10-20T10:00:00Z'), toFake: ['Date'] })
    const wrapper = mountForm({ faceId: '3f2b8c1e-9d4a-4e6b-8a1c-2d5f7e9b0a13' })
    const start = bookingMinStartDateIso()
    await wrapper.find('input#date_debut').setValue(start)
    await wrapper.find('input#date_fin').setValue(start)
    await setSelectValue(wrapper, '#lieu', 'Cotonou')
    await flushPromises()
    await wrapper.find('form').trigger('submit')
    // La validation vee-validate/zod est asynchrone : on attend l'appel réel plutôt qu'un nombre fixe
    // de ticks (sous charge, un flushPromises + setTimeout(0) ne suffisaient pas).
    await vi.waitFor(() => expect(createBookingMock).toHaveBeenCalledTimes(1), { timeout: 3000 })
    await flushPromises()

    expect(wrapper.text()).toContain('Cette date n\'est pas valide.')
  })
})

describe('BookingFormSheet — disponibilité de la Face', () => {
  const FACE_UUID = '3f2b8c1e-9d4a-4e6b-8a1c-2d5f7e9b0a13'

  /** Réponse du mois demandé : jours indisponibles fixes, filtrés sur le mois. */
  function mockUnavailable(days: string[]): void {
    getFaceAvailabilityMock.mockImplementation(async (_face: string, from: string, to: string) => ({
      data: { from, to, today: '2026-11-08', unavailable_days: days.filter((d) => d >= from && d <= to) },
    }))
  }

  beforeEach(() => {
    createBookingMock.mockReset()
    getFaceAvailabilityMock.mockReset()
    mockUnavailable([])
    // 09 nov 2026, 11 h à Porto-Novo : date minimale = 10 nov.
    vi.useFakeTimers({ now: new Date('2026-11-09T10:00:00Z'), toFake: ['Date'] })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  async function fillDates(wrapper: ReturnType<typeof mountForm>, start: string, end: string): Promise<void> {
    await wrapper.find('input#date_debut').setValue(start)
    await wrapper.find('input#date_fin').setValue(end)
    await flushPromises()
  }

  it('affiche les jours indisponibles du mois sous les dates', async () => {
    mockUnavailable(['2026-11-12', '2026-11-13', '2026-11-18', '2026-11-19', '2026-11-20', '2026-11-05'])
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillDates(wrapper, '2026-11-14', '2026-11-16')

    expect(getFaceAvailabilityMock).toHaveBeenCalledWith(FACE_UUID, '2026-11-01', '2026-11-30')
    expect(wrapper.find('[data-testid="unavailable-days-hint"]').text()).toBe(
      'Jours indisponibles en novembre : 12, 13, 18 au 20',
    )
  })

  it('charge aussi le mois de date_fin quand il diffère', async () => {
    mockUnavailable(['2026-12-02'])
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillDates(wrapper, '2026-11-27', '2026-12-01')

    expect(getFaceAvailabilityMock).toHaveBeenCalledWith(FACE_UUID, '2026-12-01', '2026-12-31')
    expect(wrapper.find('[data-testid="unavailable-days-hint"]').text()).toContain('en décembre : 2')
  })

  it('affiche une erreur en ligne sous date_debut et bloque la soumission quand la plage touche un jour indisponible', async () => {
    mockUnavailable(['2026-11-12'])
    const wrapper = mountForm({ faceId: FACE_UUID }, document.body)
    await fillDates(wrapper, '2026-11-11', '2026-11-13')
    await setSelectValue(wrapper, '#lieu', 'Cotonou')
    await flushPromises()

    expect(wrapper.text()).toContain('Cette Face est indisponible le 12 novembre. Choisissez d\'autres dates.')
    expect(wrapper.find('[data-testid="submit-booking"]').attributes('disabled')).toBeUndefined()

    await wrapper.find('form').trigger('submit')
    await vi.waitFor(() => expect(document.activeElement).toBe(wrapper.get('input#date_debut').element))
    expect(createBookingMock).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('lève le blocage quand la plage évite les jours indisponibles', async () => {
    mockUnavailable(['2026-11-12'])
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillDates(wrapper, '2026-11-11', '2026-11-13')
    expect(wrapper.text()).toContain('indisponible le 12 novembre')

    await fillDates(wrapper, '2026-11-14', '2026-11-15')
    expect(wrapper.text()).not.toContain('indisponible le 12 novembre')
    expect(wrapper.find('[data-testid="submit-booking"]').attributes('disabled')).toBeUndefined()
  })

  it('n\'affecte pas un booking UGC (pas de dates, pas de blocage, pas d\'appel)', async () => {
    mockUnavailable(['2026-11-12'])
    const wrapper = mountForm({ faceId: FACE_UUID })
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    expect(getFaceAvailabilityMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="unavailable-days-hint"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Cette Face est indisponible')
  })

  it('un jour indisponible après avoir choisi des dates puis UGC ne bloque plus', async () => {
    mockUnavailable(['2026-11-12'])
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillDates(wrapper, '2026-11-11', '2026-11-13')
    expect(wrapper.text()).toContain('indisponible le 12 novembre')

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    expect(wrapper.text()).not.toContain('Cette Face est indisponible')
  })

  it('affiche l\'erreur 422 du serveur sur date_debut comme les autres erreurs', async () => {
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { date_debut: ['Cette Face a indiqué être indisponible le 12 novembre. Choisissez d\'autres dates.'] },
    })
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillDates(wrapper, '2026-11-11', '2026-11-13')
    await setSelectValue(wrapper, '#lieu', 'Cotonou')
    await flushPromises()
    await wrapper.find('form').trigger('submit')
    await vi.waitFor(() => expect(createBookingMock).toHaveBeenCalledTimes(1), { timeout: 3000 })
    await flushPromises()

    expect(wrapper.text()).toContain('Cette Face a indiqué être indisponible le 12 novembre.')
  })
})

describe('BookingFormSheet — duration presets', () => {
  it('shows duration presets with "max" prefix in labels', () => {
    const wrapper = mountForm()
    const options = getSelectOptions(wrapper, '#duree_preset')
    const halfDay = options.find((o) => o.value === '4')
    expect(halfDay).toBeDefined()
    expect(halfDay!.label).toContain('max 4h')
  })

  it('all standard presets contain "(max" in their label', () => {
    const wrapper = mountForm()
    const options = getSelectOptions(wrapper, '#duree_preset')
    const standardPresets = options.filter((o) => o.value !== '' && o.value !== 'custom')
    for (const opt of standardPresets) {
      expect(opt.label).toMatch(/\(max \d+h\)/)
    }
  })
})

describe('BookingFormSheet — pricing preview', () => {
  it('shows pricing preview by default when a daily tariff is available', () => {
    const wrapper = mountForm()

    expect(wrapper.find('[data-testid="pricing-preview"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Total à payer')
  })

  it('does not show pricing preview when no daily tariff is provided', () => {
    const wrapper = mountForm({ tarifJournalier: null })

    expect(wrapper.find('[data-testid="pricing-preview"]').exists()).toBe(false)
  })

  it('updates the preview total when the duration preset changes', async () => {
    const wrapper = mountForm({ tarifJournalier: 40000 })

    await setSelectValue(wrapper, '#duree_preset', '8')
    await flushPromises()

    const pricing = calculatePricingPreview(40000)

    expect(wrapper.find('[data-testid="pricing-preview"]').exists()).toBe(true)
    expect(wrapper.text()).toContain(formatMoney(pricing.totalProducerPays))
    expect(wrapper.text()).toContain(formatMoney(pricing.tarifBase))
  })
})

describe('BookingFormSheet — shooting location', () => {
  it('renders a required shooting location select with Benin city options', () => {
    const wrapper = mountForm()

    const select = wrapper.get('[data-testid="lieu-select"]')
    const options = getSelectOptions(wrapper, '[data-testid="lieu-select"]')

    // Le Select shadcn n'a pas de validation native (required) : l'obligation est signalée par l'astérisque
    // et contrôlée par vee-validate.
    expect(select.attributes('data-slot')).toBe('select-trigger')
    expect(wrapper.get('label[for="lieu"]').text()).toContain('*')
    expect(options.some((option) => option.label.includes('Cotonou'))).toBe(true)
    expect(options.some((option) => option.label.includes('Porto-Novo'))).toBe(true)
  })
})

describe('BookingFormSheet — UGC', () => {
  // bookingSchema requires face_id to be a UUID — the default mountForm '1' would
  // silently fail validation (no rendered error field) and block submission.
  const FACE_UUID = '550e8400-e29b-41d4-a716-446655440000'

  const iso = (daysAhead: number): string => {
    const d = new Date()
    d.setDate(d.getDate() + daysAhead)
    return d.toISOString().slice(0, 10)
  }

  // vee-validate submit validation needs a macrotask tick, not just microtask flushes.
  const waitForValidation = async () => {
    await flushPromises()
    await nextTick()
    await new Promise((resolve) => setTimeout(resolve, 10))
    await flushPromises()
  }

  /** Selects UGC + fills a valid form, ready to submit. */
  const fillValidUgcForm = async (
    wrapper: ReturnType<typeof mountForm>,
    { hybrid = false }: { hybrid?: boolean } = {},
  ) => {
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    // UGC dotations have no shoot date/duration/location — those fields are hidden.
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
    await wrapper.find('#valeur_produit').setValue('45000')

    if (hybrid) {
      await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
      await flushPromises()
      await wrapper.find('#nombre_videos').setValue('3')
      await wrapper.find('#montant_remuneration').setValue('15000')
    }
    // Photos produit obligatoires (1-2) depuis la décision PO 2026-07-07.
    await attachProductPhoto(wrapper)
    await flushPromises()
  }

  beforeEach(() => {
    createBookingMock.mockReset()
  })

  it('sans photo (UGC) : le bouton reste actif, le clic montre l’erreur et y place le focus', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID }, document.body)

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
    await wrapper.find('#valeur_produit').setValue('45000')
    await flushPromises()

    expect(wrapper.find('[data-testid="submit-booking"]').attributes('disabled')).toBeUndefined()

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="product-photos-error"]').exists()).toBe(true)
    expect(document.activeElement).toBe(wrapper.get('[data-testid="add-product-photo"]').element)

    await attachProductPhoto(wrapper)

    expect(wrapper.find('[data-testid="product-photos-error"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('champs invalides et aucune photo : l’erreur photo s’affiche aussi, focus sur le premier champ', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID }, document.body)
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="product-photos-error"]').exists()).toBe(true)
    expect(document.activeElement).toBe(wrapper.get('#nom_produit').element)
    wrapper.unmount()
  })

  it('formulaire cash vide : focus sur la première erreur', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID }, document.body)

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(wrapper.get('input#date_debut').element)
    wrapper.unmount()
  })

  it('liste non choisie (lieu) : focus sur son déclencheur', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID }, document.body)
    const day = addDaysIso(bookingMinStartDateIso(), 5)
    await wrapper.find('input#date_debut').setValue(day)
    await wrapper.find('input#date_fin').setValue(day)
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(wrapper.get('#lieu').element)
    wrapper.unmount()
  })

  it('erreur de champ renvoyée par le serveur : focus sur ce champ', async () => {
    createBookingMock.mockResolvedValue({ success: false, errors: { valeur_produit: ['Valeur refusée'] } })
    const wrapper = mountForm({ faceId: FACE_UUID }, document.body)
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
    await wrapper.find('#valeur_produit').setValue('45000')
    await attachProductPhoto(wrapper)

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    expect(document.activeElement).toBe(wrapper.get('#valeur_produit').element)
    wrapper.unmount()
  })

  it('blocks submission and shows a French error when UGC is submitted without a photo', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID })

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
    await wrapper.find('#valeur_produit').setValue('45000')
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="product-photos-error"]').text()).toContain(
      'Au moins une photo du produit est requise.',
    )
  })

  it('reveals the UGC block and hides the cash pricing preview when UGC is selected', async () => {
    const wrapper = mountForm()

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-booking-fields"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="compensation-product"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="commission-breakdown"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="pricing-preview"]').exists()).toBe(false)
  })

  it('hides the shoot date / duration / location fields in UGC mode', async () => {
    const wrapper = mountForm()

    // Visible for a cash booking…
    expect(wrapper.find('#date_debut').exists()).toBe(true)
    expect(wrapper.find('#duree_preset').exists()).toBe(true)
    expect(wrapper.find('#lieu').exists()).toBe(true)

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    // …gone for a UGC dotation (the Face films at home, on her own schedule).
    expect(wrapper.find('#date_debut').exists()).toBe(false)
    expect(wrapper.find('#date_fin').exists()).toBe(false)
    expect(wrapper.find('#duree_preset').exists()).toBe(false)
    expect(wrapper.find('#lieu').exists()).toBe(false)
  })

  it('shows the "Payer la commission" CTA in UGC mode', async () => {
    const wrapper = mountForm()

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    expect(wrapper.find('[data-testid="submit-booking"]').text()).toContain('Payer la commission')
  })

  it('updates the pay CTA amount to the hybrid producer total when switching to hybrid', async () => {
    const wrapper = mountForm()

    await fillValidUgcForm(wrapper, { hybrid: true })

    // cash = 15 000 → producer pays cash + 10% service fee = 16 500 (computeUgcHybridProducerTotal),
    // NOT the product-only commission of 4 500 (computeUgcCommission(45 000)). The CTA must mirror
    // the "À payer maintenant" total shown in the récap.
    const cta = wrapper.find('[data-testid="submit-booking"]').text().replace(/\s/g, '')
    expect(cta).toContain('16500')
    expect(cta).not.toContain('4500')
    expect(wrapper.find('[data-testid="commission-breakdown"]').text().replace(/\s/g, '')).toContain(
      '16500',
    )
  })

  it('toggles the video count + Face remuneration fields with the compensation type', async () => {
    const wrapper = mountForm()

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    // product (default): locked "2 vidéos", no remuneration field
    expect(wrapper.text()).toContain('2 vidéos')
    expect(wrapper.find('#nombre_videos').exists()).toBe(false)
    expect(wrapper.find('#montant_remuneration').exists()).toBe(false)

    // hybrid: editable video count + remuneration field
    await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('#nombre_videos').exists()).toBe(true)
    expect(wrapper.find('#montant_remuneration').exists()).toBe(true)
  })

  it('keeps the cash flow unchanged for a non-UGC booking', () => {
    const wrapper = mountForm()

    expect(wrapper.find('[data-testid="ugc-booking-fields"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="commission-breakdown"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="pricing-preview"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="submit-booking"]').text()).toContain('Envoyer la demande')
  })

  it('submits a product-only UGC payload without video/remuneration fields', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidUgcForm(wrapper)
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    const payload = createBookingMock.mock.calls[0][0]
    expect(payload).toMatchObject({
      type_contenu: 'UGC',
      type_compensation: 'product',
      nom_produit: 'Tenue Shade Fit M',
      valeur_produit: 45000,
    })
    expect(payload).not.toHaveProperty('nombre_videos')
    expect(payload).not.toHaveProperty('montant_remuneration')
    // UGC dotations carry no shoot fields in the payload.
    expect(payload).not.toHaveProperty('date_debut')
    expect(payload).not.toHaveProperty('date_fin')
    expect(payload).not.toHaveProperty('duree_heures')
    expect(payload).not.toHaveProperty('lieu')
    expect(wrapper.emitted('success')).toBeTruthy()
    expect(wrapper.emitted('close')).toBeTruthy()
  })

  it('submits hybrid UGC payload including video count + remuneration', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidUgcForm(wrapper, { hybrid: true })
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    expect(createBookingMock.mock.calls[0][0]).toMatchObject({
      type_contenu: 'UGC',
      type_compensation: 'hybrid',
      valeur_produit: 45000,
      nombre_videos: 3,
      montant_remuneration: 15000,
    })
  })

  it('does not submit and shows an inline error when a required UGC field is invalid', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID })

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    // Fill everything valid EXCEPT valeur_produit (left empty → fails the Zod refine).
    // (UGC has no shoot date/location fields to fill.)
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="valeur_produit-error"]').exists()).toBe(true)
  })

  it('maps a 422 server error onto the matching UGC field', async () => {
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { valeur_produit: ['Valeur produit invalide côté serveur'] },
    })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidUgcForm(wrapper)
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(wrapper.find('[data-testid="valeur_produit-error"]').text()).toContain(
      'Valeur produit invalide côté serveur',
    )
  })

  it('preuve de prix (#315) : envoie le PDF et le lien joints avec la demande', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillValidUgcForm(wrapper)

    const pdf = new File(['%PDF-'], 'devis.pdf', { type: 'application/pdf' })
    const fileInput = wrapper.find('[data-testid="price-proof-file-input"]')
    Object.defineProperty(fileInput.element, 'files', { value: [pdf], writable: true })
    await fileInput.trigger('change')
    await wrapper.find('[data-testid="price-proof-add-link"]').trigger('click')
    await wrapper.find('[data-testid="price-proof-link-input"]').setValue('https://boutique.bj/tarifs')
    await wrapper.find('[data-testid="price-proof-link-confirm"]').trigger('click')

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock.mock.calls[0][0]).toMatchObject({
      price_proof_files: [pdf],
      price_proof_links: ['https://boutique.bj/tarifs'],
    })
  })

  it('preuve de prix (#315) : une erreur 422 du serveur s’affiche sous le bloc', async () => {
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { 'price_proof_files.0': ['Chaque PDF ne doit pas dépasser 10 Mo.'] },
    })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidUgcForm(wrapper)
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(wrapper.find('[data-testid="price-proof-error"]').text()).toBe('Chaque PDF ne doit pas dépasser 10 Mo.')
  })

  it('affiche le message serveur sur type_contenu quand la Face est indisponible pour l\'UGC', async () => {
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { type_contenu: ["Cette Face n'est pas disponible pour les contenus UGC."] },
    })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidUgcForm(wrapper)
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(wrapper.text()).toContain("Cette Face n'est pas disponible pour les contenus UGC.")
  })
})

describe('BookingFormSheet — rappel des tailles de la Face (UGC)', () => {
  const sizes = { taille_tshirt: 'M', taille_veste: null, taille_pantalon: 40, pointure: 42 }

  it('transmet les tailles au bloc UGC, absent hors UGC', async () => {
    const wrapper = mountForm({ faceName: 'Aïcha', clothingSizes: sizes })
    expect(wrapper.find('[data-testid="ugc-face-sizes"]').exists()).toBe(false)

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    const text = wrapper.get('[data-testid="ugc-face-sizes"]').text().replace(/\s+/g, ' ')
    expect(text).toBe("Tailles d'Aïcha : T-shirt M · Pantalon 40 · Pointure 42")
  })

  it('n\'affiche aucun rappel quand la Face n\'a renseigné aucune taille', async () => {
    const wrapper = mountForm({ faceName: 'Kossi' })
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-face-sizes"]').exists()).toBe(false)
  })
})

describe('BookingFormSheet — Face en « UGC payants uniquement »', () => {
  const FACE_UUID = '550e8400-e29b-41d4-a716-446655440000'
  const paidOnlyProps = { faceId: FACE_UUID, faceName: 'Kossi', ugcPaidOnly: true, ugcPaidOnlyMinAmount: 5000 }

  const fillUgc = async (wrapper: ReturnType<typeof mountForm>, montant: string) => {
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
    await wrapper.find('#valeur_produit').setValue('45000')
    await wrapper.find('#nombre_videos').setValue('3')
    await wrapper.find('#montant_remuneration').setValue(montant)
    await attachProductPhoto(wrapper)
    await flushPromises()
  }

  beforeEach(() => {
    createBookingMock.mockReset()
  })

  it('choisit « Produit + argent » d\'office dès le passage en UGC, « Produit seul » non sélectionnable', async () => {
    const wrapper = mountForm(paidOnlyProps)
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    expect(wrapper.find('[data-testid="compensation-hybrid"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.find('[data-testid="compensation-product"]').attributes('aria-disabled')).toBe('true')
    expect(wrapper.find('#montant_remuneration').exists()).toBe(true)

    await wrapper.find('[data-testid="compensation-product"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="compensation-hybrid"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.find('#montant_remuneration').exists()).toBe(true)
  })

  it('refuse côté client un montant sous le minimum, avec le message du serveur, sans appel', async () => {
    const wrapper = mountForm(paidOnlyProps)
    await fillUgc(wrapper, '4999')

    await wrapper.find('form').trigger('submit')
    // La validation de vee-validate se termine sur une tâche ultérieure, plus ou moins tard selon la
    // machine : on attend le résultat visible, pas un délai fixe (10 ms ne suffisaient pas en CI).
    await vi.waitFor(() => {
      expect(wrapper.find('[data-testid="montant_remuneration-error"]').exists()).toBe(true)
    })

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="montant_remuneration-error"]').text().replace(/\s/g, ' ')).toContain(
      'Le montant minimum pour cette Face est de 5 000 F CFA.',
    )
  })

  it('garde l\'erreur du minimum quand le montant est tapé puis envoyé aussitôt', async () => {
    // Régression CI : la validation du champ encore en cours effaçait une erreur posée à la main,
    // le formulaire ne partait pas et n'affichait rien.
    const wrapper = mountForm(paidOnlyProps)
    await fillUgc(wrapper, '6000')
    void wrapper.find('#montant_remuneration').setValue('4999')
    await wrapper.find('form').trigger('submit')
    await vi.waitFor(() => {
      expect(wrapper.find('[data-testid="montant_remuneration-error"]').exists()).toBe(true)
    })

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="montant_remuneration-error"]').text().replace(/\s/g, ' ')).toContain(
      'Le montant minimum pour cette Face est de 5 000 F CFA.',
    )
  })

  it('envoie le booking quand le montant atteint le minimum', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm(paidOnlyProps)
    await fillUgc(wrapper, '5000')

    await wrapper.find('form').trigger('submit')
    await vi.waitFor(() => {
      expect(createBookingMock).toHaveBeenCalledTimes(1)
    })

    expect(createBookingMock.mock.calls[0][0]).toMatchObject({
      type_compensation: 'hybrid',
      montant_remuneration: 5000,
    })
  })

  it('affiche une erreur serveur posée sur type_compensation', async () => {
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { type_compensation: ['Cette Face accepte uniquement les UGC payants : choisissez « Produit + argent ».'] },
    })
    const wrapper = mountForm(paidOnlyProps)
    await fillUgc(wrapper, '6000')

    await wrapper.find('form').trigger('submit')
    await vi.waitFor(() => {
      expect(wrapper.find('[data-testid="compensation-type-error"]').exists()).toBe(true)
    })

    expect(wrapper.find('[data-testid="compensation-type-error"]').text()).toContain('Cette Face accepte uniquement')
  })

  it('reste inchangé sans la prop : « Produit seul » par défaut et sélectionnable, pas d\'encadré', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID })
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    expect(wrapper.find('[data-testid="compensation-product"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.find('[data-testid="compensation-product"]').attributes('aria-disabled')).toBeUndefined()
    expect(wrapper.find('[data-testid="ugc-paid-only-notice"]').exists()).toBe(false)

    await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="ugc-paid-only-min-hint"]').exists()).toBe(false)
  })
})

describe('BookingFormSheet — monté déjà ouvert (chargement asynchrone)', () => {
  it('déplace le focus vers le premier champ quand le composant se monte avec isOpen=true', async () => {
    const wrapper = mount(BookingFormSheet, {
      attachTo: document.body,
      props: { isOpen: true, faceId: '1', faceName: 'Jane Doe', tarifHoraire: 5000, tarifJournalier: 30000 },
      global: { stubs: { Teleport: { template: '<slot />' } } },
    })
    await flushPromises()

    const firstInput = wrapper.find('input, select, textarea')
    expect(firstInput.exists()).toBe(true)
    expect(document.activeElement).toBe(firstInput.element)
    wrapper.unmount()
  })
})

describe('BookingFormSheet — brief facultatif (lot B12)', () => {
  const FACE_UUID = '550e8400-e29b-41d4-a716-446655440000'

  const waitForValidation = async () => {
    await flushPromises()
    await nextTick()
    await new Promise((resolve) => setTimeout(resolve, 10))
    await flushPromises()
  }

  const fillValidCashForm = async (wrapper: ReturnType<typeof mountForm>) => {
    await wrapper.find('#date_debut').setValue(addDaysIso(bookingMinStartDateIso(), 5))
    await wrapper.find('#date_fin').setValue(addDaysIso(bookingMinStartDateIso(), 5))
    await setSelectValue(wrapper, '#lieu', 'Cotonou')
    await flushPromises()
  }

  beforeEach(() => {
    createBookingMock.mockReset()
  })

  it('affiche un champ brief facultatif', () => {
    const wrapper = mountForm()
    const brief = wrapper.find('textarea#message')

    expect(brief.exists()).toBe(true)
    expect(brief.attributes('maxlength')).toBe('1000')
    expect(brief.attributes('required')).toBeUndefined()
  })

  it('envoie le brief nettoyé avec la demande', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidCashForm(wrapper)
    await wrapper.find('textarea#message').setValue('  Publicité de 30 secondes, deux tenues.  ')
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    expect(createBookingMock.mock.calls[0][0]).toMatchObject({ message: 'Publicité de 30 secondes, deux tenues.' })
  })

  it('n\'envoie pas de clé message quand le brief est vide', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidCashForm(wrapper)
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    expect(createBookingMock.mock.calls[0][0]).not.toHaveProperty('message')
  })

  it('bloque un brief contenant un numéro et explique pourquoi', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidCashForm(wrapper)
    await wrapper.find('textarea#message').setValue('Appelez-moi au 97 12 34 56')
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="message-error"]').text()).toContain('ne partagez pas de coordonnées')
  })

  it('affiche l\'erreur serveur sur le brief', async () => {
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { message: ['Refus serveur du brief'] },
    })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await fillValidCashForm(wrapper)
    await wrapper.find('textarea#message').setValue('Brief anodin')
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(wrapper.find('[data-testid="message-error"]').text()).toContain('Refus serveur du brief')
  })
})

describe('BookingFormSheet — mesure d\'usage', () => {
  const FACE_UUID = '3f2b8c1e-9d4a-4e6b-8a1c-2d5f7e9b0a13'

  beforeEach(() => {
    createBookingMock.mockReset()
    vi.mocked(captureAnalyticsEvent).mockClear()
    // 20/10 10:00 UTC = 11:00 à Porto-Novo : jour métier = 2026-10-20.
    vi.useFakeTimers({ now: new Date('2026-10-20T10:00:00Z'), toFake: ['Date'] })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  async function submitCash(wrapper: ReturnType<typeof mountForm>, start: string): Promise<void> {
    await wrapper.find('input#date_debut').setValue(start)
    await wrapper.find('input#date_fin').setValue(start)
    await setSelectValue(wrapper, '#lieu', 'Cotonou')
    await flushPromises()
    await wrapper.find('form').trigger('submit')
    await vi.waitFor(() => expect(createBookingMock).toHaveBeenCalledTimes(1), { timeout: 3000 })
    await flushPromises()
  }

  it('booking_formulaire_ouvert à l\'ouverture : au montage ouvert, puis à chaque passage de false à true', async () => {
    const wrapper = mountForm()
    const opened = () =>
      vi.mocked(captureAnalyticsEvent).mock.calls.filter(([name]) => name === 'booking_formulaire_ouvert')
    expect(opened()).toHaveLength(1)
    expect(captureAnalyticsEvent).toHaveBeenCalledWith('booking_formulaire_ouvert', {})

    await wrapper.setProps({ isOpen: false })
    expect(opened()).toHaveLength(1)

    await wrapper.setProps({ isOpen: true })
    expect(opened()).toHaveLength(2)
  })

  it('booking_formulaire_ouvert absent quand le formulaire est monté fermé', () => {
    mountForm({ isOpen: false })
    expect(captureAnalyticsEvent).not.toHaveBeenCalledWith('booking_formulaire_ouvert', expect.anything())
  })

  it('booking_demande_envoyee cash, dernière minute quand le tournage est aujourd\'hui', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'b1', date_debut: '2026-10-20T00:00:00+00:00' } })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await submitCash(wrapper, '2026-10-20')

    expect(captureAnalyticsEvent).toHaveBeenCalledWith('booking_demande_envoyee', {
      type: 'cash',
      derniere_minute: true,
    })
  })

  it('booking_demande_envoyee cash, dernière minute aussi quand le tournage est demain', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'b1', date_debut: '2026-10-21T00:00:00+00:00' } })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await submitCash(wrapper, '2026-10-21')

    expect(captureAnalyticsEvent).toHaveBeenCalledWith('booking_demande_envoyee', {
      type: 'cash',
      derniere_minute: true,
    })
  })

  it('booking_demande_envoyee cash, pas dernière minute pour un tournage après-demain', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'b1', date_debut: '2026-10-22T00:00:00+00:00' } })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await submitCash(wrapper, '2026-10-22')

    expect(captureAnalyticsEvent).toHaveBeenCalledWith('booking_demande_envoyee', {
      type: 'cash',
      derniere_minute: false,
    })
  })

  it('booking_demande_envoyee ugc : jamais dernière minute', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'b2', date_debut: null } })
    const wrapper = mountForm({ faceId: FACE_UUID })
    // Une date du jour saisie avant de basculer en UGC ne doit pas compter.
    await wrapper.find('input#date_debut').setValue('2026-10-20')
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
    await wrapper.find('#valeur_produit').setValue('45000')
    await attachProductPhoto(wrapper)
    await wrapper.find('form').trigger('submit')
    await vi.waitFor(() => expect(createBookingMock).toHaveBeenCalledTimes(1), { timeout: 3000 })
    await flushPromises()

    expect(captureAnalyticsEvent).toHaveBeenCalledWith('booking_demande_envoyee', {
      type: 'ugc',
      derniere_minute: false,
    })
  })

  it('n\'envoie pas booking_demande_envoyee quand la création échoue', async () => {
    createBookingMock.mockResolvedValue({ success: false, errors: { lieu: ['Refus'] } })
    const wrapper = mountForm({ faceId: FACE_UUID })

    await submitCash(wrapper, '2026-10-20')

    expect(captureAnalyticsEvent).not.toHaveBeenCalledWith('booking_demande_envoyee', expect.anything())
  })
})

describe('BookingFormSheet — UGC prestation (#319)', () => {
  const FACE_UUID = '550e8400-e29b-41d4-a716-446655440000'

  const waitForValidation = async () => {
    await flushPromises()
    await nextTick()
    await new Promise((resolve) => setTimeout(resolve, 10))
    await flushPromises()
  }

  const choosePrestation = async (wrapper: ReturnType<typeof mountForm>) => {
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('[data-testid="ugc-nature-prestation"]').setValue(true)
    await flushPromises()
  }

  /** Prestation valide du 22/12/2026 au 20/01/2027 (30 jours), lieu sur place. */
  const fillValidPrestation = async (
    wrapper: ReturnType<typeof mountForm>,
    { start = '2026-12-22', end = '2027-01-20' }: { start?: string; end?: string } = {},
  ) => {
    await choosePrestation(wrapper)
    await wrapper.find('#nom_produit').setValue('Soin du visage complet')
    await wrapper.find('#prestation_description').setValue('Nettoyage, gommage et masque, une heure en cabine.')
    await wrapper.find('#valeur_produit').setValue('60000')
    await wrapper.find('[data-testid="prestation-location-on_site"]').setValue(true)
    await wrapper.find('#prestation_address').setValue('Haie Vive, Cotonou')
    await wrapper.find('#validity_starts_on').setValue(start)
    await wrapper.find('#validity_ends_on').setValue(end)
    await flushPromises()
  }

  beforeEach(() => {
    createBookingMock.mockReset()
    // 22/12/2026, 10 h au Bénin.
    vi.useFakeTimers({ now: new Date('2026-12-22T09:00:00Z'), toFake: ['Date'] })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('propose un produit par défaut, puis une prestation sans photo ni taille', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID, clothingSizes: { taille_tshirt: 'M', taille_veste: null, taille_pantalon: null, pointure: null } })
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()

    const nature = wrapper.get('[data-testid="ugc-nature"]')
    expect(nature.text()).toContain('Que proposez-vous\u00A0?')
    expect(nature.text()).toContain('Un produit')
    expect(nature.text()).toContain('Vous l’envoyez à la Face par un transporteur')
    expect(nature.text()).toContain('Une prestation')
    expect(nature.text()).toContain('La Face vient chez vous, ou vous allez chez elle')
    expect((wrapper.get('[data-testid="ugc-nature-product"]').element as HTMLInputElement).checked).toBe(true)
    expect(wrapper.find('[data-testid="product-photos-upload"]').exists()).toBe(true)
    expect(wrapper.find('#prestation_description').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-face-sizes"]').exists()).toBe(true)

    await wrapper.find('[data-testid="ugc-nature-prestation"]').setValue(true)
    await flushPromises()

    expect(wrapper.find('[data-testid="product-photos-upload"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-face-sizes"]').exists()).toBe(false)
    expect(wrapper.get('label[for="nom_produit"]').text()).toContain('Nom de la prestation')
    expect(wrapper.get('label[for="valeur_produit"]').text()).toContain('Valeur déclarée')
    expect(wrapper.text()).toContain('Le prix public de la prestation. La commission UGC se calcule sur cette valeur.')
    expect(wrapper.text()).toContain('Où se passe la prestation\u00A0?')
    expect(wrapper.text()).toContain('Période de validité')
    expect(wrapper.find('[data-testid="price-proof-file-input"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="compensation-product"]').text()).toContain('UGC prestation seule')
    expect(wrapper.get('[data-testid="compensation-hybrid"]').text()).toContain('UGC payant')
    // Le bouton reste actif sans photo : une prestation n'en demande pas.
    expect(wrapper.get('[data-testid="submit-booking"]').attributes('disabled')).toBeUndefined()
  })

  it('adapte le champ d’adresse au lieu choisi', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID })
    await choosePrestation(wrapper)

    await wrapper.find('[data-testid="prestation-location-on_site"]').setValue(true)
    expect(wrapper.get('label[for="prestation_address"]').text()).toContain('Adresse')
    expect(wrapper.text()).not.toContain('La Face vous donne son adresse dans la conversation.')

    await wrapper.find('[data-testid="prestation-location-at_face_home"]').setValue(true)
    expect(wrapper.get('label[for="prestation_address"]').text()).toContain('Ville de la Face')
    expect(wrapper.text()).toContain('La Face vous donne son adresse dans la conversation.')
  })

  it('compte les jours de la période, bornes comprises', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillValidPrestation(wrapper)

    expect(wrapper.get('[data-testid="prestation-period-days"]').text()).toBe('30 jours')
    expect(wrapper.text()).toContain('Entre 7 et 60 jours.')
  })

  it.each([
    ['2026-12-27', 'Choisissez une période d’au moins 7\u00A0jours\u00A0: le 28/12/2026 au plus tôt.'],
    ['2027-02-20', 'Choisissez une période de 60\u00A0jours au plus\u00A0: le 19/02/2027 au plus tard.'],
  ])('refuse une période qui finit le %s', async (end, message) => {
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillValidPrestation(wrapper, { end })

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="validity_ends_on-error"]').text()).toBe(message)
    expect(wrapper.find('[data-testid="prestation-period-days"]').exists()).toBe(false)
  })

  it.each([
    ['2026-12-28', 7],
    ['2027-02-19', 60],
  ])('accepte une période qui finit le %s (%i jours)', async (end, days) => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillValidPrestation(wrapper, { end })
    expect(wrapper.get('[data-testid="prestation-period-days"]').text()).toBe(`${days} jours`)

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
  })

  it('refuse une période qui commence avant aujourd’hui', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillValidPrestation(wrapper, { start: '2026-12-21', end: '2027-01-20' })

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="validity_starts_on-error"]').text()).toBe(
      'La période de validité ne peut pas commencer avant aujourd’hui.',
    )
  })

  it('exige les champs de la prestation, et eux seuls', async () => {
    const wrapper = mountForm({ faceId: FACE_UUID })
    await choosePrestation(wrapper)

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="nom_produit-error"]').text()).toContain('Le nom de la prestation est obligatoire.')
    expect(wrapper.get('[data-testid="prestation_description-error"]').text()).toContain(
      'La description de la prestation est obligatoire.',
    )
    expect(wrapper.get('[data-testid="prestation-location-error"]').text()).toBe('Indiquez où se passe la prestation.')
    expect(wrapper.get('[data-testid="prestation_address-error"]').text()).toContain(
      "L'adresse de la prestation est obligatoire.",
    )
    expect(wrapper.get('[data-testid="validity_starts_on-error"]').text()).toBe(
      'La date de début de la période de validité est obligatoire.',
    )
    expect(wrapper.get('[data-testid="validity_ends_on-error"]').text()).toBe(
      'La date de fin de la période de validité est obligatoire.',
    )
    expect(wrapper.find('[data-testid="product-photos-error"]').exists()).toBe(false)
  })

  it('envoie la prestation sans photo, avec la commission d’un produit de même valeur', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillValidPrestation(wrapper)

    // 60 000 F : 5 % = 3 000 F, comme un produit.
    expect(wrapper.get('[data-testid="submit-booking"]').text().replace(/\s/g, '')).toContain('3000')
    expect(wrapper.get('[data-testid="commission-breakdown"]').text()).toContain('Valeur déclarée de la prestation')

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    const payload = createBookingMock.mock.calls[0][0]
    expect(payload).toMatchObject({
      type_contenu: 'UGC',
      type_compensation: 'product',
      ugc_nature: 'prestation',
      nom_produit: 'Soin du visage complet',
      valeur_produit: 60000,
      prestation_description: 'Nettoyage, gommage et masque, une heure en cabine.',
      prestation_location: 'on_site',
      prestation_address: 'Haie Vive, Cotonou',
      validity_starts_on: '2026-12-22',
      validity_ends_on: '2027-01-20',
    })
    expect(payload).not.toHaveProperty('product_photos')
  })

  it('n’envoie aucun champ de prestation pour un produit', async () => {
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({ faceId: FACE_UUID })
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
    await wrapper.find('#valeur_produit').setValue('45000')
    await attachProductPhoto(wrapper)
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    const payload = createBookingMock.mock.calls[0][0]
    expect(payload).not.toHaveProperty('ugc_nature')
    expect(payload).not.toHaveProperty('prestation_description')
    expect(payload).not.toHaveProperty('validity_starts_on')
    expect(payload.product_photos).toHaveLength(1)
  })

  it('affiche une erreur du serveur sous la date de fin', async () => {
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { validity_ends_on: ['Choisissez une période de 60 jours au plus : le 19/02/2027 au plus tard.'] },
    })
    const wrapper = mountForm({ faceId: FACE_UUID })
    await fillValidPrestation(wrapper)

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(wrapper.get('[data-testid="validity_ends_on-error"]').text()).toBe(
      'Choisissez une période de 60 jours au plus : le 19/02/2027 au plus tard.',
    )
  })
})
