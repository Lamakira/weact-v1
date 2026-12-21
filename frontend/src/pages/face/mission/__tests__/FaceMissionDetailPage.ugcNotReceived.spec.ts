import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { AxiosError, AxiosHeaders } from 'axios'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'

/**
 * Produit non reçu sur la page mission entière de la Face (#274), API simulée au niveau HTTP : du
 * signalement à la décision. Le droit et sa date viennent de `ugc_dispute.report`.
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
import FaceMissionDetailPage from '../FaceMissionDetailPage.vue'

const MESSAGE = "Le livreur ne m'a jamais appelé."
const NOTE = "Le transporteur confirme que le colis n'a pas été remis."
const AVAILABLE_AT = '2026-12-11T14:10:00+00:00'

const mission = (overrides: Json = {}): Json => ({
  id: 'mission-1',
  titre: 'Unboxing du sac cabas',
  description: 'Montrez le sac en situation.',
  date_tournage: null,
  budget: 0,
  date_limite_candidature: '2026-12-20T00:00:00+00:00',
  nombre_faces_voulu: 2,
  type_mission: 'ugc',
  type_mission_label: 'UGC',
  genre_voulu: 'tous',
  genre_voulu_label: 'Homme et Femme',
  lieu: 'Cotonou',
  duree: 'Livrables vidéo',
  status: 'published',
  status_label: 'Publiée',
  type_compensation: 'hybrid',
  nom_produit: 'Sac cabas en wax',
  valeur_produit: 60000,
  nombre_videos: 2,
  montant_remuneration: 30000,
  is_accepting_candidatures: true,
  producer: { id: 'producer-1', display_name: 'Maison Tissée', agency_name: 'Maison Tissée', type: 'agency' },
  ...overrides,
})

const shipment = (overrides: Json = {}): Json => ({
  id: 'envoi-1',
  transporteur: 'Gozem',
  numero_suivi: 'GZ-47702',
  note_envoi: null,
  tunnel_status: 'shipped',
  tunnel_status_label: 'Produit expédié',
  shipped_at: '2026-12-04T14:10:00+00:00',
  recu_le: null,
  unboxing_deadline_at: null,
  avis_deadline_at: null,
  destinataire: { nom: 'Kossi Adjovi', ville: 'Cotonou', pays: 'Bénin' },
  reception_photos: [],
  created_at: '2026-12-04T14:10:00+00:00',
  ...overrides,
})
const received = (overrides: Json = {}): Json =>
  shipment({
    tunnel_status: 'received',
    tunnel_status_label: 'Produit reçu',
    recu_le: '2026-12-17T08:00:00+00:00',
    unboxing_deadline_at: '2026-12-24T08:00:00+00:00',
    ...overrides,
  })

const report = (overrides: Json = {}): Json => ({
  id: 'litige-1',
  type: 'product_not_received',
  type_label: 'Produit non reçu',
  status: 'open',
  status_label: 'Litige ouvert',
  opened_by: 'face',
  is_author: true,
  reason: null,
  reason_label: 'Produit non reçu',
  message: MESSAGE,
  opened_at: '2026-12-12T07:40:00+00:00',
  withdrawn_at: null,
  resolved_at: null,
  outcome: null,
  admin_note: null,
  amounts: null,
  place: null,
  ...overrides,
})
const resolved = (outcome: string): Json =>
  report({ status: 'resolved', status_label: 'Litige tranché', outcome, admin_note: NOTE, resolved_at: '2026-12-17T08:00:00+00:00' })

const right = (allowed: boolean, reason: string | null = null, availableAt: string | null = AVAILABLE_AT): Json => ({
  allowed,
  available_at: availableAt,
  blocked_reason: reason,
})
const context = (disputes: Json[], current: Json = right(false, 'already_used')): Json => ({
  contest: null,
  report: current,
  disputes,
  is_suspended: false,
})

const candidature = (ugcDispute: Json, overrides: Json = {}): Json => ({
  id: 'cand-1',
  mission_id: 'mission-1',
  face_id: 'face-1',
  status: 'confirmed',
  status_label: 'Confirmée',
  display_status: 'confirmed',
  display_status_label: 'Confirmée',
  message_motivation: null,
  conversation_id: 'conversation-1',
  montant_face_recoit: 27000,
  created_at: '2026-12-02T10:00:00+00:00',
  updated_at: '2026-12-02T10:00:00+00:00',
  shipment: shipment(),
  deliverables: [],
  ugc_dispute: ugcDispute,
  ...overrides,
})
const closedCandidature = (ugcDispute: Json): Json =>
  candidature(ugcDispute, {
    status: 'cancelled',
    status_label: 'Annulée',
    display_status: 'cancelled',
    display_status_label: 'Annulée',
    shipment: shipment({ tunnel_status: 'closed_by_dispute', tunnel_status_label: 'Clos par litige' }),
  })

function refusal(status: number, error: Json): AxiosError {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('refus', 'ERR_BAD_REQUEST', config, {}, { status, statusText: '', headers: {}, config, data: { error } })
}

let wrapper: VueWrapper
/** Ce que le serveur répond au prochain chargement de la mission. */
let server: Json
const serverNowHas = (current: Json, currentMission: Json = mission()): void => {
  server = { data: currentMission, candidature: current }
}

