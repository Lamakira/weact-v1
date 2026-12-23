import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, type Router, type RouteRecordRaw } from 'vue-router'

/**
 * Litiges d'une mission prestation sur la page du Producteur (#340, maquette R4), API simulée au niveau HTTP :
 * il signale une fausse confirmation de passage, ou lit la prestation non assurée signalée par une Face.
 * Période du 5 au 28 décembre 2026.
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

const MESSAGE = 'Aucun rendez-vous à son nom.'

const mission = (overrides: Json = {}): Json => ({
  id: 'mission-1',
  titre: 'Soin visage offert',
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
  nom_produit: 'Soin visage éclat 60 min',
  ugc_nature: 'prestation',
  prestation_location: 'on_site',
  prestation_location_label: 'Sur place',
  validity_starts_on: '2026-12-05',
  validity_ends_on: '2026-12-28',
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
  transporteur: null,
  numero_suivi: null,
  note_envoi: null,
  tunnel_status: 'received',
  tunnel_status_label: 'Passage confirmé',
  shipped_at: null,
  recu_le: '2026-12-15T13:00:00+00:00',
  unboxing_deadline_at: '2026-12-22T13:00:00+00:00',
  avis_deadline_at: null,
  destinataire: null,
  reception_photos: [{ id: 'r1', position: 1, photo_url: '/r1.jpg', grid_url: '/r1.jpg', large_url: '/r1.jpg' }],
  created_at: '2026-12-08T08:30:00+00:00',
  ...overrides,
})
const dispute = (overrides: Json = {}): Json => ({
  id: 'litige-1',
  type: 'false_visit_confirmation',
  type_label: 'Fausse confirmation de passage',
  status: 'open',
  status_label: 'Litige ouvert',
  opened_by: 'producer',
  is_author: true,
  reason: 'face_did_not_come',
  reason_label: 'La Face n’est pas venue',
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
const resolved = (outcome: string, overrides: Json = {}): Json =>
  dispute({
    status: 'resolved',
    status_label: 'Litige tranché',
    outcome,
    admin_note: 'Aucune trace de passage.',
    resolved_at: '2026-12-16T09:00:00+00:00',
    ...overrides,
  })

const DEADLINE = '2026-12-18T13:00:00+00:00'
const allowed: Json = { allowed: true, deadline_at: DEADLINE, blocked_reason: null }
const blocked = (reason: string): Json => ({ allowed: false, deadline_at: DEADLINE, blocked_reason: reason })
const rights = (falseVisit: Json, ...disputes: Json[]): Json => ({
  contest: { allowed: false, deadline_at: null, blocked_reason: 'no_product' }, report: null, damage: null,
  false_visit: falseVisit, not_provided: null, disputes,
})
const reported = (...disputes: Json[]): Json => rights(blocked('already_used'), ...disputes)
const awaiting = shipment({
  tunnel_status: 'awaiting_visit', tunnel_status_label: 'En attente de passage', recu_le: null, unboxing_deadline_at: null, reception_photos: [],
})
const notProvided = (overrides: Json = {}): Json => dispute({
  type: 'prestation_not_provided', type_label: 'Prestation non assurée', opened_by: 'face', is_author: false,
  reason: 'producer_unreachable', reason_label: 'Le Producteur ne répond plus pour fixer un créneau', message: undefined, ...overrides,
})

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
    place: { accepted_at: '2026-12-02T12:00:00+00:00', confirmed_at: '2026-12-03T09:00:00+00:00', renounce_until: null, visit_until: '2026-12-28', closed: null },
    ugc_dispute: rights(allowed),
    deliverables: [],
    ...overrides,
  }
}

/** Mission et candidatures telles que le serveur les tient : filtre, pages et page d'une candidature. */
const server = { mission: mission(), candidatures: [] as Json[], perPage: 15 }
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
const detailToggle = (id: string): DOMWrapper<Element> => card(id).find('[data-testid="candidature-dispute-toggle"]')
const detail = (id: string): DOMWrapper<Element> => card(id).find('[data-testid="ugc-dispute-card"]')

const signal = (id: string): DOMWrapper<Element> => card(id).find('[data-testid="ugc-false-visit-btn"]')
const FOREIGN = /produit|colis|booking|unboxing/i

