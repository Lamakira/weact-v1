import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import FaceBookingDetailPage from '../FaceBookingDetailPage.vue'
import { formatBookingDeadline } from '@/features/booking/utils/formatBookingDeadline'
import { bookingApi } from '@/features/booking/services/bookingApi'

const mockBooking = ref<Record<string, unknown> | null>(null)
const mockIsLoading = ref(false)
const mockError = ref<string | null>(null)
const mockIsConfirming = ref(false)
const mockActionError = ref<string | null>(null)
const mockActionErrorCode = ref<string | null>(null)
const mockActionErrorStatus = ref<number | null>(null)
const mockIsReportingNoShow = ref(false)
const mockAccept = vi.fn()
const mockRefuse = vi.fn()
const mockReportNoShow = vi.fn()
const mockContest = vi.fn()
const mockFetchBooking = vi.fn()
const mockRefreshBooking = vi.fn()
const mockUserableType = ref('Face')
const mockUserId = ref(1)

vi.mock('@/features/booking/services/bookingApi', () => ({
  bookingApi: { checkPaymentStatus: vi.fn(), checkCommissionStatus: vi.fn() },
}))

// Temps réel (lot C6) : la page s'abonne au canal du booking ; ici un canal inerte.
vi.mock('@/plugins/echo', () => ({
  echo: {
    private: () => {
      const channel = { listen: vi.fn(() => channel), stopListening: vi.fn(() => channel) }
      return channel
    },
  },
}))

vi.mock('@/features/booking/composables', () => ({
  useBookingDetail: () => ({
    booking: mockBooking,
    isLoading: mockIsLoading,
    error: mockError,
    fetchBooking: mockFetchBooking,
    notFound: ref(false),
    refresh: mockRefreshBooking,
  }),
  useBookingActions: () => ({
    isConfirming: mockIsConfirming,
    isAccepting: ref(false),
    isRefusing: ref(false),
    isCancelling: ref(false),
    isReportingNoShow: mockIsReportingNoShow,
    isContesting: ref(false),
    error: mockActionError,
    errorCode: mockActionErrorCode,
    errorStatus: mockActionErrorStatus,
    confirm: vi.fn(),
    accept: mockAccept,
    refuse: mockRefuse,
    cancel: vi.fn(),
    reportNoShow: mockReportNoShow,
    contest: mockContest,
    clearError: vi.fn(),
  }),
}))

const mockConfirmShipment = vi.fn()
const mockConfirmReceipt = vi.fn()
const mockShipmentError = ref<string | null>(null)
const mockShipmentErrorCode = ref<string | null>(null)

vi.mock('@/composables/useUgcShipment', () => ({
  useUgcShipment: () => ({
    isSubmitting: ref(false),
    error: mockShipmentError,
    errorCode: mockShipmentErrorCode,
    confirmShipment: mockConfirmShipment,
    confirmReceipt: mockConfirmReceipt,
    clearError: vi.fn(),
  }),
}))

// Upload livrable (4.2) — factory COMPLÈTE (piège n°6) : tous les membres
// destructurés par la page doivent exister, sinon TOUS ses tests crashent.
const mockUploadDeliverable = vi.fn()
const mockDeliverableError = ref<string | null>(null)
const mockDeliverableErrorCode = ref<string | null>(null)

vi.mock('@/composables/useUgcDeliverable', () => ({
  useUgcDeliverable: () => ({
    isUploading: ref(false),
    uploadProgress: ref(null),
    error: mockDeliverableError,
    errorCode: mockDeliverableErrorCode,
    uploadDeliverable: mockUploadDeliverable,
    validateFile: vi.fn(() => ({ valid: true })),
    clearError: vi.fn(),
  }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { get id() { return mockUserId.value }, get userable_type() { return mockUserableType.value } },
  }),
}))

const mockToastSuccess = vi.fn()
const mockToastError = vi.fn()
const mockToastWarning = vi.fn()
const mockToastInfo = vi.fn()

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    success: mockToastSuccess,
    error: mockToastError,
    warning: mockToastWarning,
    info: mockToastInfo,
  }),
}))

function makeBooking(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 'booking-uuid-1',
    realtime_channel_key: 1,
    face_id: 1,
    producer_id: 2,
    status: 'paid',
    date_debut: new Date(Date.now() - 86400000).toISOString(), // yesterday
    date_fin: new Date(Date.now() + 86400000).toISOString(),
    duree_heures: 8,
    type_contenu: 'Shooting photo',
    lieu: null,
    description: 'Test booking',
    montant_base: 50000,
    commission_face: 7500,
    commission_producteur: 7500,
    montant_face_recoit: 42500,
    montant_total_producteur: 57500,
    cancellation_reason: null,
    custom_cancellation_reason: null,
    accepted_at: new Date().toISOString(),
    face: { id: 1, prenom: 'Jane', nom: 'Doe', username: 'jane', profile_photo_url: null, average_rating: 4.5 },
    producer: { id: 2, prenom: 'John', nom: 'Smith', username: 'john', profile_photo_url: null, average_rating: 4.0, agency_name: null },
    can_rate: false,
    existing_rating: null,
    ...overrides,
  }
}

function makeUgcBooking(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return makeBooking({
    status: 'accepted',
    type_contenu: 'UGC',
    type_compensation: 'product',
    type_compensation_label: 'Produit seul',
    nom_produit: 'Sneakers Shade Fit',
    valeur_produit: 20000,
    nombre_videos: 2,
    montant_remuneration: null,
    commission_ugc: 2500,
    date_debut: null,
    date_fin: null,
    duree_heures: null,
    ...overrides,
  })
}

function makeShipment(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 'shipment-uuid-1',
    transporteur: 'Gozem',
    numero_suivi: 'GZM-COT-882194',
    note_envoi: null,
    tunnel_status: 'shipped',
    tunnel_status_label: 'Produit expédié',
    shipped_at: '2026-06-12T10:00:00+00:00',
    recu_le: null,
    unboxing_deadline_at: null,
    destinataire: { nom: 'Aïcha Bello', ville: 'Cotonou', pays: 'Bénin' },
    created_at: '2026-06-12T10:00:00+00:00',
    ...overrides,
  }
}

async function mountPage(
  booking: Record<string, unknown> | null = null,
  query: Record<string, string> = {},
) {
  mockBooking.value = booking
  mockIsLoading.value = false
  mockError.value = null

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/face/bookings', name: 'face-bookings', component: { template: '<div/>' } },
      { path: '/face/bookings/:id', name: 'face-booking-detail', component: FaceBookingDetailPage },
      { path: '/pricing', name: 'pricing', component: { template: '<div/>' } },
      { path: '/face/ugc/suspension', name: 'face-ugc-suspension', component: { template: '<div/>' } },
    ],
  })

  await router.push({ path: '/face/bookings/booking-uuid-1', query })
  await router.isReady()

  const wrapper = mount(FaceBookingDetailPage, {
    global: {
      plugins: [router],
      stubs: {
        BookingTimeline: { template: '<div data-testid="cash-timeline-stub"/>' },
        UgcBookingTimeline: {
          props: ['current', 'variant'],
          template: '<div data-testid="ugc-timeline-stub" :data-current="current"/>',
        },
        UgcShipmentForm: {
          emits: ['submit'],
          template:
            '<button data-testid="shipment-form-stub" @click="$emit(\'submit\', { transporteur: \'Gozem\', numero_suivi: \'GZM-1\' })"/>',
        },
        UgcShipmentTrackingCard: {
          props: ['shipment'],
          template: '<div data-testid="tracking-card-stub"/>',
        },
        UgcFaceTrackingCard: {
          props: ['shipment', 'current', 'isSubmitting', 'isUploading', 'uploadProgress', 'deliverables', 'damage'],
          emits: ['confirm-receipt', 'upload'],
          // `new File` vit dans methods (scope JS) — indisponible dans le scope template Vue.
          methods: {
            focus: () => {},
            emitUpload() {
              this.$emit('upload', new File(['x'], 'unboxing.mp4', { type: 'video/mp4' }))
            },
          },
          template: `<div>
            <button data-testid="face-tracking-card-stub" :data-current="current" :data-deliverables-count="deliverables.length" @click="$emit('confirm-receipt')"></button>
            <button data-testid="face-tracking-upload-stub" @click="emitUpload"></button>
            <button v-if="damage?.allowed" data-testid="face-tracking-damage-stub"></button>
          </div>`,
        },
        ConfirmModal: {
          props: ['isOpen', 'confirmDisabled'],
          emits: ['confirm', 'cancel'],
          // Rend le slot (le sélecteur de photos de réception y vit) + reflète confirmDisabled.
          template: `<div v-if="isOpen">
            <slot />
            <button data-testid="receipt-modal-confirm" :disabled="confirmDisabled" @click="$emit('confirm')"></button>
          </div>`,
        },
        ProductPhotosUpload: {
          props: ['modelValue', 'maxPhotos', 'title', 'hint'],
          emits: ['update:modelValue'],
          methods: {
            selectPhoto() {
              this.$emit('update:modelValue', [new File(['x'], 'reception.jpg', { type: 'image/jpeg' })])
            },
          },
          template: '<button data-testid="select-reception-photo" @click="selectPhoto"></button>',
        },
        BookingStatusBadge: { template: '<div/>' },
        PaymentOverlay: { template: '<div/>' },
        UgcPaymentOverlay: {
          props: ['modelValue', 'amount'],
          template: '<div data-testid="ugc-overlay-stub" :data-open="String(modelValue)" :data-amount="String(amount)"/>',
        },
        UgcEngagementModal: {
          name: 'UgcEngagementModal',
          props: ['isOpen', 'nombreVideos', 'nomProduit', 'typeCompensation', 'montantFaceRecoit', 'isSubmitting'],
          emits: ['confirm', 'cancel'],
          template: '<div data-testid="ugc-engagement-modal-stub" :data-open="String(isOpen)"/>',
        },
        BookingPricingBreakdown: { template: '<div/>' },
        BookingChat: {
          props: ['booking', 'currentUserId', 'showAddressHint', 'role', 'otherPartyName'],
          template:
            '<div data-testid="booking-chat-stub" :data-hint="String(showAddressHint)" :data-role="role" :data-name="otherPartyName"/>',
        },
        CancellationDialog: { template: '<div/>' },
        BookingRatingForm: { template: '<div/>' },
      },
    },
  })

  await flushPromises()
  return wrapper
}

