import { describe, expect, it } from 'vitest'
import { getMissionActionState } from '../missionActionState'
import { missionDisplayStatusDot } from '@/components/regie/statusTone'
import type { Mission } from '../../types'

const ugc = (overrides: Partial<Mission>) =>
  ({ type_mission: 'ugc', status: 'pending_payment', has_paid_payment: false, ...overrides }) as unknown as Mission

describe('mission UGC sans preuve de prix retenue par l’admin (#316)', () => {
  it('pas de commission avant la validation', () => {
    expect(getMissionActionState(ugc({ price_review_status: 'pending' }), true).canPayCommission).toBe(false)
    expect(getMissionActionState(ugc({ price_review_status: 'refused' }), true).canPayCommission).toBe(false)
    expect(getMissionActionState(ugc({ price_review_status: 'approved' }), true).canPayCommission).toBe(true)
    expect(getMissionActionState(ugc({ price_review_status: null }), true).canPayCommission).toBe(true)
  })

  it('la liste montre l’état de la vérification à la place du statut', () => {
    expect(missionDisplayStatusDot(ugc({ price_review_status: 'pending', display_status: 'commission_due', display_status_label: 'Commission à régler' } as Partial<Mission>))).toEqual({ tone: 'pending', label: 'À vérifier par l’admin' })
    expect(missionDisplayStatusDot(ugc({ status: 'draft', price_review_status: 'refused' }))).toEqual({ tone: 'danger', label: 'Refusée' })
  })

  it('clôturée pendant la vérification : la liste montre « Clôturée », pas l’ancienne vérification', () => {
    for (const price_review_status of ['pending', 'refused'] as const) {
      expect(missionDisplayStatusDot(ugc({ status: 'closed', price_review_status, display_status: 'closed', display_status_label: 'Clôturée' } as Partial<Mission>)).label).toBe('Clôturée')
    }
  })
})
