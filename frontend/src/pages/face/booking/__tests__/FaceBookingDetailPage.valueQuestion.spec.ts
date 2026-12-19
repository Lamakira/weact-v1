import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { AxiosError } from 'axios'
import { createMemoryHistory, createRouter } from 'vue-router'
import FaceBookingDetailPage from '../FaceBookingDetailPage.vue'

/**
 * Question de valeur à la réception (#317, maquette F3), API simulée au niveau HTTP : posée dans la
 * confirmation de réception d'un booking du nouveau régime, obligatoire, envoyée avec les photos.
 * Absente d'un ancien booking.
 */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/services/apiClient', () => ({ default: api, getCsrfCookie: vi.fn() }))
vi.mock('@/plugins/echo', () => {
  const channel = { listen: () => channel, stopListening: () => channel }
  return { echo: { private: () => channel } }
})
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { id: 1, userable_type: 'Face' } }),
}))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

type Json = Record<string, unknown>

const shipped: Json = {
  id: 'envoi-1',
  transporteur: 'Gozem',
  numero_suivi: 'GZ-47702',
  note_envoi: null,
  tunnel_status: 'shipped',
  tunnel_status_label: 'Produit expédié',
  shipped_at: '2026-12-10T14:10:00+00:00',
  recu_le: null,
  unboxing_deadline_at: null,
  avis_deadline_at: null,
  destinataire: { nom: 'Inès Agbo', ville: 'Cotonou', pays: 'Bénin' },
  reception_photos: [],
  created_at: '2026-12-10T14:10:00+00:00',
}

function booking(overrides: Json = {}): Json {
  return {
    id: 'booking-1',
    realtime_channel_key: 7,
    face_id: 1,
    producer_id: 2,
    status: 'accepted',
    status_label: 'Accepté',
    type_contenu: 'UGC',
    type_compensation: 'product',
    type_compensation_label: 'Produit seul',
    nom_produit: 'Coffret soin visage karité',
    valeur_produit: 80000,
    nombre_videos: 2,
    montant_remuneration: null,
    commission_ugc: 4000,
    montant_total_producteur: 4000,
    montant_face_recoit: 0,
    tarif_base: 0,
    date_debut: null,
    date_fin: null,
    duree_heures: null,
    lieu: null,
    message: null,
    cancellation_reason: null,
    custom_cancellation_reason: null,
    accepted_at: '2026-12-08T09:00:00+00:00',
    can_accept: false,
    can_refuse: false,
    can_pay: false,
    can_rate: false,
    my_rating: null,
    face: { id: 1, userable: { prenom: 'Inès', nom: 'Agbo' } },
    producer: { id: 2, userable: { display_name: 'Nala Cosmétiques' } },
    deliverables: [],
    shipment: shipped,
    ugc_dispute: { contest: null, report: { allowed: false, available_at: null, blocked_reason: 'too_early' }, disputes: [], is_suspended: false },
    price_proof_required: true,
    price_proofs: [],
    ...overrides,
  }
}

let wrapper: VueWrapper

async function mountPage(data: Json): Promise<void> {
  api.get.mockResolvedValue({ data: { data } })
  const stub = { template: '<div/>' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/bookings/:id', component: FaceBookingDetailPage },
      { path: '/:pathMatch(.*)*', component: stub },
    ],
  })
  await router.push('/bookings/booking-1')
  wrapper = mount(FaceBookingDetailPage, {
    attachTo: document.body,
    global: { plugins: [router], stubs: { BookingChat: stub, PushMomentCard: stub, BookingOtherPartyCard: stub } },
  })
  await flushPromises()
}

const read = (text: string | null | undefined): string => (text ?? '').replace(/\s+/g, ' ').trim()
const question = (): HTMLElement | null => document.querySelector('[data-testid="ugc-value-question"]')
/** Libellés de la maquette F3 sur un nouveau deal ; un ancien deal garde les siens. */
const NEW_CONFIRM = 'Confirmer la réception'
const OLD_CONFIRM = "Oui, j'ai reçu le produit"
const confirmButton = (label: string = NEW_CONFIRM): HTMLButtonElement =>
  [...document.querySelectorAll('button')].find((button) => read(button.textContent) === label)!

async function press(name: string): Promise<void> {
  const button = [...document.querySelectorAll('button')].find((candidate) => read(candidate.textContent) === name)
  if (!button) throw new Error(`Bouton introuvable : ${name}`)
  button.click()
  await flushPromises()
}

async function openReceptionWithPhoto(): Promise<void> {
  await press('Produit reçu')
  wrapper.findComponent({ name: 'ProductPhotosUpload' }).vm.$emit('update:modelValue', [new File(['x'], 'coffret.jpg', { type: 'image/jpeg' })])
  await flushPromises()
}

async function answer(value: 'yes' | 'no' | 'unknown'): Promise<void> {
  const input = document.querySelector<HTMLInputElement>(`[data-testid="ugc-value-answer-${value}"] input`)!
  input.checked = true
  input.dispatchEvent(new Event('change'))
  await flushPromises()
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-12T07:30:00Z') })
  vi.clearAllMocks()
  api.get.mockReset()
  api.post.mockReset()
})