describe('FaceBookingDetailPage — return from the same-tab FedaPay checkout', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    mockFetchBooking.mockReset()
    mockToastSuccess.mockReset()
    vi.mocked(bookingApi.checkPaymentStatus).mockReset()
    vi.mocked(bookingApi.checkCommissionStatus).mockReset()
  })

  it('does not verify anything without ?payment_return', async () => {
    const wrapper = await mountPage(makeBooking({ status: 'accepted', producer_id: 2 }))

    expect(bookingApi.checkPaymentStatus).not.toHaveBeenCalled()
    expect(bookingApi.checkCommissionStatus).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="payment-return-verifying"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('payment_return=booking polls the CASH payment-status endpoint and shows the verification state', async () => {
    vi.mocked(bookingApi.checkPaymentStatus).mockResolvedValue({ data: { status: 'accepted' } } as never)
    const wrapper = await mountPage(
      makeBooking({ status: 'accepted', producer_id: 2, can_pay: true }),
      { payment_return: 'booking' },
    )

    expect(bookingApi.checkPaymentStatus).toHaveBeenCalledWith('booking-uuid-1')
    expect(bookingApi.checkCommissionStatus).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="payment-return-verifying"]').text()).toContain(
      'Vérification de votre paiement',
    )
    wrapper.unmount()
  })

  it('payment_return=booking confirmed: success toast, booking refetched, verification state gone', async () => {
    vi.mocked(bookingApi.checkPaymentStatus).mockResolvedValue({ data: { status: 'paid' } } as never)
    const wrapper = await mountPage(
      makeBooking({ status: 'accepted', producer_id: 2 }),
      { payment_return: 'booking' },
    )
    await flushPromises()

    expect(mockToastSuccess).toHaveBeenCalledTimes(1)
    expect(mockFetchBooking).toHaveBeenCalledTimes(2) // mount + refetch after confirmation
    expect(wrapper.find('[data-testid="payment-return-verifying"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('payment_return=booking_commission polls the commission-status endpoint, not the cash one', async () => {
    vi.mocked(bookingApi.checkCommissionStatus).mockResolvedValue({ data: { status: 'pending' } } as never)
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500, producer_id: 2 }),
      { payment_return: 'booking_commission' },
    )

    expect(bookingApi.checkCommissionStatus).toHaveBeenCalledWith('booking-uuid-1')
    expect(bookingApi.checkPaymentStatus).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('failed commission shows « Réessayer le paiement » which reopens the UGC overlay', async () => {
    vi.mocked(bookingApi.checkCommissionStatus).mockResolvedValue({
      data: { status: 'pending' },
      commission_payment_status: 'failed',
    } as never)
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500, producer_id: 2 }),
      { payment_return: 'booking_commission' },
    )
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-overlay-stub"]').attributes('data-open')).toBe('false')
    await wrapper.find('[data-testid="payment-return-retry"]').trigger('click')

    expect(wrapper.find('[data-testid="ugc-overlay-stub"]').attributes('data-open')).toBe('true')
    wrapper.unmount()
  })

  it('?pay=1 is suppressed when a payment_return is present (no auto-open of the tunnel)', async () => {
    vi.mocked(bookingApi.checkCommissionStatus).mockResolvedValue({ data: { status: 'pending' } } as never)
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500, producer_id: 2 }),
      { pay: '1', payment_return: 'booking_commission' },
    )
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-overlay-stub"]').attributes('data-open')).toBe('false')
    wrapper.unmount()
  })
})

describe('FaceBookingDetailPage — shooting date guard', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockIsConfirming.value = false
    mockActionError.value = null
    mockIsReportingNoShow.value = false
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
    mockReportNoShow.mockReset()
  })

  it('loads the booking with the UUID route param on mount', async () => {
    await mountPage(makeBooking())

    expect(mockFetchBooking).toHaveBeenCalledWith('booking-uuid-1')
  })

  it('disables confirm button when shooting date is in the future', async () => {
    const futureDate = new Date(Date.now() + 7 * 86400000).toISOString() // +7 days
    const wrapper = await mountPage(makeBooking({ date_debut: futureDate }))

    const buttons = wrapper.findAll('button')
    const confirmButton = buttons.find((b) => b.text().includes('Confirmer'))

    expect(confirmButton).toBeDefined()
    expect(confirmButton!.attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain("La confirmation n'est possible qu'à partir du jour du tournage")
  })

  it('enables confirm button when shooting date is in the past', async () => {
    const pastDate = new Date(Date.now() - 86400000).toISOString() // yesterday
    const wrapper = await mountPage(makeBooking({ date_debut: pastDate }))

    const buttons = wrapper.findAll('button')
    const confirmButton = buttons.find((b) => b.text().includes('Confirmer'))

    expect(confirmButton).toBeDefined()
    expect(confirmButton!.attributes('disabled')).toBeUndefined()
    expect(wrapper.text()).not.toContain("La confirmation n'est possible qu'à partir du jour du tournage")
  })

  it('shows a status-aware heading without exposing the booking id', async () => {
    const wrapper = await mountPage(makeBooking({ id: 42 }))

    expect(wrapper.find('[data-testid="booking-title"]').text()).toContain('Booking confirmé avec')
    expect(wrapper.find('[data-testid="booking-title"]').text()).not.toContain('42')
    expect(wrapper.text()).not.toContain('Demande de booking')
  })

  it('re-enables confirm button when the shooting time passes while the page stays open', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-04-05T12:00:00Z'))

    try {
      const wrapper = await mountPage(makeBooking({ date_debut: '2026-04-05T12:00:30Z' }))

      let buttons = wrapper.findAll('button')
      let confirmButton = buttons.find((b) => b.text().includes('Confirmer'))

      expect(confirmButton).toBeDefined()
      expect(confirmButton!.attributes('disabled')).toBeDefined()

      await vi.advanceTimersByTimeAsync(60000)
      await flushPromises()

      buttons = wrapper.findAll('button')
      confirmButton = buttons.find((b) => b.text().includes('Confirmer'))

      expect(confirmButton).toBeDefined()
      expect(confirmButton!.attributes('disabled')).toBeUndefined()
    } finally {
      vi.useRealTimers()
    }
  })
})

describe('FaceBookingDetailPage — duration display', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockIsConfirming.value = false
    mockActionError.value = null
    mockIsReportingNoShow.value = false
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
    mockReportNoShow.mockReset()
  })

  it('displays duration with "max" prefix', async () => {
    const wrapper = await mountPage(makeBooking({ duree_heures: 4 }))
    expect(wrapper.text()).toContain('max 4h')
  })

  it('displays the shooting location when present', async () => {
    const wrapper = await mountPage(makeBooking({ lieu: 'Cotonou' }))

    expect(wrapper.text()).toContain('Lieu de tournage')
    expect(wrapper.text()).toContain('Cotonou')
  })

  it('hides the shooting location block when absent', async () => {
    const wrapper = await mountPage(makeBooking({ lieu: null }))

    expect(wrapper.text()).not.toContain('Lieu de tournage')
  })
})

