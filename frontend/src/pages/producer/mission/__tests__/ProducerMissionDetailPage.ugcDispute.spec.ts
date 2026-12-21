import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { AxiosError, AxiosHeaders } from 'axios'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, type Router, type RouteRecordRaw } from 'vue-router'

/**
 * Litige UGC sur la page mission entière du Producteur (#273), API simulée au niveau HTTP :
 * plusieurs Faces sur la même mission, de la contestation à la décision.
 */
type Json = Record<string, unknown>

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/services/apiClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/apiClient')>()),
  default: { ...http, put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  getCsrfCookie: vi.fn(),
}))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

import appRouter from '@/router'
import { useAuthStore } from '@/stores/auth'
import ProducerMissionDetailPage from '../ProducerMissionDetailPage.vue'

const MESSAGE = "Les photos montrent un tube en plastique d'une autre marque."

const mission = (overrides: Json = {}): Json => ({
  id: 'mission-1',
  titre: 'Unboxing du coffret karité',
  description: 'Brief',
  date_tournage: '2027-01-15T00:00:00+00:00',
  profil_recherche: 'Créatrices lifestyle',
  budget: 0,
  date_limite_candidature: '2026-12-20T00:00:00+00:00',
  nombre_faces_voulu: 3,
  type_mission: 'ugc',
  type_mission_label: 'UGC',
  genre_voulu: 'tous',
  genre_voulu_label: 'Homme et Femme',
  lieu: 'Cotonou',
  duree: 'Livrables vidéo',
  status: 'published',
  status_label: 'Publiée',
  display_status_label: 'Publiée',
  type_compensation: 'hybrid',
  nom_produit: 'Coffret karité',
  valeur_produit: 60000,
  nombre_videos: 2,
  montant_remuneration: 40000,
  commission_ugc: null,
  commission_paid_at: null,
  is_accepting_candidatures: true,
  can_add_places: true,
  has_paid_payment: false,
  created_at: '2026-11-29T10:00:00+00:00',
  updated_at: '2026-11-29T10:00:00+00:00',
  producer: { id: 'producer-1', display_name: 'Nala Cosmétiques', type: 'agency' },
  summary: {
    step: 'recruiting',
    candidatures: { pending: 0, accepted: 0, confirmed: 2, in_progress: 0, completed: 0, rejected: 0, cancelled: 0, expired: 0 },
    selection: { faces_wanted: 3, faces_selected: 2, faces_confirmed: 2, freed_places: 0 },
    payment: { status: null, expires_at: null, paid_at: null, montant_total_producteur: null },
    attendance: null,
    ugc_deliverables: { to_review: 0, validated: 0, retouche_requested: 0 },
    ugc_shipments_to_send: 0,
    completion_blocker: null,
    faces_to_rate: 0,
    all_places_refunded: false,
    can_edit: false,
  },
  ...overrides,
})

const shipment = (overrides: Json = {}): Json => ({
  id: 'envoi-1',
  transporteur: 'Yango',
  numero_suivi: 'YG-20931',
  note_envoi: null,
  tunnel_status: 'received',
  tunnel_status_label: 'Produit reçu',
  shipped_at: '2026-12-08T08:30:00+00:00',
  recu_le: '2026-12-15T13:00:00+00:00',
  unboxing_deadline_at: '2026-12-22T13:00:00+00:00',
  avis_deadline_at: null,
  destinataire: { nom: 'Mariam Koné', ville: 'Cotonou', pays: 'Bénin' },
  reception_photos: [{ id: 'r1', position: 1, photo_url: '/r1.jpg', grid_url: '/r1.jpg', large_url: '/r1.jpg' }],
  created_at: '2026-12-08T08:30:00+00:00',
  ...overrides,
})
const closedShipment = shipment({
  tunnel_status: 'closed_by_dispute',
  tunnel_status_label: 'Clos par litige',
  unboxing_deadline_at: null,
})

