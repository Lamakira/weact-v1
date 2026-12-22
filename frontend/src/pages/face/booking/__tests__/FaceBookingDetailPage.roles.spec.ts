import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import FaceBookingDetailPage from '../FaceBookingDetailPage.vue'
import { BookingStatus } from '@/features/booking/types'

/**
 * Lot C6 — page booking adaptée au rôle : titre, carte de l'autre partie, « Et ensuite ? »,
 * action principale unique et temps réel, par rôle et par statut.
 */

const mockBooking = ref<Record<string, unknown> | null>(null)
const mockFetchBooking = vi.fn()
const mockUserableType = ref('Face')
const mockUserId = ref(1)

const echoMock = vi.hoisted(() => {
  const handlers: Record<string, () => void> = {}
  const channel = {
    listen: vi.fn((event: string, callback: () => void) => {
      handlers[event] = callback
      return channel
    }),
    stopListening: vi.fn(() => channel),
  }
  return { handlers, channel, privateMock: vi.fn(() => channel) }
})

vi.mock('@/plugins/echo', () => ({ echo: { private: echoMock.privateMock } }))

vi.mock('@/features/booking/services/bookingApi', () => ({
  bookingApi: { checkPaymentStatus: vi.fn(), checkCommissionStatus: vi.fn() },
}))

vi.mock('@/features/booking/composables', () => ({
  useBookingDetail: () => ({
    booking: mockBooking,
    isLoading: ref(false),
    error: ref(null),
    fetchBooking: mockFetchBooking,
    notFound: ref(false),
    refresh: vi.fn(),
  }),
  useBookingActions: () => ({
    isConfirming: ref(false),
    isAccepting: ref(false),
    isRefusing: ref(false),
    isCancelling: ref(false),
    isReportingNoShow: ref(false),
    isContesting: ref(false),
    error: ref(null),
    errorCode: ref(null),
    errorStatus: ref(null),
    confirm: vi.fn(),
    accept: vi.fn(),
    refuse: vi.fn(),
    cancel: vi.fn(),
    reportNoShow: vi.fn(),
    contest: vi.fn(),
    clearError: vi.fn(),
  }),
}))

vi.mock('@/composables/useUgcShipment', () => ({
  useUgcShipment: () => ({
    isSubmitting: ref(false),
    error: ref(null),
    errorCode: ref(null),
    confirmShipment: vi.fn(),
    confirmReceipt: vi.fn(),
    clearError: vi.fn(),
  }),
}))