describe('FaceBookingDetailPage — no-show report button', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockIsConfirming.value = false
    mockActionError.value = null
    mockIsReportingNoShow.value = false
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
    mockReportNoShow.mockReset()
  })

  it('shows "Signaler une absence" button when Producer, status=paid, date_debut past', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const pastDate = new Date(Date.now() - 86400000).toISOString()
    const wrapper = await mountPage(makeBooking({ date_debut: pastDate, producer_id: 2 }))

    const btn = wrapper.find('[data-testid="report-no-show-btn"]')
    expect(btn.exists()).toBe(true)
    expect(btn.text()).toContain('Signaler une absence')
  })

  it('hides "Signaler une absence" button when user is Face', async () => {
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    const pastDate = new Date(Date.now() - 86400000).toISOString()
    const wrapper = await mountPage(makeBooking({ date_debut: pastDate }))

    const btn = wrapper.find('[data-testid="report-no-show-btn"]')
    expect(btn.exists()).toBe(false)
  })

  it('hides "Signaler une absence" button when status is not paid', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const pastDate = new Date(Date.now() - 86400000).toISOString()
    const wrapper = await mountPage(makeBooking({ status: 'completed', date_debut: pastDate, producer_id: 2 }))

    const btn = wrapper.find('[data-testid="report-no-show-btn"]')
    expect(btn.exists()).toBe(false)
  })

  it('hides "Signaler une absence" button when date_debut is in the future', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const futureDate = new Date(Date.now() + 7 * 86400000).toISOString()
    const wrapper = await mountPage(makeBooking({ date_debut: futureDate, producer_id: 2 }))

    const btn = wrapper.find('[data-testid="report-no-show-btn"]')
    expect(btn.exists()).toBe(false)
  })

  it('shows "Signaler une absence" when the Face already confirmed (confirmed_by_face)', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const pastDate = new Date(Date.now() - 86400000).toISOString()
    const wrapper = await mountPage(makeBooking({ status: 'confirmed_by_face', date_debut: pastDate, producer_id: 2 }))

    expect(wrapper.find('[data-testid="report-no-show-btn"]').exists()).toBe(true)
  })

  it('hides "Signaler une absence" on the shoot day itself (allowed from the day after only)', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-10T15:00:00Z'))

    try {
      const wrapper = await mountPage(makeBooking({ date_debut: '2026-10-10T00:00:00Z', producer_id: 2 }))
      expect(wrapper.find('[data-testid="report-no-show-btn"]').exists()).toBe(false)
    } finally {
      vi.useRealTimers()
    }
  })

  it('shows "Signaler une absence" the day after the shoot day', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-11T00:30:00Z'))

    try {
      const wrapper = await mountPage(makeBooking({ date_debut: '2026-10-10T00:00:00Z', producer_id: 2 }))
      expect(wrapper.find('[data-testid="report-no-show-btn"]').exists()).toBe(true)
    } finally {
      vi.useRealTimers()
    }
  })

  it('explains the 72h hold in the no-show dialog', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const pastDate = new Date(Date.now() - 86400000).toISOString()
    const wrapper = await mountPage(makeBooking({ date_debut: pastDate, producer_id: 2 }), {})
    await wrapper.find('[data-testid="report-no-show-btn"]').trigger('click')

    expect(document.body.textContent).toContain('séquestre pendant 72 h')
    wrapper.unmount()
  })

  it('shows the custom cancellation reason when present on the booking', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(makeBooking({
      status: 'cancelled_by_producer',
      producer_id: 2,
      cancellation_reason: 'other',
      custom_cancellation_reason: 'Le client final a déplacé le tournage.',
    }))

    expect(wrapper.text()).toContain('Autre raison')
    expect(wrapper.text()).toContain('Le client final a déplacé le tournage.')
  })

  it('shows a friendly label for legacy price disagreement cancellations', async () => {
    const wrapper = await mountPage(makeBooking({
      status: 'cancelled_by_producer',
      cancellation_reason: 'price_disagreement',
    }))

    expect(wrapper.text()).toContain('Désaccord sur le prix')
    expect(wrapper.text()).not.toContain('price_disagreement')
  })
})

