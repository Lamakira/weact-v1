import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import FaceBookingDetailPage from '../FaceBookingDetailPage.vue'

/**
 * Booking UGC prestation (#319, maquette F1) : la Face lit la prestation avant d'accepter ; une fois
 * acceptée, la fiche attend le passage de la Face, sans expédition ni suivi de colis.
 */

const mockBooking = ref<Record<string, unknown> | null>(null)
const mockFetchBooking = vi.fn()
const mockConfirmVisit = vi.fn()
const mockWithdraw = vi.fn()
const mockUserableType = ref('Face')
const mockUserId = ref(1)

const echoMock = vi.hoisted(() => {
  const channel = {
    listen: vi.fn(() => channel),
    stopListening: vi.fn(() => channel),
  }
  return { channel, privateMock: vi.fn(() => channel) }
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
    confirmVisit: mockConfirmVisit,
    clearError: vi.fn(),
  }),
}))

vi.mock('@/composables/useUgcDispute', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/composables/useUgcDispute')>()
  return { ...actual, useUgcDispute: () => ({ ...actual.useUgcDispute(), withdraw: mockWithdraw }) }
})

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
    fedapay_transaction_id: null,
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
        // Même balise qu'un bouchon automatique, avec le focus que la page lui demande.
        UgcFaceTrackingCard: { template: '<ugc-face-tracking-card-stub/>', methods: { focus() {} } },
        ConfirmModal: true,
        BookingChat: true,
        CancellationDialog: true,
        BookingRatingForm: true,
      },
    },
  })
  await flushPromises()
  return wrapper
}

const prestation = {
  type_contenu: 'UGC',
  type_compensation: 'product',
  type_compensation_label: 'Produit seul',
  ugc_nature: 'prestation',
  nom_produit: 'Soin du visage complet',
  prestation_description: 'Nettoyage, gommage et masque, une heure en cabine.',
  prestation_location: 'on_site',
  prestation_location_label: 'Sur place',
  prestation_address: 'Haie Vive, Cotonou',
  validity_starts_on: '2026-12-22',
  validity_ends_on: '2027-01-20',
  valeur_produit: 60000,
  nombre_videos: 2,
  commission_ugc: 3000,
  montant_face_recoit: 0,
  montant_total_producteur: 3000,
  tarif_base: 0,
  date_debut: null,
  date_fin: null,
  duree_heures: null,
  lieu: null,
  product_photos: [],
}

const proofs = [
  {
    id: 'proof-1',
    kind: 'link',
    name: 'https://institut.bj/tarifs',
    mime_type: null,
    url: 'https://institut.bj/tarifs',
    created_at: '2026-12-18T10:00:00+00:00',
  },
]

const awaitingVisit = {
  id: 'shipment-1',
  tunnel_status: 'awaiting_visit',
  tunnel_status_label: 'En attente de passage',
  transporteur: null,
  numero_suivi: null,
  shipped_at: null,
  destinataire: null,
  recu_le: null,
  reception_photos: [],
}

// Premier jour de la période de validité des fixtures : le passage peut se confirmer.
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-22T10:00:00Z') })
})
afterEach(() => {
  vi.useRealTimers()
})

beforeEach(() => {
  mockBooking.value = null
  mockWithdraw.mockReset()
  mockFetchBooking.mockReset()
  mockConfirmVisit.mockReset()
  echoMock.privateMock.mockClear()
})

describe('fiche booking UGC prestation : avant d’accepter', () => {
  it('la Face lit la prestation, la période, la valeur, la formule et la preuve', async () => {
    const wrapper = await mountAs(
      'face',
      makeBooking({ ...prestation, status: 'commission_paid', can_accept: true, price_proofs: proofs }),
    )

    const summary = wrapper.get('[data-testid="ugc-prestation-summary"]')
    expect(summary.text()).toContain('Soin du visage complet')
    expect(summary.text()).toContain('Tropical Bénin · Booking prestation')
    expect(summary.text()).toContain('Prestation')
    expect(summary.text()).toContain('Nettoyage, gommage et masque, une heure en cabine.')
    expect(summary.get('[data-testid="prestation-location"]').text()).toBe('Sur place · Haie Vive, Cotonou')
    expect(summary.get('[data-testid="prestation-period"]').text()).toBe('Du 22 décembre au 20 janvier')
    expect(summary.text().replace(/\s/g, '')).toContain('60000')
    expect(summary.text()).toContain('UGC prestation seule')
    expect(summary.text()).toContain('Une vidéo sur place, puis un avis')
    expect(summary.find('[data-testid="price-proof-list"]').text()).toContain('https://institut.bj/tarifs')
    // Une seule liste de preuves sur la fiche.
    expect(wrapper.findAll('[data-testid="price-proof-list"]')).toHaveLength(1)

    const notice = summary.get('[data-testid="prestation-accept-notice"]')
    expect(notice.text()).toContain('Si vous acceptez')
    expect(notice.text()).toContain('Vous fixez le créneau avec Tropical Bénin dans la conversation, ouverte dès que vous acceptez.')
    expect(notice.text()).toContain('Sur place, vous confirmez votre passage avec 1 ou 2 photos.')
    expect(notice.text()).toContain('Vous avez ensuite 3\u00A0jours pour livrer la vidéo sur place.')

    expect(wrapper.find('[data-testid="ugc-face-reward-summary"]').text()).toContain('Prestation offerte')
    expect(wrapper.text()).not.toMatch(/service/i)
    wrapper.unmount()
  })

  it('UGC payant : la formule le dit', async () => {
    const wrapper = await mountAs(
      'face',
      makeBooking({ ...prestation, type_compensation: 'hybrid', nombre_videos: 3, montant_face_recoit: 36000, status: 'commission_paid', can_accept: true }),
    )

    const summary = wrapper.get('[data-testid="ugc-prestation-summary"]')
    expect(summary.text()).toContain('UGC payant')
    expect(summary.text()).toContain('3 vidéos')
    wrapper.unmount()
  })

  it('le Producteur relit sa prestation, sans le bloc réservé à la Face', async () => {
    const wrapper = await mountAs('producer', makeBooking({ ...prestation, status: 'commission_paid' }))

    const summary = wrapper.get('[data-testid="ugc-prestation-summary"]')
    expect(summary.text()).toContain('Soin du visage complet')
    expect(summary.find('[data-testid="prestation-accept-notice"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="commission-breakdown"]').text()).toContain('Valeur déclarée de la prestation')
    wrapper.unmount()
  })
})