afterEach(() => {
  wrapper?.unmount()
  document.body.innerHTML = ''
  vi.useRealTimers()
})

describe('Face : question de valeur à la réception', () => {
  it('pose la question avec la valeur annoncée et dit que le Producteur ne voit pas la réponse', async () => {
    await mountPage(booking())
    await openReceptionWithPhoto()

    const text = read(question()?.textContent)
    expect(text).toContain('La valeur annoncée correspond-elle ?')
    expect(text).toContain('Nala Cosmétiques annonce 80 000 F CFA. Nala Cosmétiques ne voit pas qui a répondu.')
    expect([...question()!.querySelectorAll('label')].map((label) => read(label.textContent))).toEqual(['Oui', 'Non', 'Je ne sais pas'])
  })

  it('dit ce qui se passe après la confirmation : délais et signalement d’un produit abîmé', async () => {
    await mountPage(booking())
    await openReceptionWithPhoto()

    const block = document.querySelector('[data-testid="ugc-reception-next-steps"]')
    const text = read(block?.textContent)
    expect(text).toContain('Après votre confirmation')
    expect(text).toContain('Vos délais commencent : vidéo Unboxing avant le 19 décembre 2026.')
    expect(text).toContain('Produit abîmé ou différent ? Vous pourrez le signaler pendant 72 h.')
  })

  it('ne confirme pas sans réponse, puis envoie la réponse avec les photos', async () => {
    await mountPage(booking())
    await openReceptionWithPhoto()

    expect(confirmButton().disabled).toBe(true)
    await answer('no')
    expect(confirmButton().disabled).toBe(false)

    api.post.mockResolvedValue({ data: { data: { ...shipped, tunnel_status: 'received', recu_le: '2026-12-12T07:30:00+00:00' }, message: 'ok' } })
    await press(NEW_CONFIRM)

    expect(api.post).toHaveBeenCalledTimes(1)
    const [url, body] = api.post.mock.calls[0]!
    expect(url).toBe('/face/shipments/envoi-1/confirm-receipt')
    expect((body as FormData).get('value_answer')).toBe('no')
    expect((body as FormData).getAll('reception_photos[]')).toHaveLength(1)
  })

  it('une nouvelle ouverture repart sans réponse', async () => {
    await mountPage(booking())
    await openReceptionWithPhoto()
    await answer('yes')
    await press('Annuler')

    await openReceptionWithPhoto()

    expect(confirmButton().disabled).toBe(true)
    expect(document.querySelector<HTMLInputElement>('[data-testid="ugc-value-answer-yes"] input')!.checked).toBe(false)
  })

  it('un booking créé avant la question se confirme sans elle', async () => {
    await mountPage(booking({ price_proof_required: false }))
    await openReceptionWithPhoto()

    expect(question()).toBeNull()
    expect(confirmButton(OLD_CONFIRM).disabled).toBe(false)

    api.post.mockResolvedValue({ data: { data: { ...shipped, tunnel_status: 'received', recu_le: '2026-12-12T07:30:00+00:00' }, message: 'ok' } })
    await press(OLD_CONFIRM)

    expect((api.post.mock.calls[0]![1] as FormData).has('value_answer')).toBe(false)
  })

  it('refus du serveur : la fenêtre reste ouverte, photos et réponse gardées, l’erreur dedans', async () => {
    await mountPage(booking())
    await openReceptionWithPhoto()
    await answer('no')
    api.post.mockRejectedValueOnce(new AxiosError('422', undefined, undefined, undefined, {
      status: 422, statusText: '', headers: {}, config: {} as never,
      data: { message: 'Photo illisible.', errors: { 'reception_photos.0': ['Photo illisible.'] } },
    }))
    await press(NEW_CONFIRM)

    expect(read(document.querySelector('[role="dialog"] [role="alert"]')?.textContent)).toBe('Photo illisible.')
    expect(wrapper.findComponent({ name: 'ProductPhotosUpload' }).props('modelValue')).toHaveLength(1)
    expect(document.querySelector<HTMLInputElement>('[data-testid="ugc-value-answer-no"] input')!.checked).toBe(true)

    // Le second essai part sans rien ressaisir, puis ferme la fenêtre.
    api.post.mockResolvedValue({ data: { data: { ...shipped, tunnel_status: 'received', recu_le: '2026-12-12T07:30:00+00:00' }, message: 'ok' } })
    await press(NEW_CONFIRM)
    expect((api.post.mock.calls[1]![1] as FormData).get('value_answer')).toBe('no')
    expect(wrapper.findComponent({ name: 'ConfirmModal' }).props('isOpen')).toBe(false)
  })

  it('une nouvelle ouverture repart sans l’erreur', async () => {
    await mountPage(booking())
    await openReceptionWithPhoto()
    await answer('no')
    api.post.mockRejectedValueOnce(new Error('Network Error'))
    await press(NEW_CONFIRM)
    expect(document.querySelector('[role="dialog"] [role="alert"]')).not.toBeNull()
    await press('Annuler')
    await openReceptionWithPhoto()

    expect(document.querySelector('[role="dialog"] [role="alert"]')).toBeNull()
  })
})
