import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import CommissionBreakdown from '../CommissionBreakdown.vue'

// `toLocaleString('fr-FR')` uses narrow no-break spaces (U+202F / U+00A0) as the
// thousands separator — normalize them to a plain space before asserting.
const normalize = (text: string): string => text.replace(/[\u202f\u00a0]/g, ' ')

const mountBreak = (props: {
  productValue: number
  payAmount?: number
  onPlatform?: boolean
  mode?: 'booking' | 'mission'
  nombreFaces?: number
  paid?: boolean
  closed?: boolean
  afterReview?: boolean
}) => mount(CommissionBreakdown, { props })

describe('CommissionBreakdown', () => {
  it('shows product value + commission and hides the Face remuneration line when payAmount is 0', () => {
    const wrapper = mountBreak({ productValue: 100000, payAmount: 0 })
    const text = normalize(wrapper.text())

    expect(text).toContain('100 000') // product value
    expect(text).toContain('5 000') // commission (5% of 100000)
    expect(text).not.toContain('Rémunération de la Face')
  })

  it.each([
    ['produit seul', { productValue: 60000 }],
    ['payant', { productValue: 60000, payAmount: 15000, onPlatform: true }],
  ])('demande à vérifier (%s) : « À payer après vérification », jamais « maintenant »', (_, props) => {
    const text = normalize(mountBreak({ ...props, afterReview: true }).text())
    expect(text).toContain('À payer après vérification')
    expect(text).not.toContain('À payer maintenant')
  })

  it('applies the 2 500 floor when 5% of the product value is below it', () => {
    const wrapper = mountBreak({ productValue: 20000 })
    const text = normalize(wrapper.text())

    expect(text).toContain('2 500')
  })

  it('shows the Face remuneration line in hybrid mode (payAmount > 0)', () => {
    const wrapper = mountBreak({ productValue: 100000, payAmount: 15000 })
    const text = normalize(wrapper.text())

    expect(text).toContain('Rémunération de la Face')
    expect(text).toContain('15 000')
    // Commission still sits on the product value only, never on the cash
    expect(text).toContain('5 000')
  })

  it('renders the commission badge and testid anchor', () => {
    const wrapper = mountBreak({ productValue: 50000 })
    expect(normalize(wrapper.text())).toContain('5 % min. 2 500 F CFA')
    expect(wrapper.find('[data-testid="commission-breakdown"]').exists()).toBe(true)
  })

  it('hides the rate badge in mission publish mode (product-only recap shows the FCFA amount only)', () => {
    const wrapper = mountBreak({ productValue: 100000, mode: 'mission' })
    const text = normalize(wrapper.text())

    expect(text).toContain('Commission WeAct')
    expect(text).toContain('5 000') // le montant reste affiché
    expect(text).not.toContain('5 % min. 2 500 F CFA') // le taux disparaît du récap de création
  })

  it('shows the service fee + escrow footer and drops the commission-only copy when onPlatform (booking hybride)', () => {
    const wrapper = mountBreak({ productValue: 50000, payAmount: 15000, onPlatform: true })
    const text = normalize(wrapper.text())

    expect(text).toContain('Frais de service')
    expect(text).toContain('16 500') // 15000 + 10% frais service
    expect(text).toContain('séquestrée par WeAct') // footer escrow honnête
    expect(text).not.toContain('WeAct ne facture que sa commission')
  })

  // Mission publish, HYBRID (produit + cash) — the WeAct commission sits on the CASH
  // (charged per-Face at acceptance), never on the product value. Publication is free.
  describe('mission publish hybrid mode', () => {
    it('drops the product commission and charges nothing at publish', () => {
      const wrapper = mountBreak({ productValue: 80000, payAmount: 25000, mode: 'mission', nombreFaces: 1 })
      const text = normalize(wrapper.text())

      // No product-based commission, no "à payer maintenant" fee at publish
      expect(text).not.toContain('4 000') // 5% of 80000 must never surface
      expect(text).not.toContain('WeAct ne facture que sa commission')
      expect(text.toLowerCase()).toContain('gratuit')
      // Face cash + service fee (per-Face cost at acceptance)
      expect(text).toContain('25 000') // cash
      expect(text).toContain('Commission WeAct')
      // Le taux n'est jamais affiché dans le récap de publication (montant FCFA uniquement)
      expect(text).not.toContain('(10 %)')
      expect(text).toContain('2 500') // 10% WeAct commission on 25000
      expect(text).toContain('27 500') // per-Face cost = cash + service fee
      expect(text).toContain('séquestrée') // escrow note
    })

    it('multiplies the per-Face cost by the number of Faces', () => {
      const wrapper = mountBreak({ productValue: 80000, payAmount: 25000, mode: 'mission', nombreFaces: 2 })
      const text = normalize(wrapper.text())

      expect(text).toContain('Nombre de Faces')
      expect(text).toContain('27 500') // per Face
      expect(text).toContain('55 000') // 2 × 27 500 total
    })

    it('hides the Faces total line for a single Face', () => {
      const wrapper = mountBreak({ productValue: 80000, payAmount: 25000, mode: 'mission', nombreFaces: 1 })
      const text = normalize(wrapper.text())

      expect(text).not.toContain('Nombre de Faces')
      expect(text).not.toContain('55 000')
    })
  })

  describe('prop paid (commission réglée)', () => {
    it('paid faux : rendu inchangé (« À payer maintenant »)', () => {
      const wrapper = mountBreak({ productValue: 20000, paid: false })

      expect(wrapper.text()).toContain('À payer maintenant')
      expect(wrapper.text()).not.toContain('Commission réglée')
    })

    it('paid vrai, produit seul : « Commission réglée », montant inchangé', () => {
      const wrapper = mountBreak({ productValue: 20000, paid: true })
      const text = normalize(wrapper.text())

      expect(text).toContain('Commission réglée')
      expect(text).not.toContain('À payer maintenant')
      expect(text).toContain('2 500')
    })

    it('paid vrai, hybride on-platform : « Réglé », total inchangé', () => {
      const wrapper = mountBreak({ productValue: 100000, payAmount: 20000, onPlatform: true, paid: true })
      const text = normalize(wrapper.text())

      expect(text).toContain('Réglé')
      expect(text).not.toContain('À payer maintenant')
      expect(text).toContain('22 000')
    })

    it('mode mission : inchangé même si paid est vrai', () => {
      const wrapper = mountBreak({ productValue: 100000, payAmount: 20000, mode: 'mission', paid: true })

      expect(wrapper.text()).toContain('À payer maintenant')
      expect(wrapper.text()).toContain('Gratuit')
    })
  })

  describe('prop closed (booking clos sans règlement)', () => {
    it('closed vrai, hybride on-platform non réglé : « Montant prévu », sans coche ni « À payer maintenant »', () => {
      const wrapper = mountBreak({ productValue: 100000, payAmount: 20000, onPlatform: true, closed: true })
      const text = normalize(wrapper.text())

      expect(text).toContain('Montant prévu')
      expect(text).not.toContain('À payer maintenant')
      expect(text).not.toContain('Réglé')
      expect(text).toContain('22 000')
      expect(wrapper.find('svg.lucide-check').exists()).toBe(false)
    })

    it('closed vrai, produit seul non réglé : « Commission prévue », sans coche', () => {
      const wrapper = mountBreak({ productValue: 20000, closed: true })
      const text = normalize(wrapper.text())

      expect(text).toContain('Commission prévue')
      expect(text).not.toContain('À payer maintenant')
      expect(text).not.toContain('Commission réglée')
      expect(text).toContain('2 500')
      expect(wrapper.find('svg.lucide-check').exists()).toBe(false)
    })

    it('paid prioritaire sur closed : « Réglé » (hybride) et « Commission réglée » (produit seul)', () => {
      const hybrid = mountBreak({ productValue: 100000, payAmount: 20000, onPlatform: true, paid: true, closed: true })
      const productOnly = mountBreak({ productValue: 20000, paid: true, closed: true })

      expect(hybrid.text()).toContain('Réglé')
      expect(hybrid.find('svg.lucide-check').exists()).toBe(true)
      expect(hybrid.text()).not.toContain('Montant prévu')
      expect(productOnly.text()).toContain('Commission réglée')
      expect(productOnly.text()).not.toContain('Commission prévue')
    })

    it('sans closed : « À payer maintenant » inchangé', () => {
      expect(mountBreak({ productValue: 20000 }).text()).toContain('À payer maintenant')
      expect(mountBreak({ productValue: 100000, payAmount: 20000, onPlatform: true }).text()).toContain(
        'À payer maintenant',
      )
    })

    it('mode mission : closed sans effet', () => {
      const wrapper = mountBreak({ productValue: 100000, payAmount: 20000, mode: 'mission', closed: true })
      const productOnly = mountBreak({ productValue: 100000, mode: 'mission', closed: true })

      expect(wrapper.text()).toContain('À payer maintenant')
      expect(productOnly.text()).toContain('À payer maintenant')
      expect(productOnly.text()).not.toContain('Commission prévue')
    })
  })
})
