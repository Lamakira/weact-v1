import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { AxiosError, AxiosHeaders } from 'axios'
import { createMemoryHistory, createRouter } from 'vue-router'
import FaceBookingDetailPage from '../FaceBookingDetailPage.vue'

/**
 * Litige UGC sur la page booking entière (#272), API simulée au niveau HTTP : ce que voient le
 * Producteur et la Face, de la contestation à la décision.
 */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/services/apiClient', () => ({ default: api, getCsrfCookie: vi.fn() }))

const realtime = vi.hoisted(() => ({ listeners: {} as Record<string, () => void> }))
vi.mock('@/plugins/echo', () => {
  const channel = {
    listen: (event: string, callback: () => void) => {
      realtime.listeners[event] = callback
      return channel
    },
    stopListening: () => channel,
  }
  return { echo: { private: () => channel } }
})

const viewer = vi.hoisted(() => ({ type: 'Producer' }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { id: viewer.type === 'Face' ? 1 : 2, userable_type: viewer.type } }),
}))

const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const MESSAGE = "Les photos montrent un tube en plastique d'une autre marque."

type Json = Record<string, unknown>

const photo = (id: string): Json => ({ id, position: 1, photo_url: `/${id}.jpg`, grid_url: `/${id}.jpg`, large_url: `/${id}.jpg` })

function shipment(overrides: Json = {}): Json {
  return {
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
    reception_photos: [photo('r1'), photo('r2')],
    created_at: '2026-12-08T08:30:00+00:00',
    ...overrides,
  }
}

function dispute(overrides: Json = {}): Json {
  return {
    id: 'litige-1',
    type: 'reception_contested',
    type_label: 'Réception contestée',
    status: 'open',
    status_label: 'Litige ouvert',
    opened_by: 'producer',
    is_author: viewer.type === 'Producer',
    reason: 'different_product',
    reason_label: 'Le produit est différent de celui envoyé',
    ...(viewer.type === 'Producer' ? { message: MESSAGE } : {}),
    opened_at: '2026-12-15T10:40:00+00:00',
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
  dispute({
    status: 'resolved',
    status_label: 'Litige tranché',
    outcome,
    admin_note: 'Le coffret envoyé est en bois.',
    resolved_at: '2026-12-16T09:00:00+00:00',
    ...overrides,
  })

const allowed: Json = { allowed: true, deadline_at: '2026-12-17T09:20:00+00:00', blocked_reason: null }
const blocked = (reason: string): Json => ({ allowed: false, deadline_at: '2026-12-17T09:20:00+00:00', blocked_reason: reason })

function context(disputes: Json[], contest: Json | null = blocked('already_used')): Json {
  return { contest: viewer.type === 'Producer' ? contest : null, disputes }
}

function booking(ugcDispute: Json | undefined, overrides: Json = {}): Json {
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
    nom_produit: 'Coffret karité',
    valeur_produit: 60000,
    nombre_videos: 2,
    montant_remuneration: 40000,
    commission_ugc: 8000,
    montant_total_producteur: 44000,
    montant_face_recoit: 36000,
    tarif_base: 0,
    date_debut: null,
    date_fin: null,
    duree_heures: null,
    lieu: null,
    message: null,
    cancellation_reason: null,
    custom_cancellation_reason: null,
    accepted_at: '2026-12-07T09:00:00+00:00',
    can_accept: false,
    can_refuse: false,
    can_pay: false,
    can_rate: false,
    my_rating: null,
    face: { id: 1, userable: { prenom: 'Aïcha', nom: 'Dossou' } },
    producer: { id: 2, userable: { display_name: 'Nala Cosmétiques' } },
    deliverables: [],
    shipment: shipment(),
    ...(ugcDispute ? { ugc_dispute: ugcDispute } : {}),
    ...overrides,
  }
}

const closedBooking = (ugcDispute: Json, overrides: Json = {}): Json =>
  booking(ugcDispute, {
    status: 'cancelled_by_face',
    shipment: shipment({ tunnel_status: 'closed_by_dispute', tunnel_status_label: 'Clos par litige', unboxing_deadline_at: null }),
    ...overrides,
  })

function httpError(status: number, data: Json): AxiosError {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('refus', 'ERR_BAD_REQUEST', config, null, { status, data, statusText: '', headers: {}, config })
}

const networkError = (): AxiosError => new AxiosError('Network Error', 'ERR_NETWORK')

let wrapper: VueWrapper

async function mountPage(data: Json, hash = ''): Promise<void> {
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
  await router.push(`/bookings/booking-1${hash}`)
  wrapper = mount(FaceBookingDetailPage, {
    attachTo: document.body,
    global: { plugins: [router], stubs: { BookingChat: stub, PushMomentCard: stub, BookingOtherPartyCard: stub } },
  })
  await flushPromises()
}

/** Texte lu, espaces insécables ramenées à des espaces simples. */
const read = (text: string | null | undefined): string => (text ?? '').replace(/\s+/g, ' ').trim()
const pageText = (): string => read(wrapper.text())
const card = () => wrapper.find('[data-testid="ugc-dispute-card"]')
const dialog = (): HTMLElement | null => document.querySelector('[role="dialog"]')
const contestButton = () => wrapper.find('[data-testid="ugc-contest-btn"]')

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
  const found = [...root.querySelectorAll('button')].find((button) => read(button.textContent) === name)
  if (!found) throw new Error(`Bouton introuvable : ${name}`)
  return found
}

