import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { bookingRowTone } from '@/components/regie/statusTone'
import BookingStatusBadge from '../BookingStatusBadge.vue'
import type { Booking } from '../../types'

/** Demande UGC refusée par l'admin : le booking reste `pending`, mais la pastille dit « Refusée » en rouge. */
describe('pastille d’une demande retenue par la vérification de prix', () => {
  const badge = (priceReview: 'pending' | 'refused' | null) =>
    mount(BookingStatusBadge, { props: { status: 'pending', label: 'Refusée', priceReview } }).classes()

  it('carte : rouge quand la demande est refusée, ambre sinon', () => {
    expect(badge('refused')).toContain('bg-red-100')
    expect(badge('refused')).not.toContain('bg-amber-100')
    expect(badge('pending')).toContain('bg-amber-100')
    expect(badge(null)).toContain('bg-amber-100')
  })

  it('tableau : même règle que les missions', () => {
    const row = (overrides: Partial<Booking>) => bookingRowTone({ status: 'pending', ...overrides } as Booking)

    expect(row({ price_review_status: 'refused' })).toBe('danger')
    expect(row({ price_review_status: 'pending' })).toBe('pending')
    expect(row({ price_review_status: null })).toBe('pending')
    expect(row({ status: 'cancelled_by_producer', price_review_status: 'refused' })).toBe('danger')
    expect(row({ status: 'completed', price_review_status: 'approved' })).toBe('done')
  })
})
