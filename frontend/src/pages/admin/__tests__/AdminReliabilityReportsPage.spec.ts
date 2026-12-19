import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { AxiosError, AxiosHeaders } from 'axios'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import AdminReliabilityReportsPage from '../AdminReliabilityReportsPage.vue'

/**
 * Signalements de fiabilité côté admin (#317, maquettes A3, A4, A7), API simulée au niveau HTTP :
 * la liste, ses états vide et en échec, et le classement définitif.
 */

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/features/admin/services/adminApiClient', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  default: http,
  getCsrfCookie: vi.fn(),
}))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

type Json = Record<string, unknown>

function report(overrides: Json = {}): Json {
  return {
    id: 'signalement-1',
    status: 'open',
    status_label: 'À classer',
    reported_at: '2026-12-11T09:00:00+00:00',
    declared_value: 50000,
    answer_label: 'Non',
    face: { id: 'face-1', display_name: 'Inès Agbo' },
    producer: { id: 'producer-1', display_name: 'Maison Tissée' },
    deal: { kind: 'booking', kind_label: 'Booking', id: 'booking-1', product_name: 'Sac cabas en wax', commission: 2500 },
    price_proofs: [
      { id: 'preuve-1', kind: 'link', name: 'https://tissee.example/tarifs', mime_type: null, url: 'https://tissee.example/tarifs', created_at: '2026-12-01T09:00:00+00:00' },
    ],
    reception_photos: [
      { id: 'photo-1', position: 1, photo_url: 'https://api.weact.bj/photo-1', grid_url: null, large_url: null },
    ],
    admin_note: null,
    decided_at: null,
    decided_by_name: null,
    actual_value: null,
    gaps_in_window: 0,
    supplement: null,
    supplement_applies: true,
    commission_rule: { rate: 0.05, floor: 2500 },
    ...overrides,
  }
}

const decided = (overrides: Json = {}): Json =>
  report({
    status: 'proven',
    status_label: 'Écart prouvé',
    decided_at: '2026-12-12T07:30:00+00:00',
    decided_by_name: 'Afi Mensah',
    gaps_in_window: 1,
    ...overrides,
  })

function refusal(status: number, data: Json): AxiosError {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('refus', 'ERR_BAD_REQUEST', config, {}, { status, statusText: '', headers: {}, config, data })
}

let wrapper: VueWrapper
let router: Router

async function openPage(query: Json = {}): Promise<void> {
  router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/admin/ugc/reliability-reports', component: AdminReliabilityReportsPage }],
  })
  await router.push({ path: '/admin/ugc/reliability-reports', query: query as Record<string, string> })
  wrapper = mount(AdminReliabilityReportsPage, { attachTo: document.body, global: { plugins: [router] } })
  await flushPromises()
}

const listReturns = (reports: Json[]): unknown =>
  http.get.mockResolvedValue({ data: { data: reports, meta: { open: reports.filter((r) => r.status === 'open').length } } })
const read = (text: string | null | undefined): string => (text ?? '').replace(/\s+/g, ' ').trim()
const dialog = (): HTMLElement | null => document.querySelector('[data-testid="reliability-dialog"]')
/** Lignes « intitulé valeur » des listes de définitions de la fenêtre. */
const facts = (): string[] =>
  [...(dialog()?.querySelectorAll('dl > div') ?? [])].map((row) =>
    [...row.children].map((cell) => read(cell.textContent)).join(' '),
  )
const texts = (selector: string): string[] => wrapper.findAll(selector).map((node) => read(node.text()))

async function click(selector: string): Promise<void> {
  const element = document.querySelector<HTMLElement>(selector)
  if (!element) throw new Error(`Introuvable : ${selector}`)
  element.click()
  await flushPromises()
}

async function type(selector: string, value: string): Promise<void> {
  const input = document.querySelector<HTMLInputElement>(selector)!
  input.value = value
  input.dispatchEvent(new Event('input'))
  await flushPromises()
}

async function choose(value: 'proven' | 'not_proven'): Promise<void> {
  const input = document.querySelector<HTMLInputElement>(`[data-testid="reliability-choice-${value}"] input`)!
  input.checked = true
  input.dispatchEvent(new Event('change'))
  await flushPromises()
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-12T09:00:00Z') })
  http.get.mockReset()
  http.post.mockReset()
  Object.values(toast).forEach((fn) => fn.mockReset())
})

