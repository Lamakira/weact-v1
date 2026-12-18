import { describe, expect, it } from 'vitest'
import { contestBlockedText } from '../ugcDisputeText'

describe('contestBlockedText : autre litige ouvert', () => {
  it('dit pourquoi la réception ne peut pas être contestée', () => {
    expect(
      contestBlockedText({ allowed: false, deadline_at: null, blocked_reason: 'ugc_dispute_already_open' }),
    ).toBe(
      "Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu'il sera tranché ou retiré.",
    )
  })
})
