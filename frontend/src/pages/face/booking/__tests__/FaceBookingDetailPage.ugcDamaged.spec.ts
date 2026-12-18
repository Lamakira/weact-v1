import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { AxiosError, AxiosHeaders } from 'axios'
import { createMemoryHistory, createRouter } from 'vue-router'
import FaceBookingDetailPage from '../FaceBookingDetailPage.vue'

/**
 * Produit abîmé ou différent sur la page booking entière (#314, maquettes F4 et F5), API simulée au
 * niveau HTTP : le signalement par la Face, ses délais arrêtés, ce que lit le Producteur.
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

const MESSAGE = 'Un des deux pots est arrivé fendu.'

type Json = Record<string, unknown>

// Reçu le 18 décembre à 10:05 (Porto-Novo) ; Unboxing dû 7 jours plus tard.
function received(overrides: Json = {}): Json {
  return {
    id: 'envoi-1',
    transporteur: 'Gozem',
    numero_suivi: 'GZ-48213',
    note_envoi: null,
    tunnel_status: 'received',
    tunnel_status_label: 'Produit reçu',
    shipped_at: '2026-12-15T08:30:00+00:00',
    recu_le: '2026-12-18T09:05:00+00:00',
    unboxing_deadline_at: '2026-12-25T09:05:00+00:00',
    avis_deadline_at: null,
    deadlines_paused: false,
    paused_remaining_seconds: null,
    destinataire: { nom: 'Aïcha Dossou', ville: 'Cotonou', pays: 'Bénin' },
    reception_photos: [],
    created_at: '2026-12-15T08:30:00+00:00',
    ...overrides,
  }
}

// Signalé le 19 décembre à 10:05 : il restait 6 jours.
const paused = (): Json =>
  received({ deadlines_paused: true, paused_remaining_seconds: 6 * 86400, unboxing_deadline_at: '2026-12-25T09:05:00+00:00' })

function damaged(overrides: Json = {}): Json {
  return {
    id: 'litige-1',
    type: 'product_damaged',
    type_label: 'Produit abîmé ou différent',
    status: 'open',
    status_label: 'Litige ouvert',
    opened_by: 'face',
    is_author: viewer.type === 'Face',
    reason: 'damaged_product',
    reason_label: 'Le produit est abîmé',
    ...(viewer.type === 'Face' ? { message: MESSAGE } : {}),
    opened_at: '2026-12-19T09:05:00+00:00',
    withdrawn_at: null,
    resolved_at: null,
    outcome: null,
    admin_note: null,
    amounts: null,
    place: null,
    ...overrides,
  }
}

const DAMAGE_DEADLINE = '2026-12-21T09:05:00+00:00'
const canReportDamage: Json = { allowed: true, deadline_at: DAMAGE_DEADLINE, blocked_reason: null }
const cannotReportDamage = (reason: string): Json => ({ allowed: false, deadline_at: DAMAGE_DEADLINE, blocked_reason: reason })
const noReport: Json = { allowed: false, available_at: null, blocked_reason: 'already_received' }

function context(disputes: Json[], damage: Json | null = null): Json {
  return viewer.type === 'Face'
    ? { contest: null, report: noReport, damage: damage ?? cannotReportDamage('already_used'), disputes, is_suspended: false }
    : { contest: { allowed: false, deadline_at: null, blocked_reason: 'other_dispute_open' }, damage: null, disputes }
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
    type_compensation: 'product_only',
    type_compensation_label: 'Produit seul',
    nom_produit: 'Coffret karité',
    valeur_produit: 60000,
    nombre_videos: 2,
    montant_remuneration: 0,
    commission_ugc: 3000,
    montant_total_producteur: 3000,
    montant_face_recoit: 0,
    tarif_base: 0,
    date_debut: null,
    date_fin: null,
    duree_heures: null,
    lieu: null,
    message: null,
    cancellation_reason: null,
    custom_cancellation_reason: null,
    accepted_at: '2026-12-10T09:00:00+00:00',
    can_accept: false,
    can_refuse: false,
    can_pay: false,
    can_rate: false,
    my_rating: null,
    face: { id: 1, userable: { prenom: 'Aïcha', nom: 'Dossou' } },
    producer: { id: 2, userable: { display_name: 'Nala Cosmétiques' } },
    deliverables: [],
    shipment: received(),
    ugc_dispute: ugcDispute,
    ...overrides,
  }
}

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
const card = () => wrapper.find('[data-testid="ugc-dispute-card"]')
/** Lignes du bloc « délais arrêtés », intitulé et valeur séparés. */
const pausedRows = (): string[] =>
  wrapper.findAll('[data-testid="ugc-dispute-paused"] dl > div').map((row) => read(`${row.get('dt').text()} | ${row.get('dd').text()}`))
const dialog = (): HTMLElement | null => document.querySelector('[data-testid="ugc-damage-dialog"]')

function buttonsNamed(name: string, root: ParentNode = document): HTMLButtonElement[] {
  return [...root.querySelectorAll('button')].filter((button) => read(button.textContent) === name)
}

