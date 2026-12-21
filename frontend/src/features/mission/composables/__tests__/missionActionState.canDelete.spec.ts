import { describe, expect, it } from 'vitest'
import { getMissionActionState } from '../missionActionState'
import type { Mission } from '../../types'

const canDelete = (overrides: Partial<Mission>) =>
  getMissionActionState({ status: 'published', has_paid_payment: false, ...overrides } as Mission, true).canDelete

describe('getMissionActionState : « Supprimer » suit le serveur (#299)', () => {
  it('cache le bouton quand le serveur refuserait', () => {
    expect(canDelete({ can_delete: false })).toBe(false)
  })

  it('garde le bouton quand le serveur accepterait', () => {
    expect(canDelete({ can_delete: true })).toBe(true)
  })
})