vi.mock('@/composables/useUgcDeliverable', () => ({
  useUgcDeliverable: () => ({
    isUploading: ref(false),
    uploadProgress: ref(null),
    error: ref(null),
    errorCode: ref(null),
    uploadDeliverable: vi.fn(),
    validateFile: vi.fn(() => ({ valid: true })),
    clearError: vi.fn(),
  }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: {
      get id() {
        return mockUserId.value
      },
      get userable_type() {
        return mockUserableType.value
      },
    },
  }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

const HOUR = 3600 * 1000

function makeBooking(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 'booking-uuid-1',
    realtime_channel_key: 7,
    face_id: 1,
    producer_id: 2,
    status: 'pending',
    date_debut: new Date(Date.now() + 5 * 24 * HOUR).toISOString(),
    date_fin: new Date(Date.now() + 5 * 24 * HOUR).toISOString(),
    duree_heures: 8,
    type_contenu: 'Publicité',
    lieu: 'Cotonou',
    tarif_base: 100000,
    montant_face_recoit: 85000,
    montant_total_producteur: 110000,
    cancellation_reason: null,
    custom_cancellation_reason: null,
    accepted_at: null,
    can_accept: false,
    can_refuse: false,
    can_pay: false,
    can_rate: false,
    my_rating: null,
    face: {
      id: 1,
      userable_type: 'Face',
      userable: {
        prenom: 'Adjoua',
        nom: 'Kouassi',
        username: 'adjoua',
        ville: 'Cotonou',
        average_rating: 4.8,
        ratings_count: 23,
        has_elite_badge: true,
        thumbnail_url: null,
        profile_photo_url: null,
      },
    },
    producer: {
      id: 2,
      userable_type: 'Producer',
      userable: {
        display_name: 'Tropical Bénin',
        type: 'agency',
        average_rating: 4.6,
        ratings_count: 9,
        thumbnail_url: null,
        profile_photo_url: null,
      },
    },
    ...overrides,
  }
}

function shipment(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 'envoi-1',
    transporteur: 'Gozem',
    numero_suivi: 'GZ-47702',
    note_envoi: null,
    tunnel_status: 'shipped',
    tunnel_status_label: 'Produit expédié',
    shipped_at: '2026-12-04T14:10:00+00:00',
    recu_le: null,
    unboxing_deadline_at: null,
    avis_deadline_at: null,
    destinataire: { nom: 'Adjoua Kouassi', ville: 'Cotonou', pays: 'Bénin' },
    reception_photos: [],
    ...overrides,
  }
}

async function mountAs(role: 'producer' | 'face', booking: Record<string, unknown>) {
  mockUserableType.value = role === 'face' ? 'Face' : 'Producer'
  mockUserId.value = role === 'face' ? 1 : 2
  mockBooking.value = booking

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/face/bookings', name: 'face-bookings', component: { template: '<div/>' } },
      { path: '/producer/bookings', name: 'producer-bookings', component: { template: '<div/>' } },
      { path: '/face/bookings/:id', name: 'face-booking-detail', component: FaceBookingDetailPage },
      { path: '/pricing', name: 'pricing', component: { template: '<div/>' } },
      { path: '/producer/ugc/validation', name: 'producer-ugc-validation', component: { template: '<div/>' } },
    ],
  })
  await router.push('/face/bookings/booking-uuid-1')
  await router.isReady()

  const wrapper = mount(FaceBookingDetailPage, {
    global: {
      plugins: [router],
      stubs: {
        PaymentOverlay: true,
        UgcPaymentOverlay: true,
        UgcEngagementModal: true,
        UgcBookingTimeline: true,
        UgcShipmentForm: true,
        UgcShipmentTrackingCard: true,
        UgcFaceTrackingCard: true,
        ConfirmModal: true,
        BookingPricingBreakdown: true,
        BookingChat: true,
        CancellationDialog: true,
        BookingRatingForm: true,
      },
    },
  })
  await flushPromises()
  return wrapper
}

const text = (wrapper: Awaited<ReturnType<typeof mountAs>>, testid: string) => wrapper.find(`[data-testid="${testid}"]`).text()
const primaryButtons = (wrapper: Awaited<ReturnType<typeof mountAs>>) =>
  wrapper.findAll('[data-testid="booking-primary-action"] button')

beforeEach(() => {
  mockBooking.value = null
  mockFetchBooking.mockReset()
  echoMock.privateMock.mockClear()
  echoMock.channel.listen.mockClear()
  echoMock.channel.stopListening.mockClear()
  for (const key of Object.keys(echoMock.handlers)) delete echoMock.handlers[key]
})

