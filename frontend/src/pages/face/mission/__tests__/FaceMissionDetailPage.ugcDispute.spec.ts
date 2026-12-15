import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'

/**
 * Litige UGC sur la page mission entière de la Face (#273), API simulée au niveau HTTP : elle voit
 * la contestation, son motif et sa date limite, jamais le message du Producteur.
 */
type Json = Record<string, unknown>

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/services/apiClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/apiClient')>()),
  default: { ...http, put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
  getCsrfCookie: vi.fn(),
}))

import appRouter from '@/router'
import { useAuthStore } from '@/stores/auth'
import FaceMissionDetailPage from '../FaceMissionDetailPage.vue'

const mission = (overrides: Json = {}): Json => ({
  id: 'mission-1',
  titre: 'Unboxing du coffret karité',
  description: 'Montrez le coffret en situation.',
  date_tournage: null,
  profil_recherche: 'Créatrices lifestyle',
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
  nom_produit: 'Coffret karité',
  valeur_produit: 60000,
  nombre_videos: 2,
  montant_remuneration: 40000,
  is_accepting_candidatures: true,
  producer: { id: 'producer-1', display_name: 'Nala Cosmétiques', agency_name: 'Nala Cosmétiques', type: 'agency' },
  ...overrides,
})

const shipment = (overrides: Json = {}): Json => ({
  id: 'envoi-1',
  transporteur: 'Gozem',
  numero_suivi: 'GZ-48213',
  note_envoi: null,
  tunnel_status: 'received',
  tunnel_status_label: 'Produit reçu',
  shipped_at: '2026-12-08T08:30:00+00:00',
  recu_le: '2026-12-14T09:20:00+00:00',
  unboxing_deadline_at: '2026-12-21T09:20:00+00:00',
  avis_deadline_at: null,
  destinataire: { nom: 'Aïcha Dossou', ville: 'Cotonou', pays: 'Bénin' },
  reception_photos: [],
  created_at: '2026-12-08T08:30:00+00:00',
  ...overrides,
})

/** Vue de la Face : l'API n'envoie ni la clé `message`, ni l'argent, ni la place. */
const dispute = (overrides: Json = {}): Json => ({
  id: 'litige-1',
  type: 'reception_contested',
  type_label: 'Réception contestée',
  status: 'open',
  status_label: 'Litige ouvert',
  opened_by: 'producer',
  is_author: false,
  reason: 'different_product',
  reason_label: 'Le produit est différent de celui envoyé',
  opened_at: '2026-12-15T10:40:00+00:00',
  withdrawn_at: null,
  resolved_at: null,
  outcome: null,
  admin_note: null,
  amounts: null,
  place: null,
  ...overrides,
})
const resolved = (outcome: string): Json =>
  dispute({
    status: 'resolved',
    status_label: 'Litige tranché',
    outcome,
    admin_note: 'Le coffret envoyé est en bois.',
    resolved_at: '2026-12-16T09:00:00+00:00',
  })

const candidature = (disputes: Json[], overrides: Json = {}): Json => ({
  id: 'cand-1',
  mission_id: 'mission-1',
  face_id: 'face-1',
  status: 'confirmed',
  status_label: 'Confirmée',
  display_status: 'confirmed',
  display_status_label: 'Confirmée',
  message_motivation: null,
  conversation_id: 'conversation-1',
  montant_face_recoit: 36000,
  created_at: '2026-12-02T10:00:00+00:00',
  updated_at: '2026-12-02T10:00:00+00:00',
  shipment: shipment(),
  deliverables: [],
  ugc_dispute: { contest: null, disputes },
  ...overrides,
})
const closed: Json = {
  status: 'cancelled',
  status_label: 'Annulée',
  display_status: 'cancelled',
  display_status_label: 'Annulée',
  shipment: shipment({ tunnel_status: 'closed_by_dispute', tunnel_status_label: 'Clos par litige', unboxing_deadline_at: null }),
}

let wrapper: VueWrapper
let payload: Json
const scrolled: string[] = []

async function openPage(current: Json, options: { mission?: Json; hash?: string } = {}): Promise<void> {
  payload = { data: options.mission ?? mission(), candidature: current }
  const pinia = createPinia()
  setActivePinia(pinia)
  useAuthStore().user = { id: 1, email: 'f@test.bj', email_verified: true, userable_type: 'Face', userable: { sexe: 'femme' } } as never
  const routes = appRouter
    .getRoutes()
    .filter((route) => !route.redirect)
    .map((route) => ({ path: route.path, name: route.name, component: { template: '<div />' } }) as RouteRecordRaw)
  const router = createRouter({ history: createMemoryHistory(), routes })
  await router.push(`/face/missions/mission-1${options.hash ?? ''}`)
  wrapper = mount(FaceMissionDetailPage, {
    attachTo: document.body,
    global: { plugins: [pinia, router], stubs: { teleport: true } },
  })
  await flushPromises()
  await flushPromises()
}

const read = (text: string): string => text.replace(/\s+/g, ' ').trim()
const card = (): DOMWrapper<Element> => wrapper.get('[data-testid="ugc-dispute-card"]')
const cardText = (): string => read(card().text())

beforeEach(() => {
  http.get.mockReset().mockImplementation(async (url: string) => ({
    data: url.split('?')[0] === '/face/missions/mission-1'
      ? structuredClone(payload)
      : { data: [], meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 } },
  }))
  http.post.mockReset().mockResolvedValue({ data: { data: { id: 'video-1' } } })
  scrolled.length = 0
  Element.prototype.scrollIntoView = function (this: Element) {
    scrolled.push(this.id)
  }
})
afterEach(() => {
  wrapper?.unmount()
  delete (Element.prototype as Partial<Element>).scrollIntoView
})

