import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { AxiosError, AxiosHeaders } from 'axios'
import { createMemoryHistory, createRouter } from 'vue-router'
import FaceBookingDetailPage from '../FaceBookingDetailPage.vue'

/**
 * Produit non reçu sur la page booking entière (#274), API simulée au niveau HTTP : ce que voient la
 * Face et le Producteur, de l'ouverture du droit à la décision.
 */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/services/apiClient', () => ({ default: api, getCsrfCookie: vi.fn() }))
vi.mock('@/plugins/echo', () => {
  const channel = { listen: () => channel, stopListening: () => channel }
  return { echo: { private: () => channel } }
})

const viewer = vi.hoisted(() => ({ type: 'Face' }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { id: viewer.type === 'Face' ? 1 : 2, userable_type: viewer.type } }),
}))

const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const MESSAGE = "Le livreur ne m'a jamais appelé et le numéro de suivi ne donne rien depuis le 5 décembre."
const NOTE = "Le transporteur confirme que le colis n'a pas été remis."

type Json = Record<string, unknown>

function shipment(overrides: Json = {}): Json {
  return {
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
  }
}

const received = (overrides: Json = {}): Json =>
  shipment({
    tunnel_status: 'received',
    tunnel_status_label: 'Produit reçu',
    recu_le: '2026-12-17T08:00:00+00:00',
    unboxing_deadline_at: '2026-12-24T08:00:00+00:00',
    ...overrides,
  })

function report(overrides: Json = {}): Json {
  return {
    id: 'litige-1',
    type: 'product_not_received',
    type_label: 'Produit non reçu',
    status: 'open',
    status_label: 'Litige ouvert',
    opened_by: 'face',
    is_author: viewer.type === 'Face',
    reason: null,
    reason_label: 'Produit non reçu',
    ...(viewer.type === 'Face' ? { message: MESSAGE } : {}),
    opened_at: '2026-12-12T07:40:00+00:00',
    withdrawn_at: null,
    resolved_at: null,
    outcome: null,
    admin_note: null,
    amounts: null,
    place: null,
    ...overrides,
  }
}

const resolved = (outcome: 'favor_face' | 'favor_producer', overrides: Json = {}): Json =>
  report({
    status: 'resolved',
    status_label: 'Litige tranché',
    outcome,
    admin_note: NOTE,
    resolved_at: '2026-12-17T08:00:00+00:00',
    ...overrides,
  })