afterEach(() => {
  wrapper?.unmount()
  document.body.innerHTML = ''
  vi.useRealTimers()
})

describe('liste des signalements', () => {
  it('montre les ouverts d’abord, avec Producteur, deal, valeur déclarée, Face et ancienneté', async () => {
    listReturns([report(), decided({ id: 'signalement-2', producer: { id: 'p-2', display_name: 'Atelier Koba' } })])
    await openPage()

    expect(http.get).toHaveBeenCalledWith('/admin/ugc/reliability-reports')
    expect(read(wrapper.get('[data-testid="reliability-open-count"]').text())).toBe('1 à classer')
    const rows = wrapper.findAll('[data-testid="reliability-table"] tbody tr')
    expect(rows[0]!.findAll('td').map((cell) => read(cell.text()))).toEqual([
      'Maison Tissée',
      'Sac cabas en wax',
      '50 000 F CFA',
      'Inès Agbo',
      'Il y a 1 jour',
      '0',
      'À classer',
      'Ouvrir',
    ])
    expect(rows[1]!.findAll('td').map((cell) => read(cell.text()))[0]).toBe('Atelier Koba')
    expect(rows[1]!.findAll('td').map((cell) => read(cell.text()))[5]).toBe('1')
    expect(rows[1]!.findAll('td').map((cell) => read(cell.text()))[6]).toBe('Écart prouvé')
    expect(texts('[data-testid="reliability-list"] li').at(1)).toContain('Écart prouvé · Il y a 1 jour · 1 écart sur 12 mois')
  })

  it('liste vide : dit ce qui apparaîtra ici', async () => {
    listReturns([])
    await openPage()

    expect(texts('[data-testid="reliability-empty"] h2, [data-testid="reliability-empty"] p')).toEqual([
      'Aucun signalement à classer',
      'Un « Non » d\'une Face à la question de valeur apparaîtra ici.',
    ])
    expect(wrapper.find('[data-testid="reliability-failed"]').exists()).toBe(false)
  })

  it('échec du chargement : message distinct du vide, puis « Réessayer » recharge', async () => {
    http.get.mockRejectedValueOnce(new Error('réseau'))
    await openPage()

    expect(texts('[data-testid="reliability-failed"] h2, [data-testid="reliability-failed"] p')).toEqual([
      'La liste n\'a pas pu se charger',
      'Vérifiez votre connexion, puis réessayez.',
    ])
    expect(wrapper.find('[data-testid="reliability-empty"]').exists()).toBe(false)

    listReturns([report()])
    await wrapper.get('[data-testid="reliability-retry"]').trigger('click')
    await flushPromises()

    expect(http.get).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="reliability-failed"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="reliability-table"] tbody tr')).toHaveLength(1)
  })
})