async function openPage(current: Json, currentMission: Json = mission()): Promise<void> {
  serverNowHas(current, currentMission)
  const pinia = createPinia()
  setActivePinia(pinia)
  useAuthStore().user = { id: 1, email: 'f@test.bj', email_verified: true, userable_type: 'Face', userable: { sexe: 'homme' } } as never
  const routes = appRouter
    .getRoutes()
    .filter((route) => !route.redirect)
    .map((route) => ({ path: route.path, name: route.name, component: { template: '<div />' } }) as RouteRecordRaw)
  const router = createRouter({ history: createMemoryHistory(), routes })
  await router.push('/face/missions/mission-1')
  wrapper = mount(FaceMissionDetailPage, {
    attachTo: document.body,
    global: { plugins: [pinia, router], stubs: { teleport: true } },
  })
  await flushPromises()
  await flushPromises()
}

const read = (text: string | null | undefined): string => (text ?? '').replace(/\s+/g, ' ').trim()
const card = (): DOMWrapper<Element> => wrapper.get('[data-testid="ugc-dispute-card"]')
const tracking = (): DOMWrapper<Element> => wrapper.get('[data-testid="ugc-face-tracking-card"]')
const hub = (part: string): string => read(wrapper.get(`[data-testid="hub-${part}"]`).text())
const dialog = (): DOMWrapper<Element> => wrapper.find('[role="dialog"]')
const buttons = (name: string, root: DOMWrapper<Element> | VueWrapper = wrapper): DOMWrapper<Element>[] =>
  root.findAll('button').filter((button) => read(button.text()) === name)

async function press(name: string, root: DOMWrapper<Element> | VueWrapper = wrapper): Promise<void> {
  const [button] = buttons(name, root)
  if (!button) throw new Error(`Bouton introuvable : ${name}`)
  ;(button.element as HTMLButtonElement).focus()
  await button.trigger('click')
  await flushPromises()
}

async function sendReport(): Promise<void> {
  await press('Signaler un produit non reçu')
  await dialog().get('textarea').setValue(MESSAGE)
  await press('Envoyer le signalement')
}

async function confirmReception(): Promise<void> {
  await press('Produit reçu')
  wrapper
    .findComponent({ name: 'ProductPhotosUpload' })
    .vm.$emit('update:modelValue', [new File(['x'], 'colis.jpg', { type: 'image/jpeg' })])
  await flushPromises()
  await press("Oui, j'ai reçu le produit")
}

