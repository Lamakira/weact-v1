import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import type { AdminUgcDisputeHistoryRow } from '@/features/admin/services/adminUgcDisputesApi'
import { resetAdminUgcDisputeCount } from '@/features/admin/composables/useAdminUgcDisputeCount'
import AdminUgcDisputesPage from '../AdminUgcDisputesPage.vue'

/** Onglet « Historique » de la page entière : seule l'API est simulée. */
const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))

vi.mock('@/features/admin/services/adminApiClient', () => ({
  default: http,
  getCsrfCookie: vi.fn().mockResolvedValue(undefined),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const HISTORY = '/admin/ugc/disputes/history'

function row(overrides: Partial<AdminUgcDisputeHistoryRow> = {}): AdminUgcDisputeHistoryRow {
  return {
    id: 'h-1',
    type: 'reception_contested',
    type_label: 'Réception contestée',
    deal_kind_label: 'Booking',
    formula_label: 'UGC payant',
    face: { id: 'face-1', display_name: 'Aïcha Dossou' },
    producer: { id: 'producer-1', display_name: 'Nala Cosmétiques' },
    status: 'resolved',
    status_label: 'Litige tranché',
    decision_label: 'Raison au Producteur',
    decision_detail: 'Le coffret envoyé est en bois : ce n’est pas le même produit.',
    refunded_amount: 36000,
    closed_at: '2026-12-16T14:10:00+00:00',
    closed_by: { role: 'admin', name: 'Afi Mensah' },
    ...overrides,
  }
}

const RESOLVED = row()
const FREE = row({
  id: 'h-2',
  type_label: 'Produit non reçu',
  type: 'product_not_received',
  deal_kind_label: 'Mission',
  formula_label: 'UGC produit seul',
  face: { id: 'face-2', display_name: 'Kossi Amevor' },
  producer: { id: 'producer-2', display_name: 'Maison Tissée' },
  decision_label: 'Raison à la Face',
  decision_detail: 'Le transporteur confirme la remise.',
  refunded_amount: 0,
  closed_at: '2026-12-09T15:45:00+00:00',
})
const WITHDRAWN = row({
  id: 'h-3',
  status: 'withdrawn',
  status_label: 'Litige retiré',
  decision_label: 'Retiré',
  decision_detail: 'Contestation retirée par le Producteur.',
  refunded_amount: null,
  closed_at: '2026-12-06T11:10:00+00:00',
  closed_by: { role: 'producer', name: 'Nala Cosmétiques' },
})
const DELETED_DEAL = row({
  id: 'h-4',
  deal_kind_label: null,
  formula_label: null,
  face: null,
  producer: null,
  closed_by: { role: 'admin', name: null },
})

function meta(over: Partial<{ current_page: number; last_page: number; total: number }> = {}) {
  return { current_page: 1, last_page: 1, per_page: 20, total: 4, ...over }
}

function serverHolds(pages: Record<number, { data: AdminUgcDisputeHistoryRow[]; meta: ReturnType<typeof meta> }>, open: unknown[] = []): void {
  http.get.mockImplementation((url: string, config?: { params?: { page?: number } }) => {
    if (url === '/admin/ugc/disputes') return Promise.resolve({ data: { data: open } })
    if (url === HISTORY) {
      const page = pages[config?.params?.page ?? 1]
      return page ? Promise.resolve({ data: { ...page, message: 'ok' } }) : Promise.reject(new Error('Network Error'))
    }
    throw new Error(`Appel inattendu : ${url}`)
  })
}

const historyCalls = () => http.get.mock.calls.filter(([url]) => url === HISTORY)

let router: Router

async function openPage(url = '/admin/ugc/disputes?onglet=historique'): Promise<VueWrapper> {
  const stub = { template: '<div />' }
  router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/ugc/disputes', name: 'admin-ugc-disputes', component: AdminUgcDisputesPage },
      { path: '/admin/ugc/suspensions', name: 'admin-ugc-suspensions', component: stub },
      { path: '/admin/faces/:id', name: 'admin-face-detail', component: stub },
      { path: '/admin/producers/:id', name: 'admin-producer-detail', component: stub },
      { path: '/admin/bookings/:id', name: 'admin-booking-detail', component: stub },
      { path: '/admin/missions/:id', name: 'admin-mission-detail', component: stub },
    ],
  })
  await router.push(url)
  const wrapper = mount(AdminUgcDisputesPage, { attachTo: document.body, global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

const norm = (text: string) => text.replace(/[\u00A0\u202F]/g, " ").replace(/\s+/g, " ").trim()
const tableRows = (page: VueWrapper) => page.findAll('[data-testid="ugc-history-table"] tbody tr')
const phoneRows = (page: VueWrapper) => page.findAll('[data-testid="ugc-history-list"] > li')

beforeEach(() => {
  vi.clearAllMocks()
  resetAdminUgcDisputeCount()
  document.body.innerHTML = ''
})

describe('AdminUgcDisputesPage : onglet Historique', () => {
  it('l\'onglet à trancher ne demande pas l\'historique ; l\'onglet Historique le demande et vit dans l\'adresse', async () => {
    serverHolds({ 1: { data: [RESOLVED], meta: meta({ total: 1 }) } })
    const page = await openPage('/admin/ugc/disputes')
    expect(historyCalls()).toHaveLength(0)

    const tab = page.findAll('nav a').find((a) => a.text() === 'Historique')!
    expect(tab.attributes('href')).toBe('/admin/ugc/disputes?onglet=historique')
    await tab.trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.query).toEqual({ onglet: 'historique' })
    expect(historyCalls()).toHaveLength(1)
    expect(page.findAll('nav a').find((a) => a.text() === 'Historique')!.attributes('aria-current')).toBe('page')
    expect(page.findAll('nav a').find((a) => a.text().startsWith('À trancher'))!.attributes('aria-current')).toBeUndefined()
  })

  it('un lien direct vers l\'historique ouvre l\'onglet et la page demandés', async () => {
    serverHolds({ 2: { data: [FREE], meta: meta({ current_page: 2, last_page: 3, total: 41 }) } })
    const page = await openPage('/admin/ugc/disputes?onglet=historique&page=2')

    expect(historyCalls()[0]![1]).toEqual({ params: { page: 2 } })
    expect(tableRows(page)).toHaveLength(1)
    expect(page.get('[aria-label="Pagination"] [aria-current="page"]').text()).toBe('2')
  })

  it('montre le type, la formule, les parties, la décision et son motif, le montant, la date et l\'auteur', async () => {
    serverHolds({ 1: { data: [RESOLVED, FREE], meta: meta({ total: 2 }) } })
    const page = await openPage()
    const [first, second] = tableRows(page)

    expect(first!.findAll('th, td').map((cell) => norm(cell.text()).trim())).toEqual([
      'Réception contestéeBooking · UGC payant',
      'Face : Aïcha DossouProducteur : Nala Cosmétiques',
      'Raison au ProducteurLe coffret envoyé est en bois : ce n’est pas le même produit.',
      '36 000 F CFA',
      '16 déc. 2026 à 15:10Afi Mensah',
    ])
    expect(norm(second!.text())).toContain('Raison à la Face')
    expect(norm(second!.text())).toContain('0 F CFA')
  })

  it('le tableau a un titre, des en-têtes de colonnes et des lignes lisibles par un lecteur d\'écran', async () => {
    serverHolds({ 1: { data: [RESOLVED], meta: meta({ total: 1 }) } })
    const page = await openPage()
    const table = page.get('[data-testid="ugc-history-table"] table')

    expect(table.get('caption').text()).toBe('Litiges UGC tranchés ou retirés, du plus récent au plus ancien')
    const headers = table.findAll('thead th')
    expect(headers.map((th) => th.text())).toEqual(['Litige', 'Parties', 'Décision et motif', 'Rendu', 'Le, par'])
    expect(headers.every((th) => th.attributes('scope') === 'col')).toBe(true)
    expect(table.findAll('tbody th')[0]!.attributes('scope')).toBe('row')
  })

  it('un retrait dit qui l\'a retiré, sans montant ni motif d\'administrateur', async () => {
    serverHolds({ 1: { data: [WITHDRAWN], meta: meta({ total: 1 }) } })
    const page = await openPage()
    const text = norm(tableRows(page)[0]!.text())

    expect(text).toContain('Retiré')
    expect(text).toContain('Contestation retirée par le Producteur.')
    expect(text).toContain('6 déc. 2026 à 12:10')
    expect(text).toContain('Nala Cosmétiques')
    expect(text).not.toContain('F CFA')
    expect(tableRows(page)[0]!.text()).toContain('Aucun montant')
  })

  it('un litige dont le deal a disparu reste lisible, sans parties', async () => {
    serverHolds({ 1: { data: [DELETED_DEAL], meta: meta({ total: 1 }) } })
    const page = await openPage()
    const text = norm(tableRows(page)[0]!.text())

    expect(text).toContain('Deal supprimé')
    expect(text).toContain('Raison au Producteur')
    expect(text).toContain('36 000 F CFA')
    expect(text).toContain('Administrateur')
    expect(text).not.toContain('null')
  })

  it('la même information est donnée au téléphone, en lignes empilées, sans défilement horizontal', async () => {
    serverHolds({ 1: { data: [RESOLVED, WITHDRAWN], meta: meta({ total: 2 }) } })
    const page = await openPage()

    expect(phoneRows(page)).toHaveLength(2)
    const phone = norm(phoneRows(page)[0]!.text())
    for (const part of ['Réception contestée', 'Aïcha Dossou', 'Nala Cosmétiques', 'Raison au Producteur', '36 000 F CFA', '16 déc. 2026 à 15:10', 'Afi Mensah']) {
      expect(phone).toContain(part)
    }
    const classes = (selector: string) => page.get(selector).classes()
    expect(classes('[data-testid="ugc-history-list"]')).toContain('lg:hidden')
    expect(classes('[data-testid="ugc-history-table"]')).toContain('max-lg:hidden')
    expect(page.html()).not.toContain('overflow-x-auto')
  })

  it('chargement : le titre de la page est là, les lignes arrivent en squelette', async () => {
    http.get.mockImplementation((url: string) =>
      url === HISTORY ? new Promise(() => {}) : Promise.resolve({ data: { data: [] } }),
    )
    const page = await openPage()

    expect(page.get('h1').text()).toBe('Litiges UGC')
    expect(page.get('[role="status"]').text()).toBe('Chargement de l\'historique…')
    expect(page.find('[data-testid="ugc-history-table"]').exists()).toBe(false)
  })

  it('échec : message, puis « Réessayer » recharge', async () => {
    serverHolds({})
    const page = await openPage()

    expect(page.get('[role="alert"]').text()).toContain('L\'historique ne s\'affiche pas')
    serverHolds({ 1: { data: [RESOLVED], meta: meta({ total: 1 }) } })
    await page.findAll('button').find((b) => b.text() === 'Réessayer')!.trigger('click')
    await flushPromises()

    expect(page.find('[role="alert"]').exists()).toBe(false)
    expect(tableRows(page)).toHaveLength(1)
  })

  it('vide : dit ce qui manque et quand cela change', async () => {
    serverHolds({ 1: { data: [], meta: meta({ total: 0 }) } })
    const page = await openPage()

    expect(page.text()).toContain('Aucun litige clos')
    expect(page.text()).toContain('Les litiges tranchés ou retirés s\'affichent ici.')
    expect(page.find('table').exists()).toBe(false)
  })

  it('pagine : la page est dans l\'adresse et le retour arrière du navigateur la respecte', async () => {
    serverHolds({
      1: { data: [RESOLVED], meta: meta({ last_page: 2, total: 21 }) },
      2: { data: [FREE], meta: meta({ current_page: 2, last_page: 2, total: 21 }) },
    })
    const page = await openPage()
    expect(norm(tableRows(page)[0]!.text())).toContain('Aïcha Dossou')

    await page.get('[data-testid="pagination-page-2"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ onglet: 'historique', page: '2' })
    expect(norm(tableRows(page)[0]!.text())).toContain('Kossi Amevor')

    router.back()
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ onglet: 'historique' })
    expect(norm(tableRows(page)[0]!.text())).toContain('Aïcha Dossou')
    expect(page.get('[role="status"]').text()).toBe('Page 1 sur 2, 1 litige')
  })

  it('une page au-delà de la dernière ramène à la dernière page', async () => {
    serverHolds({
      9: { data: [], meta: meta({ current_page: 9, last_page: 2, total: 21 }) },
      2: { data: [FREE], meta: meta({ current_page: 2, last_page: 2, total: 21 }) },
    })
    const page = await openPage('/admin/ugc/disputes?onglet=historique&page=9')

    expect(router.currentRoute.value.query).toEqual({ onglet: 'historique', page: '2' })
    expect(tableRows(page)).toHaveLength(1)
  })

  it('après une décision dans l\'autre onglet, l\'historique affiché ensuite est à jour', async () => {
    const dispute = {
      id: 'litige-aicha', type: 'reception_contested', type_label: 'Réception contestée', status: 'open', status_label: 'Litige ouvert',
      opened_at: '2026-12-15T10:40:00+00:00', opened_by: 'producer', opened_by_name: 'Nala Cosmétiques', reason_label: 'Autre',
      message: 'Message.', message_erased: false, face: { id: 'f', display_name: 'Aïcha Dossou' }, producer: { id: 'p', display_name: 'Nala Cosmétiques' },
      deal: null, amounts: null, shipment: null, product_photos: [], reception_photos: [], outcome: null, outcome_label: null,
      admin_note: null, resolved_by_name: null, resolved_at: null, withdrawn_at: null,
      options: [{
        outcome: 'favor_face', title: 'La Face a raison', action_label: 'Donner raison à la Face', closes_deal: false, refund_amount: 0,
        blocked_reason: null, summary: [], confirm: { title: 'Donner raison ?', consequences: [], submit_label: 'Confirmer la réception' },
      }],
    }
    serverHolds({ 1: { data: [FREE], meta: meta({ total: 1 }) } }, [dispute])
    const page = await openPage('/admin/ugc/disputes?litige=litige-aicha')

    await page.findAll('nav a').find((a) => a.text() === 'Historique')!.trigger('click')
    await flushPromises()
    expect(tableRows(page)).toHaveLength(1)
    await page.findAll('nav a').find((a) => a.text().startsWith('À trancher'))!.trigger('click')
    await flushPromises()

    ;[...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Donner raison à la Face')!.click()
    await flushPromises()
    const field = document.querySelector<HTMLTextAreaElement>('[role="dialog"] textarea')!
    field.value = 'Les photos montrent bien le coffret.'
    field.dispatchEvent(new Event('input', { bubbles: true }))
    http.post.mockResolvedValue({ data: { data: {}, message: 'Décision enregistrée.' } })
    serverHolds({ 1: { data: [RESOLVED, FREE], meta: meta({ total: 2 }) } })
    ;[...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Confirmer la réception')!.click()
    await flushPromises()

    await page.findAll('nav a').find((a) => a.text() === 'Historique')!.trigger('click')
    await flushPromises()

    expect(tableRows(page)).toHaveLength(2)
    expect(historyCalls()).toHaveLength(2)
  })

  it('un lien vers un litige clos continue d\'ouvrir sa décision dans l\'onglet à trancher', async () => {
    serverHolds({ 1: { data: [], meta: meta({ total: 0 }) } })
    const page = await openPage('/admin/ugc/disputes?litige=deja-tranche')

    expect(page.text()).toContain('Ce litige n\'est plus à trancher')
    expect(historyCalls()).toHaveLength(0)
  })
})