describe('classer un signalement', () => {
  it('l’adresse ouvre le signalement avec la preuve, les photos et la valeur déclarée', async () => {
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })

    const text = read(dialog()?.textContent)
    expect(text).toContain('Sac cabas en wax')
    expect(text).toContain('Maison Tissée · signalé par Inès Agbo')
    expect(text).toContain('https://tissee.example/tarifs')
    expect(text).toContain('Photos de réception')
    expect(facts()).toEqual(['Valeur déclarée 50 000 F CFA', 'Réponse de Inès Agbo « Non »', 'Commission payée 2 500 F CFA'])
    expect(text).toContain('Rien ne change pour Maison Tissée')
  })

  it('sans conclusion, rien n’est envoyé et le choix est demandé', async () => {
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })

    await click('[data-testid="reliability-submit"]')

    expect(http.post).not.toHaveBeenCalled()
    expect(read(dialog()?.textContent)).toContain('Choisissez « Écart prouvé » ou « Écart non prouvé ».')
  })

  it('écart prouvé avec une note : enregistré, la ligne change et la fenêtre se ferme', async () => {
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })
    await choose('proven')
    expect(read(document.querySelector('[data-testid="reliability-submit"]')?.textContent)).toBe('Enregistrer : écart prouvé')
    await type('[data-testid="reliability-actual-value"]', '120 000')
    const note = document.querySelector<HTMLTextAreaElement>('[data-testid="reliability-note"]')!
    note.value = '  La facture montre 30 000 F CFA.  '
    note.dispatchEvent(new Event('input'))
    await flushPromises()

    http.post.mockResolvedValue({
      data: { data: decided({ admin_note: 'La facture montre 30 000 F CFA.' }), message: 'Signalement classé.' },
    })
    // Relue après le classement (#318) : le serveur rend le signalement classé.
    listReturns([decided({ admin_note: 'La facture montre 30 000 F CFA.' })])
    await click('[data-testid="reliability-submit"]')

    expect(http.post).toHaveBeenCalledWith('/admin/ugc/reliability-reports/signalement-1/decide', {
      status: 'proven',
      note: 'La facture montre 30 000 F CFA.',
      actual_value: 120000,
    })
    expect(toast.success).toHaveBeenCalledWith('Signalement classé')
    expect(dialog()).toBeNull()
    expect(router.currentRoute.value.query).toEqual({})
    expect(read(wrapper.get('[data-testid="reliability-table"] tbody tr').text())).toContain('Écart prouvé')
    expect(wrapper.find('[data-testid="reliability-open-count"]').exists()).toBe(false)
  })

  it('après un classement, la liste est relue : les écarts du même Producteur sont à jour', async () => {
    const other = report({ id: 'signalement-2', reported_at: '2026-12-11T10:00:00+00:00' })
    listReturns([report(), other])
    await openPage({ signalement: 'signalement-1' })
    await choose('proven')
    await type('[data-testid="reliability-actual-value"]', '120000')

    http.post.mockResolvedValue({ data: { data: decided(), message: 'Signalement classé.' } })
    listReturns([decided(), { ...other, gaps_in_window: 1 }])
    await click('[data-testid="reliability-submit"]')

    expect(http.get).toHaveBeenCalledTimes(2)

    // La fenêtre de l'autre signalement annonce désormais le blocage, pas un avertissement.
    await router.replace({ query: { signalement: 'signalement-2' } })
    await flushPromises()
    await choose('proven')
    await type('[data-testid="reliability-actual-value"]', '45000')
    expect(read(document.querySelector('[data-testid="reliability-sanction"]')?.textContent)).toContain(
      'Deuxième écart prouvé de Maison Tissée en 12 mois',
    )
  })

  it('écart non prouvé sans note : la note part vide', async () => {
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })
    await choose('not_proven')

    http.post.mockResolvedValue({ data: { data: decided({ status: 'not_proven', status_label: 'Écart non prouvé' }), message: 'ok' } })
    await click('[data-testid="reliability-submit"]')

    expect(http.post).toHaveBeenCalledWith('/admin/ugc/reliability-reports/signalement-1/decide', { status: 'not_proven', note: null })
  })

  it('déjà classé par un autre administrateur : le refus s’affiche avec le classement existant', async () => {
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })
    await choose('not_proven')

    const message = 'Ce signalement est déjà classé « Écart prouvé » par Afi Mensah. Votre décision n\'a pas été enregistrée.'
    http.post.mockRejectedValue(refusal(409, { error: { code: 'CONFLICT', message, report: decided({ admin_note: 'Facture à 30 000 F CFA.' }) } }))
    // Relue après le refus : le serveur rend le classement de l'autre administrateur.
    listReturns([decided({ admin_note: 'Facture à 30 000 F CFA.' })])
    await click('[data-testid="reliability-submit"]')

    const text = read(dialog()?.textContent)
    expect(text).toContain(message)
    expect(facts()).toContain('Classement Écart prouvé')
    expect(facts()).toContain('Le 12 décembre 2026 à 08:30, par Afi Mensah')
    expect(facts()).toContain('Note Facture à 30 000 F CFA.')
    expect(document.querySelector('[data-testid="reliability-submit"]')).toBeNull()
  })

  it('échec réseau : rien n’est enregistré et le choix reste', async () => {
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })
    await choose('proven')
    await type('[data-testid="reliability-actual-value"]', '120000')

    http.post.mockRejectedValue(new Error('réseau'))
    await click('[data-testid="reliability-submit"]')

    expect(read(document.querySelector('[data-testid="reliability-submit-error"]')?.textContent)).toBe(
      'Le classement n\'a pas été enregistré. Vérifiez votre connexion, puis réessayez.',
    )
    expect(document.querySelector<HTMLInputElement>('[data-testid="reliability-choice-proven"] input')!.checked).toBe(true)
  })

  it('écart prouvé sans valeur réelle : rien n’est envoyé et la valeur est demandée', async () => {
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })
    await choose('proven')

    await click('[data-testid="reliability-submit"]')

    expect(http.post).not.toHaveBeenCalled()
    expect(read(dialog()?.textContent)).toContain('Indiquez la valeur réelle constatée, en F CFA.')
    expect(document.activeElement).toBe(document.querySelector('[data-testid="reliability-actual-value"]'))
  })
})

