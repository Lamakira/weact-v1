import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises, DOMWrapper } from '@vue/test-utils'
import { ref, nextTick } from 'vue'
import BookingFormSheet from '../BookingFormSheet.vue'
import { addDaysIso, bookingMinStartDateIso } from '@/lib/dates'
import { setSelectValue } from '@/components/ui/__tests__/selectTestUtils'
import { formatMoney } from '@/utils/money'
import { focusFirstError } from '@/lib/formErrors'

// #318 : le formulaire lit les sanctions de fiabilité au choix de l'UGC ; aucune ici.
vi.mock('@/features/producer/services/ugcReliabilityApi', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ugcReliabilityApi: {
    getStanding: vi.fn().mockResolvedValue({ can_create: true, refusal: null, gaps_in_window: 0, warning: null, blocked_until: null, supplements: [] }),
    paySupplement: vi.fn(),
    getSupplementStatus: vi.fn(),
  },
}))

// ProductPhotosUpload crée des préviews via URL.createObjectURL (absent de jsdom).
global.URL.createObjectURL = vi.fn(() => 'blob:mock-url')
global.URL.revokeObjectURL = vi.fn()

const { createBookingMock, requestCodeMock, refreshUserMock, authState } = await vi.hoisted(async () => ({
  createBookingMock: vi.fn(),
  refreshUserMock: vi.fn(),
  requestCodeMock: vi.fn(),
  authState: (await import('vue')).reactive({
    user: {
      userable_type: 'Producer',
      image_contracts_enabled: false,
      userable: { first_name: 'Jean', last_name: 'Producteur', display_name: 'Agence J' },
    } as Record<string, unknown>,
    refreshUser: undefined as unknown,
  }),
}))

// Liste réduite pour la vitesse (un composant Reka par option).
vi.mock('@/shared/constants/beninCities', () => {
  const BENIN_CITY_OPTIONS = ['Cotonou', 'Parakou', 'Porto-Novo'].map((value) => ({ value, label: value }))
  return {
    BENIN_CITY_OPTIONS,
    BENIN_CITY_VALUES: new Set(BENIN_CITY_OPTIONS.map((option) => option.value)),
  }
})

vi.mock('../../composables/useBookingCreate', () => ({
  useBookingCreate: () => ({
    createBooking: createBookingMock,
    isSubmitting: ref(false),
    error: ref(null),
    validationErrors: ref(null),
  }),
}))

vi.mock('@/features/agenda/services/agendaApi', () => ({
  agendaApi: {
    getAgenda: vi.fn(),
    updateUnavailableDays: vi.fn(),
    getFaceAvailability: vi.fn().mockResolvedValue({
      data: { from: '', to: '', today: '2026-11-08', unavailable_days: [] },
    }),
  },
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => authState,
}))

vi.mock('@/features/imageContract/services/imageContractApi', () => ({
  imageContractApi: { requestCode: requestCodeMock, getTemplate: vi.fn() },
}))

vi.mock('@/lib/formErrors', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/lib/formErrors')>()
  return { focusFirstError: vi.fn(actual.focusFirstError) }
})

const FACE_UUID = '550e8400-e29b-41d4-a716-446655440000'

const mountForm = (propsOverride: Record<string, unknown> = {}, attachTo?: HTMLElement) =>
  mount(BookingFormSheet, {
    attachTo,
    props: {
      isOpen: true,
      faceId: FACE_UUID,
      faceName: 'Jane Doe',
      tarifHoraire: 5000,
      tarifJournalier: 30000,
      ...propsOverride,
    },
    global: { stubs: { Teleport: { template: '<slot />' } } },
  })

const waitForValidation = async () => {
  await flushPromises()
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 10))
  await flushPromises()
}

async function fillValidCashForm(wrapper: ReturnType<typeof mountForm>) {
  const day = addDaysIso(bookingMinStartDateIso(), 5)
  await wrapper.find('#date_debut').setValue(day)
  await wrapper.find('#date_fin').setValue(day)
  await setSelectValue(wrapper, '#lieu', 'Cotonou')
  await flushPromises()
}

