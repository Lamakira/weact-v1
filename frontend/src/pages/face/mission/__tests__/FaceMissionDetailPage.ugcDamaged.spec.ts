import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'

/**
 * Produit abîmé ou différent sur la page mission entière de la Face (#314), API simulée au niveau
 * HTTP : le signalement, les délais arrêtés et le retrait. Le droit vient de `ugc_dispute.damage`.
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

const MESSAGE = 'Un des deux pots est arrivé fendu.'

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

// Reçu le 18 décembre à 10:05 (Porto-Novo) ; signalé le 19 à 10:05, il restait 6 jours.
const received = (overrides: Json = {}): Json => ({
  id: 'envoi-1',
  transporteur: 'Gozem',
  numero_suivi: 'GZ-47702',
  note_envoi: null,
  tunnel_status: 'received',
  tunnel_status_label: 'Produit reçu',
  shipped_at: '2026-12-15T14:10:00+00:00',
  recu_le: '2026-12-18T09:05:00+00:00',
  unboxing_deadline_at: '2026-12-25T09:05:00+00:00',
  avis_deadline_at: null,
  deadlines_paused: false,
  paused_remaining_seconds: null,
  destinataire: { nom: 'Kossi Adjovi', ville: 'Cotonou', pays: 'Bénin' },
  reception_photos: [],
  created_at: '2026-12-15T14:10:00+00:00',
  ...overrides,
})
const paused = (): Json => received({ deadlines_paused: true, paused_remaining_seconds: 6 * 86400 })

const damaged = (overrides: Json = {}): Json => ({
  id: 'litige-1',
  type: 'product_damaged',
  type_label: 'Produit abîmé ou différent',
  status: 'open',
  status_label: 'Litige ouvert',
  opened_by: 'face',
  is_author: true,
  reason: 'missing_part',
  reason_label: 'Il manque une partie du produit',
  message: MESSAGE,
  opened_at: '2026-12-19T09:05:00+00:00',
  withdrawn_at: null,
  resolved_at: null,
  outcome: null,
  admin_note: null,
  amounts: null,
  place: null,
  ...overrides,
})

const canReportDamage: Json = { allowed: true, deadline_at: '2026-12-21T09:05:00+00:00', blocked_reason: null }
const context = (disputes: Json[], damage: Json = { allowed: false, deadline_at: null, blocked_reason: 'already_used' }): Json => ({
  contest: null,
  report: { allowed: false, available_at: null, blocked_reason: 'already_received' },
  damage,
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
  shipment: received(),
  deliverables: [],
  ugc_dispute: ugcDispute,
  ...overrides,
})

let wrapper: VueWrapper
/** Ce que le serveur répond au prochain chargement de la mission. */
let server: Json
const serverNowHas = (current: Json): void => {
  server = { data: mission(), candidature: current }
}

async function openPage(current: Json): Promise<void> {
  serverNowHas(current)
  const pinia = createPinia()
  setActivePinia(pinia)
  useAuthStore().user = { id: 1, email: 'f@test.bj', email_verified: true, userable_type: 'Face', userable: { sexe: 'femme' } } as never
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
const hub = (part: string): string => read(wrapper.get(`[data-testid="hub-${part}"]`).text())
const buttons = (name: string, root: DOMWrapper<Element> | VueWrapper = wrapper): DOMWrapper<Element>[] =>
  root.findAll('button').filter((button) => read(button.text()) === name)

async function press(name: string, root: DOMWrapper<Element> | VueWrapper = wrapper): Promise<void> {
  const [button] = buttons(name, root)
  if (!button) throw new Error(`Bouton introuvable : ${name}`)
  await button.trigger('click')
  await flushPromises()
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-19T09:05:00Z') })
  http.get.mockReset().mockImplementation(async (url: string) => ({
    data: url.split('?')[0] === '/face/missions/mission-1'
      ? structuredClone(server)
      : { data: [], meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 } },
  }))
  http.post.mockReset()
  Object.values(toast).forEach((fn) => fn.mockReset())
})
afterEach(() => {
  wrapper?.unmount()
  vi.useRealTimers()
})

describe('place de mission : produit abîmé', () => {
  it('signaler : la fenêtre part vers la candidature, puis la carte montre les délais arrêtés', async () => {
    await openPage(candidature(context([], canReportDamage)))
    await press('Signaler un produit abîmé')

    const dialog = wrapper.get('[data-testid="ugc-damage-dialog"]')
    expect(read(dialog.text())).toContain("Il vous reste 6 jours pour la vidéo Unboxing : ce temps vous attend.")
    await dialog.get('[data-testid="ugc-damage-reason-missing_part"]').setValue(true)
    wrapper
      .findComponent({ name: 'UgcDamageReportDialog' })
      .findComponent({ name: 'ProductPhotosUpload' })
      .vm.$emit('update:modelValue', [new File(['x'], 'pot.jpg', { type: 'image/jpeg' })])
    await flushPromises()
    await dialog.get('textarea').setValue(MESSAGE)

    const after = candidature(context([damaged()]), { shipment: paused() })
    http.post.mockResolvedValue({ data: { message: 'Votre signalement est envoyé.', data: (after as { ugc_dispute: Json }).ugc_dispute } })
    serverNowHas(after)
    await press('Envoyer le signalement', dialog)

    const [url, form] = http.post.mock.calls[0]!
    expect(url).toBe('/face/candidatures/cand-1/disputes/damaged')
    expect((form as FormData).get('reason')).toBe('missing_part')
    expect(toast.success).toHaveBeenCalledWith('Votre signalement est envoyé.')

    const shown = read(card().text())
    expect(shown).toContain('Délais arrêtés')
    expect(shown).toContain('6 j restants, en pause')
    expect(hub('next-headline')).toBe('Décision en attente')
    expect(hub('next')).toContain('Vos délais sont arrêtés jusqu’à sa décision.')
  })

  it('retirer son signalement : appel côté Face, puis relecture', async () => {
    await openPage(candidature(context([damaged()]), { shipment: paused() }))
    await press('Retirer mon signalement')

    const withdrawn = candidature(
      context([damaged({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-19T10:00:00+00:00' })]),
    )
    http.post.mockResolvedValue({ data: { message: 'Votre signalement est retiré.', data: (withdrawn as { ugc_dispute: Json }).ugc_dispute } })
    serverNowHas(withdrawn)
    await press('Retirer définitivement', wrapper.get('[data-testid="ugc-withdraw-dialog"]'))

    expect(http.post).toHaveBeenCalledWith('/face/disputes/litige-1/withdraw')
    expect(toast.success).toHaveBeenCalledWith('Votre signalement est retiré.')
    expect(read(card().text())).toContain('Vous avez retiré votre signalement')
  })
})