beforeEach(() => {
  server.mission = mission()
  server.perPage = 15
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-12-16T09:00:00Z'))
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
  vi.useRealTimers()
  delete (Element.prototype as Partial<Element>).scrollIntoView
})

describe('signaler une fausse confirmation de passage (R4)', () => {
  it('le formulaire porte sur une seule Face, puis sa carte montre le litige', async () => {
    http.post.mockResolvedValue({ data: { data: reported(dispute()), message: 'Votre signalement est envoyé.' } })
    await openPage([candidature('mariam'), candidature('aicha')])

    // Le passage reste replié : l'action et sa date limite sont là sans l'ouvrir.
    expect(card('aicha').find('[data-testid="ugc-visit-confirmed-card"]').exists()).toBe(false)
    expect(cardText('aicha')).toContain('ou les photos du passage ne viennent pas de chez vous ? Vous pouvez le signaler jusqu’au')
    await signal('aicha').trigger('click')
    await flushPromises()

    const form = wrapper.get('[data-testid="ugc-false-visit-dialog"]')
    const text = read(form.text())
    expect(text).toContain('Signaler une fausse confirmation')
    expect(text).toContain('Soin visage éclat 60 min · Aïcha Dossou')
    expect(text).toContain('Aïcha n’est pas venue')
    expect(text).toContain('Aïcha peut continuer à livrer ses vidéos. Ses délais ne changent pas.')
    expect(text).toContain('Vous ne pouvez faire ce signalement qu’une seule fois pour cette place.')

    await form.get('[data-testid="ugc-dispute-form-reason-face_did_not_come"]').setValue(true)
    await form.get('[data-testid="ugc-dispute-form-message"]').setValue(MESSAGE)
    await form.get('[data-testid="ugc-false-visit-submit"]').trigger('click')
    await flushPromises()

    expect(http.post).toHaveBeenCalledExactlyOnceWith('/producer/candidatures/aicha/disputes/false-visit', {
      reason: 'face_did_not_come', message: MESSAGE,
    })
    expect(toast.success).toHaveBeenCalledExactlyOnceWith('Votre signalement est envoyé.')
    expect(wrapper.find('[data-testid="ugc-false-visit-dialog"]').exists()).toBe(false)
    expect(cardText('aicha')).toContain('Litige ouvert : un administrateur va trancher.')
    expect(signal('aicha').exists()).toBe(false)
    expect(signal('mariam').exists()).toBe(true)
    expect(document.activeElement).toBe(detailToggle('aicha').element)
  })

  it('échec de l’envoi : la fenêtre et la saisie restent, sans passer à une autre Face', async () => {
    http.post.mockRejectedValue(new Error('réseau'))
    const dialog = (): DOMWrapper<Element> => wrapper.get('[data-testid="ugc-false-visit-dialog"]')
    await openPage([candidature('mariam'), candidature('aicha')])
    await signal('aicha').trigger('click')
    await flushPromises()
    await dialog().get('[data-testid="ugc-dispute-form-reason-other"]').setValue(true)
    await dialog().get('[data-testid="ugc-dispute-form-message"]').setValue(MESSAGE)
    await dialog().get('[data-testid="ugc-false-visit-submit"]').trigger('click')
    await flushPromises()

    expect(dialog().get('[role="alert"]').text()).toBe('Une erreur est survenue. Veuillez réessayer.')
    expect((dialog().get('[data-testid="ugc-dispute-form-message"]').element as HTMLTextAreaElement).value).toBe(MESSAGE)

    await dialog().get('[data-testid="ugc-dispute-form-cancel"]').trigger('click')
    await signal('mariam').trigger('click')
    await flushPromises()
    expect(read(dialog().text())).toContain('Mariam Koné')
    expect(dialog().find('[role="alert"]').exists()).toBe(false)
  })

  it('passé 72 h : plus de bouton', async () => {
    await openPage([candidature('mariam', { ugc_dispute: rights(blocked('window_expired')) })])

    expect(signal('mariam').exists()).toBe(false)
    expect(card('mariam').text()).not.toMatch(FOREIGN)
  })
})