const dispute = (overrides: Json = {}): Json => ({
  id: 'litige-1',
  type: 'reception_contested',
  type_label: 'Réception contestée',
  status: 'open',
  status_label: 'Litige ouvert',
  opened_by: 'producer',
  is_author: true,
  reason: 'different_product',
  reason_label: 'Le produit est différent de celui envoyé',
  message: MESSAGE,
  opened_at: '2026-12-15T14:40:00+00:00',
  withdrawn_at: null,
  resolved_at: null,
  outcome: null,
  admin_note: null,
  amounts: null,
  place: null,
  ...overrides,
})
const withdrawn = dispute({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-15T15:00:00+00:00' })
const resolved = (outcome: 'favor_face' | 'favor_producer', overrides: Json = {}): Json =>
  dispute({
    status: 'resolved',
    status_label: 'Litige tranché',
    outcome,
    admin_note: 'Le coffret envoyé est en bois.',
    resolved_at: '2026-12-16T09:00:00+00:00',
    ...overrides,
  })

const DEADLINE = '2026-12-18T13:00:00+00:00'
const allowed: Json = { allowed: true, deadline_at: DEADLINE, blocked_reason: null }
const blocked = (reason: string): Json => ({ allowed: false, deadline_at: DEADLINE, blocked_reason: reason })
const disputed = (...disputes: Json[]): Json => ({ contest: blocked('already_used'), disputes })

const FACES: Record<string, string> = { mariam: 'Mariam Koné', aicha: 'Aïcha Dossou' }
function candidature(id: string, overrides: Json = {}): Json {
  return {
    id,
    status: 'confirmed',
    status_label: 'Confirmée',
    message_motivation: null,
    conversation_id: `conversation-${id}`,
    created_at: '2026-12-02T10:00:00+00:00',
    can_rate: false,
    my_rating: null,
    face: {
      id: `face-${id}`,
      display_name: FACES[id] ?? `Face ${id}`,
      profile_photo_url: null,
      profile_photo_thumbnail_url: null,
      category: 'createur',
      category_label: 'Créatrice de contenu',
      city: 'Cotonou',
      tarif_horaire: null,
      tarif_journalier: null,
      has_elite_badge: false,
    },
    shipment: shipment(),
    ugc_dispute: { contest: allowed, disputes: [] },
    deliverables: [],
    ...overrides,
  }
}

/** Mission et candidatures telles que le serveur les tient : filtre, pages et page d'une candidature. */
const server = { mission: mission(), candidatures: [] as Json[], perPage: 15 }
const listCalls = (): string[] =>
  http.get.mock.calls.map(([url]) => url as string).filter((url) => url.includes('/candidatures'))

function answer(url: string): Json {
  const { pathname, searchParams } = new URL(url, 'http://api')
  if (pathname === '/producer/missions/mission-1') return { data: server.mission }
  if (pathname === '/producer/missions/mission-1/candidatures') {
    const status = searchParams.get('status')
    const wanted = status === 'active' ? ['accepted', 'confirmed', 'in_progress'] : [status]
    const rows = server.candidatures.filter((row) => !status || wanted.includes(row.status as string))
    const index = rows.findIndex((row) => row.id === searchParams.get('candidature'))
    const current = searchParams.get('page')
      ? Number(searchParams.get('page'))
      : index < 0 ? 1 : Math.floor(index / server.perPage) + 1
    return {
      data: structuredClone(rows.slice((current - 1) * server.perPage, current * server.perPage)),
      meta: {
        current_page: current,
        last_page: Math.max(1, Math.ceil(rows.length / server.perPage)),
        per_page: server.perPage,
        total: rows.length,
      },
    }
  }
  return { data: [], meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 } }
}

function refusal(status: number, error: Json): AxiosError {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('refus', 'ERR_BAD_REQUEST', config, {}, {
    status, statusText: '', headers: {}, config, data: { success: false, error },
  })
}

let wrapper: VueWrapper
let router: Router
const scrolled: string[] = []

async function openPage(candidatures: Json[], path = '/producer/missions/mission-1?tab=candidatures'): Promise<void> {
  server.candidatures = candidatures
  const pinia = createPinia()
  setActivePinia(pinia)
  useAuthStore().user = { id: 2, email: 'p@test.bj', email_verified: true, userable_type: 'Producer', userable: {} } as never
  const routes = appRouter
    .getRoutes()
    .filter((route) => !route.redirect)
    .map((route) => ({ path: route.path, name: route.name, component: { template: '<div />' } }) as RouteRecordRaw)
  router = createRouter({ history: createMemoryHistory(), routes })
  await router.push(path)
  wrapper = mount(ProducerMissionDetailPage, {
    attachTo: document.body,
    global: { plugins: [pinia, router], stubs: { teleport: true } },
  })
  await flushPromises()
  await flushPromises()
}

const read = (text: string): string => text.replace(/\s+/g, ' ').trim()
const card = (id: string): DOMWrapper<Element> => wrapper.get(`[data-candidature-id="${id}"]`)
const cardText = (id: string): string => read(card(id).text())
const contestButton = (id: string): DOMWrapper<Element> => card(id).find('[data-testid="ugc-contest-btn"]')
const detailToggle = (id: string): DOMWrapper<Element> => card(id).find('[data-testid="candidature-dispute-toggle"]')
const detail = (id: string): DOMWrapper<Element> => card(id).find('[data-testid="ugc-dispute-card"]')

const button = (label: string): DOMWrapper<Element> => wrapper.findAll('button').find((b) => b.text() === label)!
async function press(label: string): Promise<void> {
  await button(label).trigger('click')
  await flushPromises()
}

beforeEach(() => {
  server.mission = mission()
  server.perPage = 15
  http.get.mockReset().mockImplementation(async (url: string) => ({ data: answer(url) }))
  http.post.mockReset()
  Object.values(toast).forEach((fn) => fn.mockReset())
  scrolled.length = 0
  Element.prototype.scrollIntoView = function (this: Element) {
    scrolled.push(this.id)
  }
})

afterEach(() => {
  wrapper?.unmount()
  delete (Element.prototype as Partial<Element>).scrollIntoView
})

describe('ce que montre la carte d’une candidature', () => {
  it('réception à vérifier : photos, date limite et « Contester la réception »', async () => {
    await openPage([candidature('mariam')])

    expect(card('mariam').findAll('img[src="/r1.jpg"]')).toHaveLength(1)
    expect(cardText('mariam').match(/Photos du produit reçu/g)).toHaveLength(1)
    expect(cardText('mariam')).toContain("Vous pouvez contester jusqu'au 18 décembre 2026 à 14:00.")
    expect(contestButton('mariam').text()).toBe('Contester la réception')
    expect(detailToggle('mariam').exists()).toBe(false)
  })

  it.each([
    ['window_expired', "Le délai pour contester la réception est terminé depuis le 18 décembre 2026 à 14:00."],
    ['recorded_by_admin', 'Réception enregistrée par un administrateur après le litige.'],
  ])('réception plus contestable (%s) : la raison remplace le bouton', async (reason, text) => {
    await openPage([candidature('mariam', { ugc_dispute: { contest: blocked(reason), disputes: [] } })])

    expect(cardText('mariam')).toContain(text)
    expect(contestButton('mariam').exists()).toBe(false)
  })

  it('une candidature sans bloc de litige garde sa carte', async () => {
    await openPage([candidature('mariam', { ugc_dispute: undefined })])

    expect(cardText('mariam')).toContain('Photos du produit reçu')
    expect(contestButton('mariam').exists()).toBe(false)
    expect(detailToggle('mariam').exists()).toBe(false)
  })

  it('litige ouvert : la carte le dit, « Voir le litige » ouvre le détail avec le retrait', async () => {
    await openPage([candidature('mariam', { ugc_dispute: disputed(dispute()) })])

    expect(cardText('mariam')).toContain('Litige ouvert : un administrateur va trancher.')
    expect(cardText('mariam')).toContain('Confirmée')
    expect(contestButton('mariam').exists()).toBe(false)
    expect(detail('mariam').exists()).toBe(false)

    const toggle = detailToggle('mariam')
    expect(toggle.text()).toBe('Voir le litige')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    await toggle.trigger('click')

    expect(toggle.attributes('aria-expanded')).toBe('true')
    expect(toggle.text()).toBe('Masquer le litige')
    expect(read(detail('mariam').text())).toContain('Un administrateur examine votre contestation')
    expect(read(detail('mariam').text())).toContain(MESSAGE)
    expect(detail('mariam').get('[data-testid="ugc-withdraw-btn"]').text()).toBe('Retirer ma contestation')
    expect(detail('mariam').attributes('id')).toBe('litige-ugc-mariam')
  })

  it('place payante close : montant rendu, montant gardé et place rouverte, lus dans le bloc', async () => {
    await openPage([
      candidature('mariam', {
        status: 'cancelled',
        status_label: 'Annulée',
        shipment: closedShipment,
        ugc_dispute: disputed(
          resolved('favor_producer', {
            amounts: { refunded: 36000, already_refunded: 0, kept: 8000, paid: 44000 },
            place: { reopened: true, apply_until: '2026-12-20' },
          }),
        ),
      }),
    ])

    const REOPENED = "La place de Mariam est rouverte : d'autres Faces peuvent postuler jusqu'au 20 décembre 2026."
    // Sans ouvrir le détail : la décision et la place.
    expect(cardText('mariam')).toContain('Un administrateur vous a donné raison')
    expect(cardText('mariam')).toContain(REOPENED)

    await detailToggle('mariam').trigger('click')
    const text = read(detail('mariam').text())
    expect(text).toContain('36 000 F CFA ont été crédités sur votre portefeuille le 16 décembre 2026.')
    expect(text).toContain('WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.')
    expect(text).toContain(REOPENED)
    expect(cardText('mariam').match(/est rouverte/g)).toHaveLength(1)
  })

  it('place produit seul close : la carte explique pourquoi la commission n’est pas rendue', async () => {
    server.mission = mission({ type_compensation: 'product', montant_remuneration: null, commission_ugc: 3000 })
    await openPage([
      candidature('mariam', {
        status: 'cancelled',
        status_label: 'Annulée',
        shipment: closedShipment,
        ugc_dispute: disputed(
          resolved('favor_producer', {
            amounts: { refunded: 0, already_refunded: 0, kept: null, paid: null },
            place: { reopened: false, apply_until: null },
          }),
        ),
      }),
    ])
    expect(cardText('mariam')).toContain('La place de Mariam est libérée. La mission ne reçoit plus de candidatures.')

    await detailToggle('mariam').trigger('click')
    const text = read(detail('mariam').text())
    expect(text).toContain("La commission de la mission couvre toutes les places, elle n'est donc pas rendue.")
    expect(text).not.toContain('portefeuille')
  })

  it('une place close porte « Clos par litige » une seule fois, jamais « Annulée »', async () => {
    await openPage([
      candidature('mariam', {
        status: 'cancelled',
        status_label: 'Annulée',
        shipment: closedShipment,
        ugc_dispute: disputed(resolved('favor_producer', { place: { reopened: false, apply_until: null } })),
      }),
    ])

    expect(cardText('mariam')).not.toContain('Annulée')
    expect(cardText('mariam').match(/Clos par litige/g)).toHaveLength(1)
    expect(cardText('mariam')).toContain('Yango · YG-20931')
  })

  it.each([
    ['raison à la Face', resolved('favor_face'), 'Un administrateur a donné raison à Mariam'],
    ['contestation retirée', withdrawn, 'Vous avez retiré votre contestation'],
  ])('%s : la carte le dit, la candidature reste confirmée', async (_, current, text) => {
    await openPage([candidature('mariam', { ugc_dispute: disputed(current) })])

    expect(cardText('mariam')).toContain(text)
    expect(cardText('mariam')).toContain('Confirmée')
    await detailToggle('mariam').trigger('click')
    expect(detail('mariam').find('[data-testid="ugc-withdraw-btn"]').exists()).toBe(false)
  })
})

describe('produit non reçu, signalé par la Face', () => {
  const NOTE = "Le transporteur confirme que le colis n'a pas été remis."
  const report = (overrides: Json = {}): Json => {
    const { message: _message, ...seen } = dispute({
      type: 'product_not_received',
      type_label: 'Produit non reçu',
      opened_by: 'face',
      is_author: false,
      reason: null,
      reason_label: 'Produit non reçu',
      opened_at: '2026-12-12T07:40:00+00:00',
      ...overrides,
    })
    return seen
  }
  const decided = (outcome: 'favor_face' | 'favor_producer', overrides: Json = {}): Json =>
    report({ status: 'resolved', status_label: 'Litige tranché', outcome, admin_note: NOTE, resolved_at: '2026-12-17T08:00:00+00:00', ...overrides })
  const onTheWay = shipment({ tunnel_status: 'shipped', tunnel_status_label: 'Produit expédié', recu_le: null, unboxing_deadline_at: null, reception_photos: [] })

  it('ouvert : la carte le dit, le détail demande de garder la preuve d’envoi', async () => {
    await openPage([
      candidature('mariam', { shipment: onTheWay, ugc_dispute: { contest: blocked('not_received_yet'), disputes: [report()] } }),
    ])
    expect(cardText('mariam')).toContain('Produit non reçu : un administrateur va trancher.')

    await detailToggle('mariam').trigger('click')
    const text = read(detail('mariam').text())
    expect(text).toContain('Mariam signale ne pas avoir reçu le produit')
    expect(text).toContain('Signalé le 12 décembre 2026 à 08:40.')
    expect(text).toContain("Gardez votre preuve d'envoi")
    expect(text).toContain('Si le colis arrive, Mariam confirmera la réception et le litige se fermera.')
    expect(detail('mariam').find('[data-testid="ugc-withdraw-btn"]').exists()).toBe(false)
    expect(cardText('mariam').match(/un administrateur va trancher/gi)).toHaveLength(1)
  })

  it('réception confirmée entre-temps : litige fermé et droit de contester', async () => {
    await openPage([
      candidature('mariam', {
        ugc_dispute: { contest: allowed, disputes: [report({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-15T13:00:00+00:00' })] },
      }),
    ])
    expect(cardText('mariam')).toContain('Mariam a confirmé la réception du produit')
    expect(cardText('mariam')).toContain("Vous pouvez contester jusqu'au 18 décembre 2026 à 14:00.")
    expect(contestButton('mariam').exists()).toBe(true)
  })

  it.each([
    ['payante', { refunded: 36000, already_refunded: 0, kept: 8000, paid: 44000 }, ['36 000 F CFA ont été crédités sur votre portefeuille le 17 décembre 2026.', 'WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.']],
    ['produit seul', { refunded: 0, already_refunded: 0, kept: null, paid: null }, ["La commission de la mission couvre toutes les places, elle n'est donc pas rendue."]],
  ])('raison à la Face, place %s : le bilan de l’argent et la place', async (_, amounts, sentences) => {
    await openPage([
      candidature('mariam', {
        status: 'cancelled',
        status_label: 'Annulée',
        shipment: { ...closedShipment, recu_le: null, reception_photos: [] },
        ugc_dispute: disputed(decided('favor_face', { amounts, place: { reopened: true, apply_until: '2026-12-20' } })),
      }),
    ])
    expect(cardText('mariam')).toContain('Un administrateur a donné raison à Mariam')
    expect(cardText('mariam')).not.toContain('Annulée')

    await detailToggle('mariam').trigger('click')
    const text = read(detail('mariam').text())
    for (const sentence of ['Le deal est clos.', ...sentences, "La place de Mariam est rouverte : d'autres Faces peuvent postuler jusqu'au 20 décembre 2026.", NOTE]) {
      expect(text).toContain(sentence)
    }
    expect(cardText('mariam').match(/Un administrateur a donné raison à Mariam/g)).toHaveLength(1)
  })

  it('raison au Producteur : réception enregistrée, délai de la Face, non contestable', async () => {
    await openPage([
      candidature('mariam', {
        shipment: shipment({ recu_le: '2026-12-17T08:00:00+00:00', unboxing_deadline_at: '2026-12-24T08:00:00+00:00', reception_photos: [] }),
        ugc_dispute: { contest: blocked('recorded_by_admin'), disputes: [decided('favor_producer')] },
      }),
    ])
    expect(cardText('mariam')).toContain('Réception enregistrée par un administrateur après le litige. Elle ne peut pas être contestée.')
    expect(cardText('mariam')).not.toContain('Photos du produit reçu')
    expect(contestButton('mariam').exists()).toBe(false)

    await detailToggle('mariam').trigger('click')
    expect(read(detail('mariam').text())).toContain(
      "La réception est enregistrée au 17 décembre 2026. Mariam a jusqu'au 24 décembre 2026 à 09:00 pour envoyer sa vidéo Unboxing.",
    )
    expect(cardText('mariam').match(/Un administrateur vous a donné raison/g)).toHaveLength(1)
  })

  it('Face sans nom : elle est appelée par son rôle', async () => {
    const nameless = candidature('mariam', {
      status: 'cancelled',
      status_label: 'Annulée',
      shipment: closedShipment,
      ugc_dispute: disputed(decided('favor_face', { place: { reopened: false, apply_until: null } })),
    })
    await openPage([{ ...nameless, face: { ...(nameless.face as Json), display_name: '' } }])

    expect(cardText('mariam')).toContain('Un administrateur a donné raison à la Face. La place de la Face est libérée.')
    wrapper.unmount()

    const toCheck = candidature('mariam')
    await openPage([{ ...toCheck, face: { ...(toCheck.face as Json), display_name: '' } }])
    await contestButton('mariam').trigger('click')
    await flushPromises()
    const form = read(wrapper.get('[data-testid="ugc-contest-dialog"]').text())
    expect(form).toContain("Seul l'administrateur lit ce message ; la Face verra le motif.")
    expect(form).toContain('La Face peut continuer à livrer ses vidéos.')
  })
})

/** Remplit et envoie la contestation ouverte. */
async function sendContest(message = MESSAGE): Promise<void> {
  await wrapper.get('[data-testid="ugc-contest-dialog"] input[value="different_product"]').setValue()
  await wrapper.get('[data-testid="ugc-contest-dialog"] textarea').setValue(message)
  await wrapper.get('[data-testid="ugc-contest-submit"]').trigger('click')
  await flushPromises()
}
async function withdrawFrom(id: string): Promise<void> {
  await detailToggle(id).trigger('click')
  await detail(id).get('[data-testid="ugc-withdraw-btn"]').trigger('click')
  await wrapper
    .get('[data-testid="ugc-withdraw-dialog"]')
    .findAll('button')
    .find((button) => button.text() === 'Retirer définitivement')!
    .trigger('click')
  await flushPromises()
}

describe('deux Faces sur la même mission', () => {
  it('contester l’une met à jour sa carte, sans rien changer à l’autre ni recharger la liste', async () => {
    await openPage([candidature('mariam'), candidature('aicha')])
    const before = cardText('aicha')
    const requests = http.get.mock.calls.length
    http.post.mockResolvedValue({ data: { data: disputed(dispute()), message: 'Votre contestation est envoyée.' } })

    await contestButton('mariam').trigger('click')
    expect(read(wrapper.get('[data-testid="ugc-contest-dialog"]').text())).toContain('Coffret karité · Mariam Koné')
    await sendContest()

    expect(http.post).toHaveBeenCalledWith('/producer/candidatures/mariam/disputes', {
      reason: 'different_product',
      message: MESSAGE,
    })
    expect(wrapper.find('[data-testid="ugc-contest-dialog"]').exists()).toBe(false)
    expect(cardText('mariam')).toContain('Litige ouvert : un administrateur va trancher.')
    expect(document.activeElement).toBe(detailToggle('mariam').element)
    expect(toast.success).toHaveBeenCalledWith('Votre contestation est envoyée.')

    expect(cardText('aicha')).toBe(before)
    expect(contestButton('aicha').exists()).toBe(true)
    expect(http.get.mock.calls.length).toBe(requests)
    expect(router.currentRoute.value.fullPath).toBe('/producer/missions/mission-1?tab=candidatures')
  })

  it('le brouillon écrit pour une Face n’apparaît pas pour une autre, et reste si l’envoi échoue', async () => {
    await openPage([candidature('mariam'), candidature('aicha')])
    await contestButton('mariam').trigger('click')
    http.post.mockRejectedValue(new AxiosError('Network Error', 'ERR_NETWORK'))
    await sendContest('Ce n’est pas mon coffret.')
    const textarea = (): HTMLTextAreaElement =>
      wrapper.get('[data-testid="ugc-contest-dialog"] textarea').element as HTMLTextAreaElement
    expect(textarea().value).toBe('Ce n’est pas mon coffret.')
    expect(wrapper.get('[data-testid="ugc-contest-dialog"] [role="alert"]').text()).not.toBe('')

    await wrapper.get('[data-testid="ugc-contest-dialog"]').trigger('keydown', { key: 'Escape' })
    await contestButton('aicha').trigger('click')

    expect(textarea().value).toBe('')
    expect(wrapper.find('[data-testid="ugc-contest-dialog"] [role="alert"]').exists()).toBe(false)
    expect(read(wrapper.get('[data-testid="ugc-contest-dialog"]').text())).toContain('Aïcha Dossou')
  })

  it('retirer l’une garde l’autre litige ouvert, avec ses propres actions', async () => {
    await openPage([
      candidature('mariam', { ugc_dispute: disputed(dispute()) }),
      candidature('aicha', { ugc_dispute: disputed(dispute({ id: 'litige-2' })) }),
    ])
    http.post.mockResolvedValue({ data: { data: disputed(withdrawn), message: 'Votre contestation est retirée.' } })
    await withdrawFrom('mariam')

    expect(http.post).toHaveBeenCalledWith('/producer/disputes/litige-1/withdraw')
    expect(cardText('mariam')).toContain('Vous avez retiré votre contestation')
    expect(document.activeElement).toBe(detail('mariam').get('[data-testid="ugc-dispute-title"]').element)
    expect(cardText('aicha')).toContain('Litige ouvert : un administrateur va trancher.')
    await detailToggle('aicha').trigger('click')
    expect(detail('aicha').find('[data-testid="ugc-withdraw-btn"]').exists()).toBe(true)
  })

  it('un retrait en échec ne montre son erreur que sur la carte concernée', async () => {
    await openPage([
      candidature('mariam', { ugc_dispute: disputed(dispute()) }),
      candidature('aicha', { ugc_dispute: disputed(dispute({ id: 'litige-2' })) }),
    ])
    http.post.mockRejectedValue(new AxiosError('Network Error', 'ERR_NETWORK'))
    await withdrawFrom('mariam')
    expect(detail('mariam').find('[role="alert"]').exists()).toBe(true)

    await detailToggle('aicha').trigger('click')
    await detail('aicha').get('[data-testid="ugc-withdraw-btn"]').trigger('click')
    expect(detail('aicha').find('[role="alert"]').exists()).toBe(false)
  })
})

describe('litige changé entre-temps', () => {
  const decided = (): Json =>
    candidature('mariam', {
      status: 'cancelled',
      status_label: 'Annulée',
      shipment: closedShipment,
      ugc_dispute: disputed(
        resolved('favor_producer', {
          amounts: { refunded: 36000, already_refunded: 0, kept: 8000, paid: 44000 },
          place: { reopened: true, apply_until: '2026-12-20' },
        }),
      ),
    })

  it('la carte dit la raison et l’état réel, sous le même filtre et sans perdre la liste', async () => {
    server.perPage = 1
    await openPage([candidature('aicha'), candidature('mariam', { ugc_dispute: disputed(dispute()) })])
    await press('En cours')
    await press('2')
    expect(cardText('mariam')).toContain('Litige ouvert')
    http.post.mockImplementation(async () => {
      server.candidatures = [candidature('aicha'), decided()]
      server.mission = mission({ nombre_faces_voulu: 4 })
      throw refusal(409, {
        code: 'CONFLICT',
        message: 'Un administrateur a déjà tranché ce litige : votre contestation ne peut plus être retirée.',
        ugc_dispute: decided().ugc_dispute,
      })
    })
    const node = card('mariam').element

    await withdrawFrom('mariam')

    expect(toast.error).toHaveBeenCalledWith(
      'Un administrateur a déjà tranché ce litige : votre contestation ne peut plus être retirée.',
    )
    // La même carte, au même endroit, à l'état du serveur : elle ne suit plus le filtre, mais reste lisible.
    expect(card('mariam').element).toBe(node)
    expect(cardText('mariam')).toContain('Clos par litige')
    expect(cardText('mariam')).not.toContain('Confirmée')
    expect(cardText('mariam')).toContain('36 000 F CFA')
    // Le filtre et la page n'ont pas bougé ; les places de la mission sont relues.
    expect(button('2').classes()).toContain('bg-primary')
    expect(button('En cours').attributes('aria-pressed')).toBe('true')
    expect(wrapper.text()).toContain('sur 4')
  })

  it('une contestation refusée parce que le délai est passé relit la carte', async () => {
    await openPage([candidature('mariam')])
    await contestButton('mariam').trigger('click')
    http.post.mockImplementation(async () => {
      server.candidatures = [candidature('mariam', { ugc_dispute: { contest: blocked('window_expired'), disputes: [] } })]
      throw refusal(422, { code: 'INVALID_STATUS', message: 'Le délai de 72 h pour contester cette réception est passé.', blocked_reason: 'window_expired' })
    })
    await sendContest()

    expect(wrapper.find('[data-testid="ugc-contest-dialog"]').exists()).toBe(false)
    expect(toast.error).toHaveBeenCalledWith('Le délai de 72 h pour contester cette réception est passé.')
    expect(contestButton('mariam').exists()).toBe(false)
    expect(cardText('mariam')).toContain('Le délai pour contester la réception est terminé')
  })
})

describe('arrivée par le lien d’un litige', () => {
  const others = (count: number): Json[] =>
    Array.from({ length: count }, (_, i) => candidature(`autre-${i}`, { status: 'pending', status_label: 'En attente', shipment: undefined, ugc_dispute: undefined }))
  const LINK = '/producer/missions/mission-1?tab=candidatures#litige-ugc-mariam'
  const contested = (): Json => candidature('mariam', { ugc_dispute: disputed(dispute()) })

  it('ouvre le détail de LA bonne candidature et l’amène à l’écran', async () => {
    await openPage([candidature('aicha', { ugc_dispute: disputed(dispute({ id: 'litige-2' })) }), contested()], LINK)

    expect(detail('mariam').exists()).toBe(true)
    expect(detail('aicha').exists()).toBe(false)
    expect(scrolled).toEqual(['litige-ugc-mariam'])
  })

  it('une candidature de la page 3 est trouvée en une seule requête', async () => {
    await openPage([...others(31), contested()], LINK)

    expect(detail('mariam').exists()).toBe(true)
    expect(listCalls()).toEqual(['/producer/missions/mission-1/candidatures?candidature=mariam'])
    expect(button('3').classes()).toContain('bg-primary')
  })

  it('« Voir le litige » depuis l’onglet Livrables ouvre l’onglet Candidatures, malgré le filtre et la page', async () => {
    await openPage([...others(20), contested()])
    await press('En cours')
    await router.replace({ query: { tab: 'livrables' } })
    await flushPromises()
    scrolled.length = 0

    await router.push(LINK)
    await flushPromises()

    expect(wrapper.get('#mission-panel-candidatures').attributes('style') ?? '').not.toContain('none')
    expect(detail('mariam').exists()).toBe(true)
    expect(scrolled).toContain('litige-ugc-mariam')
    // « En cours » ne cachait pas la candidature : le filtre choisi est gardé.
    expect(button('En cours').attributes('aria-pressed')).toBe('true')
  })

  it('un filtre qui cache la candidature est levé', async () => {
    await openPage([...others(20), candidature('mariam', { status: 'cancelled', status_label: 'Annulée', shipment: closedShipment, ugc_dispute: disputed(resolved('favor_producer')) })])
    await press('En cours')

    await router.push(LINK)
    await flushPromises()

    expect(detail('mariam').exists()).toBe(true)
    expect(button('Tous').attributes('aria-pressed')).toBe('true')
  })

  it('le lien ne sert qu’une fois : masquer le détail puis agir ne le rouvre pas', async () => {
    await openPage([contested()], LINK)
    await detailToggle('mariam').trigger('click')
    scrolled.length = 0
    await press('En cours')

    expect(detail('mariam').exists()).toBe(false)
    expect(scrolled).toEqual([])
  })

  it.each(['#litige-ugc', '#litige-ugc-inconnue'])('%s, qui ne désigne aucune candidature, ouvre la liste', async (hash) => {
    await openPage([contested()], `/producer/missions/mission-1${hash}`)

    expect(card('mariam').exists()).toBe(true)
    expect(detail('mariam').exists()).toBe(false)
  })
})