describe('FaceBookingDetailPage — UGC commission CTA (story 1.6)', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockActionError.value = null
    mockActionErrorCode.value = null
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
    mockAccept.mockReset()
  })

  it('shows the "Payer la commission" CTA for a Producer viewing a pending UGC booking', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500, producer_id: 2 }),
    )

    const cta = wrapper.find('[data-testid="ugc-pay-commission-cta"]')
    expect(cta.exists()).toBe(true)
    expect(cta.text()).toContain('Payer la commission')
  })

  it('hides the UGC commission CTA from the Face', async () => {
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500 }),
    )

    expect(wrapper.find('[data-testid="ugc-pay-commission-cta"]').exists()).toBe(false)
  })

  it('hides the UGC commission CTA on a non-UGC (cash) booking', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'Shooting photo', producer_id: 2 }),
    )

    expect(wrapper.find('[data-testid="ugc-pay-commission-cta"]').exists()).toBe(false)
  })

  it('opens the UgcPaymentOverlay when the Producer clicks the commission CTA', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500, producer_id: 2 }),
    )

    const overlay = wrapper.find('[data-testid="ugc-overlay-stub"]')
    expect(overlay.exists()).toBe(true)
    expect(overlay.attributes('data-open')).toBe('false')

    await wrapper.find('[data-testid="ugc-pay-commission-cta"] button').trigger('click')

    const opened = wrapper.find('[data-testid="ugc-overlay-stub"]')
    expect(opened.attributes('data-open')).toBe('true')
    // RH.2 : l'overlay reçoit le règlement complet (montant_total_producteur), pas la commission.
    expect(opened.attributes('data-amount')).toBe('57500')
  })

  it('#316 : une demande sans preuve en attente de l’admin ne se paie pas et propose une preuve ou l’annulation', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500, producer_id: 2, price_review_status: 'pending' }),
      { pay: '1' },
    )
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-pay-commission-cta"]').exists()).toBe(false)
    // ?pay=1 n'ouvre pas le tunnel tant que l'admin n'a pas validé.
    expect(wrapper.find('[data-testid="ugc-overlay-stub"][data-open="true"]').exists()).toBe(false)
    const notice = wrapper.get('[data-testid="booking-price-review"]')
    expect(notice.text()).toContain('Un administrateur vérifie la valeur déclarée, en général sous 24')
    expect(notice.find('[data-testid="price-review-add-proof"]').exists()).toBe(true)
    expect(notice.find('[data-testid="price-review-cancel"]').text()).toBe('Annuler la demande')
    expect(wrapper.get('[data-testid="booking-pill"]').text()).toBe('À vérifier par l’admin')
  })

  it('#316 : une demande refusée montre le motif et « Corriger et renvoyer »', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({
        status: 'pending',
        type_contenu: 'UGC',
        commission_ugc: 2500,
        producer_id: 2,
        price_review_status: 'refused',
        price_review_note: 'La valeur ne correspond pas aux tarifs publiés.',
      }),
    )

    expect(wrapper.find('[data-testid="ugc-pay-commission-cta"]').exists()).toBe(false)
    const notice = wrapper.get('[data-testid="booking-price-review"]')
    expect(notice.get('[data-testid="price-review-note"]').text()).toContain('La valeur ne correspond pas aux tarifs publiés.')
    expect(notice.get('[data-testid="price-review-resubmit"]').text()).toBe('Corriger et renvoyer')
    expect(wrapper.get('[data-testid="booking-pill"]').text()).toBe('Refusée')
  })

  it('auto-opens the UgcPaymentOverlay on arrival with ?pay=1 for an eligible Producer', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500, producer_id: 2 }),
      { pay: '1' },
    )
    await flushPromises()

    const overlay = wrapper.find('[data-testid="ugc-overlay-stub"]')
    expect(overlay.exists()).toBe(true)
    expect(overlay.attributes('data-open')).toBe('true')
  })

  it('consumes ?pay=1 from the URL once handled, so a full-reload Back cannot reopen the tunnel', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', type_contenu: 'UGC', commission_ugc: 2500, producer_id: 2 }),
      { pay: '1', keep: 'me' },
    )
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-overlay-stub"]').attributes('data-open')).toBe('true')
    const query = wrapper.vm.$route.query
    expect(query.pay).toBeUndefined()
    expect(query.keep).toBe('me')
  })

  it('opens the engagement modal on Accepter for a UGC booking without calling accept (story 2.4)', async () => {
    const wrapper = await mountPage(
      makeBooking({
        status: 'commission_paid',
        type_contenu: 'UGC',
        can_accept: true,
        can_refuse: true,
        nombre_videos: 2,
        nom_produit: 'Tenue Shade Fit',
        commission_ugc: 2500,
        accepted_at: null,
      }),
    )

    const modal = wrapper.find('[data-testid="ugc-engagement-modal-stub"]')
    expect(modal.attributes('data-open')).toBe('false')

    const acceptButton = wrapper.findAll('button').find((b) => b.text() === 'Accepter')
    expect(acceptButton).toBeDefined()
    await acceptButton!.trigger('click')

    expect(wrapper.find('[data-testid="ugc-engagement-modal-stub"]').attributes('data-open')).toBe('true')
    expect(mockAccept).not.toHaveBeenCalled()
  })

  it('calls accept when the engagement modal is confirmed (story 2.4)', async () => {
    mockAccept.mockResolvedValueOnce(
      makeBooking({ status: 'accepted', type_contenu: 'UGC', can_accept: false }),
    )
    const wrapper = await mountPage(
      makeBooking({
        status: 'commission_paid',
        type_contenu: 'UGC',
        can_accept: true,
        nombre_videos: 2,
        nom_produit: 'Tenue Shade Fit',
        accepted_at: null,
      }),
    )

    const stub = wrapper.findComponent({ name: 'UgcEngagementModal' })
    stub.vm.$emit('confirm')
    await flushPromises()

    expect(mockAccept).toHaveBeenCalledWith('booking-uuid-1')
  })

  it('opens the recap dialog (no request) for a cash booking, then accepts once on confirm (story 2.4 witness + lot D9)', async () => {
    mockAccept.mockResolvedValueOnce(makeBooking({ status: 'accepted' }))
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', can_accept: true, accepted_at: null }),
    )

    const acceptButton = wrapper.findAll('button').find((b) => b.text() === 'Accepter')
    expect(acceptButton).toBeDefined()
    await acceptButton!.trigger('click')
    await flushPromises()

    expect(mockAccept).not.toHaveBeenCalled()
    expect(document.body.querySelector('[data-testid="accept-recap-dialog"]')).not.toBeNull()
    expect(wrapper.find('[data-testid="ugc-engagement-modal-stub"]').attributes('data-open')).toBe('false')

    document.body.querySelector<HTMLButtonElement>('[data-testid="accept-recap-confirm"]')!.click()
    await flushPromises()

    expect(mockAccept).toHaveBeenCalledTimes(1)
    expect(mockAccept).toHaveBeenCalledWith('booking-uuid-1')
    expect(document.body.querySelector('[data-testid="accept-recap-dialog"]')).toBeNull()
    wrapper.unmount()
  })

  it('passes the compensation type and net amount to the UGC engagement modal (lot D9)', async () => {
    const wrapper = await mountPage(
      makeBooking({
        status: 'commission_paid',
        type_contenu: 'UGC',
        can_accept: true,
        type_compensation: 'hybrid',
        montant_face_recoit: 8500,
        nombre_videos: 2,
        nom_produit: 'Tenue Shade Fit',
        accepted_at: null,
      }),
    )

    const stub = wrapper.findComponent({ name: 'UgcEngagementModal' })
    expect(stub.props('typeCompensation')).toBe('hybrid')
    expect(stub.props('montantFaceRecoit')).toBe(8500)
  })

  describe('cash accept recap dialog (lot D9)', () => {
    async function openRecap(overrides: Record<string, unknown> = {}) {
      const wrapper = await mountPage(
        makeBooking({
          status: 'pending',
          can_accept: true,
          accepted_at: null,
          date_debut: '2026-11-10T12:00:00Z',
          date_fin: '2026-11-12T12:00:00Z',
          duree_heures: 6,
          lieu: 'Cotonou',
          montant_face_recoit: 42500,
          ...overrides,
        }),
      )
      await wrapper.findAll('button').find((b) => b.text() === 'Accepter')!.trigger('click')
      await flushPromises()
      return wrapper
    }

    it('shows dates, place, duration, net amount and the verified cancellation rules', async () => {
      const wrapper = await openRecap()
      const text = document.body.querySelector('[data-testid="accept-recap-dialog"]')!.textContent ?? ''

      expect(text).toContain('Du 10 novembre 2026 au 12 novembre 2026')
      expect(text).toContain('Cotonou')
      expect(text).toContain('max 6h')
      expect(document.body.querySelector('[data-testid="accept-recap-amount"]')!.textContent).toContain('42')
      expect(text).toContain("jusqu'à 24 h avant le jour du tournage")
      expect(text).toContain("pénalité d'un point")
      expect(text).toContain('24 h pour payer')
      wrapper.unmount()
    })

    it('Retour closes the dialog without sending any request', async () => {
      const wrapper = await openRecap()
      document.body.querySelector<HTMLButtonElement>('[data-testid="accept-recap-back"]')!.click()
      await flushPromises()

      expect(document.body.querySelector('[data-testid="accept-recap-dialog"]')).toBeNull()
      expect(mockAccept).not.toHaveBeenCalled()
      wrapper.unmount()
    })

    it('Escape closes the dialog without sending any request', async () => {
      const wrapper = await openRecap()
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
      await flushPromises()

      expect(document.body.querySelector('[data-testid="accept-recap-dialog"]')).toBeNull()
      expect(mockAccept).not.toHaveBeenCalled()
      wrapper.unmount()
    })

    it('puts the initial focus on the confirm action', async () => {
      const wrapper = await openRecap()
      await flushPromises()

      expect(document.activeElement).toBe(
        document.body.querySelector('[data-testid="accept-recap-confirm"]'),
      )
      wrapper.unmount()
    })
  })

  it('hides the 24h payment deadline for an accepted UGC booking and keeps it for cash (story 2.4)', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2

    const ugcWrapper = await mountPage(
      makeBooking({
        status: 'accepted',
        type_contenu: 'UGC',
        producer_id: 2,
        accepted_at: new Date().toISOString(),
      }),
    )
    expect(ugcWrapper.text()).not.toContain('Paiement requis avant')

    const cashWrapper = await mountPage(
      makeBooking({
        status: 'accepted',
        producer_id: 2,
        accepted_at: new Date().toISOString(),
      }),
    )
    expect(cashWrapper.text()).toContain('Paiement requis avant')
  })

  it('routes to pricing on a UGC_SUBSCRIPTION_REQUIRED accept failure (story 2.4)', async () => {
    mockAccept.mockImplementationOnce(async () => {
      mockActionError.value = "L'accès aux missions UGC est réservé aux Faces abonnées Pro ou Élite."
      mockActionErrorCode.value = 'UGC_SUBSCRIPTION_REQUIRED'
      return null
    })
    const wrapper = await mountPage(
      makeBooking({
        status: 'commission_paid',
        type_contenu: 'UGC',
        can_accept: true,
        accepted_at: null,
      }),
    )

    const stub = wrapper.findComponent({ name: 'UgcEngagementModal' })
    stub.vm.$emit('confirm')
    await flushPromises()

    expect(wrapper.vm.$router.currentRoute.value.name).toBe('pricing')
    expect(wrapper.vm.$router.currentRoute.value.query.redirect).toBe('/face/bookings/booking-uuid-1')
  })

  it('routes to the suspension page on a UGC_SUSPENDED accept failure', async () => {
    mockAccept.mockImplementationOnce(async () => {
      mockActionError.value = 'Votre accès aux missions UGC est suspendu.'
      mockActionErrorCode.value = 'UGC_SUSPENDED'
      return null
    })
    const wrapper = await mountPage(
      makeBooking({
        status: 'commission_paid',
        type_contenu: 'UGC',
        can_accept: true,
        accepted_at: null,
      }),
    )

    const stub = wrapper.findComponent({ name: 'UgcEngagementModal' })
    stub.vm.$emit('confirm')
    await flushPromises()

    expect(wrapper.vm.$router.currentRoute.value.name).toBe('face-ugc-suspension')
  })

  it('shows the UGC dotation summary and hides the shoot fields + cash finances for a UGC booking', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({
        status: 'commission_paid',
        type_contenu: 'UGC',
        commission_ugc: 2500,
        nom_produit: 'Tenue Shade Fit',
        valeur_produit: 45000,
        type_compensation_label: 'Produit seul',
        date_debut: null,
        date_fin: null,
        duree_heures: null,
        lieu: null,
        producer_id: 2,
      }),
    )

    const text = wrapper.text()
    expect(text).toContain('Dotation UGC')
    expect(text).toContain('Tenue Shade Fit')
    expect(text).not.toContain('Date de début')
    expect(text).not.toContain('Invalid Date')
    expect(text).not.toContain('Finances') // cash finances card hidden for UGC
  })
})

describe('FaceBookingDetailPage — UGC shipment & timeline (story 3.2)', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockActionError.value = null
    mockActionErrorCode.value = null
    mockShipmentError.value = null
    mockShipmentErrorCode.value = null
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
    mockConfirmShipment.mockReset()
  })

  it('renders the UGC timeline instead of the cash timeline for UGC bookings', async () => {
    const wrapper = await mountPage(makeUgcBooking())

    expect(wrapper.find('[data-testid="ugc-booking-timeline-card"]').exists()).toBe(true)
    // accepted sans shipment → étape 3 (fix du « recul » defer 2.4)
    expect(wrapper.find('[data-testid="ugc-timeline-stub"]').attributes('data-current')).toBe('3')
    expect(wrapper.find('[data-testid="cash-timeline-stub"]').exists()).toBe(false)
  })

  it('shows the cash step bar (not the UGC timeline) for non-UGC bookings', async () => {
    const wrapper = await mountPage(makeBooking())

    expect(wrapper.find('[data-testid="booking-steps"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-booking-timeline-card"]').exists()).toBe(false)
  })

  it('shows the shipment panel to the producer on an accepted UGC booking', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(makeUgcBooking({ producer_id: 2 }))

    const panel = wrapper.find('[data-testid="ugc-shipment-panel"]')
    expect(panel.exists()).toBe(true)
    expect(panel.text()).toContain('Étape 3 sur 6 · Expédition')
    expect(panel.text()).toContain("Confirmer l'envoi du produit")
    expect(panel.text()).toContain('Sneakers Shade Fit')
  })

  it('hides the shipment panel from the Face', async () => {
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    const wrapper = await mountPage(makeUgcBooking())

    expect(wrapper.find('[data-testid="ugc-shipment-panel"]').exists()).toBe(false)
  })

  it('shows the tracking card instead of the panel once shipped', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(makeUgcBooking({ producer_id: 2, shipment: makeShipment() }))

    expect(wrapper.find('[data-testid="tracking-card-stub"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-shipment-panel"]').exists()).toBe(false)
    // Le shipment fait avancer la timeline à l'étape 4.
    expect(wrapper.find('[data-testid="ugc-timeline-stub"]').attributes('data-current')).toBe('4')
  })

  it('shows the chat section on an accepted UGC booking', async () => {
    const wrapper = await mountPage(makeUgcBooking())

    expect(wrapper.find('[data-testid="booking-chat-section"]').exists()).toBe(true)
  })

  it('does not show the chat section on an accepted cash booking', async () => {
    const wrapper = await mountPage(makeBooking({ status: 'accepted' }))

    expect(wrapper.find('[data-testid="booking-chat-section"]').exists()).toBe(false)
  })

  it('applies the shipment locally on success without refetching (D-3.1.c)', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    mockConfirmShipment.mockResolvedValue(makeShipment())
    const wrapper = await mountPage(makeUgcBooking({ producer_id: 2 }))

    expect(wrapper.find('[data-testid="ugc-shipment-panel"]').exists()).toBe(true)

    await wrapper.find('[data-testid="shipment-form-stub"]').trigger('click')
    await flushPromises()

    // Le statut booking ne change pas au confirm : assignation locale, AUCUN refetch.
    expect(mockFetchBooking).toHaveBeenCalledTimes(1) // mount uniquement
    expect(wrapper.find('[data-testid="ugc-shipment-panel"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="tracking-card-stub"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-timeline-stub"]').attributes('data-current')).toBe('4')
  })

  it('refetches the booking when confirmation fails with ALREADY_SHIPPED', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    mockConfirmShipment.mockImplementation(async () => {
      mockShipmentError.value = "L'expédition de ce deal a déjà été confirmée."
      mockShipmentErrorCode.value = 'ALREADY_SHIPPED'
      return null
    })
    const wrapper = await mountPage(makeUgcBooking({ producer_id: 2 }))

    expect(mockFetchBooking).toHaveBeenCalledTimes(1) // mount

    await wrapper.find('[data-testid="shipment-form-stub"]').trigger('click')
    await flushPromises()

    expect(mockConfirmShipment).toHaveBeenCalledWith('booking', 'booking-uuid-1', {
      transporteur: 'Gozem',
      numero_suivi: 'GZM-1',
    })
    expect(mockFetchBooking).toHaveBeenCalledTimes(2) // refetch D-3.2.e
    expect(mockFetchBooking).toHaveBeenLastCalledWith('booking-uuid-1')
  })
})

