import { describe, expect, it } from 'vitest'
import { getMissionActionState } from '../missionActionState'
import type { Mission } from '../../types'

const canReopen = (overrides: Partial<Mission>, emailVerified = true) =>
  getMissionActionState({ status: 'closed', has_paid_payment: false, ...overrides } as Mission, emailVerified).canReopen

describe('getMissionActionState : « Rouvrir » suit le serveur', () => {
  it('cache le bouton quand le serveur refuserait (commission rendue)', () => {
    expect(canReopen({ can_reopen: false })).toBe(false)
  })

  it('garde le bouton quand le serveur accepterait', () => {
    expect(canReopen({ can_reopen: true })).toBe(true)
  })

  it("demande toujours un e-mail vérifié", () => {
    expect(canReopen({ can_reopen: true }, false)).toBe(false)
  })
})