describe('litige d’une place, lu par le Producteur', () => {
  const statement = async (id: string): Promise<string> => {
    await detailToggle(id).trigger('click')
    return read(detail(id).get('[data-testid="ugc-dispute-text"]').text())
  }
  const closed = (step: Json, ...disputes: Json[]): Json => candidature('aicha', {
    status: 'cancelled', status_label: 'Annulée', ugc_dispute: reported(...disputes),
    place: { accepted_at: '2026-12-02T12:00:00+00:00', confirmed_at: null, renounce_until: null, visit_until: '2026-12-28', closed: { kind: 'dispute', text: 'Fermée après un litige le 16 décembre', reopening: null, is_open: true } },
    shipment: { ...step, tunnel_status: 'closed_by_dispute', tunnel_status_label: 'Clos par litige', unboxing_deadline_at: null },
  })
  const place = { reopened: true, apply_until: '2026-12-21T22:59:59+00:00' }

  it('prestation non assurée signalée : dite sur la carte, sans le message de la Face', async () => {
    await openPage([candidature('aicha', { shipment: awaiting, ugc_dispute: reported(notProvided()) })])

    expect(cardText('aicha')).toContain('Prestation non assurée : un administrateur va trancher.')
    expect(await statement('aicha')).toContain('Le Producteur ne répond plus pour fixer un créneau')
    expect(read(detail('aicha').text())).toContain('Aïcha signale une prestation non assurée')
    expect(card('aicha').text()).not.toMatch(FOREIGN)
  })

  it.each([
    ['payante, fausse confirmation', { refunded: 44000, already_refunded: 0, kept: 0, paid: 44000 }, 'false_visit',
      '44 000 F CFA ont été crédités sur votre portefeuille'],
    ['prestation seule, fausse confirmation', { refunded: 0, already_refunded: 0, kept: null, paid: null }, 'false_visit',
      "La commission de publication vous sera rendue si aucune Face n'est venue sur cette mission."],
    ['payante, non assurée', { refunded: 36000, already_refunded: 0, kept: 8000, paid: 44000 }, 'not_provided',
      'WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.'],
    ['prestation seule, non assurée', { refunded: 0, already_refunded: 0, kept: null, paid: null }, 'not_provided',
      "WeAct garde la commission de publication : la prestation n'a pas été assurée."],
  ])('place close, %s : ce qui est rendu et gardé', async (_name, amounts, kind, expected) => {
    const decided = kind === 'false_visit'
      ? resolved('favor_producer', { amounts, place })
      : notProvided({ status: 'resolved', status_label: 'Litige tranché', outcome: 'favor_face', resolved_at: '2026-12-16T09:00:00+00:00', amounts, place })
    await openPage([closed(kind === 'false_visit' ? shipment() : awaiting, decided)])

    expect(card('aicha').findAll('[data-testid="status-pill"]').map((pill) => pill.text())).toEqual(['Clos par litige'])
    const text = await statement('aicha')
    expect(text).toContain(expected)
    expect(text).toContain('est rouverte')
    expect(text).not.toContain('couvre toutes les places')
    expect(card('aicha').text()).not.toMatch(FOREIGN)
  })

  it('délai de la Face dépassé : le Producteur lit le délai, jamais une suspension', async () => {
    const lost = resolved('favor_face')
    await openPage([candidature('aicha', {
      shipment: shipment({ tunnel_status: 'overdue', tunnel_status_label: 'Délai dépassé' }), ugc_dispute: reported(lost),
    })])

    expect(await statement('aicha')).toBe('Le passage reste confirmé. Le délai pour envoyer la vidéo est dépassé.')
    expect(card('aicha').text()).not.toMatch(/suspen/i)
  })

  it('le Producteur a raison après la période : le deal ne continue pas', async () => {
    vi.setSystemTime(new Date('2026-12-29T09:00:00Z'))
    const decided = notProvided({ status: 'resolved', status_label: 'Litige tranché', outcome: 'favor_producer', resolved_at: '2026-12-29T08:00:00+00:00' })
    await openPage([candidature('aicha', { shipment: awaiting, ugc_dispute: reported(decided) })])

    expect(await statement('aicha')).toBe("Aucun passage n'est enregistré et la période de validité est terminée.")
  })
})
