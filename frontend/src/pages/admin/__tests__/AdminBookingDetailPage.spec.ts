import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AdminBookingData } from '@/features/admin/services/adminBookingsApi'
import AdminBookingDetailPage from '../AdminBookingDetailPage.vue'

const mockFetchBooking = vi.fn()

let bookingRef = ref<AdminBookingData | null>(null)
let isLoadingRef = ref(false)
let errorRef = ref<string | null>(null)

vi.mock('@/features/admin/composables/useAdminBookings', () => ({
  useAdminBookings: () => ({
    booking: bookingRef,
    isLoading: isLoadingRef,
    error: errorRef,
    fetchBooking: mockFetchBooking,
  }),
}))

function makeBooking(overrides: Partial<AdminBookingData> = {}): AdminBookingData {
  return {
    id: 'bk-1',
    status: 'accepted',
    status_label: 'Acceptée',
    face: { id: 5, name: 'Adjoua Dossou', email: 'face@example.com', role: 'Face' },
    producer: { id: 9, name: 'Studio Lumière', email: 'prod@example.com', role: 'Producer' },
    type_contenu: 'Publicité',
    type_compensation: null,
    type_compensation_label: null,
    nom_produit: null,
    valeur_produit: null,
    nombre_videos: null,
    lieu: 'Cotonou',
    message: null,
    tarif_base: 100000,
    montant_total_producteur: 110000,
    montant_face_recoit: 90000,
    montant_remuneration: null,
    commission_ugc: null,
    payment_mode: null,
    fedapay_transaction_id: null,
    commission_paid_at: null,
    commission_refund_requested_at: null,
    commission_refunded_at: null,
    commission_refund_reason: null,
    commission_refund_reason_label: null,
    escrow: null,
    cancellation_reason: null,
    custom_cancellation_reason: null,
    date_debut: '2026-03-01T00:00:00.000Z',
    date_fin: '2026-03-02T00:00:00.000Z',
    duree_heures: 8,
    accepted_at: '2026-02-01T00:00:00.000Z',
    created_at: '2026-01-15T00:00:00.000Z',
    updated_at: '2026-01-16T00:00:00.000Z',
    closed_by_dispute: false,
    ...overrides,
  }
}

async function mountPage(booking: AdminBookingData) {
  bookingRef.value = booking
  isLoadingRef.value = false
  errorRef.value = null

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/bookings', name: 'admin-bookings-list', component: { template: '<div>List</div>' } },
      { path: '/admin/ugc/price-reviews', name: 'admin-ugc-price-reviews', component: { template: '<div>Demandes</div>' } },
      { path: '/admin/bookings/:id', name: 'admin-booking-detail', component: AdminBookingDetailPage },
    ],
  })

  await router.push('/admin/bookings/bk-1')
  await router.isReady()

  const wrapper = mount(AdminBookingDetailPage, {
    global: { plugins: [router] },
  })

  await flushPromises()
  return wrapper
}

describe('AdminBookingDetailPage', () => {
  beforeEach(() => {
    bookingRef = ref<AdminBookingData | null>(null)
    isLoadingRef = ref(false)
    errorRef = ref<string | null>(null)
    mockFetchBooking.mockReset()
  })

  it('fetches the booking by the route id on mount', async () => {
    await mountPage(makeBooking())
    expect(mockFetchBooking).toHaveBeenCalledWith('bk-1')
  })

  it('renders both parties with their emails, and the full money breakdown', async () => {
    const wrapper = await mountPage(makeBooking())
    const text = wrapper.text().replace(/\s+/g, ' ')

    expect(text).toContain('Adjoua Dossou')
    expect(text).toContain('face@example.com')
    expect(text).toContain('Studio Lumière')
    expect(text).toContain('prod@example.com')
    expect(text).toContain('100 000 F CFA') // tarif_base
    expect(text).toContain('110 000 F CFA') // montant_total_producteur
    expect(text).toContain('90 000 F CFA') // montant_face_recoit
    expect(text).toContain('Acceptée')
  })

  it('affiche « Clos par litige » à côté du statut, seulement pour un deal clos', async () => {
    const closed = await mountPage(
      makeBooking({ status: 'cancelled_by_face', status_label: 'Annulée par la Face', closed_by_dispute: true }),
    )
    expect(closed.get('[data-testid="status-pill"]').text()).toBe('Clos par litige')

    const cancelled = await mountPage(makeBooking({ status: 'cancelled_by_face', status_label: 'Annulée par la Face' }))
    expect(cancelled.find('[data-testid="status-pill"]').exists()).toBe(false)
  })

  it('shows the escrow card only when escrow data is present', async () => {
    const withoutEscrow = await mountPage(makeBooking({ escrow: null }))
    expect(withoutEscrow.text()).not.toContain('Escrow')

    const withEscrow = await mountPage(
      makeBooking({
        escrow: {
          status: 'locked',
          amount: 90000,
          locked_at: '2026-02-02T00:00:00.000Z',
          released_at: null,
          refunded_at: null,
        },
      }),
    )
    const text = withEscrow.text().replace(/\s+/g, ' ')
    expect(text).toContain('Escrow')
    expect(text).toContain('locked')
    expect(text).toContain('90 000 F CFA')
  })

  it('shows the cancellation block only when a cancellation reason is set', async () => {
    const active = await mountPage(makeBooking({ cancellation_reason: null }))
    expect(active.text()).not.toContain('Annulation')

    const cancelled = await mountPage(
      makeBooking({
        status: 'cancelled_by_face',
        status_label: 'Annulée par la Face',
        cancellation_reason: 'schedule_conflict',
      }),
    )
    expect(cancelled.text()).toContain('Annulation')
  })

  it('nomme la prestation au lieu du produit', async () => {
    const text = (await mountPage(makeBooking({ type_contenu: 'UGC', ugc_nature: 'prestation', nom_produit: 'Soin visage éclat' }))).text()

    expect(text).toContain('PrestationSoin visage éclat')
    expect(text).not.toContain('Produit')
  })

  it('demande à vérifier : le badge mène aux demandes à vérifier', async () => {
    const wrapper = await mountPage(makeBooking({ status: 'pending', status_label: 'En attente', price_review_status: 'pending' }))
    const badge = wrapper.get('[data-testid="admin-price-review-badge"]')

    expect(badge.text()).toBe('À vérifier')
    expect(badge.attributes('href')).toBe('/admin/ugc/price-reviews')
    expect(wrapper.text()).not.toContain('En attente')
  })

  it('demande refusée : badge rouge et motif, sans lien', async () => {
    const wrapper = await mountPage(
      makeBooking({ status: 'pending', status_label: 'En attente', price_review_status: 'refused', price_review_note: 'Prix introuvable.' }),
    )
    const badge = wrapper.get('[data-testid="admin-price-review-badge"]')

    expect(badge.text()).toBe('Refusée')
    expect(badge.classes()).toContain('bg-red-100')
    expect(badge.attributes('href')).toBeUndefined()
    expect(wrapper.get('[data-testid="admin-price-review-note"]').text()).toBe('Motif du refus\u00A0: Prix introuvable.')
  })

  it('demande refusée puis annulée : le statut du booking reprend sa place', async () => {
    const wrapper = await mountPage(
      makeBooking({ status: 'cancelled_by_producer', status_label: 'Annulée par le Producteur', price_review_status: 'refused' }),
    )
    expect(wrapper.find('[data-testid="admin-price-review-badge"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Annulée par le Producteur')
  })
})
