import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import CommissionBreakdown from '../CommissionBreakdown.vue'
import {
  formatPrestationDay,
  formatPrestationPeriod,
  formatPrestationPeriodShort,
  formatPrestationPeriodWithYear,
  latestPrestationDeadline,
  prestationDeadlineError,
} from '../prestationPeriod'

const norm = (text: string): string => text.replace(/[\u00A0\u202F]/g, ' ').replace(/\s+/g, ' ')
const NOW = new Date('2026-12-22T10:00:00Z')

describe('jours d’une période', () => {
  it('premier du mois : « 1er »', () => {
    expect(formatPrestationDay('2027-01-01')).toBe('1er janvier')
    expect(formatPrestationDay('2027-01-11')).toBe('11 janvier')
    expect(formatPrestationPeriod('2027-01-01', '2027-02-01')).toBe('Du 1er janvier au 1er février')
    expect(formatPrestationPeriodWithYear('2026-12-21', '2027-01-01')).toBe('Du 21 décembre 2026 au 1er janvier 2027')
    expect(formatPrestationPeriodShort('2027-01-01', '2027-01-21')).toBe('Du 1er janv. au 21 janv.')
  })
})

describe('clôture des candidatures d’une mission prestation', () => {
  it('fin le 9 février : au plus tard le 2 février', () => {
    expect(latestPrestationDeadline('2027-02-09')).toBe('2027-02-02')
    expect(prestationDeadlineError('2027-02-02', '2027-02-09', NOW)).toBeNull()

    const refusal = prestationDeadlineError('2027-02-03', '2027-02-09', NOW)!
    expect(refusal.field).toBe('date_limite_candidature')
    expect(norm(refusal.message)).toBe('Choisissez une date au plus tard le 02/02/2027, 7 jours avant la fin de la période.')
  })

  it('aucune clôture possible : c’est la fin de la période qui se corrige', () => {
    // Fin le 29 décembre : la clôture tomberait le 22, aujourd'hui. Première fin possible : 23 + 7 = 30.
    const refusal = prestationDeadlineError('2026-12-23', '2026-12-29', NOW)!
    expect(refusal.field).toBe('validity_ends_on')
    expect(norm(refusal.message)).toBe('Choisissez une fin au plus tôt le 30/12/2026 : les candidatures se clôturent au moins 7 jours avant.')
    expect(prestationDeadlineError('2026-12-23', '2026-12-30', NOW)).toBeNull()
  })

  it('sans fin de période ni clôture, rien à dire', () => {
    expect(prestationDeadlineError('2027-02-03', '', NOW)).toBeNull()
    expect(prestationDeadlineError('', '2027-02-09', NOW)).toBeNull()
  })
})

describe('récapitulatif d’une mission prestation', () => {
  const note = (props: Record<string, unknown>) =>
    mount(CommissionBreakdown, { props: { mode: 'mission', productValue: 60000, prestation: true, ...props } }).find('[data-testid="prestation-refund-note"]')

  it('dit quand l’argent revient', () => {
    expect(norm(note({}).text())).toContain('Si aucune Face ne vient, les 3 000 F CFA vous sont rendus')
    expect(norm(note({ payAmount: 40000, nombreFaces: 3 }).text())).toContain('les 44 000 F CFA payés pour elle vous sont rendus')
  })

  it('n’apparaît ni pour un produit, ni pour un booking', () => {
    expect(note({ prestation: false }).exists()).toBe(false)
    expect(note({ mode: 'booking' }).exists()).toBe(false)
  })
})