describe('FaceBookingDetailPage — carte de suivi Face & réception (story 3.4)', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockShipmentError.value = null
    mockShipmentErrorCode.value = null
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
    mockConfirmShipment.mockReset()
    mockConfirmReceipt.mockReset()
    mockUploadDeliverable.mockReset()
    mockDeliverableError.value = null
    mockDeliverableErrorCode.value = null
    mockToastSuccess.mockReset()
    mockToastError.mockReset()
    mockToastWarning.mockReset()
    mockToastInfo.mockReset()
  })

  it('shows the Face tracking card instead of the horizontal timeline once shipped', async () => {
    const wrapper = await mountPage(makeUgcBooking({ shipment: makeShipment() }))

    const card = wrapper.find('[data-testid="face-tracking-card-stub"]')
    expect(card.exists()).toBe(true)
    // La timeline verticale vit DANS la carte : la H disparaît (D-3.4.e).
    expect(wrapper.find('[data-testid="ugc-booking-timeline-card"]').exists()).toBe(false)
    expect(card.attributes('data-current')).toBe('4')
  })

  it('keeps the horizontal timeline for the Face before shipment', async () => {
    const wrapper = await mountPage(makeUgcBooking())

    expect(wrapper.find('[data-testid="ugc-booking-timeline-card"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="face-tracking-card-stub"]').exists()).toBe(false)
  })

  it('does not show the Face tracking card to the producer', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(makeUgcBooking({ producer_id: 2, shipment: makeShipment() }))

    // Le Producteur garde timeline H + tracking card 3.2 (D-3.4.e).
    expect(wrapper.find('[data-testid="face-tracking-card-stub"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-booking-timeline-card"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="tracking-card-stub"]').exists()).toBe(true)
  })

  it('confirms the receipt through the modal and applies the shipment locally without refetching (D-3.3.i)', async () => {
    mockConfirmReceipt.mockResolvedValue({
      shipment: makeShipment({
        tunnel_status: 'received',
        tunnel_status_label: 'Produit reçu',
        recu_le: '2026-06-12T12:00:00+00:00',
        unboxing_deadline_at: '2026-06-19T12:00:00+00:00',
      }),
      dispute: { contest: null, report: { allowed: false, available_at: null, blocked_reason: 'already_received' }, damage: { allowed: true, deadline_at: '2026-06-15T12:00:00+00:00', blocked_reason: null }, disputes: [] },
    })
    const wrapper = await mountPage(makeUgcBooking({ shipment: makeShipment() }))

    // Le CTA de la carte ouvre la modal — pas de POST direct (D-3.4.c).
    await wrapper.find('[data-testid="face-tracking-card-stub"]').trigger('click')
    expect(mockConfirmReceipt).not.toHaveBeenCalled()

    // Photos de réception obligatoires (spec réception) : confirmation bloquée tant
    // qu'aucune photo n'est jointe, puis les photos partent avec la confirmation.
    expect(wrapper.find('[data-testid="receipt-modal-confirm"]').attributes('disabled')).toBeDefined()
    await wrapper.find('[data-testid="select-reception-photo"]').trigger('click')
    expect(wrapper.find('[data-testid="receipt-modal-confirm"]').attributes('disabled')).toBeUndefined()

    await wrapper.find('[data-testid="receipt-modal-confirm"]').trigger('click')
    await flushPromises()

    expect(mockConfirmReceipt).toHaveBeenCalledWith('shipment-uuid-1', [expect.any(File)])
    expect(mockFetchBooking).toHaveBeenCalledTimes(1) // mount uniquement — pas de refetch
    expect(mockToastSuccess).toHaveBeenCalledWith('Réception confirmée. Vous avez 7 jours pour envoyer la vidéo Unboxing.')
    expect((mockBooking.value?.shipment as Record<string, unknown>).tunnel_status).toBe('received')
    // « Signaler un produit abîmé » est là sans rechargement.
    expect(wrapper.find('[data-testid="face-tracking-damage-stub"]').exists()).toBe(true)
  })

  it('refetches the booking when receipt fails with ALREADY_RECEIVED', async () => {
    mockConfirmReceipt.mockImplementation(async () => {
      mockShipmentError.value = 'La réception de ce produit a déjà été confirmée.'
      mockShipmentErrorCode.value = 'ALREADY_RECEIVED'
      return null
    })
    const wrapper = await mountPage(makeUgcBooking({ shipment: makeShipment() }))

    await wrapper.find('[data-testid="face-tracking-card-stub"]').trigger('click')
    await wrapper.find('[data-testid="select-reception-photo"]').trigger('click')
    await wrapper.find('[data-testid="receipt-modal-confirm"]').trigger('click')
    await flushPromises()

    expect(mockToastInfo).toHaveBeenCalledWith('La réception de ce produit a déjà été confirmée.')
    expect(mockFetchBooking).toHaveBeenCalledTimes(2) // mount + refetch multi-onglets (D-3.2.e)
    expect(mockFetchBooking).toHaveBeenLastCalledWith('booking-uuid-1')
  })

  it('shows the server message and refetches when the deal no longer accepts the receipt', async () => {
    mockConfirmReceipt.mockImplementation(async () => {
      mockShipmentError.value = 'La commission de ce deal est en cours de remboursement — action impossible.'
      mockShipmentErrorCode.value = 'INVALID_STATUS'
      return null
    })
    const wrapper = await mountPage(makeUgcBooking({ shipment: makeShipment() }))

    await wrapper.find('[data-testid="face-tracking-card-stub"]').trigger('click')
    await wrapper.find('[data-testid="select-reception-photo"]').trigger('click')
    await wrapper.find('[data-testid="receipt-modal-confirm"]').trigger('click')
    await flushPromises()

    expect(mockToastError).toHaveBeenCalledWith(
      'La commission de ce deal est en cours de remboursement — action impossible.',
    )
    expect(mockFetchBooking).toHaveBeenCalledTimes(2) // le deal a changé entre-temps : la page se recharge
  })

  it('uploads the unboxing video and refetches the booking on success', async () => {
    mockUploadDeliverable.mockResolvedValue({ id: 'deliverable-uuid-1', kind: 'unboxing' })
    const wrapper = await mountPage(makeUgcBooking({ shipment: makeShipment() }))

    await wrapper.find('[data-testid="face-tracking-upload-stub"]').trigger('click')
    await flushPromises()

    expect(mockUploadDeliverable).toHaveBeenCalledWith('shipment-uuid-1', expect.any(File))
    expect(mockToastSuccess).toHaveBeenCalledWith('Vidéo Unboxing déposée\u00A0: en attente de validation')
    // D-4.2.d : le 201 porte la DeliverableResource, PAS le shipment → refetch.
    expect(mockFetchBooking).toHaveBeenCalledTimes(2) // mount + refetch
    expect(mockFetchBooking).toHaveBeenLastCalledWith('booking-uuid-1')
  })

  const received = { tunnel_status: 'received', recu_le: '2026-06-14T10:00:00+00:00', unboxing_deadline_at: '2099-01-01T12:00:00+00:00' }
  const avisPending = { tunnel_status: 'avis_pending', avis_deadline_at: '2099-01-01T12:00:00+00:00' }
  const validatedUnboxing = [{ id: 'd1', kind: 'unboxing', validation_status: 'validated', validated_at: '2026-06-15T10:00:00+00:00' }]

  it.each([
    ['sur place', { ugc_nature: 'prestation', shipment: makeShipment(received) }, 'unboxing'],
    ['Avis', { shipment: makeShipment(avisPending), deliverables: validatedUnboxing }, 'avis'],
  ])('nomme la vidéo %s après le dépôt, et quand l’envoi échoue', async (label, overrides, kind) => {
    mockUploadDeliverable.mockResolvedValueOnce({ id: 'deliverable-uuid-2', kind }).mockResolvedValue(null)
    const wrapper = await mountPage(makeUgcBooking(overrides))
    const upload = async () => {
      await wrapper.find('[data-testid="face-tracking-upload-stub"]').trigger('click')
      await flushPromises()
    }

    await upload()
    expect(mockToastSuccess).toHaveBeenCalledWith(`Vidéo ${label} déposée\u00A0: en attente de validation`)

    mockDeliverableError.value = null
    mockDeliverableErrorCode.value = 'ALREADY_UPLOADED'
    await upload()
    expect(mockToastInfo).toHaveBeenCalledWith(`Votre vidéo ${label} a déjà été déposée.`)

    mockDeliverableErrorCode.value = null
    await upload()
    expect(mockToastError).toHaveBeenCalledWith(`La vidéo ${label} n'a pas pu être envoyée. Réessayez.`)
  })

  it('refetches the booking when the upload reports ALREADY_UPLOADED', async () => {
    mockUploadDeliverable.mockImplementation(async () => {
      mockDeliverableError.value = 'Votre vidéo Unboxing a déjà été déposée pour ce deal.'
      mockDeliverableErrorCode.value = 'ALREADY_UPLOADED'
      return null
    })
    const wrapper = await mountPage(makeUgcBooking({ shipment: makeShipment() }))

    await wrapper.find('[data-testid="face-tracking-upload-stub"]').trigger('click')
    await flushPromises()

    expect(mockToastInfo).toHaveBeenCalledWith('Votre vidéo Unboxing a déjà été déposée pour ce deal.')
    expect(mockFetchBooking).toHaveBeenCalledTimes(2) // mount + resync multi-onglets
    expect(mockFetchBooking).toHaveBeenLastCalledWith('booking-uuid-1')
  })

  it('refetches the booking when the upload reports INVALID_STATUS', async () => {
    mockUploadDeliverable.mockImplementation(async () => {
      mockDeliverableError.value = "La vidéo ne peut pas être déposée dans l'état actuel de ce deal."
      mockDeliverableErrorCode.value = 'INVALID_STATUS'
      return null
    })
    const wrapper = await mountPage(makeUgcBooking({ shipment: makeShipment() }))

    await wrapper.find('[data-testid="face-tracking-upload-stub"]').trigger('click')
    await flushPromises()

    expect(mockToastError).toHaveBeenCalledWith(
      "La vidéo ne peut pas être déposée dans l'état actuel de ce deal.",
    )
    expect(mockFetchBooking).toHaveBeenCalledTimes(2) // mount + resync (fenêtre fermée)
  })

  it('shows an error toast without refetching when the upload fails', async () => {
    mockUploadDeliverable.mockImplementation(async () => {
      mockDeliverableError.value = 'Format non supporté.'
      mockDeliverableErrorCode.value = null // validation client/errors.video → branche « autre »
      return null
    })
    const wrapper = await mountPage(makeUgcBooking({ shipment: makeShipment() }))

    await wrapper.find('[data-testid="face-tracking-upload-stub"]').trigger('click')
    await flushPromises()

    expect(mockToastError).toHaveBeenCalledWith('Format non supporté.')
    expect(mockFetchBooking).toHaveBeenCalledTimes(1) // pas de refetch : l'état du deal n'a pas changé
  })

  it('passes the booking deliverables to the Face tracking card (4.6)', async () => {
    const wrapper = await mountPage(
      makeUgcBooking({
        shipment: makeShipment({ tunnel_status: 'avis_pending', avis_deadline_at: '2026-06-26T12:00:00+00:00' }),
        deliverables: [
          { id: 'd1', kind: 'unboxing', validation_status: 'validated' },
          { id: 'd2', kind: 'avis', validation_status: 'rejected' },
        ],
      }),
    )

    const card = wrapper.find('[data-testid="face-tracking-card-stub"]')
    expect(card.exists()).toBe(true)
    expect(card.attributes('data-deliverables-count')).toBe('2')
  })

  it('uploads in the Avis phase and refetches the booking (handler réutilisé, kind dérivé serveur)', async () => {
    mockUploadDeliverable.mockResolvedValue({ id: 'deliverable-uuid-2', kind: 'avis' })
    const wrapper = await mountPage(
      makeUgcBooking({
        shipment: makeShipment({ tunnel_status: 'avis_pending', avis_deadline_at: '2026-06-26T12:00:00+00:00' }),
        deliverables: [{ id: 'd1', kind: 'unboxing', validation_status: 'validated' }],
      }),
    )

    await wrapper.find('[data-testid="face-tracking-upload-stub"]').trigger('click')
    await flushPromises()

    expect(mockUploadDeliverable).toHaveBeenCalledWith('shipment-uuid-1', expect.any(File))
    // D-4.2.d : le 201 porte la DeliverableResource → refetch (mount + refetch).
    expect(mockFetchBooking).toHaveBeenCalledTimes(2)
    expect(mockFetchBooking).toHaveBeenLastCalledWith('booking-uuid-1')
  })
})