describe('page booking — titre et pastille selon le rôle', () => {
  it('Producer, demande en attente : « Demande envoyée à {prénom} »', async () => {
    const wrapper = await mountAs('producer', makeBooking({ status: 'pending' }))

    expect(text(wrapper, 'booking-title')).toBe('Demande envoyée à Adjoua')
    expect(text(wrapper, 'booking-pill')).toBe('En attente de réponse')
    expect(wrapper.text()).not.toContain('Demande de booking')
    wrapper.unmount()
  })

  it('Face, demande en attente : « Nouvelle demande de {producteur} »', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'pending', can_accept: true, can_refuse: true }))

    expect(text(wrapper, 'booking-title')).toBe('Nouvelle demande de Tropical Bénin')
    expect(text(wrapper, 'booking-pill')).toBe('Réponse attendue')
    wrapper.unmount()
  })

  it('Producer, booking accepté : « {prénom} a accepté : payez avant {heure} »', async () => {
    const wrapper = await mountAs(
      'producer',
      makeBooking({
        status: 'accepted',
        can_pay: true,
        accepted_at: new Date().toISOString(),
        payment_deadline: '2099-10-20T14:00:00+01:00',
      }),
    )

    expect(text(wrapper, 'booking-title')).toBe('Adjoua a accepté : payez avant 14:00')
    wrapper.unmount()
  })

  it('Face, booking accepté : « Booking accepté : en attente du paiement »', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'accepted', accepted_at: new Date().toISOString() }))

    expect(text(wrapper, 'booking-title')).toBe('Booking accepté : en attente du paiement')
    wrapper.unmount()
  })

  it.each([
    ['producer', 'paid', 'Booking confirmé avec Adjoua', 'Paiement sécurisé'],
    ['face', 'paid', 'Booking confirmé avec Tropical Bénin', 'Paiement sécurisé'],
    ['producer', 'completed', 'Booking terminé avec Adjoua', 'Terminé'],
    ['face', 'completed', 'Booking terminé avec Tropical Bénin', 'Terminé'],
    ['face', 'expired', 'Demande expirée sans réponse', 'Expirée'],
    ['producer', 'refused', 'Adjoua a refusé la demande', 'Refusée'],
    ['face', 'cancelled_by_producer', 'Booking annulé par Tropical Bénin', 'Annulée'],
    ['producer', 'no_show', "Absence d'Adjoua signalée", 'Absence signalée'],
  ] as const)('%s, statut %s : « %s »', async (role, status, expectedTitle, expectedPill) => {
    const wrapper = await mountAs(role, makeBooking({ status, date_debut: new Date(Date.now() - 24 * HOUR).toISOString() }))

    expect(text(wrapper, 'booking-title')).toBe(expectedTitle)
    expect(text(wrapper, 'booking-pill')).toBe(expectedPill)
    wrapper.unmount()
  })
})

describe('page booking — carte de l’autre partie', () => {
  it('le Producer voit la Face : nom complet, palier, ville, note et nombre d’avis', async () => {
    const wrapper = await mountAs('producer', makeBooking())

    expect(text(wrapper, 'booking-other-party-name')).toContain('Adjoua Kouassi')
    const meta = text(wrapper, 'booking-other-party-meta')
    expect(meta).toContain('Face Élite')
    expect(meta).toContain('Cotonou')
    expect(meta).toContain('4,8')
    expect(meta).toContain('(23 avis)')
    wrapper.unmount()
  })

  it('la Face voit le Producteur : nom, type, note', async () => {
    const wrapper = await mountAs('face', makeBooking())

    expect(text(wrapper, 'booking-other-party-name')).toContain('Tropical Bénin')
    const meta = text(wrapper, 'booking-other-party-meta')
    expect(meta).toContain('Producteur')
    expect(meta).toContain('Agence')
    expect(meta).toContain('4,6')
    expect(meta).toContain('(9 avis)')
    wrapper.unmount()
  })

  it('sans avis : « Pas encore noté »', async () => {
    const booking = makeBooking()
    ;(booking.face as { userable: Record<string, unknown> }).userable.average_rating = null
    ;(booking.face as { userable: Record<string, unknown> }).userable.ratings_count = 0
    const wrapper = await mountAs('producer', booking)

    expect(text(wrapper, 'booking-other-party-meta')).toContain('Pas encore noté')
    wrapper.unmount()
  })
})

