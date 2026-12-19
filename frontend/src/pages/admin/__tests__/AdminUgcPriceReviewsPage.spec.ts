import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import { AxiosError, AxiosHeaders } from 'axios'
import type { AdminUgcPriceReview } from '@/features/admin/services/adminUgcPriceReviewsApi'
import { formatSubmittedAt } from '@/features/admin/services/adminUgcPriceReviewsApi'
import { resetAdminPriceReviewCount, useAdminPriceReviewCount } from '@/features/admin/composables/useAdminPriceReviewCount'
import AdminUgcPriceReviewsPage from '../AdminUgcPriceReviewsPage.vue'

/** Page entière (maquettes A1, A2, A2-refuser, A7) : seule l'API est simulée. */
const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))

vi.mock('@/features/admin/services/adminApiClient', () => ({
  default: http,
  getCsrfCookie: vi.fn().mockResolvedValue(undefined),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const LIST = '/admin/ugc/price-reviews'
// 18 décembre 2026, 14:00 à Cotonou (UTC+1).
const NOW = new Date('2026-12-18T13:00:00Z')

function review(overrides: Partial<AdminUgcPriceReview> = {}): AdminUgcPriceReview {
  return {
    id: 'b-1',
    version: 'v-b-1',
    kind: 'booking',
    nature: 'prestation',
    title: 'Soin visage éclat 60 min',
    product_name: 'Soin visage éclat 60 min',
    description: 'Nettoyage, gommage, masque à l’argile et massage du visage.',
    declared_value: 60000,
    type_compensation: 'product',
    montant_remuneration: null,
    commission_ugc: 3000,
    producer: { name: 'Spa Lumière' },
    face: { name: 'Aïcha Dossou' },
    places: null,
    candidature_deadline: null,
    prestation: {
      location: 'on_site',
      location_label: 'Sur place',
      address: 'Haie Vive, Cotonou',
      validity_starts_on: '2026-12-22',
      validity_ends_on: '2027-01-20',
    },
    price_proofs: [],
    price_review_status: 'pending',
    submitted_at: '2026-12-18T11:00:00Z',
    created_at: '2026-12-18T11:00:00Z',
    acceptance_window_days: 7,
    payment_window_hours: 48,
    proven_gaps: 0,
    ...overrides,
  }
}

const BOOKING = review()
const MISSION = review({
  id: 'm-1',
  version: 'v-m-1',
  kind: 'mission',
  nature: 'product',
  title: 'Lancement pagne Koba',
  product_name: 'Pagne Koba',
  declared_value: 35000,
  producer: { name: 'Atelier Koba' },
  face: null,
  places: 3,
  candidature_deadline: '2027-01-15',
  prestation: null,
  submitted_at: '2026-12-17T17:40:00Z',
})

function serverHolds(reviews: AdminUgcPriceReview[] | 'fails'): void {
  http.get.mockImplementation((url: string) => {
    if (url !== LIST) throw new Error(`Appel inattendu : ${url}`)
    return reviews === 'fails' ? Promise.reject(new Error('Network Error')) : Promise.resolve({ data: { data: reviews, meta: { total: reviews.length } } })
  })
}

function codedError(status: number, code: string, details: Record<string, string[]> = {}): AxiosError {
  return new AxiosError('Request failed', String(status), undefined, undefined, {
    status,
    statusText: '',
    headers: {},
    config: { headers: new AxiosHeaders() },
    data: { error: { code, message: 'Les données fournies ne sont pas valides', details }, errors: details },
  })
}

let router: Router

async function openPage(url = '/admin/ugc/price-reviews'): Promise<VueWrapper> {
  router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/admin/ugc/price-reviews', name: 'admin-ugc-price-reviews', component: AdminUgcPriceReviewsPage }],
  })
  await router.push(url)
  const wrapper = mount(AdminUgcPriceReviewsPage, { attachTo: document.body, global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

const norm = (text: string) => text.replace(/[\u00A0\u202F]/g, ' ').replace(/\s+/g, ' ').trim()
/** Texte d'un élément, un espace entre ses éléments enfants (titre, phrase, bouton…). */
const words = (element: Element | null): string => {
  if (element === null) return ''
  const parts = Array.from(element.childNodes).map((node) => (node.nodeType === Node.ELEMENT_NODE ? words(node as Element) : node.textContent ?? ''))
  return norm(parts.join(' '))
}
const dialog = () => document.body.querySelector('[data-testid="price-review-refuse-dialog"]')

beforeEach(() => {
  vi.clearAllMocks()
  resetAdminPriceReviewCount()
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(NOW)
  document.body.innerHTML = ''
})

afterEach(() => {
  vi.useRealTimers()
})

describe('AdminUgcPriceReviewsPage', () => {
  it('liste les demandes en attente avec Producteur, demande, nature, valeur et envoi (A1)', async () => {
    serverHolds([BOOKING, MISSION])
    const page = await openPage()

    expect(page.get('h1').text()).toBe('Demandes à vérifier')
    expect(page.get('[data-testid="price-reviews-count"]').text()).toBe('2 en attente')
    const rows = page.findAll('[data-testid="price-reviews-row"]').map((row) => row.findAll('td').map((cell) => norm(cell.text())))
    expect(rows).toEqual([
      ['Spa Lumière', 'Booking · Aïcha Dossou', 'Prestation', '60 000 F CFA', 'Il y a 2 h', 'Ouvrir'],
      ['Atelier Koba', 'Mission · 3 places', 'Produit', '35 000 F CFA', 'Hier à 18:40', 'Ouvrir'],
    ])
    expect(page.get('[data-testid="price-reviews-open"]').attributes('href')).toBe('/admin/ugc/price-reviews?demande=b-1&type=booking')
  })

  it('liste vide : le dit sans tableau (A7)', async () => {
    serverHolds([])
    const page = await openPage()

    expect(words(page.get('[data-testid="price-reviews-empty"]').element)).toBe(
      'Aucune demande à vérifier Les demandes envoyées sans preuve de prix apparaîtront ici.',
    )
    expect(page.find('[data-testid="price-reviews-list"]').exists()).toBe(false)
    expect(page.find('[data-testid="price-reviews-count"]').exists()).toBe(false)
  })

  it('échec du chargement : un message distinct du vide et un bouton qui recharge (A7)', async () => {
    serverHolds('fails')
    const page = await openPage()

    const failure = page.get('[data-testid="price-reviews-failure"]')
    expect(failure.attributes('role')).toBe('alert')
    expect(words(failure.element)).toBe('La liste n’a pas pu se charger Vérifiez votre connexion, puis réessayez. Réessayer')
    expect(page.find('[data-testid="price-reviews-empty"]').exists()).toBe(false)

    serverHolds([BOOKING])
    await page.get('[data-testid="price-reviews-retry"]').trigger('click')
    await flushPromises()
    expect(page.findAll('[data-testid="price-reviews-row"]')).toHaveLength(1)
  })

  it('une demande montre tout pour décider, commission « après validation » (A2)', async () => {
    serverHolds([BOOKING])
    const page = await openPage('/admin/ugc/price-reviews?demande=b-1&type=booking')

    const detail = page.get('[data-testid="price-review-detail"]')
    expect(detail.get('h1').text()).toBe('Soin visage éclat 60 min')
    expect(norm(page.get('[data-testid="price-review-context"]').text())).toBe(
      'Spa Lumière · booking prestation pour Aïcha Dossou · envoyé il y a 2 h',
    )
    const lines = detail.findAll('dl > div').map((line) => words(line.element))
    expect(lines).toEqual([
      'Valeur déclarée 60 000 F CFA',
      'Commission UGC payée Pas encore : après validation',
      'Lieu Sur place · Haie Vive, Cotonou',
      'Période Du 22 décembre au 20 janvier',
      'Preuve de prix Aucune',
      'Écarts prouvés de Spa Lumière Aucun en 12 mois',
    ])
    expect(norm(page.get('[data-testid="price-review-outcome"]').text())).toBe(
      'Si vous validez, Spa Lumière a 48 h pour régler la commission. La demande part vers Aïcha Dossou après ce paiement, avec une fenêtre d’acceptation complète de 7 jours.',
    )
  })

  it('valider envoie la décision puis revient à la liste rechargée', async () => {
    serverHolds([BOOKING])
    http.post.mockResolvedValue({ data: { message: 'Demande validée.' } })
    const page = await openPage('/admin/ugc/price-reviews?demande=b-1&type=booking')

    serverHolds([])
    await page.get('[data-testid="price-review-approve"]').trigger('click')
    await flushPromises()

    expect(http.post).toHaveBeenCalledWith('/admin/ugc/price-reviews/bookings/b-1/approve', { version: 'v-b-1' })
    expect(toast.success).toHaveBeenCalledWith('Demande validée.')
    expect(router.currentRoute.value.query).toEqual({})
    expect(page.find('[data-testid="price-reviews-empty"]').exists()).toBe(true)
  })

  it('une demande déjà traitée ailleurs : le dit et recharge, sans rien valider', async () => {
    serverHolds([MISSION])
    http.post.mockRejectedValue(codedError(422, 'PRICE_REVIEW_ALREADY_DECIDED', { status: ['Cette demande a déjà été traitée. Rechargez la liste.'] }))
    const page = await openPage('/admin/ugc/price-reviews?demande=m-1&type=mission')

    serverHolds([])
    await page.get('[data-testid="price-review-approve"]').trigger('click')
    await flushPromises()

    expect(http.post).toHaveBeenCalledWith('/admin/ugc/price-reviews/missions/m-1/approve', { version: 'v-m-1' })
    expect(toast.error).toHaveBeenCalledWith('Cette demande a déjà été traitée.')
    expect(page.find('[data-testid="price-review-gone"]').exists()).toBe(true)
  })

  it('une valeur changée depuis l’affichage : le dit et recharge la demande, sans rien valider', async () => {
    serverHolds([BOOKING])
    http.post.mockRejectedValue(
      Object.assign(codedError(409, 'PRICE_REVIEW_STALE'), {
        response: {
          status: 409,
          statusText: '',
          headers: {},
          config: { headers: new AxiosHeaders() },
          data: { error: { code: 'PRICE_REVIEW_STALE', message: 'La demande a changé\u00A0: rechargez-la avant de décider.' } },
        },
      }),
    )
    const page = await openPage('/admin/ugc/price-reviews?demande=b-1&type=booking')

    serverHolds([review({ declared_value: 30000, commission_ugc: 2500 })])
    await page.get('[data-testid="price-review-approve"]').trigger('click')
    await flushPromises()

    expect(toast.error).toHaveBeenCalledWith('La demande a changé\u00A0: rechargez-la avant de décider.')
    expect(toast.success).not.toHaveBeenCalled()
    expect(http.get).toHaveBeenCalledTimes(2)
    const lines = page.get('[data-testid="price-review-detail"]').findAll('dl > div').map((line) => words(line.element))
    expect(lines[0]).toBe('Valeur déclarée 30 000 F CFA')
  })

  it('refuser demande un motif, compte les caractères et l’envoie (A2-refuser)', async () => {
    serverHolds([BOOKING])
    http.post.mockResolvedValue({ data: { message: 'Demande refusée. Le Producteur a reçu le motif.' } })
    const page = await openPage('/admin/ugc/price-reviews?demande=b-1&type=booking')

    await page.get('[data-testid="price-review-refuse"]').trigger('click')
    expect(words(dialog())).toContain('Refuser la demande ? Spa Lumière · Soin visage éclat 60 min')
    expect(words(dialog())).toContain('Envoyé à Spa Lumière.')
    expect(words(dialog())).toContain('Spa Lumière pourra corriger sa demande et la renvoyer.')

    const submit = dialog()!.querySelector<HTMLButtonElement>('[data-testid="price-review-refuse-submit"]')!
    submit.click()
    await flushPromises()
    expect(http.post).not.toHaveBeenCalled()
    expect(dialog()!.textContent).toContain('Écrivez un motif d\'au moins 5 caractères.')

    const field = dialog()!.querySelector<HTMLTextAreaElement>('[data-testid="price-review-refuse-note"]')!
    field.value = 'La valeur ne correspond pas aux tarifs publiés.'
    field.dispatchEvent(new Event('input'))
    await flushPromises()
    expect(norm(dialog()!.querySelector('[data-testid="price-review-refuse-count"]')!.textContent ?? '')).toBe('47 / 1 000')

    serverHolds([])
    submit.click()
    await flushPromises()

    expect(http.post).toHaveBeenCalledWith('/admin/ugc/price-reviews/bookings/b-1/refuse', {
      version: 'v-b-1',
      note: 'La valeur ne correspond pas aux tarifs publiés.',
    })
    expect(toast.success).toHaveBeenCalledWith('Demande refusée. Le Producteur a reçu le motif.')
    expect(dialog()).toBeNull()
  })
})

describe('formatSubmittedAt', () => {
  it('dit l’heure relative le jour même, « Hier à » la veille, puis la date', () => {
    expect(formatSubmittedAt('2026-12-18T12:59:40Z', NOW)).toBe('À l’instant')
    expect(formatSubmittedAt('2026-12-18T12:35:00Z', NOW)).toBe('Il y a 25\u00A0min')
    expect(formatSubmittedAt('2026-12-18T11:00:00Z', NOW)).toBe('Il y a 2\u00A0h')
    expect(formatSubmittedAt('2026-12-17T17:40:00Z', NOW)).toBe('Hier à 18:40')
    expect(formatSubmittedAt('2026-12-15T09:20:00Z', NOW)).toBe('15 décembre à 10:20')
  })
})

describe('période de validité finie (N11)', () => {
  const ending = review({ prestation: { ...review().prestation!, validity_starts_on: '2026-12-10', validity_ends_on: '2026-12-18' } })
  const openAt = async (now: string) => {
    vi.setSystemTime(new Date(now))
    serverHolds([ending])
    return openPage(`${LIST}?demande=b-1&type=booking`)
  }

  it('dernier jour, 23 h 30 au Bénin : la demande se valide encore', async () => {
    const page = await openAt('2026-12-18T22:30:00Z')

    expect(page.get('[data-testid="price-review-approve"]').attributes('disabled')).toBeUndefined()
    expect(page.get('[data-testid="price-review-outcome"]').text()).toContain('Si vous validez')
    page.unmount()
  })

  it('lendemain, 00 h 30 au Bénin : la demande se refuse seulement', async () => {
    const page = await openAt('2026-12-18T23:30:00Z')
    const approve = page.get('[data-testid="price-review-approve"]')
    const outcome = page.get('[data-testid="price-review-outcome"]')

    expect(norm(outcome.text())).toBe('La période de validité est terminée : refusez cette demande.')
    expect(approve.attributes('disabled')).toBeDefined()
    expect(approve.attributes('aria-describedby')).toBe(outcome.attributes('id'))
    expect(page.get('[data-testid="price-review-refuse"]').attributes('disabled')).toBeUndefined()
    page.unmount()
  })
})

describe('date limite de candidature passée (C5)', () => {
  const openAt = async (now: string) => {
    vi.setSystemTime(new Date(now))
    serverHolds([{ ...MISSION, candidature_deadline: '2026-12-18' }])
    return openPage(`${LIST}?demande=m-1&type=mission`)
  }

  it('dernier jour, 23 h 30 au Bénin : la mission se valide encore', async () => {
    const page = await openAt('2026-12-18T22:30:00Z')

    expect(page.get('[data-testid="price-review-approve"]').attributes('disabled')).toBeUndefined()
    expect(page.get('[data-testid="price-review-outcome"]').text()).toContain('Si vous validez')
    page.unmount()
  })

  it('lendemain, 00 h 30 au Bénin : la mission se refuse seulement', async () => {
    const page = await openAt('2026-12-18T23:30:00Z')
    const approve = page.get('[data-testid="price-review-approve"]')
    const outcome = page.get('[data-testid="price-review-outcome"]')

    expect(norm(outcome.text())).toBe('La date limite de candidature est passée : refusez cette demande.')
    expect(approve.attributes('disabled')).toBeDefined()
    expect(approve.attributes('aria-describedby')).toBe(outcome.attributes('id'))
    expect(page.get('[data-testid="price-review-refuse"]').attributes('disabled')).toBeUndefined()
    page.unmount()
  })
})

describe('téléphone (N10)', () => {
  it('une carte cliquable par demande, le tableau est réservé aux écrans larges', async () => {
    serverHolds([BOOKING, MISSION])
    const page = await openPage()
    const cards = page.findAll('[data-testid="price-reviews-card"]')

    expect(page.get('[data-testid="price-reviews-list"]').classes()).toContain('max-lg:hidden')
    expect(page.get('[data-testid="price-reviews-cards"]').classes()).toContain('lg:hidden')
    expect(cards.map((card) => words(card.element))).toEqual([
      'Soin visage éclat 60 min 60 000 F CFA Spa Lumière · Aïcha Dossou Booking · Prestation · Il y a 2 h',
      `Lancement pagne Koba 35 000 F CFA Atelier Koba Mission · 3 places · Produit · ${formatSubmittedAt(MISSION.submitted_at!)}`,
    ])
    expect(cards[0]!.attributes('href')).toBe('/admin/ugc/price-reviews?demande=b-1&type=booking')
    page.unmount()
  })
})

describe('compteur du menu (C2)', () => {
  it('la page donne le nombre exact, puis le baisse dès la décision, même si la liste ne se recharge pas', async () => {
    serverHolds([BOOKING, MISSION])
    const page = await openPage(`${LIST}?demande=b-1&type=booking`)
    expect(useAdminPriceReviewCount().openCount.value).toBe(2)

    http.post.mockResolvedValue({ data: { message: 'Demande validée.' } })
    serverHolds('fails')
    await page.get('[data-testid="price-review-approve"]').trigger('click')
    await flushPromises()

    expect(useAdminPriceReviewCount().openCount.value).toBe(1)
    page.unmount()
  })

  it('un échec de chargement ne donne aucun nombre', async () => {
    serverHolds('fails')
    const page = await openPage()

    expect(useAdminPriceReviewCount().openCount.value).toBeNull()
    page.unmount()
  })
})