describe('FaceBookingDetailPage — fenêtre de contestation 72 h', () => {
  const dueAt = '2099-01-01T12:00:00Z'

  beforeEach(() => {
    document.body.innerHTML = ''
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockActionError.value = null
    mockActionErrorCode.value = null
    mockActionErrorStatus.value = null
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
    mockContest.mockReset()
    mockToastSuccess.mockReset()
    mockToastError.mockReset()
  })

  it('shows the producer a refund date banner and no contest button', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(makeBooking({ status: 'no_show', producer_id: 2, settlement_due_at: dueAt }))

    expect(wrapper.find('[data-testid="settlement-producer"]').text()).toContain('Remboursement prévu le')
    expect(wrapper.find('[data-testid="settlement-producer"]').text()).toContain('si la Face ne conteste pas')
    expect(wrapper.find('[data-testid="contest-btn"]').exists()).toBe(false)
  })

  it('shows the face the contest deadline and a Contester button', async () => {
    const wrapper = await mountPage(makeBooking({ status: 'no_show', settlement_due_at: dueAt }))

    expect(wrapper.find('[data-testid="settlement-face"]').text()).toContain('Vous pouvez contester jusqu\'au')
    expect(wrapper.find('[data-testid="contest-btn"]').exists()).toBe(true)
  })

  it('shows the same banner for a late producer cancellation', async () => {
    const wrapper = await mountPage(
      makeBooking({ status: 'cancelled_by_producer', settlement_due_at: dueAt, cancellation_reason: 'other' }),
    )

    expect(wrapper.find('[data-testid="contest-btn"]').exists()).toBe(true)
  })

  it('hides the contest button once the window is over', async () => {
    const wrapper = await mountPage(
      makeBooking({ status: 'no_show', settlement_due_at: '2020-01-01T00:00:00Z' }),
    )

    expect(wrapper.find('[data-testid="contest-btn"]').exists()).toBe(false)
    // Avant le passage du job horaire : plus de date passée promise, message neutre aux deux parties.
    expect(wrapper.find('[data-testid="settlement-over"]').text()).toContain('Délai terminé : règlement en cours.')
    expect(wrapper.find('[data-testid="settlement-face"]').exists()).toBe(false)
  })

  it('tells the producer too that the window is over instead of a past refund date', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(
      makeBooking({ status: 'no_show', producer_id: 2, settlement_due_at: '2020-01-01T00:00:00Z' }),
    )

    expect(wrapper.find('[data-testid="settlement-over"]').text()).toContain('Délai terminé : règlement en cours.')
    expect(wrapper.find('[data-testid="settlement-producer"]').exists()).toBe(false)
  })

  it('tells the face what happens without a contest', async () => {
    const wrapper = await mountPage(makeBooking({ status: 'no_show', settlement_due_at: dueAt }))

    expect(wrapper.find('[data-testid="settlement-face"]').text()).toContain(
      'Sans contestation de votre part, le Producteur sera remboursé le',
    )
  })

  it.each([
    ['Face', 1, 'favor_producer', null, 'Délai de contestation écoulé : le Producteur a été remboursé.'],
    ['Face', 1, 'favor_producer', '2026-10-10T10:00:00Z', 'L\'administrateur a tranché en faveur du Producteur.'],
    ['Face', 1, 'favor_face', '2026-10-10T10:00:00Z', 'L\'administrateur a tranché en votre faveur'],
    ['Producer', 2, 'favor_producer', null, 'Aucune contestation : vous avez été remboursé.'],
    ['Producer', 2, 'favor_producer', '2026-10-10T10:00:00Z', 'L\'administrateur a tranché en votre faveur : vous avez été remboursé.'],
    ['Producer', 2, 'favor_face', '2026-10-10T10:00:00Z', 'L\'administrateur a tranché en faveur de la Face'],
  ])('outcome line for %s (outcome %s, disputed_at %s)', async (role, userId, outcome, disputedAt, expected) => {
    mockUserableType.value = role as string
    mockUserId.value = userId as number
    const wrapper = await mountPage(
      makeBooking({
        status: outcome === 'favor_face' ? 'completed' : 'no_show',
        producer_id: 2,
        settlement_due_at: dueAt,
        disputed_at: disputedAt,
        dispute_resolved_at: '2026-10-11T10:00:00Z',
        dispute_outcome: outcome,
      }),
    )

    expect(wrapper.find('[data-testid="dispute-outcome"]').text()).toContain(expected as string)
  })

  it('closes the dialog and refetches the booking when the contest is rejected with a 422', async () => {
    mockContest.mockResolvedValue(null)
    mockActionError.value = 'Le délai de contestation de 72 h est dépassé.'
    mockActionErrorStatus.value = 422
    const wrapper = await mountPage(makeBooking({ status: 'no_show', settlement_due_at: dueAt }))
    mockFetchBooking.mockClear()

    await wrapper.find('[data-testid="contest-btn"]').trigger('click')
    const textarea = document.body.querySelector<HTMLTextAreaElement>('[data-testid="contest-message"]')!
    textarea.value = 'Message de contestation suffisant.'
    textarea.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()
    document.body.querySelector<HTMLButtonElement>('[data-testid="confirm-contest-btn"]')!.click()
    await flushPromises()

    expect(document.body.querySelector('[data-testid="contest-dialog"]')).toBeNull()
    expect(mockFetchBooking).toHaveBeenCalledWith('booking-uuid-1')
    mockActionErrorStatus.value = null
    wrapper.unmount()
  })

  it('shows "Contestation en cours" when disputed, without contest button', async () => {
    const wrapper = await mountPage(
      makeBooking({ status: 'no_show', settlement_due_at: dueAt, disputed_at: '2026-10-10T10:00:00Z' }),
    )

    expect(wrapper.find('[data-testid="settlement-disputed"]').text()).toContain(
      'Contestation en cours : un administrateur va trancher.',
    )
    expect(wrapper.find('[data-testid="contest-btn"]').exists()).toBe(false)
  })

  it('shows the resolved outcome on one line', async () => {
    const wrapper = await mountPage(
      makeBooking({
        status: 'completed',
        settlement_due_at: dueAt,
        dispute_resolved_at: '2026-10-11T10:00:00Z',
        dispute_outcome: 'favor_face',
      }),
    )

    expect(wrapper.find('[data-testid="settlement-banner"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="dispute-outcome"]').text()).toContain('en votre faveur')
  })

  it('shows no settlement banner on a legacy no-show (no settlement_due_at)', async () => {
    const wrapper = await mountPage(makeBooking({ status: 'no_show', settlement_due_at: null }))

    expect(wrapper.find('[data-testid="settlement-banner"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="dispute-outcome"]').exists()).toBe(false)
  })

  it('keeps the confirm button disabled until the message has 10 characters, then calls the API', async () => {
    const contested = makeBooking({ status: 'no_show', settlement_due_at: dueAt, disputed_at: '2026-10-10T10:00:00Z' })
    mockContest.mockResolvedValue(contested)
    const wrapper = await mountPage(makeBooking({ status: 'no_show', settlement_due_at: dueAt }))

    await wrapper.find('[data-testid="contest-btn"]').trigger('click')
    const textarea = document.body.querySelector<HTMLTextAreaElement>('[data-testid="contest-message"]')
    const confirmBtn = () => document.body.querySelector<HTMLButtonElement>('[data-testid="confirm-contest-btn"]')
    expect(textarea).not.toBeNull()
    expect(confirmBtn()!.disabled).toBe(true)

    textarea!.value = 'court'
    textarea!.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()
    expect(confirmBtn()!.disabled).toBe(true)

    textarea!.value = '  J\'étais bien présente sur place.  '
    textarea!.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()
    expect(confirmBtn()!.disabled).toBe(false)

    confirmBtn()!.click()
    await flushPromises()

    expect(mockContest).toHaveBeenCalledWith('booking-uuid-1', 'J\'étais bien présente sur place.')
    expect(mockToastSuccess).toHaveBeenCalled()
    expect(wrapper.find('[data-testid="settlement-disputed"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows an error toast and keeps the dialog open when the contest fails', async () => {
    mockContest.mockResolvedValue(null)
    mockActionError.value = 'Le délai de contestation de 72 h est dépassé.'
    const wrapper = await mountPage(makeBooking({ status: 'no_show', settlement_due_at: dueAt }))

    await wrapper.find('[data-testid="contest-btn"]').trigger('click')
    const textarea = document.body.querySelector<HTMLTextAreaElement>('[data-testid="contest-message"]')!
    textarea.value = 'Message de contestation suffisant.'
    textarea.dispatchEvent(new Event('input', { bubbles: true }))
    await flushPromises()
    document.body.querySelector<HTMLButtonElement>('[data-testid="confirm-contest-btn"]')!.click()
    await flushPromises()

    expect(mockToastError).toHaveBeenCalledWith('Le délai de contestation de 72 h est dépassé.')
    expect(document.body.querySelector('[data-testid="contest-dialog"]')).not.toBeNull()
    wrapper.unmount()
  })
})

describe('FaceBookingDetailPage — délai d\'annulation Face (24 h avant le jour du tournage)', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    mockFetchBooking.mockReset()
  })

  it('avant l\'échéance : bouton Annuler visible et échéance affichée', async () => {
    const deadline = new Date(Date.now() + 2 * 86400000).toISOString()
    const wrapper = await mountPage(
      makeBooking({ status: 'accepted', face_cancellation_deadline: deadline }),
    )

    expect(wrapper.find('[data-testid="face-cancel-btn"]').exists()).toBe(true)
    const info = wrapper.find('[data-testid="face-cancel-deadline"]')
    expect(info.exists()).toBe(true)
    expect(info.text()).toContain('Annulation possible jusqu\'au')
    expect(info.classes()).toEqual(expect.arrayContaining([
      'rounded-[10px]', 'border', 'border-gray-200', 'bg-gray-50', 'px-4', 'py-3', 'text-sm', 'text-gray-700',
    ]))
    wrapper.unmount()
  })

  it('après l\'échéance : bouton masqué et explication affichée', async () => {
    const deadline = new Date(Date.now() - 60000).toISOString()
    const wrapper = await mountPage(
      makeBooking({ status: 'paid', face_cancellation_deadline: deadline }),
    )

    expect(wrapper.find('[data-testid="face-cancel-btn"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="face-cancel-closed"]').text()).toContain(
      'Annulation impossible à moins de 24 h du jour du tournage',
    )
    expect(wrapper.find('[data-testid="face-cancel-closed"]').classes()).toEqual(expect.arrayContaining([
      'rounded-[10px]', 'border', 'border-amber-200', 'bg-amber-50', 'px-4', 'py-3', 'text-sm', 'text-amber-800',
    ]))
    wrapper.unmount()
  })

  it('le Producteur n\'est pas concerné par l\'échéance', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const deadline = new Date(Date.now() - 60000).toISOString()
    const wrapper = await mountPage(
      makeBooking({ status: 'accepted', producer_id: 2, face_cancellation_deadline: deadline }),
    )

    expect(wrapper.find('[data-testid="face-cancel-closed"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('FaceBookingDetailPage — dialogue de refus, filtre de coordonnées (lot B12)', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockActionError.value = null
    mockActionErrorCode.value = null
    mockActionErrorStatus.value = null
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    mockRefuse.mockReset()
    mockToastError.mockReset()
  })

  async function openRefuseDialog() {
    const wrapper = await mountPage(makeBooking({ status: 'pending', can_refuse: true, can_accept: true }))
    await wrapper.findAll('button').find((b) => b.text().startsWith('Refuser'))!.trigger('click')
    const showReason = Array.from(document.body.querySelectorAll('button')).find((b) =>
      b.textContent?.includes('Ajouter une raison'),
    )
    showReason!.click()
    await flushPromises()
    return wrapper
  }

  async function typeReason(text: string) {
    const textarea = document.body.querySelector<HTMLTextAreaElement>('[data-testid="refuse-reason-textarea"]')!
    textarea.value = text
    textarea.dispatchEvent(new Event('input'))
    await flushPromises()
  }

  it('shows the client-side error and blocks the request when the reason contains a phone number', async () => {
    const wrapper = await openRefuseDialog()
    await typeReason('Appelez-moi au 97 12 34 56')

    expect(document.body.querySelector('[data-testid="refuse-reason-error"]')?.textContent).toContain('coordonnées')
    const confirm = document.body.querySelector<HTMLButtonElement>('[data-testid="confirm-refuse-button"]')!
    expect(confirm.disabled).toBe(true)
    confirm.click()
    await flushPromises()
    expect(mockRefuse).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('sends a clean reason without error', async () => {
    mockRefuse.mockResolvedValueOnce(makeBooking({ status: 'refused' }))
    const wrapper = await openRefuseDialog()
    await typeReason('Je ne suis pas disponible.')

    expect(document.body.querySelector('[data-testid="refuse-reason-error"]')).toBeNull()
    document.body.querySelector<HTMLButtonElement>('[data-testid="confirm-refuse-button"]')!.click()
    await flushPromises()
    expect(mockRefuse).toHaveBeenCalledWith('booking-uuid-1', 'Je ne suis pas disponible.')
    wrapper.unmount()
  })

  it('displays the server 422 message under the field instead of a toast', async () => {
    mockRefuse.mockImplementationOnce(async () => {
      mockActionError.value = 'Pour votre sécurité, ne partagez pas de coordonnées.'
      mockActionErrorStatus.value = 422
      return null
    })
    const wrapper = await openRefuseDialog()
    await typeReason('Je suis disponible')
    document.body.querySelector<HTMLButtonElement>('[data-testid="confirm-refuse-button"]')!.click()
    await flushPromises()

    expect(document.body.querySelector('[data-testid="refuse-reason-error"]')?.textContent).toContain(
      'ne partagez pas de coordonnées',
    )
    expect(mockToastError).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})

describe('FaceBookingDetailPage — échéances de réponse et de commission (lot B10)', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    mockFetchBooking.mockReset()
  })

  it('la Face voit « Répondez avant le … » sur une demande en attente', async () => {
    const deadline = new Date(Date.now() + 2 * 86400000)
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', accepted_at: null, face_response_deadline: deadline.toISOString() }),
    )

    const banner = wrapper.find('[data-testid="face-response-deadline"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain(`Répondez avant le ${formatBookingDeadline(deadline.toISOString())}`)
    wrapper.unmount()
  })

  it('le Producer voit le délai laissé à la Face', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const deadline = new Date(Date.now() + 86400000).toISOString()
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', accepted_at: null, face_response_deadline: deadline }),
    )

    expect(wrapper.find('[data-testid="face-response-deadline"]').text()).toContain('La Face a jusqu\'au')
    wrapper.unmount()
  })

  it('aucune échéance affichée une fois dépassée ou hors attente', async () => {
    const past = await mountPage(
      makeBooking({ status: 'pending', accepted_at: null, face_response_deadline: new Date(Date.now() - 60000).toISOString() }),
    )
    expect(past.find('[data-testid="face-response-deadline"]').exists()).toBe(false)
    past.unmount()

    const accepted = await mountPage(
      makeBooking({ status: 'accepted', face_response_deadline: new Date(Date.now() + 86400000).toISOString() }),
    )
    expect(accepted.find('[data-testid="face-response-deadline"]').exists()).toBe(false)
    accepted.unmount()
  })

  it('le Producer voit l\'échéance de la commission UGC', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const deadline = new Date(Date.now() + 86400000).toISOString()
    const wrapper = await mountPage(
      makeUgcBooking({ status: 'pending', commission_ugc: 2500, ugc_commission_payment_deadline: deadline }),
    )

    expect(wrapper.find('[data-testid="ugc-commission-deadline"]').text()).toContain('Réglez la commission avant le')
    wrapper.unmount()
  })
})