async function pickSupport(wrapper: ReturnType<typeof mountForm>, value: string) {
  await wrapper.find(`[data-testid="image-support-${value}"]`).trigger('click')
}

async function submitForm(wrapper: ReturnType<typeof mountForm>) {
  await wrapper.find('form').trigger('submit')
  await waitForValidation()
}

function setFlag(enabled: boolean | undefined): void {
  authState.user = {
    userable_type: 'Producer',
    userable: { first_name: 'Jean', last_name: 'Producteur', display_name: 'Agence J' },
    ...(enabled === undefined ? {} : { image_contracts_enabled: enabled }),
  }
}

authState.refreshUser = refreshUserMock

describe('BookingFormSheet : drapeau image_contracts_enabled faux', () => {
  beforeEach(() => {
    createBookingMock.mockReset()
    requestCodeMock.mockReset()
  })

  it.each([false, undefined])('rendu inchangé (drapeau %s) : ni section, ni encadré, ni fenêtre', (flag) => {
    setFlag(flag)
    const wrapper = mountForm()

    expect(wrapper.find('[data-testid="image-terms-section"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="image-contract-code-notice"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="image-contract-dialog"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="submit-booking"]').text()).toContain('Envoyer la demande')
  })

  it('envoi inchangé : aucune clé image_terms ni signature', async () => {
    setFlag(false)
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm()

    await fillValidCashForm(wrapper)
    await submitForm(wrapper)

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    const payload = createBookingMock.mock.calls[0][0]
    expect(payload).not.toHaveProperty('image_terms')
    expect(payload).not.toHaveProperty('signature')
    expect(wrapper.emitted('success')).toBeTruthy()
  })

  it.each(['', '3'])('durée personnalisée refusée (%j) : la demande ne part pas, le champ reçoit le focus', async (days) => {
    setFlag(false)
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm({}, document.body)

    await fillValidCashForm(wrapper)
    // Plage assez longue pour que seule la durée soit en cause.
    await wrapper.find('#date_fin').setValue(addDaysIso(bookingMinStartDateIso(), 12))
    await setSelectValue(wrapper, '#duree_preset', 'custom')
    await wrapper.get('#custom_days').setValue(days)
    await submitForm(wrapper)

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(wrapper.get('#custom_days').element)
    wrapper.unmount()
  })
})

describe('BookingFormSheet : relecture du compte à l\'ouverture', () => {
  it('relit le compte : une session ouverte avant l\'activation voit la section', () => {
    const refreshUser = vi.fn().mockResolvedValue(true)
    Object.assign(authState, { refreshUser })

    mountForm()

    expect(refreshUser).toHaveBeenCalledTimes(1)
    Object.assign(authState, { refreshUser: undefined })
  })

  it('422 sur image_terms alors que la section est absente : relit le compte et explique', async () => {
    setFlag(false)
    authState.refreshUser = refreshUserMock
    refreshUserMock.mockReset()
    createBookingMock.mockReset()
    refreshUserMock.mockImplementation(async () => {
      if (createBookingMock.mock.calls.length === 0) return true
      setFlag(true)
      return true
    })
    createBookingMock.mockResolvedValue({
      success: false,
      errors: { 'image_terms.finalite': ['La finalité est obligatoire.'] },
    })
    const wrapper = mountForm({}, document.body)

    await fillValidCashForm(wrapper)
    await submitForm(wrapper)

    expect(refreshUserMock).toHaveBeenCalled()
    expect(wrapper.get('[data-testid="image-terms-section"]').element.contains(document.activeElement)).toBe(true)
    authState.refreshUser = undefined
    expect(wrapper.find('[data-testid="image-terms-error"]').text()).toBe(
      "Une nouvelle étape est nécessaire : renseignez l'utilisation de l'image.",
    )
  })
})

