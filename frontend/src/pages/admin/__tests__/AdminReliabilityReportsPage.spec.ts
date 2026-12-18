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
    ...overrides,
  }
}

const decided = (overrides: Json = {}): Json =>
  report({
    status: 'proven',
    status_label: 'Écart prouvé',
    decided_at: '2026-12-12T07:30:00+00:00',
    decided_by_name: 'Afi Mensah',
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
      'À classer',
      'Ouvrir',
    ])
    expect(rows[1]!.findAll('td').map((cell) => read(cell.text()))[0]).toBe('Atelier Koba')
    expect(rows[1]!.findAll('td').map((cell) => read(cell.text()))[5]).toBe('Écart prouvé')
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
    const note = document.querySelector<HTMLTextAreaElement>('[data-testid="reliability-note"]')!
    note.value = '  La facture montre 30 000 F CFA.  '
    note.dispatchEvent(new Event('input'))
    await flushPromises()

    http.post.mockResolvedValue({
      data: { data: decided({ admin_note: 'La facture montre 30 000 F CFA.' }), message: 'Signalement classé.' },
    })
    await click('[data-testid="reliability-submit"]')

    expect(http.post).toHaveBeenCalledWith('/admin/ugc/reliability-reports/signalement-1/decide', {
      status: 'proven',
      note: 'La facture montre 30 000 F CFA.',
    })
    expect(toast.success).toHaveBeenCalledWith('Signalement classé')
    expect(dialog()).toBeNull()
    expect(router.currentRoute.value.query).toEqual({})
    expect(read(wrapper.get('[data-testid="reliability-table"] tbody tr').text())).toContain('Écart prouvé')
    expect(wrapper.find('[data-testid="reliability-open-count"]').exists()).toBe(false)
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

    http.post.mockRejectedValue(new Error('réseau'))
    await click('[data-testid="reliability-submit"]')

    expect(read(document.querySelector('[data-testid="reliability-submit-error"]')?.textContent)).toBe(
      'Le classement n\'a pas été enregistré. Vérifiez votre connexion, puis réessayez.',
    )
    expect(document.querySelector<HTMLInputElement>('[data-testid="reliability-choice-proven"] input')!.checked).toBe(true)
  })
})