describe('FaceBookingDetailPage — paiement du booking sous 24 h (lot B11)', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    mockFetchBooking.mockReset()
  })

  it('la Face voit aussi l\'échéance de paiement', async () => {
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    const deadline = new Date(Date.now() + 3 * 3600000).toISOString()
    const wrapper = await mountPage(
      makeBooking({ status: 'accepted', payment_deadline: deadline, can_pay: false }),
    )

    const banner = wrapper.find('[data-testid="payment-deadline"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain(`Le Producteur doit payer avant le ${formatBookingDeadline(deadline)}`)
    expect(banner.text()).toContain('sinon la demande expirera')
    expect(banner.text()).not.toContain('annulé')
    wrapper.unmount()
  })

  it('le bouton « Payer » reste visible jusqu\'à l\'échéance exacte puis disparaît', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'Date'] })
    try {
      vi.setSystemTime(new Date('2026-10-21T11:59:30Z'))
      const wrapper = await mountPage(
        makeBooking({
          status: 'accepted',
          accepted_at: '2026-10-20T12:00:00Z',
          payment_deadline: '2026-10-21T12:00:00+00:00',
          can_pay: true,
        }),
      )

      expect(wrapper.text()).toMatch(/Payer\s+57/)
      expect(wrapper.find('[data-testid="payment-deadline"]').text()).toContain('Paiement requis avant le 21/10 à 13:00')

      await vi.advanceTimersByTimeAsync(29000)
      expect(wrapper.text()).toMatch(/Payer\s+57/)

      await vi.advanceTimersByTimeAsync(1000)
      expect(wrapper.text()).not.toMatch(/Payer\s+57/)
      expect(wrapper.find('[data-testid="payment-deadline"]').text()).toContain('Délai expiré')
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })
})