describe('BookingFormSheet : drapeau image_contracts_enabled vrai', () => {
  beforeEach(() => {
    setFlag(true)
    createBookingMock.mockReset()
    requestCodeMock.mockReset()
  })

  it('affiche la section « Utilisation de l\'image » avec ses choix', () => {
    const wrapper = mountForm()

    const section = wrapper.find('[data-testid="image-terms-section"]')
    expect(section.text()).toContain("Utilisation de l'image")
    expect(section.find('[data-testid="image-terms-intro"]').text()).toBe(
      "La Face verra ces conditions avant d'accepter. Les droits démarrent une fois la Face payée.",
    )
    expect(wrapper.findAll('[data-testid^="image-support-"]').map((b) => b.text())).toEqual([
      'Réseaux sociaux', 'Site web', 'Télévision', 'Affichage', 'Cinéma', 'Tous supports',
    ])
    expect(wrapper.findAll('[data-testid^="image-territoire-"]').map((b) => b.text())).toEqual([
      'Bénin', "Afrique de l'Ouest", 'Monde entier',
    ])
    expect(wrapper.findAll('[data-testid^="image-duree-"]').map((b) => b.text())).toEqual(['1 an', '3 ans', '5 ans', '10 ans'])
    expect((wrapper.find('[data-testid="image-finalite"]').element as HTMLInputElement).value).toBe('Publicité')
  })

  it('affiche l\'encadré orange au-dessus du bouton « Lire et signer le contrat »', () => {
    const wrapper = mountForm()

    const notice = wrapper.find('[data-testid="image-contract-code-notice"]')
    expect(notice.text()).toContain('Un code vous sera envoyé par e-mail')
    expect(notice.text()).toContain('Vous devrez le saisir pour signer. Ouvrez votre boîte e-mail.')
    expect(notice.classes()).toEqual(expect.arrayContaining(['border-2', 'border-[#d97706]', 'bg-[#fef3c7]', 'text-[#78350f]']))
    expect(wrapper.find('[data-testid="submit-booking"]').text()).toContain('Lire et signer le contrat')

    const html = wrapper.html()
    expect(html.indexOf('image-contract-code-notice')).toBeLessThan(html.indexOf('submit-booking'))
  })

  it('sous-titre selon le moment où les droits démarrent, suivi en direct', async () => {
    const wrapper = mountForm()
    const intro = () => wrapper.get('[data-testid="image-terms-intro"]').text()
    const AFTER_PAYMENT =
      "La Face verra ces conditions avant d'accepter. Les droits démarrent une fois la Face payée."

    // UGC produit seul : réception du produit.
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    expect(intro()).toBe(
      "La Face verra ces conditions avant d'accepter. Les droits démarrent à la réception du produit par la Face.",
    )

    // Produit + argent : après le paiement.
    await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
    await flushPromises()
    expect(intro()).toBe(AFTER_PAYMENT)

    // Prestation + argent : après le paiement.
    await wrapper.find('[data-testid="ugc-nature-prestation"]').setValue(true)
    await flushPromises()
    expect(intro()).toBe(AFTER_PAYMENT)

    // Prestation seule : confirmation du passage.
    await wrapper.find('[data-testid="compensation-product"]').trigger('click')
    await flushPromises()
    expect(intro()).toBe(
      "La Face verra ces conditions avant d'accepter. Les droits démarrent à la confirmation du passage de la Face.",
    )

    // Retour au cash : le moment du paiement.
    await setSelectValue(wrapper, '#type_contenu', 'Publicité')
    await flushPromises()
    expect(intro()).toBe(AFTER_PAYMENT)
  })

  it('« Tous supports » est exclusif', async () => {
    const wrapper = mountForm()

    await pickSupport(wrapper, 'social')
    await pickSupport(wrapper, 'web')
    expect(wrapper.find('[data-testid="image-support-social"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.find('[data-testid="image-support-web"]').attributes('aria-pressed')).toBe('true')

    await pickSupport(wrapper, 'all')
    expect(wrapper.find('[data-testid="image-support-all"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.find('[data-testid="image-support-social"]').attributes('aria-pressed')).toBe('false')
    expect(wrapper.find('[data-testid="image-support-web"]').attributes('aria-pressed')).toBe('false')

    await pickSupport(wrapper, 'tv')
    expect(wrapper.find('[data-testid="image-support-all"]').attributes('aria-pressed')).toBe('false')
    expect(wrapper.find('[data-testid="image-support-tv"]').attributes('aria-pressed')).toBe('true')
  })

  it('sans finalité, l\'envoi ramène au champ Finalité', async () => {
    const wrapper = mountForm({}, document.body)

    await fillValidCashForm(wrapper)
    await wrapper.get('[data-testid="image-finalite"]').setValue('')
    await submitForm(wrapper)

    expect(wrapper.find('[data-testid="image-terms-error"]').text()).toBe("Indiquez la finalité de l'utilisation de l'image.")
    expect(document.activeElement).toBe(wrapper.get('[data-testid="image-finalite"]').element)
    wrapper.unmount()
  })

  it('refuse d\'ouvrir la signature sans support choisi', async () => {
    const wrapper = mountForm({}, document.body)

    await fillValidCashForm(wrapper)
    await submitForm(wrapper)

    expect(wrapper.find('[data-testid="image-terms-error"]').text()).toBe('Choisissez au moins un support.')
    expect(wrapper.find('[data-testid="image-contract-dialog"]').exists()).toBe(false)
    expect(createBookingMock).not.toHaveBeenCalled()
    // Le champ fautif, pas la pastille voisine du message.
    expect(document.activeElement).toBe(wrapper.get('[data-testid="image-supports"] button').element)
    wrapper.unmount()
  })

  it('refuse d\'ouvrir la signature avec une finalité vide', async () => {
    const wrapper = mountForm()

    await fillValidCashForm(wrapper)
    await pickSupport(wrapper, 'social')
    await wrapper.find('[data-testid="image-finalite"]').setValue('   ')
    await submitForm(wrapper)

    expect(wrapper.find('[data-testid="image-terms-error"]').text()).toContain('finalité')
    expect(wrapper.find('[data-testid="image-contract-dialog"]').exists()).toBe(false)
  })

  it('ouvre la fenêtre de signature sans créer le booking, nom prérempli', async () => {
    const wrapper = mountForm()

    await fillValidCashForm(wrapper)
    await pickSupport(wrapper, 'social')
    await submitForm(wrapper)

    expect(createBookingMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="image-contract-dialog"]').exists()).toBe(true)
    expect((wrapper.find('[data-testid="image-contract-name"]').element as HTMLInputElement).value).toBe('Jean Producteur')
    expect(wrapper.find('[data-testid="summary-supports"]').text()).toBe('Réseaux sociaux')
    expect(wrapper.find('[data-testid="summary-territoire"]').text()).toBe('Bénin')
    expect(wrapper.find('[data-testid="summary-duree"]').text()).toBe('1 an')
  })

  it('envoie le booking avec image_terms et signature après saisie du code', async () => {
    requestCodeMock.mockResolvedValue({ data: { sent_to: 'j•••@gmail.com', expires_at: 'x', retry_after: 60 } })
    createBookingMock.mockResolvedValue({ success: true, data: { id: 'abc' } })
    const wrapper = mountForm()

    await fillValidCashForm(wrapper)
    await pickSupport(wrapper, 'social')
    await pickSupport(wrapper, 'web')
    await wrapper.find('[data-testid="image-territoire-west_africa"]').trigger('click')
    await wrapper.find('[data-testid="image-duree-5"]').trigger('click')
    await submitForm(wrapper)

    await wrapper.find('[data-testid="image-contract-accept"]').setValue(true)
    await wrapper.find('[data-testid="image-contract-send"]').trigger('click')
    await flushPromises()
    expect(requestCodeMock).toHaveBeenCalledWith({ purpose: 'booking_request' })

    const paste = new Event('paste', { bubbles: true, cancelable: true }) as Event & { clipboardData: unknown }
    paste.clipboardData = { getData: () => '987654' }
    wrapper.find('[data-testid="code-digit-0"]').element.dispatchEvent(paste)
    await flushPromises()
    await wrapper.find('[data-testid="image-contract-confirm"]').trigger('click')
    await flushPromises()

    expect(createBookingMock).toHaveBeenCalledTimes(1)
    expect(createBookingMock.mock.calls[0][0]).toMatchObject({
      face_id: FACE_UUID,
      type_contenu: 'Publicité',
      lieu: 'Cotonou',
      image_terms: {
        finalite: 'Publicité',
        supports: ['social', 'web'],
        territoire: 'west_africa',
        duree_annees: 5,
      },
      signature: { name: 'Jean Producteur', code: '987654' },
    })
    expect(wrapper.emitted('success')).toBeTruthy()
    expect(wrapper.emitted('close')).toBeTruthy()
  })

  it('code refusé : la fenêtre reste ouverte avec l\'erreur, le booking n\'est pas créé', async () => {
    requestCodeMock.mockResolvedValue({ data: { sent_to: 'j•••@gmail.com', expires_at: 'x', retry_after: 60 } })
    createBookingMock.mockResolvedValue({
      success: false,
      errorCode: 'SIGNATURE_CODE_INVALID',
      message: 'Code invalide',
      errors: {},
    })
    const wrapper = mountForm()

    await fillValidCashForm(wrapper)
    await pickSupport(wrapper, 'cinema')
    await submitForm(wrapper)
    await wrapper.find('[data-testid="image-contract-accept"]').setValue(true)
    await wrapper.find('[data-testid="image-contract-send"]').trigger('click')
    await flushPromises()
    const paste = new Event('paste', { bubbles: true, cancelable: true }) as Event & { clipboardData: unknown }
    paste.clipboardData = { getData: () => '111111' }
    wrapper.find('[data-testid="code-digit-0"]').element.dispatchEvent(paste)
    await flushPromises()
    await wrapper.find('[data-testid="image-contract-confirm"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="image-contract-error"]').text()).toBe(
      "Ce code n'est pas le bon. Vérifiez-le et réessayez.",
    )
    expect(wrapper.find('[data-testid="image-contract-dialog"]').exists()).toBe(true)
    expect(wrapper.emitted('success')).toBeFalsy()
  })

  it('nom de signature refusé : la fenêtre reste ouverte avec le message', async () => {
    requestCodeMock.mockResolvedValue({ data: { sent_to: 'j•••@gmail.com', expires_at: 'x', retry_after: 60 } })
    createBookingMock.mockResolvedValue({
      success: false,
      errorCode: 'VALIDATION_ERROR',
      message: 'Invalide',
      errors: { 'signature.name': ['Le nom ne doit pas contenir de numéro ni de lien.'] },
    })
    vi.mocked(focusFirstError).mockClear()
    const wrapper = mountForm({}, document.body)

    await fillValidCashForm(wrapper)
    await pickSupport(wrapper, 'social')
    await submitForm(wrapper)
    await wrapper.find('[data-testid="image-contract-accept"]').setValue(true)
    await wrapper.find('[data-testid="image-contract-send"]').trigger('click')
    await flushPromises()
    const paste = new Event('paste', { bubbles: true, cancelable: true }) as Event & { clipboardData: unknown }
    paste.clipboardData = { getData: () => '123456' }
    wrapper.find('[data-testid="code-digit-0"]').element.dispatchEvent(paste)
    await flushPromises()
    await wrapper.find('[data-testid="image-contract-confirm"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="image-contract-dialog"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="image-contract-error"]').text()).toBe(
      'Le nom ne doit pas contenir de numéro ni de lien.',
    )
    expect(wrapper.find('[data-testid="image-contract-edit-name"]').exists()).toBe(true)
    // La fenêtre reste ouverte : le formulaire derrière ne vole pas le focus.
    expect(focusFirstError).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('erreur de champ du booking : ferme la fenêtre et l\'affiche sur le formulaire', async () => {
    requestCodeMock.mockResolvedValue({ data: { sent_to: 'j•••@gmail.com', expires_at: 'x', retry_after: 60 } })
    createBookingMock.mockResolvedValue({
      success: false,
      errorCode: 'VALIDATION_ERROR',
      message: 'Invalide',
      errors: { date_debut: ['Date refusée par le serveur'] },
    })
    const wrapper = mountForm()

    await fillValidCashForm(wrapper)
    await pickSupport(wrapper, 'social')
    await submitForm(wrapper)
    await wrapper.find('[data-testid="image-contract-accept"]').setValue(true)
    await wrapper.find('[data-testid="image-contract-send"]').trigger('click')
    await flushPromises()
    const paste = new Event('paste', { bubbles: true, cancelable: true }) as Event & { clipboardData: unknown }
    paste.clipboardData = { getData: () => '123456' }
    wrapper.find('[data-testid="code-digit-0"]').element.dispatchEvent(paste)
    await flushPromises()
    await wrapper.find('[data-testid="image-contract-confirm"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="image-contract-dialog"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Date refusée par le serveur')
  })

  // Vrai Teleport : le stub ci-dessus remonte le formulaire à chaque changement de fenêtre,
  // alors que la prise de focus vise le formulaire resté en place.
  it('erreur de champ après signature : focus sur ce champ une fois la fenêtre fermée', async () => {
    requestCodeMock.mockResolvedValue({ data: { sent_to: 'j•••@gmail.com', expires_at: 'x', retry_after: 60 } })
    createBookingMock.mockResolvedValue({
      success: false,
      errorCode: 'VALIDATION_ERROR',
      message: 'Invalide',
      errors: { date_debut: ['Date refusée par le serveur'] },
    })
    const wrapper = mount(BookingFormSheet, {
      props: { isOpen: true, faceId: FACE_UUID, faceName: 'Jane Doe', tarifHoraire: 5000, tarifJournalier: 30000 },
      attachTo: document.body,
    })
    const get = (selector: string) => new DOMWrapper(document.querySelector<HTMLElement>(selector)!)
    const day = addDaysIso(bookingMinStartDateIso(), 5)
    await get('#date_debut').setValue(day)
    await get('#date_fin').setValue(day)
    await setSelectValue(wrapper, '#lieu', 'Cotonou')
    await get('[data-testid="image-support-social"]').trigger('click')
    // Comme au clic : le bouton a le focus, c'est à lui que la fenêtre le rendra en se fermant.
    await flushPromises()
    ;(get('[data-testid="submit-booking"]').element as HTMLElement).focus()
    await get('form').trigger('submit')
    await waitForValidation()
    await get('[data-testid="image-contract-accept"]').setValue(true)
    await get('[data-testid="image-contract-send"]').trigger('click')
    await flushPromises()
    const paste = new Event('paste', { bubbles: true, cancelable: true }) as Event & { clipboardData: unknown }
    paste.clipboardData = { getData: () => '123456' }
    get('[data-testid="code-digit-0"]').element.dispatchEvent(paste)
    await flushPromises()
    await get('[data-testid="image-contract-confirm"]').trigger('click')
    await waitForValidation()

    expect(document.querySelector('[data-testid="image-contract-dialog"]')).toBeNull()
    expect(document.activeElement).toBe(document.querySelector('input#date_debut'))
    wrapper.unmount()
  })
})

describe('BookingFormSheet : contrepartie affichée dans la fenêtre de signature', () => {
  beforeEach(() => {
    setFlag(true)
    createBookingMock.mockReset()
    requestCodeMock.mockReset()
  })

  const plain = (text: string): string => text.replace(/[\u00a0\u202f]/g, ' ')

  // Lignes de cachet/produit (le net, réservé à la Face, a son propre élément).
  const contrepartieLines = (wrapper: ReturnType<typeof mountForm>): string[] =>
    wrapper
      .findAll('[data-testid="summary-contrepartie"] > span:not([data-testid="summary-net"])')
      .map((span) => plain(span.text()))

  async function fillUgc(wrapper: ReturnType<typeof mountForm>, hybrid: boolean): Promise<void> {
    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('#nom_produit').setValue('Tenue Shade Fit M')
    await wrapper.find('#valeur_produit').setValue('45000')
    if (hybrid) {
      await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
      await flushPromises()
      await wrapper.find('#nombre_videos').setValue('3')
      await wrapper.find('#montant_remuneration').setValue('15000')
    }
    const input = wrapper.find('[data-testid="product-photos-input"]')
    const file = new File(['x'], 'produit.jpg', { type: 'image/jpeg' })
    Object.defineProperty(file, 'size', { value: 1024 })
    Object.defineProperty(input.element, 'files', { value: [file], writable: true })
    await input.trigger('change')
    await flushPromises()
    await pickSupport(wrapper, 'social')
    await submitForm(wrapper)
  }

  it('cash : cachet brut avant commission, sans ligne net', async () => {
    const wrapper = mountForm()

    await fillValidCashForm(wrapper)
    await pickSupport(wrapper, 'social')
    await submitForm(wrapper)

    // Durée par défaut 4 h sur un tarif journalier de 30 000 (8 h) : 15 000 avant commission.
    expect(contrepartieLines(wrapper)).toEqual([
      plain(`Cachet : ${formatMoney(15000)}, avant commission WeAct`),
    ])
    expect(wrapper.find('[data-testid="summary-net"]').exists()).toBe(false)
  })

  it('cash sans estimation de tarif : cachet selon le tarif de la Face', async () => {
    const wrapper = mountForm({ tarifJournalier: 0 })

    await fillValidCashForm(wrapper)
    await pickSupport(wrapper, 'social')
    await submitForm(wrapper)

    expect(contrepartieLines(wrapper)).toEqual([
      'Cachet selon le tarif de la Face, avant commission WeAct',
    ])
  })

  it('UGC hybride : produit remis puis cachet', async () => {
    const wrapper = mountForm()

    await fillUgc(wrapper, true)

    expect(contrepartieLines(wrapper)).toEqual([
      plain(`Produit remis : Tenue Shade Fit M (valeur ${formatMoney(45000)})`),
      plain(`Cachet : ${formatMoney(15000)}, avant commission WeAct`),
    ])
    expect(wrapper.find('[data-testid="summary-net"]').exists()).toBe(false)
  })

  it('UGC produit seul : une seule ligne produit', async () => {
    const wrapper = mountForm()

    await fillUgc(wrapper, false)

    expect(contrepartieLines(wrapper)).toEqual([
      plain(`Produit remis : Tenue Shade Fit M (valeur ${formatMoney(45000)})`),
    ])
    expect(wrapper.find('[data-testid="summary-net"]').exists()).toBe(false)
  })

  it('UGC prestation : « Prestation offerte » au lieu de « Produit remis »', async () => {
    const wrapper = mountForm()

    await setSelectValue(wrapper, '#type_contenu', 'UGC')
    await flushPromises()
    await wrapper.find('[data-testid="ugc-nature-prestation"]').setValue(true)
    await flushPromises()
    await wrapper.find('#nom_produit').setValue('Soin du visage complet')
    await wrapper.find('#prestation_description').setValue('Nettoyage, gommage et masque, une heure en cabine.')
    await wrapper.find('#valeur_produit').setValue('60000')
    await wrapper.find('[data-testid="prestation-location-on_site"]').setValue(true)
    await wrapper.find('#prestation_address').setValue('Haie Vive, Cotonou')
    await wrapper.find('#validity_starts_on').setValue('2030-01-10')
    await wrapper.find('#validity_ends_on').setValue('2030-01-20')
    await flushPromises()
    await pickSupport(wrapper, 'social')
    await submitForm(wrapper)

    expect(contrepartieLines(wrapper)).toEqual([
      plain(`Prestation offerte : Soin du visage complet (valeur ${formatMoney(60000)})`),
    ])
  })
})
