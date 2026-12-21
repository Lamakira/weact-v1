import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { AxiosError } from 'axios'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'

/**
 * Question de valeur à la réception d'une place de mission (#317, maquette F3), API simulée au
 * niveau HTTP : posée quand la mission est du nouveau régime, obligatoire, envoyée avec les photos.
 * Harnais repris de FaceMissionDetailPage.ugcNotReceived.spec.ts.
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
const buttons = (name: string, root: DOMWrapper<Element> | VueWrapper = wrapper): DOMWrapper<Element>[] =>
  root.findAll('button').filter((button) => read(button.text()) === name)

async function press(name: string, root: DOMWrapper<Element> | VueWrapper = wrapper): Promise<void> {
  const [button] = buttons(name, root)
  if (!button) throw new Error(`Bouton introuvable : ${name}`)
  ;(button.element as HTMLButtonElement).focus()
  await button.trigger('click')
  await flushPromises()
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

describe('question de valeur à la réception', () => {
  it('mission du nouveau régime : la question est posée et sa réponse envoyée', async () => {
    await openPage(candidature(context([], right(true))), mission({ price_proof_required: true }))
    await press('Produit reçu')
    wrapper
      .findComponent({ name: 'ProductPhotosUpload' })
      .vm.$emit('update:modelValue', [new File(['x'], 'colis.jpg', { type: 'image/jpeg' })])
    await flushPromises()

    const question = wrapper.get('[data-testid="ugc-value-question"]')
    expect(read(question.text())).toContain('Maison Tissée annonce 60 000 F CFA. Maison Tissée ne voit pas qui a répondu.')
    expect((buttons('Confirmer la réception')[0]!.element as HTMLButtonElement).disabled).toBe(true)

    await wrapper.get('[data-testid="ugc-value-answer-unknown"] input').setValue(true)
    expect((buttons('Confirmer la réception')[0]!.element as HTMLButtonElement).disabled).toBe(false)

    expect(buttons('Annuler')).not.toHaveLength(0)
    http.post.mockResolvedValue({ data: { data: received(), message: 'ok' } })
    await press('Confirmer la réception')

    const [url, body] = http.post.mock.calls[0]!
    expect(url).toBe('/face/shipments/envoi-1/confirm-receipt')
    expect((body as FormData).get('value_answer')).toBe('unknown')
  })

  it('le bloc « Après votre confirmation » est dans la fenêtre de réception d’une mission', async () => {
    await openPage(candidature(context([], right(true))), mission({ price_proof_required: false }))
    await press('Produit reçu')

    const block = wrapper.get('[data-testid="ugc-reception-next-steps"]')
    expect(read(block.text())).toContain('Après votre confirmation')
    expect(read(block.text())).toContain('Vos délais commencent : vidéo Unboxing avant le')
    expect(read(block.text())).toContain('Produit abîmé ou différent ? Vous pourrez le signaler pendant 72 h.')
  })

  it('mission créée avant la question : réception confirmée sans elle', async () => {
    await openPage(candidature(context([], right(true))), mission({ price_proof_required: false }))
    http.post.mockResolvedValue({ data: { data: received(), message: 'ok' } })
    await confirmReception()

    expect(wrapper.find('[data-testid="ugc-value-question"]').exists()).toBe(false)
    expect((http.post.mock.calls[0]![1] as FormData).has('value_answer')).toBe(false)
  })

  it('refus du serveur : la fenêtre reste ouverte, photos et réponse gardées, l’erreur dedans', async () => {
    await openPage(candidature(context([], right(true))), mission({ price_proof_required: true }))
    await press('Produit reçu')
    wrapper
      .findComponent({ name: 'ProductPhotosUpload' })
      .vm.$emit('update:modelValue', [new File(['x'], 'colis.jpg', { type: 'image/jpeg' })])
    await wrapper.get('[data-testid="ugc-value-answer-no"] input').setValue(true)
    http.post.mockRejectedValueOnce(new AxiosError('422', undefined, undefined, undefined, {
      status: 422, statusText: '', headers: {}, config: {} as never,
      data: { message: 'Photo illisible.', errors: { 'reception_photos.0': ['Photo illisible.'] } },
    }))
    await press('Confirmer la réception')

    expect(read(wrapper.get('[role="dialog"] [role="alert"]').text())).toBe('Photo illisible.')
    expect(wrapper.findComponent({ name: 'ProductPhotosUpload' }).props('modelValue')).toHaveLength(1)
    expect((wrapper.get('[data-testid="ugc-value-answer-no"] input').element as HTMLInputElement).checked).toBe(true)

    http.post.mockResolvedValue({ data: { data: received(), message: 'ok' } })
    await press('Confirmer la réception')
    expect((http.post.mock.calls[1]![1] as FormData).get('value_answer')).toBe('no')
    expect(wrapper.find('[data-testid="ugc-value-question"]').exists()).toBe(false)
  })
})