describe('fiche booking UGC prestation : acceptée, en attente de passage', () => {
  it('la Face n’a ni suivi de colis, ni réception à confirmer', async () => {
    const wrapper = await mountAs('face', makeBooking({ ...prestation, status: 'accepted', shipment: awaitingVisit }))

    // #320 : la carte de suivi, en variante prestation, porte « Confirmer mon passage ».
    const card = wrapper.get('ugc-face-tracking-card-stub')
    expect(card.attributes('prestation')).toBe('true')
    expect(wrapper.find('[data-testid="prestation-accept-notice"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Fixez votre passage')
    expect(wrapper.text()).not.toContain('Confirmez la réception')
    wrapper.unmount()
  })

  it('le Producteur n’a rien à expédier', async () => {
    const wrapper = await mountAs('producer', makeBooking({ ...prestation, status: 'accepted', shipment: awaitingVisit }))

    expect(wrapper.find('[data-testid="ugc-shipment-panel"]').exists()).toBe(false)
    expect(wrapper.find('ugc-shipment-tracking-card-stub').exists()).toBe(false)
    expect(wrapper.text()).toContain("Fixez le passage d'Adjoua")
    expect(wrapper.text()).not.toContain("Confirmer l'expédition")
    wrapper.unmount()
  })
})

describe('fiche booking UGC prestation : confirmation de passage (#320)', () => {
  const visited = {
    ...awaitingVisit,
    tunnel_status: 'received',
    tunnel_status_label: 'Passage confirmé',
    recu_le: '2026-12-23T10:20:00+00:00',
    unboxing_deadline_at: '2026-12-26T10:20:00+00:00',
    avis_deadline_at: null,
    reception_photos: [],
  }

  it('la Face confirme son passage depuis la barre d’action : la fenêtre F2 s’ouvre', async () => {
    const wrapper = await mountAs('face', makeBooking({ ...prestation, status: 'accepted', shipment: awaitingVisit, price_proof_required: true }))

    const bar = wrapper.get('[data-testid="booking-action-bar"]')
    const button = bar.findAll('button').find((b) => b.text().includes('Confirmer mon passage'))
    expect(button).toBeDefined()
    await button!.trigger('click')
    await flushPromises()

    const dialog = document.body.querySelector('[data-testid="ugc-visit-dialog"]')
    expect(dialog?.textContent).toContain('Soin du visage complet · Tropical Bénin')
    expect(document.body.querySelector('[data-testid="ugc-value-question"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('après la confirmation, « Signaler une prestation non assurée » disparaît sans rechargement', async () => {
    const dispute = { contest: null, not_provided: { allowed: false, deadline_at: null, blocked_reason: 'visit_confirmed' }, disputes: [] }
    mockConfirmVisit.mockResolvedValue({ shipment: visited, dispute })
    const wrapper = await mountAs('face', makeBooking({
      ...prestation,
      status: 'accepted',
      shipment: awaitingVisit,
      ugc_dispute: { contest: null, not_provided: { allowed: true, deadline_at: null, blocked_reason: null }, disputes: [] },
    }))

    await wrapper.get('[data-testid="booking-action-bar"]').findAll('button').find((b) => b.text().includes('Confirmer mon passage'))!.trigger('click')
    wrapper.getComponent({ name: 'UgcVisitConfirmDialog' }).vm.$emit('submit', { photos: [new File(['x'], 'p.jpg')], valueAnswer: null })
    await flushPromises()

    expect(mockBooking.value?.shipment).toEqual(visited)
    expect(mockBooking.value?.ugc_dispute).toEqual(dispute)
    expect(mockFetchBooking).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it.each([
    ['dernier jour, 23 h 30 au Bénin', '2027-01-20T22:30:00Z', true],
    ['lendemain, 00 h 30 au Bénin', '2027-01-20T23:30:00Z', false],
  ])('demande à accepter, %s', async (_name, now, acceptable) => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date(now) })
    try {
      const wrapper = await mountAs('face', makeBooking({ ...prestation, status: 'commission_paid', can_accept: true, can_refuse: true }))
      const labels = wrapper.findAll('button').map((button) => button.text())

      expect(labels.includes('Accepter')).toBe(acceptable)
      expect(labels.some((label) => label.startsWith('Refuser'))).toBe(true)
      expect(wrapper.text().includes('La période de validité est terminée')).toBe(!acceptable)
      expect(wrapper.text().includes('Ce booking ne peut plus être accepté.')).toBe(!acceptable)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('signalement « prestation non assurée » ouvert : le passage n’est plus proposé en haut ni en bas, la carte le grise', async () => {
    const wrapper = await mountAs('face', makeBooking({
      ...prestation,
      status: 'accepted',
      shipment: awaitingVisit,
      ugc_dispute: {
        contest: null,
        not_provided: { allowed: false, deadline_at: null, blocked_reason: 'already_used' },
        disputes: [{ id: 'd1', type: 'prestation_not_provided', status: 'open', opened_by: 'face', is_author: true, opened_at: '2026-12-26T10:00:00+00:00' }],
      },
    }))

    expect(wrapper.text()).not.toContain('Confirmer mon passage')
    expect(wrapper.text()).not.toContain("À vous d'agir")
    expect(wrapper.get('ugc-face-tracking-card-stub').attributes('visit-blocked')).toBe('true')
    wrapper.unmount()
  })

  it('un booking annulé en attente de passage ne propose plus de confirmer', async () => {
    const wrapper = await mountAs('face', makeBooking({ ...prestation, status: 'cancelled_by_producer', shipment: awaitingVisit }))

    expect(wrapper.text()).not.toContain('Confirmer mon passage')
    wrapper.unmount()
  })

  it('une fois le passage confirmé, le Producteur voit la carte P3 sans la réponse de la Face', async () => {
    const wrapper = await mountAs('producer', makeBooking({ ...prestation, status: 'accepted', shipment: visited }))

    const card = wrapper.get('[data-testid="ugc-visit-confirmed-card"]')
    expect(card.text()).toContain('Adjoua a confirmé son passage le 23 décembre 2026 à 11:20')
    expect(card.text()).toContain('Soin du visage complet · Booking prestation')
    expect(card.get('[data-testid="ugc-visit-on-site-deadline"]').text()).toContain('Avant le 26 décembre')
    expect(card.text()).not.toContain('a répondu')
    wrapper.unmount()
  })

  it('le Producteur ne voit pas la carte P3 avant le passage', async () => {
    const wrapper = await mountAs('producer', makeBooking({ ...prestation, status: 'accepted', shipment: awaitingVisit }))

    expect(wrapper.find('[data-testid="ugc-visit-confirmed-card"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it.each([
    ['avant le premier jour', '2026-12-21T22:30:00Z'],
    ['après le dernier jour', '2027-01-20T23:30:00Z'],
  ])('%s : aucune action principale « Confirmer mon passage »', async (_name, now) => {
    vi.setSystemTime(new Date(now))
    const wrapper = await mountAs('face', makeBooking({ ...prestation, status: 'accepted', shipment: awaitingVisit }))

    expect(wrapper.text()).not.toContain('Confirmer mon passage')
    expect(wrapper.get('[data-testid="booking-pill"]').text()).toBe('En attente de passage')
    wrapper.unmount()
  })

  it('retrait après la période : la fiche est relue, le booking est clos', async () => {
    vi.setSystemTime(new Date('2027-01-25T10:00:00Z'))
    mockWithdraw.mockResolvedValue({ kind: 'saved', message: 'Signalement retiré.', context: null })
    const wrapper = await mountAs('face', makeBooking({
      ...prestation,
      status: 'accepted',
      shipment: awaitingVisit,
      ugc_dispute: {
        contest: null,
        not_provided: { allowed: false, deadline_at: null, blocked_reason: 'already_used' },
        disputes: [{
          id: 'd1', type: 'prestation_not_provided', status: 'open', opened_by: 'face', is_author: true,
          opened_at: '2026-12-26T10:00:00+00:00', withdrawal_closes_booking: true,
        }],
      },
    }))
    mockFetchBooking.mockClear()

    wrapper.getComponent({ name: 'UgcDisputeCard' }).vm.$emit('withdraw')
    await flushPromises()

    expect(mockFetchBooking).toHaveBeenCalledOnce()
    wrapper.unmount()
  })
})