beforeEach(() => {
  http.get.mockReset().mockImplementation(async (url: string) => ({
    data: url.split('?')[0] === '/face/missions/mission-1'
      ? structuredClone(server)
      : { data: [], meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 } },
  }))
  http.post.mockReset()
  Object.values(toast).forEach((fn) => fn.mockReset())
})
afterEach(() => wrapper?.unmount())

describe('colis en route', () => {
  // jsdom ne rend pas les styles : le bouton plein se reconnaît à sa classe de fond.
  it.each([
    // La barre du téléphone porte « Produit reçu » tant que rien n'est signalé.
    ['sans litige', context([], right(true)), ['hub-action-desktop']],
    ['produit non reçu signalé', context([report()]), ['hub-action-desktop', 'hub-action-mobile']],
  ])('colis en route, %s : « Produit reçu » est plein, « Ouvrir le chat » en contour', async (_, ugcDispute, chats) => {
    await openPage(candidature(ugcDispute))

    for (const id of chats) {
      const chat = wrapper.get(`[data-testid="${id}"]`)
      expect(chat.text()).toContain('Ouvrir le chat')
      expect(chat.classes()).not.toContain('bg-primary')
    }
    expect(buttons('Produit reçu')[0]!.classes()).toContain('bg-weact-600')
  })

  it('téléphone : le bouton de la barre ouvre la confirmation de réception, le chat garde son lien', async () => {
    await openPage(candidature(context([], right(true))))

    expect(wrapper.find('[data-testid="hub-chat-link"]').exists()).toBe(true)
    const action = wrapper.get('[data-testid="hub-action-mobile"]')
    expect(action.text()).toBe('Produit reçu')
    await action.trigger('click')
    await flushPromises()
    expect(wrapper.findComponent({ name: 'ProductPhotosUpload' }).exists()).toBe(true)
  })

  it('droit ouvert : « Produit reçu » puis le signalement, avant le brief', async () => {
    await openPage(candidature(context([], right(true))))

    expect(tracking().findAll('button').map((button) => read(button.text()))).toEqual([
      'Produit reçu',
      'Signaler un produit non reçu',
    ])
    const html = wrapper.html()
    expect(html.indexOf('ugc-face-tracking-card')).toBeLessThan(html.indexOf('hub-details'))
    expect(hub('next-headline')).toBe('Confirmez la réception du produit')
    expect(hub('next')).toContain("Le colis est parti le 4 décembre 2026. S'il n'est pas arrivé, signalez-le.")
    expect(hub('who')).toBe('C’est à vous d’agir')
  })

  it('trop tôt : la date de l’API remplace le bouton', async () => {
    await openPage(candidature(context([], right(false, 'too_early', '2026-12-17T14:10:00+00:00'))))

    expect(buttons('Signaler un produit non reçu')).toHaveLength(0)
    expect(read(tracking().text())).toContain('Vous pourrez le signaler à partir du 17 décembre 2026 à 15:10.')
    expect(hub('next')).not.toContain('signalez-le')
  })

  it('sans droit dans la réponse : ni bouton ni date', async () => {
    await openPage(candidature({ contest: null, disputes: [] }))

    expect(buttons('Signaler un produit non reçu')).toHaveLength(0)
    expect(wrapper.text()).not.toContain('Vous pourrez le signaler')
    expect(buttons('Produit reçu', tracking())).toHaveLength(1)
  })
})