describe('FaceBookingDetailPage — récapitulatif de la dotation UGC selon le rôle', () => {
  beforeEach(() => {
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockActionError.value = null
    mockActionErrorCode.value = null
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
  })

  function asFace() {
    mockUserableType.value = 'Face'
    mockUserId.value = 1
  }

  function asProducer() {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
  }

  it('Face, UGC produit seul : voit ce qu\'elle reçoit, sans commission ni « À payer »', async () => {
    asFace()
    const wrapper = await mountPage(makeUgcBooking({ status: 'accepted' }))
    const text = wrapper.text()

    expect(text).toContain('Ce que vous recevez')
    expect(text).toContain('Sneakers Shade Fit')
    expect(text).toMatch(/20\s000/)
    expect(text).toContain('Vous n\'avez rien à payer.')
    expect(text).not.toContain('Commission WeAct')
    expect(text).not.toContain('À payer')
    expect(wrapper.find('[data-testid="commission-breakdown"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('Face, UGC hybride : « Rémunération nette » avec le montant reçu', async () => {
    asFace()
    const wrapper = await mountPage(
      makeUgcBooking({
        status: 'accepted',
        type_compensation: 'hybrid',
        type_compensation_label: 'Produit + cachet',
        montant_remuneration: 30000,
        montant_face_recoit: 27000,
      }),
    )
    const text = wrapper.text()

    expect(text).toContain('Rémunération nette')
    expect(text).toMatch(/27\s000/)
    expect(text).toContain('Vous n\'avez rien à payer.')
    expect(text).not.toContain('Commission WeAct')
    expect(text).not.toContain('Frais de service')
    expect(text).not.toContain('À payer')
    wrapper.unmount()
  })

  it('Producteur, UGC accepté : « Commission réglée » à la place de « À payer maintenant »', async () => {
    asProducer()
    const wrapper = await mountPage(makeUgcBooking({ status: 'accepted', producer_id: 2 }))
    const breakdown = wrapper.find('[data-testid="commission-breakdown"]')

    expect(breakdown.exists()).toBe(true)
    expect(breakdown.text()).toContain('Commission réglée')
    expect(breakdown.text()).not.toContain('À payer maintenant')
    wrapper.unmount()
  })

  it('Producteur, UGC en attente de paiement : « À payer maintenant » inchangé', async () => {
    asProducer()
    const wrapper = await mountPage(makeUgcBooking({ status: 'pending', producer_id: 2 }))
    const breakdown = wrapper.find('[data-testid="commission-breakdown"]')

    expect(breakdown.text()).toContain('À payer maintenant')
    expect(breakdown.text()).not.toContain('Commission réglée')
    wrapper.unmount()
  })
})

describe('FaceBookingDetailPage — consigne « adresse de livraison » du chat', () => {
  const people = {
    face: {
      id: 1, prenom: 'Jane', nom: 'Doe', username: 'jane', profile_photo_url: null, average_rating: 4.5,
      userable: { prenom: 'Jane', nom: 'Doe' },
    },
    producer: {
      id: 2, prenom: 'John', nom: 'Smith', username: 'john', profile_photo_url: null, average_rating: 4.0, agency_name: null,
      userable: { display_name: 'Boutique Kora' },
    },
  }

  beforeEach(() => {
    mockBooking.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockActionError.value = null
    mockActionErrorCode.value = null
    mockFetchBooking.mockReset()
    mockRefreshBooking.mockReset()
  })

  it('UGC accepté sans shipment, Face : consigne demandée avec le nom du Producteur', async () => {
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    const wrapper = await mountPage(makeUgcBooking({ status: 'accepted', ...people }))
    const chat = wrapper.find('[data-testid="booking-chat-stub"]')

    expect(chat.attributes('data-hint')).toBe('true')
    expect(chat.attributes('data-role')).toBe('face')
    expect(chat.attributes('data-name')).toBe('Boutique Kora')
    wrapper.unmount()
  })

  it('UGC accepté sans shipment, Producteur : consigne demandée avec le nom de la Face', async () => {
    mockUserableType.value = 'Producer'
    mockUserId.value = 2
    const wrapper = await mountPage(makeUgcBooking({ status: 'accepted', producer_id: 2, ...people }))
    const chat = wrapper.find('[data-testid="booking-chat-stub"]')

    expect(chat.attributes('data-hint')).toBe('true')
    expect(chat.attributes('data-role')).toBe('producer')
    expect(chat.attributes('data-name')).toBe('Jane Doe')
    wrapper.unmount()
  })

  it('absente dès qu\'un shipment existe', async () => {
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    const wrapper = await mountPage(makeUgcBooking({ status: 'accepted', shipment: makeShipment(), ...people }))

    expect(wrapper.find('[data-testid="booking-chat-stub"]').attributes('data-hint')).toBe('false')
    wrapper.unmount()
  })

  it('absente pour un booking non UGC', async () => {
    mockUserableType.value = 'Face'
    mockUserId.value = 1
    const wrapper = await mountPage(makeBooking({ status: 'paid', ...people }))

    expect(wrapper.find('[data-testid="booking-chat-stub"]').attributes('data-hint')).toBe('false')
    wrapper.unmount()
  })
})