describe('page booking — « Et ensuite ? »', () => {
  it('Face, demande en attente : à elle d’agir, avec un décompte', async () => {
    const wrapper = await mountAs(
      'face',
      makeBooking({
        status: 'pending',
        can_accept: true,
        face_response_deadline: new Date(Date.now() + 26 * HOUR).toISOString(),
      }),
    )

    expect(text(wrapper, 'booking-next-headline')).toMatch(/^Répondez avant le /)
    expect(text(wrapper, 'booking-next-who')).toBe("À vous d'agir")
    expect(text(wrapper, 'booking-next-countdown')).toMatch(/^Reste 1 j/)
    wrapper.unmount()
  })

  it('Producer, booking accepté : « Payez pour confirmer le booking », décompte jusqu’à l’échéance', async () => {
    const wrapper = await mountAs(
      'producer',
      makeBooking({
        status: 'accepted',
        can_pay: true,
        accepted_at: new Date().toISOString(),
        payment_deadline: new Date(Date.now() + 3 * HOUR + 40 * 60000).toISOString(),
      }),
    )

    expect(text(wrapper, 'booking-next-headline')).toBe('Payez pour confirmer le booking')
    expect(text(wrapper, 'booking-next-countdown')).toMatch(/^Reste 3 h/)
    wrapper.unmount()
  })

  it('booking terminé : aucun décompte', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'completed' }))

    expect(wrapper.find('[data-testid="booking-next-countdown"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('page booking — une seule action principale par état', () => {
  it('Face, demande en attente : Accepter (Refuser reste secondaire)', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'pending', can_accept: true, can_refuse: true }))

    const buttons = primaryButtons(wrapper)
    expect(buttons).toHaveLength(1)
    expect(buttons[0].text()).toBe('Accepter')
    expect(wrapper.findAll('button').some((b) => b.text().startsWith('Refuser'))).toBe(true)
    expect(text(wrapper, 'booking-action-bar')).toContain('Accepter')
    wrapper.unmount()
  })

  it('Producer, booking accepté : Payer {montant}', async () => {
    const wrapper = await mountAs(
      'producer',
      makeBooking({ status: 'accepted', can_pay: true, accepted_at: new Date().toISOString() }),
    )

    const buttons = primaryButtons(wrapper)
    expect(buttons).toHaveLength(1)
    expect(buttons[0].text()).toMatch(/^Payer\s+110\s000\sF\sCFA$/)
    wrapper.unmount()
  })

  it('Producer, demande en attente (cash) : seule action possible = Annuler la demande, en retrait', async () => {
    const wrapper = await mountAs('producer', makeBooking({ status: 'pending' }))

    const buttons = primaryButtons(wrapper)
    expect(buttons).toHaveLength(1)
    expect(buttons[0].text()).toBe('Annuler la demande')
    expect(buttons[0].classes()).toContain('border-gray-300')
    wrapper.unmount()
  })

  it('Producer, tournage passé : Confirmer la réalisation, Signaler une absence reste secondaire', async () => {
    const wrapper = await mountAs(
      'producer',
      makeBooking({ status: 'paid', date_debut: new Date(Date.now() - 3 * 24 * HOUR).toISOString() }),
    )

    const buttons = primaryButtons(wrapper)
    expect(buttons).toHaveLength(1)
    expect(buttons[0].text()).toBe('Confirmer la réalisation')
    expect(wrapper.find('[data-testid="report-no-show-btn"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('Producer, booking payé avant le tournage : Ouvrir le chat (confirmer reste désactivé)', async () => {
    const wrapper = await mountAs('producer', makeBooking({ status: 'paid' }))

    const buttons = primaryButtons(wrapper)
    expect(buttons).toHaveLength(1)
    expect(buttons[0].text()).toBe('Ouvrir le chat')
    // Masqué en CSS (container query) quand le chat est dans la colonne de droite : classe dédiée sur le conteneur.
    expect(wrapper.find('[data-testid="booking-primary-action"]').classes()).toContain('booking-primary-action--chat')
    wrapper.unmount()
  })

  it('l\'en-tête ne porte la classe de masquage que pour l\'action « chat »', async () => {
    const wrapper = await mountAs('producer', makeBooking({ status: 'completed', can_rate: true }))

    expect(wrapper.find('[data-testid="booking-primary-action"]').classes()).not.toContain('booking-primary-action--chat')
    wrapper.unmount()
  })

  it('booking terminé à noter : Noter {nom}', async () => {
    const wrapper = await mountAs('producer', makeBooking({ status: 'completed', can_rate: true }))

    const buttons = primaryButtons(wrapper)
    expect(buttons).toHaveLength(1)
    expect(buttons[0].text()).toBe('Noter Adjoua Kouassi')
    wrapper.unmount()
  })

  it('booking clos : aucune action principale ni barre d’action', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'expired' }))

    expect(primaryButtons(wrapper)).toHaveLength(0)
    expect(wrapper.find('[data-testid="booking-action-bar"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('page booking — messagerie fermée avant paiement', () => {
  it('affiche la note de messagerie verrouillée tant que le booking cash n’est pas payé', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'accepted', accepted_at: new Date().toISOString() }))

    expect(text(wrapper, 'booking-chat-locked')).toContain("La messagerie s'ouvre après le paiement")
    expect(wrapper.find('[data-testid="booking-chat-section"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('demande UGC : chacun lit ce qui ouvre la messagerie, à sa place', async () => {
    const ugc = makeBooking({ status: 'commission_paid', type_contenu: 'UGC' })
    const face = await mountAs('face', ugc)
    expect(text(face, 'booking-chat-locked')).toBe("La messagerie s'ouvre quand vous acceptez la demande.")
    face.unmount()

    const producer = await mountAs('producer', ugc)
    expect(text(producer, 'booking-chat-locked')).toBe("La messagerie s'ouvre quand la Face accepte la demande.")
    producer.unmount()
  })

  it('la note disparaît une fois la messagerie ouverte', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'paid' }))

    expect(wrapper.find('[data-testid="booking-chat-locked"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="booking-chat-section"]').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('page booking — temps réel', () => {
  it('s’abonne au canal du booking dès un statut non terminal (pas seulement « accepté »)', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'pending' }))
    await vi.waitFor(() => expect(echoMock.channel.listen).toHaveBeenCalled())

    expect(echoMock.privateMock).toHaveBeenCalledWith('booking.7')
    expect(Object.keys(echoMock.handlers).sort()).toEqual([
      '.booking.cancelled',
      '.booking.expired',
      '.booking.no_show_reported',
      '.booking.status_changed',
    ])
    wrapper.unmount()
  })

  it('recharge le booking à chaque événement de changement d’état', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'pending' }))
    await vi.waitFor(() => expect(echoMock.channel.listen).toHaveBeenCalled())
    mockFetchBooking.mockClear()

    for (const event of ['.booking.status_changed', '.booking.expired', '.booking.cancelled', '.booking.no_show_reported']) {
      echoMock.handlers[event]()
    }
    await flushPromises()

    expect(mockFetchBooking).toHaveBeenCalledTimes(4)
    expect(mockFetchBooking).toHaveBeenCalledWith('booking-uuid-1')
    wrapper.unmount()
  })

  it('ne s’abonne pas à un booking déjà terminal', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'completed' }))
    await flushPromises()

    expect(echoMock.channel.listen).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('se désabonne au démontage', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'accepted' }))
    await vi.waitFor(() => expect(echoMock.channel.listen).toHaveBeenCalled())

    wrapper.unmount()
    await vi.waitFor(() => expect(echoMock.channel.stopListening).toHaveBeenCalledTimes(4))
  })

  it('se désabonne quand le booking devient terminal, puis ne réagit plus', async () => {
    const wrapper = await mountAs('face', makeBooking({ status: 'pending' }))
    await vi.waitFor(() => expect(echoMock.channel.listen).toHaveBeenCalled())

    mockBooking.value = makeBooking({ status: 'refused' })
    await flushPromises()

    await vi.waitFor(() => expect(echoMock.channel.stopListening).toHaveBeenCalledTimes(4))
    wrapper.unmount()
  })

  it('un changement de statut reçu met à jour titre et pastille', async () => {
    const wrapper = await mountAs('producer', makeBooking({ status: 'pending' }))
    expect(text(wrapper, 'booking-title')).toBe('Demande envoyée à Adjoua')

    mockBooking.value = makeBooking({ status: 'accepted', can_pay: true, accepted_at: new Date().toISOString() })
    await flushPromises()

    expect(text(wrapper, 'booking-title')).toContain('Adjoua a accepté')
    expect(text(wrapper, 'booking-pill')).toBe('À payer')
    wrapper.unmount()
  })
})