async function press(name: string, root: ParentNode = document): Promise<void> {
  buttonNamed(name, root).click()
  await flushPromises()
}

async function fillForm(message = MESSAGE): Promise<void> {
  const radio = dialog()!.querySelector<HTMLInputElement>('input[value="different_product"]')!
  radio.click()
  const field = dialog()!.querySelector('textarea')!
  field.value = message
  field.dispatchEvent(new Event('input'))
  await flushPromises()
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-15T10:20:00Z') })
  viewer.type = 'Producer'
  realtime.listeners = {}
  vi.clearAllMocks()
  api.get.mockReset()
  api.post.mockReset()
})

afterEach(() => {
  wrapper?.unmount()
  document.body.innerHTML = ''
  vi.useRealTimers()
})

describe('Producteur : contester la réception', () => {
  it('montre les photos, la date limite et le bouton quand la contestation est possible', async () => {
    await mountPage(booking(context([], allowed)))

    expect(wrapper.find('[data-testid="booking-title"]').text()).toBe('Aïcha a confirmé la réception')
    const zone = read(wrapper.find('[data-testid="ugc-contest-card"]').text())
    expect(zone).toContain('Photos du produit reçu')
    expect(zone).toContain('Envoyées par Aïcha le 14 décembre 2026 à 10:20')
    expect(zone).toContain("jusqu'au 17 décembre 2026 à 10:20")
    expect(contestButton().text()).toBe('Contester la réception')
    // Les photos ne sont montrées qu'une fois.
    expect(wrapper.findAll('[data-testid="product-photo-gallery"]')).toHaveLength(1)

    expect(wrapper.find('[data-testid="booking-next-headline"]').text()).toBe('Vérifiez les photos de réception')
    expect(read(wrapper.find('[data-testid="booking-next-text"]').text())).toContain('attendue avant le 21 décembre 2026 à 10:20')
    expect(read(wrapper.find('[data-testid="booking-next-countdown"]').text())).toBe('1 j 23 h pour contester')
  })

  it.each([
    ['window_expired', 'Le délai pour contester la réception est terminé depuis le 17 décembre 2026 à 10:20.'],
    ['recorded_by_admin', 'Réception enregistrée par un administrateur après le litige. Elle ne peut pas être contestée.'],
  ])('%s : pas de bouton, une phrase dit pourquoi', async (reason, sentence) => {
    await mountPage(booking(context([], blocked(reason))))

    expect(contestButton().exists()).toBe(false)
    expect(read(wrapper.find('[data-testid="ugc-shipment-tracking-card"]').text())).toContain(sentence)
  })

  it.each(['already_used', 'deal_ended', 'not_received_yet', 'motif_inconnu'])('%s : ni bouton ni phrase inventée', async (reason) => {
    await mountPage(booking(context([], blocked(reason))))

    expect(contestButton().exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-contest-note"]').exists()).toBe(false)
  })

  it('sans motif ni message : une erreur à côté de chaque champ, rien n’est envoyé', async () => {
    await mountPage(booking(context([], allowed)))
    await contestButton().trigger('click')
    await press('Envoyer la contestation')

    expect(api.post).not.toHaveBeenCalled()
    const fieldset = dialog()!.querySelector('fieldset')!
    const reasonError = document.getElementById(fieldset.getAttribute('aria-describedby')!)
    expect(read(reasonError?.textContent)).toBe('Choisissez un motif.')
    const field = dialog()!.querySelector('textarea')!
    expect(field.getAttribute('aria-invalid')).toBe('true')
    const errorId = field.getAttribute('aria-describedby')!.split(' ')[0]!
    expect(read(document.getElementById(errorId)?.textContent)).toBe(
      "Écrivez un message pour que l'administrateur puisse trancher.",
    )
    expect(document.activeElement).toBe(dialog()!.querySelector('input[type="radio"]'))

    // Motif choisi, message encore vide : le curseur va au message, le motif reste.
    dialog()!.querySelector<HTMLInputElement>('input[value="other"]')!.click()
    await press('Envoyer la contestation')
    expect(api.post).not.toHaveBeenCalled()
    expect(dialog()!.querySelector<HTMLInputElement>('input[value="other"]')!.checked).toBe(true)
    expect(document.activeElement).toBe(dialog()!.querySelector('textarea'))
  })

  it('envoie le motif et le message, puis affiche le litige ouvert', async () => {
    await mountPage(booking(context([], allowed)))
    await contestButton().trigger('click')
    expect(read(dialog()!.textContent)).toContain('Coffret karité · Aïcha Dossou')
    expect(read(dialog()!.textContent)).toContain('Vous ne pouvez contester cette réception qu\'une seule fois.')
    await fillForm()
    api.post.mockResolvedValue({ data: { data: context([dispute()]), message: 'Votre contestation est envoyée.' } })
    await press('Envoyer la contestation')

    expect(api.post).toHaveBeenCalledExactlyOnceWith('/producer/bookings/booking-1/disputes', {
      reason: 'different_product',
      message: MESSAGE,
    })
    expect(dialog()).toBeNull()
    expect(contestButton().exists()).toBe(false)
    expect(toast.success).toHaveBeenCalledWith('Votre contestation est envoyée.')
    const text = read(card().text())
    expect(text).toContain('Litige ouvert')
    expect(text).toContain('Un administrateur examine votre contestation')
    expect(text).toContain('Votre contestation, le 15 décembre 2026 à 11:40')
    expect(text).toContain('Le produit est différent de celui envoyé')
    expect(text).toContain(MESSAGE)
    expect(text).toContain('Vous ne pouvez pas valider sa vidéo Avis avant la décision.')
    expect(wrapper.find('[data-testid="booking-title"]').text()).toBe('Réception contestée')
    expect(wrapper.find('[data-testid="booking-next"]').exists()).toBe(false)
    expect(card().element.contains(document.activeElement)).toBe(true)
  })

  it('panne réseau : la fenêtre reste ouverte avec la saisie, et un second envoi passe', async () => {
    await mountPage(booking(context([], allowed)))
    await contestButton().trigger('click')
    await fillForm()
    api.post.mockRejectedValueOnce(networkError())
    await press('Envoyer la contestation')

    expect(read(dialog()!.querySelector('[role="alert"]')?.textContent)).toContain('Vérifiez votre connexion')
    expect(dialog()!.querySelector('textarea')!.value).toBe(MESSAGE)
    expect(dialog()!.querySelector<HTMLInputElement>('input[value="different_product"]')!.checked).toBe(true)

    api.post.mockResolvedValue({ data: { data: context([dispute()]), message: 'Votre contestation est envoyée.' } })
    await press('Envoyer la contestation')
    expect(card().exists()).toBe(true)
  })

  it('champ refusé par le serveur : son texte s’affiche à côté du champ, la saisie reste', async () => {
    await mountPage(booking(context([], allowed)))
    await contestButton().trigger('click')
    await fillForm()
    api.post.mockRejectedValue(
      httpError(422, { message: 'invalide', errors: { message: ['Le message ne peut pas dépasser 1 000 caractères.'] } }),
    )
    await press('Envoyer la contestation')

    const field = dialog()!.querySelector('textarea')!
    const errorId = field.getAttribute('aria-describedby')!.split(' ')[0]!
    expect(read(document.getElementById(errorId)?.textContent)).toBe('Le message ne peut pas dépasser 1 000 caractères.')
    expect(field.value).toBe(MESSAGE)
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it('contestation devenue impossible : la raison s’affiche et la page se met à jour', async () => {
    await mountPage(booking(context([], allowed)))
    await contestButton().trigger('click')
    await fillForm()
    api.post.mockRejectedValue(
      httpError(422, {
        error: { code: 'INVALID_STATUS', message: 'Le délai de 72 h pour contester est terminé.', blocked_reason: 'window_expired' },
      }),
    )
    api.get.mockResolvedValue({ data: { data: booking(context([], blocked('window_expired'))) } })
    await press('Envoyer la contestation')

    expect(dialog()).toBeNull()
    expect(toast.error).toHaveBeenCalledWith('Le délai de 72 h pour contester est terminé.')
    expect(contestButton().exists()).toBe(false)
    expect(pageText()).toContain('Le délai pour contester la réception est terminé depuis le 17 décembre 2026')
  })

  it('un rechargement temps réel ne ferme pas la fenêtre et garde la saisie', async () => {
    await mountPage(booking(context([], allowed)))
    await contestButton().trigger('click')
    await fillForm()
    api.get.mockResolvedValue({ data: { data: booking(context([], blocked('window_expired'))) } })
    realtime.listeners['.booking.status_changed']!()
    await flushPromises()

    expect(dialog()!.querySelector('textarea')!.value).toBe(MESSAGE)
  })

  it('fermer puis rouvrir garde le brouillon, Échap rend le focus au bouton', async () => {
    await mountPage(booking(context([], allowed)))
    ;(contestButton().element as HTMLButtonElement).focus()
    await contestButton().trigger('click')
    await fillForm()
    dialog()!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await flushPromises()
    expect(dialog()).toBeNull()
    expect(document.activeElement).toBe(contestButton().element)

    await contestButton().trigger('click')
    expect(dialog()!.querySelector('textarea')!.value).toBe(MESSAGE)
  })
})

describe('Producteur : retirer sa contestation', () => {
  it('demande confirmation, ferme le litige et ne propose plus de contester', async () => {
    await mountPage(booking(context([dispute()])))
    await press('Retirer ma contestation')

    expect(read(dialog()!.textContent)).toContain("vous pourrez valider la vidéo Avis d'Aïcha")
    expect(read(dialog()!.textContent)).toContain('Ce retrait est définitif')
    expect(document.activeElement).not.toBe(buttonNamed('Retirer définitivement'))

    api.post.mockResolvedValue({
      data: {
        data: context([dispute({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-15T11:00:00+00:00' })]),
        message: 'Votre contestation est retirée.',
      },
    })
    await press('Retirer définitivement')

    expect(api.post).toHaveBeenCalledExactlyOnceWith('/producer/disputes/litige-1/withdraw')
    expect(dialog()).toBeNull()
    expect(toast.success).toHaveBeenCalledWith('Votre contestation est retirée.')
    const text = read(card().text())
    expect(text).toContain('Litige retiré')
    expect(text).toContain('Vous avez retiré votre contestation')
    expect(text).toContain('Vous ne pouvez plus contester cette réception.')
    expect(text).not.toContain('Vous ne pouvez pas valider')
    expect(document.activeElement).toBe(card().find('h3').element)
    expect(contestButton().exists()).toBe(false)
    expect(wrapper.find('[data-testid="booking-title"]').text()).toBe('Aïcha a confirmé la réception')
  })

  it('Face au compte supprimé : le retrait clôt le booking, la page se recharge et dit le montant', async () => {
    await mountPage(booking(context([dispute()])))
    await press('Retirer ma contestation')
    const closed = context([
      dispute({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-15T11:00:00+00:00', face_gone_refund: 3000 }),
    ])
    api.post.mockResolvedValue({ data: { data: closed, message: 'Votre contestation est retirée.' } })
    api.get.mockResolvedValue({
      data: { data: { ...booking(closed), status: 'cancelled_by_face', cancellation_reason: 'Vidéos non livrées' } },
    })
    await press('Retirer définitivement')

    expect(api.get).toHaveBeenCalledTimes(2)
    const text = read(card().text())
    expect(text).toContain('Le booking est clos : la Face a supprimé son compte. 3 000 F CFA ont été crédités sur votre portefeuille.')
    expect(card().find('a').attributes('href')).toBe('/producer/wallet')
  })

  it('déjà tranchée entre-temps : la décision et la raison s’affichent', async () => {
    await mountPage(booking(context([dispute()])))
    await press('Retirer ma contestation')
    const updated = context([resolved('favor_face')])
    api.post.mockRejectedValue(
      httpError(409, { error: { code: 'CONFLICT', message: 'Cette contestation est déjà tranchée.', ugc_dispute: updated } }),
    )
    api.get.mockResolvedValue({ data: { data: booking(updated) } })
    await press('Retirer définitivement')

    expect(dialog()).toBeNull()
    expect(toast.error).toHaveBeenCalledWith('Cette contestation est déjà tranchée.')
    expect(read(card().text())).toContain('Un administrateur a donné raison à Aïcha')
  })

  it('panne réseau : la confirmation reste ouverte avec l’erreur', async () => {
    await mountPage(booking(context([dispute()])))
    await press('Retirer ma contestation')
    api.post.mockRejectedValue(networkError())
    await press('Retirer définitivement')

    expect(read(dialog()!.querySelector('[role="alert"]')?.textContent)).toContain('Vérifiez votre connexion')
    expect(read(card().text())).toContain('Litige ouvert')
  })
})

describe('Producteur : décision', () => {
  it('raison au Producteur, booking payant : montants de l’API', async () => {
    const amounts = { refunded: 36000, already_refunded: 0, kept: 8000, paid: 44000 }
    await mountPage(closedBooking(context([resolved('favor_producer', { amounts })])))

    const text = read(card().text())
    expect(text).toContain('Clos par litige')
    expect(text).toContain('Un administrateur vous a donné raison')
    expect(text).toContain('36 000 F CFA ont été crédités sur votre portefeuille le 16 décembre 2026.')
    expect(text).toContain('WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.')
    expect(text).toContain('Motif de l\'administrateur')
    expect(text).toContain('Le coffret envoyé est en bois.')
    expect(text).not.toContain('frais de service')
    expect(card().find('a').attributes('href')).toBe('/producer/wallet')
    expect(wrapper.find('[data-testid="booking-next"]').exists()).toBe(false)
  })

  it('séquestre déjà rendu par une suspension : aucun nouveau versement annoncé', async () => {
    const amounts = { refunded: 0, already_refunded: 36000, kept: 8000, paid: 44000 }
    await mountPage(closedBooking(context([resolved('favor_producer', { amounts })])))

    const text = read(card().text())
    expect(text).toContain('Les 36 000 F CFA vous avaient déjà été rendus.')
    expect(text).toContain('WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.')
    expect(text).not.toContain('crédités')
    expect(text).not.toMatch(/(^| )0 F CFA/)
  })

  it('booking produit seul : la commission rendue, sans montant gardé', async () => {
    const amounts = { refunded: 3000, already_refunded: 0, kept: null, paid: 3000 }
    await mountPage(
      closedBooking(context([resolved('favor_producer', { amounts })]), { montant_remuneration: null, montant_face_recoit: 0 }),
    )

    const text = read(card().text())
    expect(text).toContain('Votre commission de 3 000 F CFA a été créditée sur votre portefeuille le 16 décembre 2026.')
    expect(text).not.toContain('WeAct garde')
  })

  it('raison à la Face : le deal continue et l’avis est de nouveau validable', async () => {
    await mountPage(booking(context([resolved('favor_face')])))

    const text = read(card().text())
    expect(text).toContain('Litige tranché')
    expect(text).toContain('Un administrateur a donné raison à Aïcha')
    expect(text).toContain('La réception est confirmée et le deal continue. Vous pouvez de nouveau valider la vidéo Avis.')
    expect(contestButton().exists()).toBe(false)
  })
})

describe('Face', () => {
  beforeEach(() => {
    viewer.type = 'Face'
  })

  it('réception contestée : le motif, pas le message, et l’envoi de la vidéo en action principale', async () => {
    await mountPage(booking(context([dispute()])))

    const text = read(card().text())
    expect(text).toContain('Nala Cosmétiques conteste votre réception')
    expect(text).toContain('Motif : « Le produit est différent de celui envoyé ».')
    expect(text).toContain('Vos délais continuent. Envoyez votre vidéo à temps pour éviter la suspension.')
    expect(text).toContain('Envoyez votre vidéo Unboxing')
    expect(text).toContain('Avant le 21 décembre 2026 à 10:20')
    expect(pageText()).not.toContain('tube en plastique')
    expect(text).not.toContain('Retirer')

    expect(wrapper.findAll('[data-testid="ugc-upload-dropzone"]')).toHaveLength(1)
    const input = card().find<HTMLInputElement>('[data-testid="ugc-upload-input"]')
    const picker = vi.spyOn(input.element, 'click').mockImplementation(() => {})
    const bar = wrapper.find('[data-testid="booking-action-bar"]')
    expect(read(bar.text())).toContain('Envoyez votre vidéo Avant le 21 décembre à 10:20')
    await bar.find('button').trigger('click')
    expect(bar.find('button').text()).toBe('Choisir une vidéo')
    expect(picker).toHaveBeenCalledOnce()
  })

  it('envoie la vidéo choisie depuis la carte du litige', async () => {
    await mountPage(booking(context([dispute()])))
    const input = card().find<HTMLInputElement>('[data-testid="ugc-upload-input"]')
    Object.defineProperty(input.element, 'files', { value: [new File(['x'], 'unboxing.mp4', { type: 'video/mp4' })] })
    api.post.mockResolvedValue({ data: { data: { id: 'livrable-1' } } })
    await input.trigger('change')
    await flushPromises()

    expect(api.post.mock.calls[0]?.[0]).toBe('/face/shipments/envoi-1/deliverables')
  })

  it('vidéo déjà envoyée : rien à envoyer, le litige reste affiché', async () => {
    await mountPage(
      booking(context([dispute()]), { shipment: shipment({ tunnel_status: 'unboxing_in_review', tunnel_status_label: 'En validation' }) }),
    )

    expect(card().find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(false)
    expect(read(card().text())).toContain('conteste votre réception')
    // Aucun délai ne court pendant la validation : celui de l'Avis part quand l'Unboxing est validé.
    expect(read(card().text())).not.toContain('Vos délais continuent')
    expect(read(card().text())).not.toContain('Envoyez votre vidéo')
  })

  it('contestation retirée : les délais restent les mêmes', async () => {
    await mountPage(booking(context([dispute({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-15T11:00:00+00:00' })])))

    const text = read(card().text())
    expect(text).toContain('Nala Cosmétiques a retiré sa contestation')
    expect(text).toContain('Vos délais restent les mêmes.')
  })

  it('raison à la Face', async () => {
    await mountPage(booking(context([resolved('favor_face')])))

    const text = read(card().text())
    expect(text).toContain('Un administrateur vous a donné raison')
    expect(text).toContain('La réception est confirmée et le deal continue. Vos délais restent les mêmes.')
    expect(text).toContain('Le coffret envoyé est en bois.')
  })

  it.each([
    [{}, 'Le booking est clos. Les 36 000 F CFA prévus ne vous seront pas versés.'],
    [{ montant_remuneration: null, montant_face_recoit: 0 }, "Le booking est clos. Vous n'avez plus de vidéo à envoyer."],
  ])('raison au Producteur : clos, sans l’argent du Producteur (%#)', async (overrides, sentence) => {
    await mountPage(closedBooking(context([resolved('favor_producer')]), overrides))

    const text = read(card().text())
    expect(text).toContain('Clos par litige')
    expect(text).toContain('Un administrateur a donné raison à Nala Cosmétiques')
    expect(text).toContain(sentence)
    expect(text).not.toContain('portefeuille')
  })

  it('la page ouverte affiche la contestation dès qu’elle arrive', async () => {
    await mountPage(booking(context([])))
    expect(card().exists()).toBe(false)

    api.get.mockResolvedValue({ data: { data: booking(context([dispute()])) } })
    realtime.listeners['.booking.status_changed']!()
    await flushPromises()

    expect(read(card().text())).toContain('Nala Cosmétiques conteste votre réception')
  })
})

describe('Producteur : barre du téléphone', () => {
  it('photos à vérifier : le bouton mène aux photos', async () => {
    const scrolled: Element[] = []
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolled.push(this)
    }
    await mountPage(booking(context([], allowed)))
    await wrapper.get('[data-testid="booking-action-bar"] button').trigger('click')
    delete (Element.prototype as Partial<Element>).scrollIntoView

    expect(scrolled.map((element) => element.getAttribute('data-testid'))).toEqual(['ugc-contest-card'])
  })
})

describe('Arrivée par le lien #litige-ugc', () => {
  const scrolled: Element[] = []

  beforeEach(() => {
    scrolled.length = 0
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolled.push(this)
    }
  })

  afterEach(() => {
    delete (Element.prototype as Partial<Element>).scrollIntoView
  })

  it('défile jusqu’à la carte même quand le booking arrive après la navigation', async () => {
    await mountPage(booking(context([dispute()])), '#litige-ugc')

    expect(scrolled.map((element) => element.id)).toEqual(['litige-ugc'])
  })

  it('sans l’ancre, la page ne bouge pas, et un rechargement ne refait pas défiler', async () => {
    await mountPage(booking(context([dispute()])))
    expect(scrolled).toEqual([])
    wrapper.unmount()

    await mountPage(booking(context([dispute()])), '#litige-ugc')
    realtime.listeners['.booking.status_changed']!()
    await flushPromises()
    expect(scrolled).toHaveLength(1)
  })
})

describe('Face : argent rendu au Producteur (face_pay_returned)', () => {
  it('la carte de suivi et le récapitulatif reçoivent l’information', async () => {
    viewer.type = 'Face'
    await mountPage(booking(context([]), { face_pay_returned: true }))

    const note = wrapper.find('[data-testid="ugc-upload-unpaid"]')
    expect(note.exists()).toBe(true)
    expect(read(note.text())).toBe("Cette vidéo ne sera pas payée : l'argent a été rendu au Producteur.")
    expect(wrapper.find('[data-testid="ugc-face-tracking-card"]').text()).not.toContain('automatiquement suspendu')

    const summary = read(wrapper.find('[data-testid="ugc-face-reward-summary"]').text())
    expect(summary).toContain('Argent rendu au Producteur')
    expect(summary).not.toContain('versée après validation de vos vidéos')
    expect(summary).not.toContain('36')
  })

  it('face_pay_returned absent : avertissement et rémunération comme avant', async () => {
    viewer.type = 'Face'
    await mountPage(booking(context([])))

    expect(wrapper.find('[data-testid="ugc-upload-unpaid"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-face-tracking-card"]').text()).toContain('automatiquement suspendu')
    const summary = read(wrapper.find('[data-testid="ugc-face-reward-summary"]').text())
    expect(summary).toContain('versée après validation de vos vidéos')
    expect(summary).not.toContain('Argent rendu au Producteur')
  })
})

describe('Booking UGC clos sans les vidéos (Face partie, commission rendue)', () => {
  const closedWithoutVideos = (): Json =>
    booking({ disputes: [], is_suspended: false }, {
      status: 'cancelled_by_face',
      status_label: 'Annulée par la Face',
      type_compensation: 'product',
      montant_remuneration: null,
      commission_ugc: 2500,
      montant_total_producteur: 2500,
      montant_face_recoit: 0,
      cancellation_reason: 'Vidéos non livrées',
      shipment: shipment({ tunnel_status: 'suspended', tunnel_status_label: 'Suspendu', unboxing_deadline_at: null }),
    })

  it.each(['Producer', 'Face'])('%s : booking clos, ni annulation ni motif d’annulation', async (type) => {
    viewer.type = type
    await mountPage(closedWithoutVideos())

    expect(wrapper.find('[data-testid="booking-title"]').text()).toBe('Booking clos\u00A0: vidéos non livrées')
    expect(pageText()).not.toContain("Raison de l'annulation")
    expect(pageText()).not.toMatch(/annulé/i)
    expect(pageText()).not.toMatch(/suspendu/i)
  })
})