async function press(name: string, root: ParentNode = document): Promise<void> {
  const [button] = buttonsNamed(name, root)
  if (!button) throw new Error(`Bouton introuvable : ${name}`)
  button.click()
  await flushPromises()
}

async function write(message: string): Promise<void> {
  const field = dialog()!.querySelector('textarea')!
  field.value = message
  field.dispatchEvent(new Event('input'))
  await flushPromises()
}

async function fillForm(): Promise<void> {
  const radio = dialog()!.querySelector<HTMLInputElement>('[data-testid="ugc-damage-reason-not_the_announced_product"]')!
  radio.click()
  wrapper
    .findComponent({ name: 'UgcDamageReportDialog' })
    .findComponent({ name: 'ProductPhotosUpload' })
    .vm.$emit('update:modelValue', [new File(['x'], 'pot.jpg', { type: 'image/jpeg' })])
  await flushPromises()
  await write(`  ${MESSAGE}  `)
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-19T09:05:00Z') })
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

describe('Face : signaler un produit abîmé (F4)', () => {
  it('sous 72 h : le suivi propose de signaler, avec la date limite', async () => {
    await mountPage(booking(context([], canReportDamage)))

    const zone = wrapper.get('[data-testid="ugc-damage-zone"]')
    expect(read(zone.text())).toContain(
      "Produit abîmé ou différent de l'annonce ? Signalez-le avant le 21 décembre 2026 à 10:05 : vos délais s'arrêteront.",
    )
    expect(buttonsNamed('Signaler un produit abîmé')).toHaveLength(1)
  })

  it('un autre litige ouvert : le bouton reste visible, désactivé, avec la raison', async () => {
    await mountPage(booking(context([], cannotReportDamage('ugc_dispute_already_open'))))

    const [button] = buttonsNamed('Signaler un produit abîmé')
    expect(button!.disabled).toBe(true)
    expect(read(wrapper.get('[data-testid="ugc-damage-blocked"]').text())).not.toBe('')
  })

  it.each([['window_expired'], ['not_received_yet'], ['already_used'], ['deal_ended']])(
    '%s : pas de bouton',
    async (reason) => {
      await mountPage(booking(context([], cannotReportDamage(reason))))

      expect(buttonsNamed('Signaler un produit abîmé')).toHaveLength(0)
    },
  )

  it('la fenêtre dit ce qui se passe après l’envoi, avec le temps qui attend la Face', async () => {
    await mountPage(booking(context([], canReportDamage)))
    await press('Signaler un produit abîmé')

    const text = read(dialog()!.textContent)
    expect(text).toContain('Signaler un produit abîmé ou différent')
    expect(text).toContain('Coffret karité · Nala Cosmétiques')
    expect(text).toContain('Le produit est abîmé')
    expect(text).toContain('Ce n’est pas le produit annoncé')
    expect(text).toContain('Il manque une partie du produit')
    expect(text).toContain("Seul l'administrateur lit ce message ; Nala Cosmétiques verra le motif.")
    expect(text).toContain("Vos délais s'arrêtent. Il vous reste 6 jours pour la vidéo Unboxing : ce temps vous attend.")
    expect(text).toContain('Un administrateur tranche. Si Nala Cosmétiques a raison, vous repartez du temps qui vous restait.')
    expect(text).toContain("Vous pouvez retirer votre signalement tant que l'administrateur n'a pas tranché.")
    expect(text).toContain("Possible jusqu'au 21 décembre 2026 à 10:05, 72 h après votre réception.")
  })

  it('envoi vide : trois erreurs, rien n’est envoyé', async () => {
    await mountPage(booking(context([], canReportDamage)))
    await press('Signaler un produit abîmé')
    await press('Envoyer le signalement')

    const text = read(dialog()!.textContent)
    expect(text).toContain('Choisissez un motif.')
    expect(text).toContain('Ajoutez une photo qui montre le problème.')
    expect(text).toContain("Écrivez un message pour que l'administrateur puisse trancher.")
    expect(api.post).not.toHaveBeenCalled()
  })

  it('envoi : motif, photo et message partent en multipart ; la carte montre les délais arrêtés', async () => {
    await mountPage(booking(context([], canReportDamage)))
    await press('Signaler un produit abîmé')
    await fillForm()

    const after = booking(context([damaged({ reason: 'not_the_announced_product', reason_label: 'Ce n’est pas le produit annoncé' })]), {
      shipment: paused(),
    })
    api.post.mockResolvedValue({
      data: { message: 'Votre signalement est envoyé.', data: (after as { ugc_dispute: Json }).ugc_dispute },
    })
    api.get.mockResolvedValue({ data: { data: after } })
    await press('Envoyer le signalement')

    expect(api.post).toHaveBeenCalledTimes(1)
    const [url, form] = api.post.mock.calls[0]!
    expect(url).toBe('/face/bookings/booking-1/disputes/damaged')
    expect(form).toBeInstanceOf(FormData)
    expect((form as FormData).get('reason')).toBe('not_the_announced_product')
    expect((form as FormData).get('message')).toBe(MESSAGE)
    expect((form as FormData).getAll('damage_photos[]')).toHaveLength(1)
    expect(toast.success).toHaveBeenCalledWith('Votre signalement est envoyé.')
    expect(dialog()).toBeNull()

    // Les délais du colis ont changé : la page est relue.
    const shown = read(card().text())
    expect(shown).toContain('Votre signalement est en cours')
    expect(shown).toContain('Délais arrêtés')
    expect(pausedRows()).toEqual(['Vidéo Unboxing | 6 j restants, en pause', 'Votre motif | Ce n’est pas le produit annoncé'])
  })

  it('photo refusée par le serveur : la fenêtre reste ouverte et garde la saisie', async () => {
    await mountPage(booking(context([], canReportDamage)))
    await press('Signaler un produit abîmé')
    await fillForm()
    api.post.mockRejectedValue(
      httpError(422, {
        error: {
          code: 'VALIDATION_ERROR',
          message: 'Les données fournies sont invalides.',
          details: { 'damage_photos.0': ['Chaque photo doit être au format JPG ou PNG.'] },
        },
      }),
    )
    await press('Envoyer le signalement')

    expect(dialog()).not.toBeNull()
    expect(read(dialog()!.textContent)).toContain('Chaque photo doit être au format JPG ou PNG.')
    expect(dialog()!.querySelector('textarea')!.value).toBe(`  ${MESSAGE}  `)
  })
})

describe('Face : délais arrêtés (F5)', () => {
  it('carte du litige : délais en pause, motif, retrait du signalement', async () => {
    await mountPage(booking(context([damaged()]), { shipment: paused() }))

    const shown = read(card().text())
    expect(shown).toContain('Votre signalement est en cours')
    expect(shown).toContain('Délais arrêtés')
    expect(shown).toContain('Produit abîmé ou différent · envoyé le 19 décembre 2026 à 10:05')
    expect(pausedRows()).toEqual(['Vidéo Unboxing | 6 j restants, en pause', 'Votre motif | Le produit est abîmé'])
    expect(shown).toContain('Un administrateur examine votre photo et celles de Nala Cosmétiques.')
    // Aucun chrono ne court pendant la pause : ni date d'envoi, ni dépôt de vidéo, nulle part sur la page.
    expect(wrapper.find('[data-testid="ugc-damage-zone"]').exists()).toBe(false)
    expect(read(wrapper.get('[data-testid="booking-title"]').text())).toBe('Produit abîmé signalé')
    const page = read(wrapper.text())
    expect(page).toContain('Décision en attente')
    expect(page).not.toContain('Envoyez votre vidéo')
    expect(page).not.toContain('25 décembre')
    expect(wrapper.find('[data-testid="ugc-choose-video"]').exists()).toBe(false)
  })

  it('retirer son signalement : confirmation, puis appel côté Face et relecture', async () => {
    await mountPage(booking(context([damaged()]), { shipment: paused() }))
    await press('Retirer mon signalement')

    const confirm = read(document.querySelector('[data-testid="ugc-withdraw-dialog"]')?.textContent)
    expect(confirm).toContain('Retirer votre signalement ?')
    expect(confirm).toContain('Le litige se ferme et vos délais reprennent avec le temps qui vous restait.')
    expect(confirm).toContain('Ce retrait est définitif : vous ne pourrez plus signaler ce produit.')

    const after = booking(
      context([damaged({ status: 'withdrawn', status_label: 'Litige retiré', withdrawn_at: '2026-12-19T10:00:00+00:00' })]),
    )
    api.post.mockResolvedValue({
      data: { message: 'Votre signalement est retiré.', data: (after as { ugc_dispute: Json }).ugc_dispute },
    })
    api.get.mockResolvedValue({ data: { data: after } })
    await press('Retirer définitivement', document.querySelector('[data-testid="ugc-withdraw-dialog"]')!)

    expect(api.post).toHaveBeenCalledWith('/face/disputes/litige-1/withdraw')
    expect(toast.success).toHaveBeenCalledWith('Votre signalement est retiré.')
    expect(read(card().text())).toContain('Vous avez retiré votre signalement')
  })
})

describe('Producteur : le signalement ouvert', () => {
  beforeEach(() => {
    viewer.type = 'Producer'
  })

  it('lit le motif, jamais le message, et sait que les délais sont arrêtés', async () => {
    await mountPage(booking(context([damaged()]), { shipment: paused() }))

    const shown = read(card().text())
    expect(shown).toContain('Aïcha signale un produit abîmé ou différent')
    expect(shown).toContain('Motif : « Le produit est abîmé ».')
    expect(shown).toContain('Ses délais sont arrêtés pendant ce temps.')
    expect(shown).not.toContain(MESSAGE)
    expect(shown).not.toContain('Retirer')
    // Pas d'échéance périmée pendant la pause.
    expect(read(wrapper.get('[data-testid="booking-title"]').text())).toBe('Produit abîmé signalé')
    const page = read(wrapper.text())
    expect(page).toContain('Décision en attente')
    expect(page).not.toContain('attendue avant le')
  })
})