describe('Annulation : proposée seulement quand le serveur l’accepte', () => {
  const cancelButtons = (wrapper: Awaited<ReturnType<typeof mountAs>>) =>
    wrapper.findAll('button').filter((button) => /^annuler/i.test(button.text().trim()))

  it.each([
    ['face', 'produit à expédier', null],
    ['face', 'colis en route', shipment()],
    ['producer', 'produit à expédier', null],
    ['producer', 'colis en route', shipment()],
  ] as const)('%s, booking UGC accepté, %s : ni bouton ni délai d’annulation', async (role, _, parcel) => {
    const deadline = new Date(Date.now() + 4 * 24 * HOUR).toISOString()
    const wrapper = await mountAs(
      role,
      makeBooking({ type_contenu: 'UGC', status: 'accepted', shipment: parcel, face_cancellation_deadline: deadline }),
    )

    expect(wrapper.find('[data-testid="booking-action-bar"]').exists()).toBe(true)
    expect(cancelButtons(wrapper)).toHaveLength(0)
    expect(wrapper.find('[data-testid="face-cancel-deadline"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="face-cancel-closed"]').exists()).toBe(false)
  })

  it('Producteur, booking UGC dont la commission est à régler : il peut encore annuler', async () => {
    const wrapper = await mountAs('producer', makeBooking({ type_contenu: 'UGC', status: 'pending', commission_ugc: 2500 }))

    expect(cancelButtons(wrapper)).toHaveLength(1)
  })

  it.each([
    ['face', 'accepted'],
    ['face', 'paid'],
    ['producer', 'accepted'],
    ['producer', 'paid'],
  ] as const)('%s, booking classique %s : le bouton reste', async (role, status) => {
    const wrapper = await mountAs(role, makeBooking({ status }))

    expect(cancelButtons(wrapper).length).toBeGreaterThan(0)
  })
})