describe('sanctions annoncées avant d’enregistrer (#318, maquette A4)', () => {
  it('sous-déclaration : commission sur la valeur réelle, complément et avertissement', async () => {
    // Déclaré 50 000, commission payée 2 500 ; réel 120 000 : 5 % = 6 000, complément 3 500.
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })
    await choose('proven')
    await type('[data-testid="reliability-actual-value"]', '120 000')

    expect(read(document.querySelector('[data-testid="reliability-actual"]')?.textContent)).toContain(
      'Si elle est plus haute que la valeur déclarée, Maison Tissée doit un complément.',
    )
    expect(facts()).toContain('Commission sur la valeur réelle 6 000 F CFA')
    expect(facts()).toContain('Complément dû 3 500 F CFA')
    expect(read(document.querySelector('[data-testid="reliability-sanction"]')?.textContent)).toBe(
      'Premier écart prouvé de Maison Tissée : il reçoit un avertissement. Il ne peut plus proposer d\'UGC tant que le complément n\'est pas payé.',
    )
  })

  it('valeur réelle sous le plancher : pas de complément, avertissement seul', async () => {
    // Réel 45 000 : 5 % = 2 250, plancher 2 500, rien de plus que la commission payée.
    listReturns([report()])
    await openPage({ signalement: 'signalement-1' })
    await choose('proven')
    await type('[data-testid="reliability-actual-value"]', '45000')

    expect(facts()).toContain('Complément dû 0 F CFA')
    expect(read(document.querySelector('[data-testid="reliability-sanction"]')?.textContent)).toBe(
      'Premier écart prouvé de Maison Tissée : il reçoit un avertissement.',
    )
  })

  it('deuxième écart sur 12 mois : le blocage est annoncé', async () => {
    listReturns([report({ gaps_in_window: 1, supplement_applies: false, deal: { kind: 'booking', kind_label: 'Booking', id: 'b', product_name: 'Sac cabas en wax', commission: 8000 } })])
    await openPage({ signalement: 'signalement-1' })
    await choose('proven')
    await type('[data-testid="reliability-actual-value"]', '120000')

    expect(document.querySelector('[data-testid="reliability-supplement"]')).toBeNull()
    expect(read(document.querySelector('[data-testid="reliability-actual"]')?.textContent)).toContain('pas de complément')
    expect(read(document.querySelector('[data-testid="reliability-sanction"]')?.textContent)).toBe(
      'Deuxième écart prouvé de Maison Tissée en 12 mois : il ne peut plus proposer d\'UGC.',
    )
  })

  it('un écart classé montre la valeur réelle et le complément', async () => {
    listReturns([decided({ actual_value: 120000, supplement: { id: 'c-1', amount: 3500, status: 'pending', paid_at: null } })])
    await openPage({ signalement: 'signalement-1' })

    expect(facts()).toContain('Valeur réelle 120 000 F CFA')
    expect(facts()).toContain('Complément 3 500 F CFA, à payer')
  })

  it('un complément annulé, commission rendue, n\'est plus à payer', async () => {
    listReturns([decided({ actual_value: 120000, supplement: { id: 'c-1', amount: 3500, status: 'cancelled', paid_at: null } })])
    await openPage({ signalement: 'signalement-1' })

    expect(facts()).toContain('Complément 3 500 F CFA, annulé')
    expect(facts()).not.toContain('à payer')
  })
})