describe('signaler', () => {
  it('rappelle l’envoi, envoie le message de cette candidature et affiche le litige', async () => {
    await openPage(candidature(context([], right(true))))
    await press('Signaler un produit non reçu')
    const form = read(dialog().text())
    expect(form).toContain('Sac cabas en wax · Maison Tissée')
    expect(form).toContain('GZ-47702')
    expect(form).toContain('Un administrateur vérifie avec vous et Maison Tissée, puis tranche.')

    http.post.mockResolvedValue({ data: { data: context([report()]), message: 'Votre signalement est envoyé.' } })
    await dialog().get('textarea').setValue(MESSAGE)
    await press('Envoyer le signalement')

    expect(http.post).toHaveBeenCalledExactlyOnceWith('/face/candidatures/cand-1/disputes', { message: MESSAGE })
    expect(toast.success).toHaveBeenCalledWith('Votre signalement est envoyé.')
    expect(dialog().exists()).toBe(false)
    expect(read(card().text())).toContain('Un administrateur examine votre signalement')
    expect(card().element.contains(document.activeElement)).toBe(true)
  })

  it('panne : la saisie reste dans la fenêtre', async () => {
    await openPage(candidature(context([], right(true))))
    http.post.mockRejectedValue(new AxiosError('Network Error', 'ERR_NETWORK'))
    await sendReport()

    expect(read(dialog().get('[role="alert"]').text())).toContain('Vérifiez votre connexion')
    expect(dialog().get('textarea').element.value).toBe(MESSAGE)
  })

  it('signalement devenu impossible : la raison du serveur et le deal rechargé', async () => {
    await openPage(candidature(context([], right(true))))
    http.post.mockRejectedValue(refusal(422, { code: 'INVALID_STATUS', message: 'La réception est déjà confirmée.' }))
    serverNowHas(candidature(context([], right(false, 'already_received')), { shipment: received() }))
    await sendReport()

    expect(toast.error).toHaveBeenCalledWith('La réception est déjà confirmée.')
    expect(dialog().exists()).toBe(false)
    expect(read(tracking().text())).toContain('Produit reçu')
    expect(buttons('Signaler un produit non reçu')).toHaveLength(0)
  })
})