describe('Barre du téléphone : le titre et le bouton parlent de la même action', () => {
  type Role = 'face' | 'producer'
  type State = Record<string, unknown>
  type Bar = [title: string, button: string] | null

  const inDays = (days: number) => new Date(Date.now() + days * 24 * HOUR).toISOString()
  const received = (tunnel_status: string, overrides: State = {}) =>
    shipment({ tunnel_status, recu_le: inDays(-1), unboxing_deadline_at: inDays(6), ...overrides })
  const ugc = (status: string, overrides: State = {}) => makeBooking({ type_contenu: 'UGC', date_debut: null, status, ...overrides })
  const dispute = (type: string, role: Role): State => ({
    id: 'litige-1',
    type,
    type_label: 'Litige',
    status: 'open',
    status_label: 'Litige ouvert',
    opened_by: type === 'product_not_received' ? 'face' : 'producer',
    is_author: (type === 'product_not_received') === (role === 'face'),
    reason: null,
    reason_label: 'Motif',
    opened_at: inDays(-1),
    withdrawn_at: null,
    resolved_at: null,
    outcome: null,
    admin_note: null,
    amounts: null,
    place: null,
  })
  const disputed = (type: string, role: Role): State => ({ contest: null, disputes: [dispute(type, role)] })
  const contestable: State = { contest: { allowed: true, deadline_at: inDays(1), blocked_reason: null }, disputes: [] }
  const validated = [{ id: 'video-1', kind: 'unboxing', validation_status: 'validated', validated_at: inDays(-1) }]

  /** État, ce que la Face lit dans la barre, ce que le Producteur y lit ; null : pas de barre. */
  const STATES: Array<[state: string, booking: (role: Role) => State, face: Bar, producer: Bar]> = [
    ['classique, demande envoyée', (role) => makeBooking({ status: 'pending', can_accept: role === 'face' }),
      ['Répondez à cette demande', 'Accepter'],
      ["En attente de la réponse d'Adjoua", 'Annuler la demande']],
    ['classique, à payer', (role) => makeBooking({ status: 'accepted', accepted_at: inDays(0), can_pay: role === 'producer' }),
      ['Le Producteur doit payer', 'Annuler le booking'],
      ['Payez pour confirmer', 'Payer 110 000 F CFA']],
    ['classique, délai de paiement passé', () => makeBooking({ status: 'accepted', accepted_at: inDays(-2), payment_deadline: inDays(-1) }),
      ['Délai de paiement dépassé', 'Annuler le booking'],
      ['Délai de paiement dépassé', 'Annuler le booking']],
    ['classique, payé, avant le tournage', () => makeBooking({ status: 'paid', date_debut: '2099-01-15T12:00:00Z' }),
      ['Rendez-vous jeu. 15 janv.', 'Ouvrir le chat'],
      ['Rendez-vous jeu. 15 janv.', 'Ouvrir le chat']],
    ['classique, payé, tournage passé', () => makeBooking({ status: 'paid', date_debut: '2026-01-15T12:00:00Z' }),
      ['Confirmez le tournage', 'Confirmer la réalisation'],
      ['Confirmez le tournage', 'Confirmer la réalisation']],
    ['classique, en cours', () => makeBooking({ status: 'in_progress', date_debut: '2026-01-15T12:00:00Z' }),
      ['Tournage du jeu. 15 janv.', 'Ouvrir le chat'],
      ['Tournage du jeu. 15 janv.', 'Ouvrir le chat']],
    ['classique, confirmé par la Face', () => makeBooking({ status: 'confirmed_by_face', date_debut: inDays(-3) }),
      ['Vous avez confirmé le tournage', 'Ouvrir le chat'],
      ['La Face a confirmé le tournage', 'Confirmer aussi']],
    ['classique, confirmé par le Producteur', () => makeBooking({ status: 'confirmed_by_producer', date_debut: inDays(-3) }),
      ['Le Producteur a confirmé le tournage', 'Confirmer aussi'],
      ['Vous avez confirmé le tournage', 'Ouvrir le chat']],
    ['classique, terminé, à noter', () => makeBooking({ status: 'completed', can_rate: true }),
      ['85 000 F CFA versés sur votre portefeuille', 'Noter Tropical Bénin'],
      ["Merci, c'est terminé", 'Noter Adjoua Kouassi']],
    ['refusé', () => makeBooking({ status: 'refused' }), null, null],
    ['expiré', () => makeBooking({ status: 'expired' }), null, null],
    ['annulé par le Producteur', () => makeBooking({ status: 'cancelled_by_producer' }), null, null],
    ['annulé par la Face', () => makeBooking({ status: 'cancelled_by_face' }), null, null],
    ['absence signalée', () => makeBooking({ status: 'no_show' }), null, null],
    ['UGC, commission à régler', () => ugc('pending', { commission_ugc: 2500, montant_total_producteur: 2500 }),
      null,
      ['Réglez la commission', 'Payer la commission · 2 500 F CFA']],
    ['UGC, commission réglée', (role) => ugc('commission_paid', { can_accept: role === 'face' }),
      ['Répondez à cette demande', 'Accepter'],
      null],
    ['UGC, produit à expédier', () => ugc('accepted'),
      ["Le Producteur prépare l'envoi", 'Ouvrir le chat'],
      ['Expédiez le produit', "Confirmer l'expédition"]],
    ['UGC, colis en route', () => ugc('accepted', { shipment: shipment() }),
      ['Confirmez la réception', 'Produit reçu'],
      ['Le colis est en route vers Adjoua', 'Ouvrir le chat']],
    ['UGC, produit non reçu signalé', (role) => ugc('accepted', { shipment: shipment(), ugc_dispute: disputed('product_not_received', role) }),
      ['Décision en attente', 'Ouvrir le chat'],
      ['Décision en attente', 'Ouvrir le chat']],
    ['UGC, réception à vérifier', (role) => ugc('accepted', { shipment: received('received'), ugc_dispute: role === 'producer' ? contestable : null }),
      ['Envoyez votre vidéo Unboxing', 'Choisir une vidéo'],
      ['Vérifiez les photos', 'Voir les photos']],
    ['UGC, réception contestée', (role) => ugc('accepted', { shipment: received('received'), ugc_dispute: disputed('reception_contested', role) }),
      ['Envoyez votre vidéo', 'Choisir une vidéo'],
      ['Décision en attente', 'Ouvrir le chat']],
    ['UGC, Unboxing attendu', () => ugc('accepted', { shipment: received('received') }),
      ['Envoyez votre vidéo Unboxing', 'Choisir une vidéo'],
      ['Adjoua prépare sa vidéo Unboxing', 'Ouvrir le chat']],
    ['UGC, Unboxing à valider', () => ugc('accepted', { shipment: received('unboxing_in_review') }),
      ['Le Producteur regarde votre vidéo Unboxing', 'Ouvrir le chat'],
      ['Validez la vidéo Unboxing', 'Voir la vidéo']],
    ['UGC, Avis attendu', () => ugc('accepted', { shipment: received('avis_pending', { avis_deadline_at: inDays(3) }), deliverables: validated }),
      ['Envoyez votre vidéo Avis', 'Choisir une vidéo'],
      ['Adjoua prépare sa vidéo Avis', 'Ouvrir le chat']],
    ['UGC, Avis à valider', () => ugc('accepted', { shipment: received('avis_in_review') }),
      ['Le Producteur regarde votre vidéo Avis', 'Ouvrir le chat'],
      ['Validez la vidéo Avis', 'Voir la vidéo']],
    ['UGC, deal suspendu', () => ugc('accepted', { shipment: received('suspended') }),
      ['Deal suspendu', 'Ouvrir le chat'],
      ['Deal suspendu', 'Ouvrir le chat']],
    ['UGC, terminé, à noter', () => ugc('completed', { shipment: received('completed'), can_rate: true }),
      ['Deal terminé', 'Noter Tropical Bénin'],
      ['Deal terminé', 'Noter Adjoua Kouassi']],
    ['UGC, clos par litige', () => ugc('cancelled_by_producer', { shipment: shipment({ tunnel_status: 'closed_by_dispute' }) }), null, null],
  ]

  const read = (value: string) => value.replace(/\s+/g, ' ').trim()
  const ROWS = STATES.flatMap(([state, build, face, producer]) => [
    { role: 'face' as Role, state, build, expected: face },
    { role: 'producer' as Role, state, build, expected: producer },
  ])
  /** « Confirmez… », « À vous d'agir » : le lecteur a quelque chose à faire. */
  const announcesAction = (words: string) => /(?<!\p{L})(?!rendez-vous|avez)\p{L}+ez(?!\p{L})|à vous d/iu.test(words)

  it.each(ROWS)('$role, $state', async ({ role, build, expected }) => {
    const wrapper = await mountAs(role, build(role))
    const bar = wrapper.find('[data-testid="booking-action-bar"]')

    if (!expected) {
      expect(bar.exists()).toBe(false)
      return
    }
    const title = read(bar.get('b').text())
    const button = read(bar.get('button, a').text())
    expect([title, button]).toEqual(expected)
    if (/chat|^annuler/i.test(button)) expect(announcesAction(read(bar.text()).replace(button, ''))).toBe(false)
  })

  it('couvre tous les statuts du booking et toutes les étapes de la livraison', () => {
    const states = STATES.map(([, build]) => build('face'))
    expect(new Set(states.map((state) => state.status))).toEqual(new Set(Object.values(BookingStatus)))
    expect(new Set(states.flatMap((state) => (state.shipment as State | undefined)?.tunnel_status ?? []))).toEqual(
      new Set([
        'shipped', 'received', 'unboxing_in_review', 'avis_pending', 'avis_in_review',
        'completed', 'suspended', 'closed_by_dispute',
      ]),
    )
  })

  it.each([
    ['face', 'colis en route', { shipment: shipment() }],
    ['producer', 'vidéo à valider', { shipment: received('unboxing_in_review') }],
    ['producer', 'photos à vérifier', { shipment: received('received'), ugc_dispute: contestable }],
  ] as const)('ordinateur, %s, %s : le bouton du haut reste le chat, l’action a déjà son bouton', async (role, _, overrides) => {
    const wrapper = await mountAs(role, ugc('accepted', overrides))

    expect(primaryButtons(wrapper).map((button) => button.text())).toEqual(['Ouvrir le chat'])
  })

  it('Producteur, vidéo à valider : un vrai lien mène à la page de validation', async () => {
    const wrapper = await mountAs('producer', ugc('accepted', { shipment: received('unboxing_in_review') }))
    const link = wrapper.get('[data-testid="booking-action-bar"] a')

    expect(link.attributes('href')).toBe('/producer/ugc/validation')
    await link.trigger('click')
    await flushPromises()

    expect(wrapper.vm.$router.currentRoute.value.name).toBe('producer-ugc-validation')
  })
})