describe('réception contestée', () => {
  it.each([
    ['mission payante', mission()],
    ['mission produit seul', mission({ type_compensation: 'product', montant_remuneration: null })],
  ])('%s : la Face voit la contestation, son motif et sa date limite, avant le brief', async (_, current) => {
    await openPage(candidature([dispute()]), { mission: current })

    expect(cardText()).toContain('Nala Cosmétiques conteste votre réception')
    expect(cardText()).toContain('Le produit est différent de celui envoyé')
    expect(cardText()).toContain('21 décembre 2026 à 10:20')
    expect(cardText()).toContain('Vos délais continuent.')
    expect(card().find('[data-testid="ugc-withdraw-btn"]').exists()).toBe(false)

    const html = wrapper.html()
    expect(html.indexOf('ugc-dispute-card')).toBeLessThan(html.indexOf('hub-details'))
    expect(wrapper.get('[data-testid="hub-pill"]').text()).toBe('Réception contestée')
  })

  it('la vidéo s’envoie depuis la carte du litige, sans second dépôt ni changement de délai', async () => {
    await openPage(candidature([dispute()]))

    expect(wrapper.findAll('[data-testid="ugc-upload-dropzone"]')).toHaveLength(1)
    expect(card().find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="hub-next-headline"]').text()).toBe('Envoyez votre vidéo')
    expect(read(wrapper.get('[data-testid="hub-actionbar"]').text())).toContain('Avant le 21 décembre à 10:20')

    const input = card().get('input[type="file"]').element as HTMLInputElement
    const opened = vi.spyOn(input, 'click')
    const action = wrapper.get('[data-testid="hub-action-mobile"]')
    expect(action.text()).toBe('Choisir une vidéo')
    await action.trigger('click')
    expect(opened).toHaveBeenCalledOnce()
  })

  it('vidéo déjà envoyée : la décision revient à l’administrateur', async () => {
    await openPage(candidature([dispute()], {
      shipment: shipment({ tunnel_status: 'unboxing_in_review', tunnel_status_label: 'Unboxing en validation' }),
    }))

    expect(wrapper.find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="hub-next-headline"]').text()).toBe('Décision en attente')
    expect(wrapper.get('[data-testid="hub-action-mobile"]').text()).toBe('Ouvrir le chat')
  })
})

describe('après le litige', () => {
  it('raison au Producteur : la candidature est close et la Face lit ce qu’elle ne recevra pas', async () => {
    await openPage(candidature([resolved('favor_producer')], closed))

    expect(cardText()).toContain('Un administrateur a donné raison à Nala Cosmétiques')
    expect(cardText()).toContain('Les 36 000 F CFA prévus ne vous seront pas versés.')
    expect(cardText()).toContain('Le coffret envoyé est en bois.')
    expect(wrapper.get('[data-testid="hub-pill"]').text()).toBe('Clos par litige')
    expect(wrapper.text()).not.toContain('Annulée')
    // Le deal est fini : annoncer un chat qui « s'ouvrira » serait faux.
    expect(wrapper.find('[data-testid="hub-chat-locked"]').exists()).toBe(false)
  })

  it('raison au Producteur, produit seul : aucune somme annoncée', async () => {
    await openPage(candidature([resolved('favor_producer')], { ...closed, montant_face_recoit: null }), {
      mission: mission({ type_compensation: 'product', montant_remuneration: null }),
    })

    expect(cardText()).toContain("Le deal est clos. Vous n'avez plus de vidéo à envoyer.")
    expect(cardText()).not.toContain('F CFA')
  })

  it.each([
    ['raison à la Face', resolved('favor_face'), 'Un administrateur vous a donné raison'],
    ['contestation retirée', dispute({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-15T11:00:00+00:00' }), 'Nala Cosmétiques a retiré sa contestation'],
  ])('%s : le suivi reprend sa place, avec son dépôt de vidéo', async (_, current, text) => {
    await openPage(candidature([current]))

    expect(cardText()).toContain(text)
    expect(card().find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="ugc-upload-dropzone"]')).toHaveLength(1)
    const html = wrapper.html()
    expect(html.indexOf('ugc-dispute-card')).toBeGreaterThan(html.indexOf('hub-details'))
    expect(wrapper.get('[data-testid="hub-pill"]').text()).toBe('Confirmée')
  })
})

describe('lien vers le litige', () => {
  it('amène la carte à l’écran une fois la mission chargée, une seule fois', async () => {
    await openPage(candidature([dispute()]), { hash: '#litige-ugc-cand-1' })
    expect(scrolled).toEqual(['litige-ugc-cand-1'])

    await wrapper.findComponent({ name: 'FaceMissionHub' }).vm.$emit('contested')
    await flushPromises()
    expect(scrolled).toHaveLength(1)
  })

  it('sans l’ancre, la page reste en haut', async () => {
    await openPage(candidature([dispute()]))
    expect(scrolled).toEqual([])
  })

  it('une candidature sans litige garde sa page', async () => {
    await openPage(candidature([], { ugc_dispute: undefined }))
    expect(wrapper.find('[data-testid="ugc-dispute-card"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="hub-next-headline"]').text()).toBe('Suivez votre livraison et vos vidéos')
  })
})
