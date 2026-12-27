import { describe, expect, it } from 'vitest'
import type { Mission, MissionSummary } from '../../types'
import { prestationIntro, prestationSummaryRows } from '../prestationMissionView'

const mission = (overrides: Partial<Mission> = {}) => ({
  status: 'published', nombre_faces_voulu: 3, date_limite_candidature: '2027-01-04', validity_starts_on: '2027-01-11', validity_ends_on: '2027-02-09',
  commission_ugc: 3000, commission_paid_at: '2026-12-23T10:00:00Z', commission_refund: null, ...overrides,
}) as unknown as Mission
const summary = (filled = 2, closed = 0) => ({
  prestation_places: { filled, closed }, candidatures: { accepted: 1, confirmed: 1 },
}) as unknown as MissionSummary
const plain = (rows: { label: string; value: string }[]) => rows.map((row) => [row.label, row.value.replace(/\s/g, ' ')])

/** Résumé et mot d'introduction de la maquette P2 (#341). */
describe('prestationSummaryRows', () => {
  it('période, clôture, places et commission payée', () => {
    expect(plain(prestationSummaryRows(mission(), summary()))).toEqual([
      ['Période de validité', 'Du 11 janvier au 9 février 2027'],
      ['Clôture des candidatures', '4 janvier 2027'],
      ['Places', '2 sur 3 pourvues'],
      ['Commission de publication', '3 000 F CFA payés'],
    ])
    expect(plain(prestationSummaryRows(mission(), summary(2, 1)))[2]).toEqual(['Places', '2 sur 3 pourvues, 1 fermée'])
    expect(plain(prestationSummaryRows(mission(), summary(1, 2)))[2]).toEqual(['Places', '1 sur 3 pourvue, 2 fermées'])
  })

  it('commission non payée, rendue ou absente (UGC payant) : aucune ligne', () => {
    for (const overrides of [{ commission_paid_at: null }, { commission_refund: 'done' as const }, { commission_refund: 'requested' as const }, { commission_ugc: null, commission_paid_at: null }]) {
      expect(prestationSummaryRows(mission(overrides), summary()).map((row) => row.label)).not.toContain('Commission de publication')
    }
  })
})

describe('prestationIntro', () => {
  // La période commence le 11 janvier à minuit au Bénin, soit le 10 à 23:00 UTC.
  it('avant, pendant et après la période', () => {
    expect(prestationIntro(mission(), summary(), new Date('2027-01-10T22:59:59Z'))).toEqual({
      title: null, text: 'Vous pouvez libérer une place jusqu\'au 10 janvier, veille du début de la période.',
    })
    expect(prestationIntro(mission(), summary(), new Date('2027-01-10T23:00:00Z'))).toEqual({
      title: 'La période de validité a commencé', text: 'Les Faces passent jusqu\'au 9 février. Vous êtes prévenu à chaque passage confirmé.',
    })
    expect(prestationIntro(mission(), summary(), new Date('2027-02-09T23:00:00Z'))?.title).toBe('La période de validité est terminée')
  })

  it('rien sans Face retenue : personne à attendre, aucune place à libérer', () => {
    const empty = { ...summary(0, 3), candidatures: { accepted: 0, confirmed: 0 } } as unknown as MissionSummary

    for (const day of ['2027-01-05', '2027-01-20', '2027-02-20']) {
      expect(prestationIntro(mission({ status: 'closed', commission_refund: 'done' }), empty, new Date(`${day}T10:00:00Z`))).toBeNull()
    }
  })

  it('rien pour une mission pas encore publiée ou terminée', () => {
    expect(prestationIntro(mission({ status: 'pending_payment' }), summary(), new Date('2027-01-05T10:00:00Z'))).toBeNull()
    expect(prestationIntro(mission({ status: 'completed' }), summary(), new Date('2027-02-20T10:00:00Z'))).toBeNull()
  })
})
