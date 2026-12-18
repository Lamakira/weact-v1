import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ChatHeader from '../ChatHeader.vue'
import type { Booking } from '@/features/booking/types'

function makeBooking(overrides: Partial<Booking> = {}): Booking {
  return {
    id: 'booking-uuid-1',
    realtime_channel_key: 1,
    face_id: 2,
    producer_id: 3,
    status: 'pending',
    status_label: 'En attente',
    date_debut: '2026-04-10T08:00:00Z',
    date_fin: '2026-04-10T12:00:00Z',
    duree_heures: 4,
    type_contenu: 'Publicité',
    message: null,
    tarif_base: 50000,
    montant_total_producteur: 55000,
    montant_face_recoit: 45000,
    cancellation_reason: null,
    custom_cancellation_reason: null,
    fedapay_transaction_id: null,
    payment_mode: null,
    accepted_at: null,
    face: {
      id: 2,
      email: 'face@example.com',
      userable_type: 'Face',
      userable_id: 20,
      userable: {
        id: 20,
        nom: 'Doe',
        prenom: 'Jane',
        username: 'jane',
        profile_photo_url: null,
        thumbnail_url: null,
        average_rating: null,
        ratings_count: 0,
      },
    },
    producer: {
      id: 3,
      email: 'producer@example.com',
      userable_type: 'Producer',
      userable_id: 30,
      userable: {
        id: 30,
        display_name: 'Studio Cotonou',
        profile_photo_url: null,
        thumbnail_url: null,
        average_rating: null,
        ratings_count: 0,
      },
    },
    can_accept: false,
    can_refuse: false,
    can_pay: false,
    can_rate: false,
    my_rating: null,
    created_at: '2026-04-08T10:00:00Z',
    updated_at: '2026-04-08T10:00:00Z',
    ...overrides,
  }
}

describe('ChatHeader', () => {
  it('displays duration with the max prefix in the booking label', () => {
    const wrapper = mount(ChatHeader, {
      props: {
        booking: makeBooking(),
        currentUserId: 2,
      },
      global: {
        stubs: {
          BookingStatusBadge: true,
        },
      },
    })

    expect(wrapper.get('[data-testid="chat-header"]').text()).toContain('max 4h')
  })

  it('dit « Clos par litige » en neutre, au lieu de « annulé » en rouge', () => {
    const shipment = { tunnel_status: 'closed_by_dispute', tunnel_status_label: 'Clos par litige' } as Booking['shipment']
    const wrapper = mount(ChatHeader, {
      props: { booking: makeBooking({ status: 'cancelled_by_face', shipment }), currentUserId: 2 },
    })

    expect(wrapper.text()).toContain('Clos par litige')
    expect(wrapper.text()).not.toMatch(/annulé/i)
    expect(wrapper.html()).not.toContain('bg-red-100')
  })

  it('booking UGC clos sans les vidéos : « Clos » en neutre, au lieu de « annulé » en rouge', () => {
    const shipment = { tunnel_status: 'suspended', tunnel_status_label: 'Suspendu' } as Booking['shipment']
    const wrapper = mount(ChatHeader, {
      props: {
        booking: makeBooking({ status: 'cancelled_by_face', type_contenu: 'UGC', cancellation_reason: 'Vidéos non livrées', shipment }),
        currentUserId: 2,
      },
    })

    expect(wrapper.text()).toContain('Clos, vidéos non livrées')
    expect(wrapper.text()).not.toMatch(/annulé/i)
    expect(wrapper.html()).not.toContain('bg-red-100')
  })
})
