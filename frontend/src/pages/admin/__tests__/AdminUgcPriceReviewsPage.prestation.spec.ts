import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AdminUgcPriceReview } from '@/features/admin/services/adminUgcPriceReviewsApi'
import AdminUgcPriceReviewsPage from '../AdminUgcPriceReviewsPage.vue'

/** Mission prestation à vérifier (#341, maquettes A1 et A2) : seule l'API est simulée. */
const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('@/features/admin/services/adminApiClient', () => ({ default: http, getCsrfCookie: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))

const MISSION: AdminUgcPriceReview = {
  id: 'm-1', version: 'v1', kind: 'mission', nature: 'prestation',
  title: 'Soin visage offert contre 2 vidéos', product_name: 'Soin visage éclat 60 min',
  description: 'Nous cherchons 3 Faces pour filmer leur soin.', declared_value: 60000,
  type_compensation: 'product', montant_remuneration: null, commission_ugc: 3000,
  producer: { name: 'Spa Lumière' }, face: null, places: 3, candidature_deadline: '2027-01-04',
  prestation: {
    description: 'Nettoyage, gommage, masque à l’argile et massage du visage.', location: 'on_site', location_label: 'Sur place',
    address: 'Rue 12.104, Haie Vive, Cotonou', validity_starts_on: '2027-01-11', validity_ends_on: '2027-02-09',
  },
  price_proofs: [], price_review_status: 'pending', submitted_at: '2026-12-23T09:15:00Z', created_at: '2026-12-23T09:15:00Z',
  acceptance_window_days: 7, payment_window_hours: 48, proven_gaps: 0,
}
const PRODUCT: AdminUgcPriceReview = { ...MISSION, id: 'm-2', nature: 'product', title: 'Lancement pagne Koba', prestation: null, producer: { name: 'Atelier Koba' } }

async function openPage(reviews: AdminUgcPriceReview[], query = ''): Promise<VueWrapper> {
  http.get.mockResolvedValue({ data: { data: reviews } })
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: AdminUgcPriceReviewsPage }] })
  await router.push(`/${query}`)
  const page = mount(AdminUgcPriceReviewsPage, { global: { plugins: [router] } })
  await flushPromises()
  return page
}
const norm = (text: string) => text.replace(/\s+/g, ' ').trim()

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-23T11:15:00Z') })
})
afterEach(() => {
  vi.useRealTimers()
})

describe('AdminUgcPriceReviewsPage : mission prestation', () => {
  it('la liste donne la nature et la période, « Sans objet » pour un produit (A1)', async () => {
    const page = await openPage([MISSION, PRODUCT])
    const rows = page.findAll('[data-testid="price-reviews-row"]').map((row) => row.findAll('td').map((cell) => norm(cell.text())))

    expect(page.findAll('th').map((cell) => cell.text())).toEqual(['Producteur', 'Demande', 'Nature', 'Période', 'Valeur déclarée', 'Envoyée', 'Action'])
    expect(rows).toEqual([
      ['Spa Lumière', 'Mission · 3 places', 'Prestation', 'Du 11 janv. au 9 févr.', '60 000 F CFA', 'Il y a 2 h', 'Ouvrir'],
      ['Atelier Koba', 'Mission · 3 places', 'Produit', 'Sans objet', '60 000 F CFA', 'Il y a 2 h', 'Ouvrir'],
    ])
    const cards = page.findAll('[data-testid="price-reviews-card"]').map((card) => norm(card.text()))
    expect(cards[0]).toContain('Mission · 3 places · Prestation · Du 11 janv. au 9 févr. · Il y a 2 h')
    expect(cards[1]).toContain('Mission · 3 places · Produit · Il y a 2 h')
  })

  it('la demande montre les deux descriptions et tout pour décider (A2)', async () => {
    const page = await openPage([MISSION], '?demande=m-1&type=mission')
    const detail = page.get('[data-testid="price-review-detail"]')

    expect(norm(detail.get('[data-testid="price-review-context"]').text())).toBe('Mission · Prestation · envoyée il y a 2 h')
    expect(detail.text()).toContain('Nous cherchons 3 Faces pour filmer leur soin.')
    expect(detail.get('[data-testid="price-review-prestation-description"]').text()).toBe('Nettoyage, gommage, masque à l’argile et massage du visage.')
    expect(detail.findAll('dl dt').map((term, index) => [norm(term.text()), norm(detail.findAll('dl dd')[index]!.text())])).toEqual([
      ['Producteur', 'Spa Lumière'],
      ['Prestation', 'Soin visage éclat 60 min'],
      ['Formule', 'UGC prestation seule'],
      ['Places', '3'],
      ['Valeur déclarée', '60 000 F CFA'],
      ['Commission UGC payée', 'Pas encore : après validation'],
      ['Lieu', 'Sur place · Rue 12.104, Haie Vive, Cotonou'],
      ['Période', 'Du 11 janvier au 9 février 2027'],
      ['Clôture des candidatures', '4 janvier 2027'],
      ['Preuve de prix', 'Aucune'],
      ['Écarts prouvés de Spa Lumière', 'Aucun en 12 mois'],
    ])
    expect(norm(detail.get('[data-testid="price-review-outcome"]').text())).toBe('Si vous validez, Spa Lumière peut régler la commission. La mission est publiée ensuite.')
  })

  it('une mission produit garde sa fiche', async () => {
    const page = await openPage([PRODUCT], '?demande=m-2&type=mission')

    expect(norm(page.get('[data-testid="price-review-context"]').text())).toBe('Atelier Koba · mission produit · 3 places · envoyée il y a 2 h')
    expect(page.find('[data-testid="price-review-formula"]').exists()).toBe(false)
    expect(page.find('[data-testid="price-review-deadline"]').exists()).toBe(false)
  })
})
