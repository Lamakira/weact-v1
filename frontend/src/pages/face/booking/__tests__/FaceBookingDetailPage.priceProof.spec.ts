import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import FaceBookingDetailPage from '../FaceBookingDetailPage.vue'

/**
 * Preuve de prix (#315) sur la fiche booking UGC : la Face la voit avant d'accepter, le Producteur
 * la retrouve ; un booking créé avant la preuve de prix s'affiche sans bloc.
 */

const mockBooking = ref<Record<string, unknown> | null>(null)
const mockFetchBooking = vi.fn()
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
        UgcFaceTrackingCard: true,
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

const ugc = {
  type_contenu: 'UGC',
  type_compensation: 'product',
  type_compensation_label: 'Produit seul',
  nom_produit: 'Coffret Karité',
  valeur_produit: 20000,
  nombre_videos: 2,
  commission_ugc: 2500,
  montant_face_recoit: 0,
  montant_total_producteur: 2500,
  tarif_base: 0,
  date_debut: null,
  date_fin: null,
  duree_heures: null,
  lieu: null,
}

const proofs = [
  {
    id: 'proof-1',
    kind: 'file',
    name: 'carte-des-prix.pdf',
    mime_type: 'application/pdf',
    url: 'https://api.weact.bj/api/v1/price-proofs/proof-1?expires=1&signature=abc',
    created_at: '2026-12-18T10:00:00+00:00',
  },
]

beforeEach(() => {
  mockBooking.value = null
  mockFetchBooking.mockReset()
  echoMock.privateMock.mockClear()
})

describe('fiche booking UGC : preuve de prix', () => {
  it('la Face voit la preuve avant d’accepter, ouverte dans un nouvel onglet', async () => {
    const wrapper = await mountAs('face', makeBooking({ ...ugc, status: 'commission_paid', price_proof_required: true, price_proofs: proofs }))

    const link = wrapper.find('[data-testid="price-proof-link"]')
    expect(link.exists()).toBe(true)
    expect(link.text()).toContain('carte-des-prix.pdf')
    expect(link.text()).toContain('PDF · ajoutée par Tropical Bénin')
    expect(link.attributes('href')).toBe(proofs[0]!.url)
    expect(link.attributes('target')).toBe('_blank')
    wrapper.unmount()
  })

  it('le Producteur retrouve sa preuve', async () => {
    const wrapper = await mountAs('producer', makeBooking({ ...ugc, status: 'pending', price_proof_required: true, price_proofs: proofs }))

    expect(wrapper.find('[data-testid="price-proof-list"]').text()).toContain('carte-des-prix.pdf')
    wrapper.unmount()
  })

  it('un booking créé avant la preuve de prix s’affiche sans bloc', async () => {
    const wrapper = await mountAs('face', makeBooking({ ...ugc, status: 'commission_paid', price_proof_required: false, price_proofs: [] }))

    expect(wrapper.text()).toContain('Coffret Karité')
    expect(wrapper.find('[data-testid="price-proof-list"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