const withdrawn = (): Json =>
  report({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-13T09:00:00+00:00' })

const AVAILABLE_AT = '2026-12-11T14:10:00+00:00'
const canReport: Json = { allowed: true, available_at: AVAILABLE_AT, blocked_reason: null }
const cannotReport = (reason: string, availableAt: string | null = AVAILABLE_AT): Json => ({
  allowed: false,
  available_at: availableAt,
  blocked_reason: reason,
})

/** Bloc `ugc_dispute` : la clé `report` n'est envoyée qu'à la Face, `contest` n'est rempli que pour le Producteur. */
function context(disputes: Json[], right: Json | null = null): Json {
  return viewer.type === 'Face'
    ? { contest: null, report: right ?? cannotReport('already_used'), disputes, is_suspended: false }
    : { contest: right ?? { allowed: false, deadline_at: null, blocked_reason: 'not_received_yet' }, disputes }
}

function booking(ugcDispute: Json, overrides: Json = {}): Json {
  return {
    id: 'booking-1',
    realtime_channel_key: 7,
    face_id: 1,
    producer_id: 2,
    status: 'accepted',
    status_label: 'Accepté',
    type_contenu: 'UGC',
    type_compensation: 'hybrid',
    type_compensation_label: 'Produit et rémunération',
    nom_produit: 'Sac cabas en wax',
    valeur_produit: 60000,
    nombre_videos: 2,
    montant_remuneration: 30000,
    commission_ugc: 6000,
    montant_total_producteur: 33000,
    montant_face_recoit: 27000,
    tarif_base: 0,
    date_debut: null,
    date_fin: null,
    duree_heures: null,
    lieu: null,
    message: null,
    cancellation_reason: null,
    custom_cancellation_reason: null,
    accepted_at: '2026-12-03T09:00:00+00:00',
    can_accept: false,
    can_refuse: false,
    can_pay: false,
    can_rate: false,
    my_rating: null,
    face: { id: 1, userable: { prenom: 'Kossi', nom: 'Adjovi' } },
    producer: { id: 2, userable: { display_name: 'Maison Tissée' } },
    deliverables: [],
    shipment: shipment(),
    ugc_dispute: ugcDispute,
    ...overrides,
  }
}

/** Décision « produit non reçu » : le serveur range le booking en `cancelled_by_producer`. */
const closedBooking = (ugcDispute: Json, overrides: Json = {}): Json =>
  booking(ugcDispute, {
    status: 'cancelled_by_producer',
    status_label: 'Annulée par le Producteur',
    shipment: shipment({ tunnel_status: 'closed_by_dispute', tunnel_status_label: 'Clos par litige' }),
    ...overrides,
  })

function httpError(status: number, data: Json): AxiosError {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('refus', 'ERR_BAD_REQUEST', config, null, { status, data, statusText: '', headers: {}, config })
}

let wrapper: VueWrapper

async function mountPage(data: Json): Promise<void> {
  api.get.mockResolvedValue({ data: { data } })
  const stub = { template: '<div/>' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/bookings/:id', component: FaceBookingDetailPage },
      { path: '/producer/wallet', name: 'producer-wallet', component: stub },
      { path: '/face/bookings', name: 'face-bookings', component: stub },
      { path: '/producer/bookings', name: 'producer-bookings', component: stub },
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

const serverNowHas = (data: Json): unknown => api.get.mockResolvedValue({ data: { data } })

/** Texte lu, espaces insécables ramenées à des espaces simples. */
const read = (text: string | null | undefined): string => (text ?? '').replace(/\s+/g, ' ').trim()
const pageText = (): string => read(wrapper.text())
const card = () => wrapper.find('[data-testid="ugc-dispute-card"]')
const tracking = () => wrapper.find('[data-testid="ugc-face-tracking-card"]')
const title = (): string => read(wrapper.find('[data-testid="booking-title"]').text())
const actionBar = (): string => read(wrapper.find('[data-testid="booking-action-bar"]').text())
const actionBarElement = (): Element => wrapper.get('[data-testid="booking-action-bar"]').element
const dialog = (): HTMLElement | null => document.querySelector('[role="dialog"]')

function buttonsNamed(name: string, root: ParentNode = document): HTMLButtonElement[] {
  return [...root.querySelectorAll('button')].filter((button) => read(button.textContent) === name)
}

async function press(name: string, root: ParentNode = document): Promise<void> {
  const [button] = buttonsNamed(name, root)
  if (!button) throw new Error(`Bouton introuvable : ${name}`)
  button.focus()
  button.click()
  await flushPromises()
}

async function write(message: string): Promise<void> {
  const field = dialog()!.querySelector('textarea')!
  field.value = message
  field.dispatchEvent(new Event('input'))
  await flushPromises()
}

/** Ouvre « Produit reçu », joint une photo et confirme. */
async function confirmReception(): Promise<void> {
  await press('Produit reçu')
  wrapper.findComponent({ name: 'ProductPhotosUpload' }).vm.$emit('update:modelValue', [new File(['x'], 'colis.jpg', { type: 'image/jpeg' })])
  await flushPromises()
  await press("Oui, j'ai reçu le produit")
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-12T07:30:00Z') })
  viewer.type = 'Face'
  vi.clearAllMocks()
  api.get.mockReset()
  api.post.mockReset()
})

afterEach(() => {
  wrapper?.unmount()
  document.body.innerHTML = ''
  vi.useRealTimers()
})

describe('Face : quand signaler', () => {
  it('droit ouvert : « Produit reçu » d’abord, puis « Signaler un produit non reçu »', async () => {
    await mountPage(booking(context([], canReport)))

    expect(title()).toBe('Booking accepté : produit expédié')
    expect(read(wrapper.find('[data-testid="booking-next-headline"]').text())).toBe('Confirmez la réception du produit')
    expect(read(wrapper.find('[data-testid="booking-next-text"]').text())).toBe(
      "Le colis est parti le 4 décembre 2026. S'il n'est pas arrivé, signalez-le.",
    )
    const text = read(tracking().text())
    expect(text).toContain('Expédié le4 décembre 2026 à 15:10')
    expect(text).toContain(
      'Confirmez seulement quand le produit est entre vos mains : vous aurez ensuite 7 jours pour envoyer la vidéo Unboxing.',
    )
    const actions = tracking().findAll('button').map((button) => read(button.text()))
    expect(actions).toEqual(['Produit reçu', 'Signaler un produit non reçu'])
    expect(text).not.toContain('Vous pourrez le signaler')
    expect(actionBar()).toMatch(/Confirmez la réception ?C'est à vous d'agir/)
  })

  it('trop tôt : la date de l’API remplace le bouton, même si l’horloge du téléphone l’a dépassée', async () => {
    vi.setSystemTime(new Date('2027-03-01T00:00:00Z'))
    await mountPage(booking(context([], cannotReport('too_early', '2026-12-17T14:10:00+00:00'))))

    expect(buttonsNamed('Signaler un produit non reçu')).toHaveLength(0)
    expect(read(tracking().text())).toContain("Le colis n'est pas arrivé ? Vous pourrez le signaler à partir du 17 décembre 2026 à 15:10.")
    expect(read(wrapper.find('[data-testid="booking-next"]').text())).not.toContain('signalez-le')
  })

  it.each([
    ['droit absent de la réponse', null],
    ['trop tôt, sans date', cannotReport('too_early', null)],
    ['deal terminé', cannotReport('deal_ended')],
    ['motif inconnu', cannotReport('motif_inconnu')],
  ])('%s : ni bouton ni date inventée', async (_, right) => {
    await mountPage(booking({ contest: null, ...(right ? { report: right } : {}), disputes: [] }))

    expect(buttonsNamed('Signaler un produit non reçu')).toHaveLength(0)
    expect(pageText()).not.toContain('Vous pourrez le signaler')
    expect(buttonsNamed('Produit reçu', tracking().element)).toHaveLength(1)
  })
})

// jsdom ne rend pas les styles : le bouton plein se reconnaît à sa classe de fond.
describe('Face : une seule action principale', () => {
  it.each([
    // En haut de la page seulement : la barre du téléphone porte « Produit reçu ».
    ['sans litige', context([], canReport), 1],
    ['produit non reçu signalé', context([report()]), 2],
  ])('colis en route, %s : « Produit reçu » est plein, « Ouvrir le chat » en contour', async (_, ugcDispute, chatCount) => {
    await mountPage(booking(ugcDispute))

    const chats = buttonsNamed('Ouvrir le chat')
    expect(chats).toHaveLength(chatCount)
    for (const chat of chats) expect(chat.className).not.toMatch(/(^| )bg-weact/)
    expect(buttonsNamed('Produit reçu')[0]!.className).toMatch(/(^| )bg-weact/)
  })
})

describe('Face : barre du téléphone', () => {
  it('colis en route : le bouton ouvre la confirmation de réception avec ses photos', async () => {
    await mountPage(booking(context([], canReport)))
    await press('Produit reçu', actionBarElement())

    expect(read(document.body.textContent)).toContain('Joignez 1 à 2 photos du produit reçu')
    expect(wrapper.findComponent({ name: 'ProductPhotosUpload' }).exists()).toBe(true)
    expect(buttonsNamed("Oui, j'ai reçu le produit")[0]!.disabled).toBe(true)
  })

  it('vidéo attendue : le bouton ouvre le choix du fichier', async () => {
    await mountPage(booking(context([]), { shipment: received() }))
    const picker = vi.spyOn(wrapper.find<HTMLInputElement>('[data-testid="ugc-upload-input"]').element, 'click').mockImplementation(() => {})
    await press('Choisir une vidéo', actionBarElement())

    expect(picker).toHaveBeenCalledOnce()
  })
})

describe('Face : signaler un produit non reçu', () => {
  it('rappelle l’envoi et les conséquences, puis envoie le message et affiche le litige', async () => {
    await mountPage(booking(context([], canReport)))
    await press('Signaler un produit non reçu')

    const form = read(dialog()!.textContent)
    for (const sentence of [
      'Signaler un produit non reçu',
      'Sac cabas en wax · Maison Tissée',
      'Numéro de suiviGZ-47702',
      'Expédié le4 décembre 2026 à 15:10',
      "Que s'est-il passé ?",
      "Dites si le transporteur vous a contacté et où le colis devait arriver. Seul l'administrateur lit ce message.",
      'Un administrateur vérifie avec vous et Maison Tissée, puis tranche.',
      'Si le colis arrive entre-temps, confirmez la réception : le litige se fermera.',
      "Vous ne pouvez faire ce signalement qu'une seule fois pour ce deal.",
    ]) {
      expect(form).toContain(sentence)
    }
    expect(dialog()!.querySelector('input[type="radio"]')).toBeNull()

    await write(MESSAGE)
    const updated = context([report()])
    api.post.mockResolvedValue({ data: { data: updated, message: 'Votre signalement est envoyé.' } })
    await press('Envoyer le signalement')

    expect(api.post).toHaveBeenCalledExactlyOnceWith('/face/bookings/booking-1/disputes', { message: MESSAGE })
    expect(dialog()).toBeNull()
    expect(toast.success).toHaveBeenCalledWith('Votre signalement est envoyé.')
    expect(read(card().text())).toContain('Un administrateur examine votre signalement')
    expect(card().element.contains(document.activeElement)).toBe(true)
  })

  it('sans message : l’erreur est à côté du champ, rien n’est envoyé', async () => {
    await mountPage(booking(context([], canReport)))
    await press('Signaler un produit non reçu')
    await press('Envoyer le signalement')

    expect(api.post).not.toHaveBeenCalled()
    const field = dialog()!.querySelector('textarea')!
    const errorId = field.getAttribute('aria-describedby')!.split(' ')[0]!
    expect(read(document.getElementById(errorId)?.textContent)).toBe("Écrivez un message pour que l'administrateur puisse trancher.")
    expect(document.activeElement).toBe(field)
  })

  it('panne réseau : la saisie reste, un second envoi passe ; Échap ferme et garde le brouillon', async () => {
    await mountPage(booking(context([], canReport)))
    await press('Signaler un produit non reçu')
    await write(MESSAGE)
    api.post.mockRejectedValueOnce(new AxiosError('Network Error', 'ERR_NETWORK'))
    await press('Envoyer le signalement')
    expect(read(dialog()!.querySelector('[role="alert"]')?.textContent)).toContain('Vérifiez votre connexion')

    dialog()!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await flushPromises()
    expect(dialog()).toBeNull()
    expect(read(document.activeElement?.textContent)).toBe('Signaler un produit non reçu')

    await press('Signaler un produit non reçu')
    expect(dialog()!.querySelector('textarea')!.value).toBe(MESSAGE)
    api.post.mockResolvedValue({ data: { data: context([report()]), message: 'Votre signalement est envoyé.' } })
    await press('Envoyer le signalement')
    expect(card().exists()).toBe(true)
  })

  it('signalement devenu impossible : la raison du serveur s’affiche et le deal se recharge', async () => {
    await mountPage(booking(context([], canReport)))
    await press('Signaler un produit non reçu')
    await write(MESSAGE)
    api.post.mockRejectedValue(
      httpError(422, {
        error: { code: 'INVALID_STATUS', message: 'Vous avez déjà signalé ce produit.', blocked_reason: 'already_used' },
      }),
    )
    serverNowHas(booking(context([report()])))
    await press('Envoyer le signalement')

    expect(dialog()).toBeNull()
    expect(toast.error).toHaveBeenCalledWith('Vous avez déjà signalé ce produit.')
    expect(read(card().text())).toContain('Litige ouvert')
  })
})

describe('Face : pendant le litige', () => {
  it('montre son signalement et garde « Produit reçu » comme seule action du litige', async () => {
    await mountPage(booking(context([report()])))

    expect(title()).toBe('Produit non reçu signalé')
    const text = read(card().text())
    expect(text).toContain('Litige ouvert')
    expect(text).toContain('Vous recevrez sa décision par notification et par e-mail.')
    expect(text).toContain(`Votre signalement, le 12 décembre 2026 à 08:40Produit non reçu${MESSAGE}`)
    expect(text).toContain(
      'Le colis est arrivé ? Confirmez la réception : le litige se fermera et vous aurez 7 jours pour envoyer la vidéo Unboxing.',
    )
    expect(card().findAll('button').map((button) => read(button.text()))).toEqual(['Produit reçu'])
    expect(tracking().findAll('button')).toHaveLength(0)
    expect(wrapper.find('[data-testid="booking-next"]').exists()).toBe(false)
    expect(actionBar()).toMatch(/Décision en attente ?C'est à l'administrateur d'agir ?Ouvrir le chat/)
  })

  it('confirmer la réception : photos obligatoires, litige fermé, vidéo à envoyer', async () => {
    await mountPage(booking(context([report()])))
    await press('Produit reçu')
    const question = read(document.body.textContent)
    expect(question).toContain('Joignez 1 à 2 photos du produit reçu, puis confirmez : le litige se fermera. Cette action est définitive.')
    expect(question).not.toContain('Vous aurez ensuite')
    expect(question).not.toMatch(/Joins|—/)
    expect(buttonsNamed("Oui, j'ai reçu le produit")[0]!.disabled).toBe(true)
    await press('Pas encore')

    api.post.mockResolvedValue({ data: { data: received({ recu_le: '2026-12-13T09:00:00+00:00' }), message: 'ok' } })
    serverNowHas(booking(context([withdrawn()]), { shipment: received({ unboxing_deadline_at: '2026-12-20T09:00:00+00:00' }) }))
    await confirmReception()

    expect(api.post.mock.calls[0]?.[0]).toBe('/face/shipments/envoi-1/confirm-receipt')
    expect(toast.success).toHaveBeenCalledWith('Réception confirmée. Le litige est fermé.')
    expect(title()).toBe('Réception confirmée')
    expect(read(card().text())).toContain('Vous avez confirmé la réception du produit')
    expect(pageText()).not.toContain('Litige ouvert')
    expect(buttonsNamed('Produit reçu')).toHaveLength(0)
    expect(wrapper.findAll('[data-testid="ugc-upload-dropzone"]')).toHaveLength(1)
    expect(tracking().element.contains(document.activeElement)).toBe(true)
  })

  it.each([
    [
      'réception déjà enregistrée',
      'ALREADY_RECEIVED',
      "Un administrateur a déjà enregistré la réception de ce produit. Vos photos n'ont pas été ajoutées.",
      'info' as const,
      (): Json => booking(context([resolved('favor_producer')]), { shipment: received() }),
      'Un administrateur a enregistré la réception',
    ],
    [
      'deal clos',
      'INVALID_STATUS',
      'Ce deal est clos par un litige : la réception ne peut plus être confirmée.',
      'error' as const,
      (): Json => closedBooking(context([resolved('favor_face')])),
      'Un administrateur vous a donné raison',
    ],
  ])('l’admin tranche pendant la confirmation, %s : message du serveur puis décision', async (_, code, message, level, after, decision) => {
    await mountPage(booking(context([report()])))
    api.post.mockRejectedValue(httpError(422, { error: { code, message } }))
    serverNowHas(after())
    await confirmReception()

    expect(toast[level]).toHaveBeenCalledWith(message)
    expect(read(card().text())).toContain(decision)
    expect(buttonsNamed('Produit reçu')).toHaveLength(0)
  })
})

describe('Face : décision', () => {
  it('raison à la Face : clos, sans vidéo à envoyer ni argent du Producteur', async () => {
    await mountPage(closedBooking(context([resolved('favor_face')])))

    expect(title()).toBe('Booking clos par litige')
    const text = read(card().text())
    expect(text).toContain('Clos par litige')
    expect(text).toContain('Un administrateur vous a donné raison')
    expect(text).toContain("Le booking est clos. Vous n'avez pas de vidéo à envoyer et votre compte n'est pas suspendu.")
    expect(text).toContain(`Motif de l'administrateur${NOTE}`)
    expect(text).not.toContain('portefeuille')
    expect(buttonsNamed('Produit reçu')).toHaveLength(0)
    expect(pageText()).not.toMatch(/annulée? /i)
  })

  it('raison à la Face, compte suspendu par un autre deal : rien n’est affirmé sur la suspension', async () => {
    await mountPage(closedBooking({ ...context([resolved('favor_face')]), is_suspended: true }))

    const text = read(card().text())
    expect(text).toContain("Le booking est clos. Vous n'avez pas de vidéo à envoyer.")
    expect(text).not.toContain('suspendu')
  })

  it('raison au Producteur : la date limite et le choix de la vidéo', async () => {
    await mountPage(booking(context([resolved('favor_producer')]), { shipment: received() }))

    expect(title()).toBe('Réception enregistrée par un administrateur')
    const text = read(card().text())
    expect(text).toContain('Litige tranché')
    expect(text).toContain('Un administrateur a enregistré la réception')
    expect(text).toContain('Envoyez votre vidéo Unboxing avant le 24 décembre 2026 à 09:00.')
    expect(text).toContain(NOTE)

    expect(wrapper.findAll('[data-testid="ugc-upload-dropzone"]')).toHaveLength(1)
    const input = wrapper.find<HTMLInputElement>('[data-testid="ugc-upload-input"]')
    const picker = vi.spyOn(input.element, 'click').mockImplementation(() => {})
    await press('Choisir une vidéo', card().element)
    expect(picker).toHaveBeenCalledOnce()
    await press('Choisir une vidéo', wrapper.find('[data-testid="booking-action-bar"]').element)
    expect(picker).toHaveBeenCalledTimes(2)
    // La carte porte déjà le bouton : celui de l'en-tête s'efface à côté du chat.
    expect(wrapper.get('[data-testid="booking-primary-action"]').classes()).toContain('booking-primary-action--in-card')
  })

  it('vidéo déjà envoyée : la date limite dépassée n’est plus demandée', async () => {
    await mountPage(
      booking(context([resolved('favor_producer')]), {
        shipment: received({ tunnel_status: 'unboxing_in_review', tunnel_status_label: 'En validation' }),
      }),
    )

    const text = read(card().text())
    expect(text).toContain('La réception est enregistrée au 17 décembre 2026.')
    expect(text).not.toContain('Envoyez')
    expect(buttonsNamed('Choisir une vidéo')).toHaveLength(0)
  })

  it('deal déjà terminé avant la décision : rien ne change', async () => {
    await mountPage(
      booking(context([resolved('favor_producer')]), { status: 'completed', shipment: shipment() }),
    )

    expect(read(card().text())).toContain('Le deal était déjà terminé : rien ne change.')
  })
})

describe('Producteur', () => {
  beforeEach(() => {
    viewer.type = 'Producer'
  })

  it('signalement ouvert : garder la preuve d’envoi, sans le message de la Face', async () => {
    await mountPage(booking(context([report()])))

    expect(title()).toBe('Produit non reçu signalé')
    const text = read(card().text())
    expect(text).toContain('Kossi signale ne pas avoir reçu le produit')
    expect(text).toContain('Signalé le 12 décembre 2026 à 08:40. Un administrateur va trancher.')
    expect(text).toContain("Gardez votre preuve d'envoi : l'administrateur peut vous la demander.")
    expect(text).toContain('Si le colis arrive, Kossi confirmera la réception et le litige se fermera.')
    expect(card().findAll('button')).toHaveLength(0)
    expect(buttonsNamed('Produit reçu')).toHaveLength(0)
    expect(buttonsNamed('Signaler un produit non reçu')).toHaveLength(0)
    expect(pageText()).not.toContain('livreur')
  })

  it('réception confirmée entre-temps : litige fermé, photos à vérifier et 72 h pour contester', async () => {
    const photo = { id: 'r1', position: 1, photo_url: '/r1.jpg', grid_url: '/r1.jpg', large_url: '/r1.jpg' }
    await mountPage(
      booking(context([withdrawn()], { allowed: true, deadline_at: '2026-12-16T09:00:00+00:00', blocked_reason: null }), {
        shipment: received({ recu_le: '2026-12-13T09:00:00+00:00', reception_photos: [photo] }),
      }),
    )

    expect(read(card().text())).toContain('Kossi a confirmé la réception du produit')
    expect(read(wrapper.find('[data-testid="ugc-contest-card"]').text())).toContain("jusqu'au 16 décembre 2026 à 10:00")
    expect(buttonsNamed('Contester la réception')).toHaveLength(1)
  })

  it.each([
    [
      'payant',
      { refunded: 27000, already_refunded: 0, kept: 6000, paid: 33000 },
      {},
      'Le booking est clos. 27 000 F CFA ont été crédités sur votre portefeuille le 17 décembre 2026. WeAct garde 6 000 F CFA sur les 33 000 F CFA payés.',
    ],
    [
      'produit seul',
      { refunded: 0, already_refunded: 0, kept: 3000, paid: 3000 },
      { montant_remuneration: null, montant_face_recoit: 0, montant_total_producteur: 3000, commission_ugc: 3000 },
      "Le booking est clos. La commission de 3 000 F CFA n'est pas rendue.",
    ],
  ])('raison à la Face, booking %s : les montants de l’API', async (_, amounts, overrides, sentence) => {
    await mountPage(closedBooking(context([resolved('favor_face', { amounts })]), overrides))

    expect(title()).toBe('Booking clos par litige')
    const text = read(card().text())
    expect(text).toContain('Un administrateur a donné raison à Kossi')
    expect(text).toContain(sentence)
    expect(text).toContain(NOTE)
    expect(card().findAll('a')).toHaveLength(amounts.refunded > 0 ? 1 : 0)
    expect(pageText()).not.toMatch(/annulée? /i)
  })

  it('raison au Producteur : date de la réception, délai de la Face, sans photo ni contestation', async () => {
    await mountPage(
      booking(
        context([resolved('favor_producer')], {
          allowed: false,
          deadline_at: '2026-12-20T08:00:00+00:00',
          blocked_reason: 'recorded_by_admin',
        }),
        { shipment: received() },
      ),
    )

    expect(title()).toBe('Réception enregistrée par un administrateur')
    const text = read(card().text())
    expect(text).toContain('Un administrateur vous a donné raison')
    expect(text).toContain(
      "La réception est enregistrée au 17 décembre 2026. Kossi a jusqu'au 24 décembre 2026 à 09:00 pour envoyer sa vidéo Unboxing.",
    )
    expect(pageText()).toContain('Elle ne peut pas être contestée.')
    expect(buttonsNamed('Contester la réception')).toHaveLength(0)
    expect(wrapper.find('[data-testid="product-photo-gallery"]').exists()).toBe(false)
  })
})
