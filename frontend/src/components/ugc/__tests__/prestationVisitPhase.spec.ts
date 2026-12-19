import { describe, expect, it } from 'vitest'
import { formatPrestationDay, prestationVisitPhase } from '../prestationPeriod'

/** Du 22 au 28 décembre, jours du Bénin (UTC+1) ; booking clos le 31 à 00:00, soit le 30 à 23:00 UTC. */
const phase = (now: string, closesAt: string | null = '2026-12-30T23:00:00+00:00') =>
  prestationVisitPhase({ startsOn: '2026-12-22', endsOn: '2026-12-28', closesAt }, new Date(now))

describe('prestationVisitPhase', () => {
  it.each([
    ['veille, 23 h 59 au Bénin', '2026-12-21T22:59:00Z', 'before'],
    ['premier jour, 00 h 00 au Bénin', '2026-12-21T23:00:00Z', 'open'],
    ['dernier jour, 23 h 59 au Bénin', '2026-12-28T22:59:00Z', 'open'],
    ['lendemain, 00 h 00 au Bénin', '2026-12-28T23:00:00Z', 'over'],
    ['une minute avant la clôture', '2026-12-30T22:59:00Z', 'over'],
    ['à l’instant de la clôture', '2026-12-30T23:00:00Z', 'closing'],
  ])('%s', (_label, now, expected) => {
    expect(phase(now)).toBe(expected)
  })

  it('sans date de clôture, la période finie reste « over »', () => {
    expect(phase('2027-02-01T10:00:00Z', null)).toBe('over')
  })

  it('sans période, le passage reste ouvert : le serveur tranche', () => {
    expect(prestationVisitPhase({ startsOn: null, endsOn: null, closesAt: null }, new Date())).toBe('open')
  })

  it('formatPrestationDay : jour et mois, sans fuseau', () => {
    expect(formatPrestationDay('2026-12-22')).toBe('22 décembre')
  })
})