describe('signalement ouvert', () => {
  it('le litige passe en tête, garde « Produit reçu » et l’administrateur doit agir', async () => {
    await openPage(candidature(context([report()])))

    expect(hub('pill')).toBe('Produit non reçu signalé')
    expect(hub('next-headline')).toBe('Décision en attente')
    expect(hub('who')).toBe('C’est à l’administrateur d’agir')
    expect(read(card().text())).toContain(MESSAGE)
    expect(read(card().text())).toContain('Confirmez la réception : le litige se fermera')
    expect(buttons('Produit reçu')).toHaveLength(1)
    expect(buttons('Produit reçu', card())).toHaveLength(1)
    const html = wrapper.html()
    expect(html.indexOf('ugc-dispute-card')).toBeLessThan(html.indexOf('hub-details'))
  })

  it('confirmer la réception ferme le litige et demande la vidéo', async () => {
    await openPage(candidature(context([report()])))
    await press('Produit reçu')
    expect(read(dialog().text())).toContain('Joignez 1 à 2 photos du produit reçu, puis confirmez : le litige se fermera. Cette action est définitive.')
    expect(read(dialog().text())).not.toContain('Vous aurez ensuite')
    expect(buttons("Oui, j'ai reçu le produit")[0]!.attributes('disabled')).toBeDefined()
    await press('Pas encore')

    http.post.mockResolvedValue({ data: { data: received() } })
    serverNowHas(
      candidature(context([report({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-17T08:00:00+00:00' })]), {
        shipment: received(),
      }),
    )
    await confirmReception()

    expect(http.post.mock.calls[0]![0]).toBe('/face/shipments/envoi-1/confirm-receipt')
    expect(toast.success).toHaveBeenCalledWith('Réception confirmée. Le litige est fermé.')
    expect(read(card().text())).toContain('Vous avez confirmé la réception du produit')
    expect(hub('pill')).toBe('Confirmée')
    expect(hub('next')).not.toContain('Confirmez la réception')
    expect(tracking().find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(true)
    expect(tracking().element.contains(document.activeElement)).toBe(true)
  })

  it('l’administrateur a tranché entre-temps : message du serveur et deal rechargé', async () => {
    await openPage(candidature(context([report()])))
    http.post.mockRejectedValue(refusal(422, { code: 'INVALID_STATUS', message: 'Ce deal est clos par un litige.' }))
    serverNowHas(closedCandidature(context([resolved('favor_face')])))
    await confirmReception()

    expect(toast.error).toHaveBeenCalledWith('Ce deal est clos par un litige.')
    expect(hub('pill')).toBe('Clos par litige')
    expect(card().element.contains(document.activeElement)).toBe(true)
  })
})

describe('décision', () => {
  it('raison à la Face : le deal est clos, sans vidéo à envoyer ni argent du Producteur', async () => {
    await openPage(closedCandidature(context([resolved('favor_face')])))

    const text = read(card().text())
    expect(text).toContain('Un administrateur vous a donné raison')
    expect(text).toContain("Le deal est clos. Vous n'avez pas de vidéo à envoyer et votre compte n'est pas suspendu.")
    expect(text).toContain(NOTE)
    expect(text).not.toContain('F CFA')
    expect(wrapper.text()).not.toContain('Annulée')
  })

  it('raison à la Face, compte suspendu par un autre deal : rien n’est affirmé sur la suspension', async () => {
    await openPage(closedCandidature({ ...context([resolved('favor_face')]), is_suspended: true }))

    const text = read(card().text())
    expect(text).toContain("Le deal est clos. Vous n'avez pas de vidéo à envoyer.")
    expect(text).not.toContain('suspendu')
  })

  it('raison au Producteur : la date limite et le choix de la vidéo, en tête', async () => {
    await openPage(candidature(context([resolved('favor_producer')]), { shipment: received() }))

    const text = read(card().text())
    expect(text).toContain('Un administrateur a enregistré la réception')
    expect(text).toContain('Envoyez votre vidéo Unboxing avant le 24 décembre 2026 à 09:00.')
    expect(hub('next-headline')).toBe('Envoyez votre vidéo Unboxing')
    expect(hub('actionbar')).toContain('Avant le 24 décembre à 09:00')
    const html = wrapper.html()
    expect(html.indexOf('ugc-dispute-card')).toBeLessThan(html.indexOf('hub-details'))

    expect(wrapper.findAll('[data-testid="ugc-upload-dropzone"]')).toHaveLength(1)
    const opened = vi.spyOn(wrapper.get<HTMLInputElement>('[data-testid="ugc-upload-input"]').element, 'click')
    opened.mockImplementation(() => {})
    await press('Choisir une vidéo', card())
    await wrapper.get('[data-testid="hub-action-mobile"]').trigger('click')
    expect(opened).toHaveBeenCalledTimes(2)
  })

  it('vidéo déjà envoyée : la date passée n’est plus demandée', async () => {
    await openPage(
      candidature(context([resolved('favor_producer')]), {
        shipment: received({ tunnel_status: 'unboxing_in_review', tunnel_status_label: 'Unboxing en validation' }),
      }),
    )

    expect(read(card().text())).toContain('La réception est enregistrée au 17 décembre 2026.')
    expect(read(card().text())).not.toContain('Envoyez votre vidéo')
    expect(buttons('Choisir une vidéo')).toHaveLength(0)
  })
})

it('Producteur sans nom : il est appelé par son rôle', async () => {
  const nameless = mission({ producer: { id: 'producer-1', display_name: '', agency_name: '', first_name: '', last_name: '', type: 'agency' } })
  const contested = report({ type: 'reception_contested', type_label: 'Réception contestée', opened_by: 'producer', is_author: false, message: undefined })
  await openPage(candidature(context([contested]), { shipment: received() }), nameless)
  expect(read(card().text())).toContain('Le Producteur conteste votre réception')
  wrapper.unmount()

  await openPage(
    closedCandidature(context([{ ...contested, status: 'resolved', status_label: 'Litige tranché', outcome: 'favor_producer', admin_note: NOTE, resolved_at: '2026-12-17T08:00:00+00:00' }])),
    nameless,
  )
  expect(read(card().text())).toContain('Un administrateur a donné raison au Producteur')
})
