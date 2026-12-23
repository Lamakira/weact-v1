import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { createRouter, createWebHistory } from 'vue-router'
import MissionForm from '../MissionForm.vue'
import { setSelectValue } from '@/components/ui/__tests__/selectTestUtils'
import type { Mission } from '../../types'
import { buildRepublishValues } from '../../utils/republishPrefill'

vi.mock('@/features/producer/services/ugcReliabilityApi', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ugcReliabilityApi: {
    getStanding: vi.fn().mockResolvedValue({ can_create: true, refusal: null, gaps_in_window: 0, warning: null, blocked_until: null, supplements: [] }),
    paySupplement: vi.fn(),
    getSupplementStatus: vi.fn(),
  },
}))

const { createMissionMock } = vi.hoisted(() => ({ createMissionMock: vi.fn() }))

vi.mock('../../composables/useMissionCreate', () => ({
  useMissionCreate: () => ({
    createMission: createMissionMock,
    isSubmitting: { value: false },
    error: { value: null },
    errorCode: { value: null },
  }),
}))
vi.mock('@/features/auth/services/authApi', () => ({ authApi: { resendVerificationEmail: vi.fn() } }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))
global.URL.createObjectURL = vi.fn(() => 'blob:mock-url')
global.URL.revokeObjectURL = vi.fn()

const router = createRouter({
  history: createWebHistory(),
  routes: [{ path: '/', component: { template: '<div />' } }],
})

type Form = ReturnType<typeof mountForm>

function mountForm(initialValues: Record<string, unknown> = {}) {
  return mount(MissionForm, {
    props: { mode: 'create', initialValues },
    global: { plugins: [router, createTestingPinia({ createSpy: vi.fn })] },
  })
}

const settle = async (): Promise<void> => {
  await flushPromises()
  await new Promise((resolve) => setTimeout(resolve, 10))
  await flushPromises()
}

async function choose(form: Form, testId: string): Promise<void> {
  await form.find(`[data-testid="${testId}"]`).setValue(true)
  await flushPromises()
}

/** Planche P1 : 3 Faces, soin de 60 000 F, du 11 janvier au 9 février 2027, clôture le 4 janvier. */
async function fillPrestation(form: Form, overrides: Record<string, string> = {}): Promise<void> {
  await setSelectValue(form, '#type_mission', 'ugc')
  await flushPromises()
  await choose(form, 'ugc-nature-prestation')
  await choose(form, 'prestation-location-on_site')
  const values: Record<string, string> = {
    titre: 'Soin visage offert contre 2 vidéos',
    description: 'Nous cherchons 3 Faces pour filmer leur soin.',
    profil_recherche: 'Créatrices beauté',
    nombre_faces_voulu: '3',
    nom_produit: 'Soin visage éclat 60 min',
    prestation_description: 'Nettoyage, gommage et massage du visage.',
    valeur_produit: '60000',
    lieu: 'Cotonou, Haie Vive',
    prestation_address: 'Rue 12.104, Haie Vive, Cotonou',
    validity_starts_on: '2027-01-11',
    validity_ends_on: '2027-02-09',
    date_limite_candidature: '2027-01-04',
    ...overrides,
  }
  for (const [id, value] of Object.entries(values)) await form.find(`#${id}`).setValue(value)
  await flushPromises()
}

async function submit(form: Form): Promise<void> {
  await form.find('form').trigger('submit')
  await settle()
}

const text = (form: Form): string => form.text().replace(/[\u00A0\u202F]/g, ' ').replace(/\s+/g, ' ')
const errorOf = (form: Form, id: string): string => form.find(`#${id}-error`).text().replace(/\u00A0/g, ' ')

describe('MissionForm : mission UGC prestation', () => {
  beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2026-12-22T10:00:00Z'))
    createMissionMock.mockReset()
    createMissionMock.mockResolvedValue({ success: true, data: { status: 'pending_payment' } })
    await router.push('/')
  })
  afterEach(() => vi.useRealTimers())

  it('envoie les champs de la prestation, sans aucune photo de produit', async () => {
    const form = mountForm()
    await fillPrestation(form)

    expect(form.find('[data-testid="product-photos-input"]').exists()).toBe(false)
    await submit(form)

    expect(createMissionMock).toHaveBeenCalledTimes(1)
    const payload = createMissionMock.mock.calls[0]![0]
    expect(payload).toMatchObject({
      type_mission: 'ugc',
      ugc_nature: 'prestation',
      type_compensation: 'product',
      nom_produit: 'Soin visage éclat 60 min',
      valeur_produit: 60000,
      prestation_description: 'Nettoyage, gommage et massage du visage.',
      prestation_location: 'on_site',
      lieu: 'Cotonou, Haie Vive',
      prestation_address: 'Rue 12.104, Haie Vive, Cotonou',
      validity_starts_on: '2027-01-11',
      validity_ends_on: '2027-02-09',
      date_limite_candidature: '2027-01-04',
      nombre_faces_voulu: 3,
    })
    expect(payload).not.toHaveProperty('product_photos')
  })

  it('à domicile : la ville seule, aucune adresse envoyée', async () => {
    const form = mountForm()
    await fillPrestation(form)
    await choose(form, 'prestation-location-at_face_home')
    await form.find('#lieu').setValue('Cotonou')

    expect(form.find('label[for="lieu"]').text()).toContain('Ville où vous vous déplacez')
    expect(form.find('#prestation_address').exists()).toBe(false)
    await submit(form)

    const payload = createMissionMock.mock.calls[0]![0]
    expect(payload).toMatchObject({ prestation_location: 'at_face_home', lieu: 'Cotonou' })
    expect(payload).not.toHaveProperty('prestation_address')
  })

  it('affiche les textes de la planche', async () => {
    const form = mountForm()
    await fillPrestation(form)

    const shown = text(form)
    for (const phrase of [
      "Vous l'envoyez à chaque Face par un transporteur",
      'Les Faces viennent chez vous, ou vous allez chez elles',
      'Description de la prestation',
      'Ce que chaque Face reçoit, en quelques phrases.',
      'UGC prestation seule',
      'La Face est payée par la prestation offerte',
      'La Face reçoit aussi une rémunération',
      '1. Vidéo sur place3 jours après le passage',
      '2. Vidéo Avis7 jours après la validation de la première',
      'Lieu et dates',
      'Visible par tout le monde sur la mission.',
      'Visible seulement par les Faces qui ont confirmé leur place.',
      'Entre 7 et 60 jours, la même pour toutes les Faces. Chaque Face passe quand elle veut dans cette période',
      '30 jours',
      'Au moins 7 jours avant la fin de la période, pour que chaque Face ait le temps de venir.',
      "WeAct garde la commission dès qu'une Face est venue. Si aucune Face ne vient, les 3 000 F CFA vous sont rendus en crédit sur votre portefeuille WeAct.",
    ]) {
      expect(shown.replace(/’/g, "'")).toContain(phrase)
    }
    expect(shown).not.toContain('Unboxing')
    expect(shown).not.toContain('Nom du produit')
  })

  it('UGC payant : 44 000 F par Face, rendus si elle ne vient pas', async () => {
    const form = mountForm()
    await fillPrestation(form)
    await form.find('[data-testid="compensation-hybrid"]').trigger('click')
    await flushPromises()
    await form.find('#nombre_videos').setValue('2')
    await form.find('#montant_remuneration').setValue('40000')

    expect(text(form)).toContain('Montant de la rémunération par Face')
    expect(text(form)).toContain('132 000 F CFA')
    expect(text(form)).toContain('Si une Face renonce ou ne vient pas, les 44 000 F CFA payés pour elle vous sont rendus en crédit sur votre portefeuille WeAct.')
    await submit(form)

    expect(createMissionMock.mock.calls[0]![0]).toMatchObject({ type_compensation: 'hybrid', nombre_videos: 2, montant_remuneration: 40000 })
  })

  it('refuse ensemble une période trop courte et une clôture trop tardive (planche des erreurs)', async () => {
    const form = mountForm()
    await fillPrestation(form, { validity_ends_on: '2027-01-14', date_limite_candidature: '2027-01-12' })
    await submit(form)

    expect(createMissionMock).not.toHaveBeenCalled()
    expect(errorOf(form, 'validity_ends_on')).toBe('Choisissez une période d’au moins 7 jours : le 17/01/2027 au plus tôt.')
    expect(errorOf(form, 'date_limite_candidature')).toBe('Choisissez une date au plus tard le 07/01/2027, 7 jours avant la fin de la période.')
  })

  it('accepte la clôture 7 jours avant la fin et borne le calendrier à ce jour', async () => {
    const form = mountForm()
    await fillPrestation(form, { date_limite_candidature: '2027-02-02' })

    expect(form.find('#date_limite_candidature').attributes('max')).toBe('2027-02-02')
    await submit(form)
    expect(createMissionMock).toHaveBeenCalledTimes(1)
  })

  it('demande chaque champ, avec les mots du serveur', async () => {
    const form = mountForm()
    await fillPrestation(form, {
      nom_produit: '', prestation_description: '', lieu: '', prestation_address: '', validity_starts_on: '', validity_ends_on: '',
    })
    await submit(form)

    expect(createMissionMock).not.toHaveBeenCalled()
    expect(errorOf(form, 'nom_produit')).toBe('Le nom de la prestation est obligatoire.')
    expect(errorOf(form, 'prestation_description')).toBe('La description de la prestation est obligatoire.')
    expect(errorOf(form, 'lieu')).toBe('La ville et le quartier sont obligatoires.')
    expect(errorOf(form, 'prestation_address')).toBe("L'adresse exacte est obligatoire.")
    expect(errorOf(form, 'validity_starts_on')).toBe('La date de début de la période de validité est obligatoire.')
    expect(errorOf(form, 'validity_ends_on')).toBe('La date de fin de la période de validité est obligatoire.')
  })

  it('refuse un numéro dans les textes publics, pas dans l’adresse exacte', async () => {
    const form = mountForm()
    await fillPrestation(form, {
      titre: 'Soin visage : 01 97 00 00 01',
      profil_recherche: 'Écrivez à spa@lumiere.bj',
      nom_produit: 'Soin @spalumiere',
      description: 'Appelez le 01 97 00 00 01',
      prestation_description: 'Appelez le 01 97 00 00 01',
      lieu: 'Cotonou, 01 97 00 00 01',
      prestation_address: 'Rue 12.104, sonner au 01 97 00 00 01',
    })
    await submit(form)

    for (const id of ['titre', 'profil_recherche', 'nom_produit', 'description', 'prestation_description', 'lieu']) {
      expect(errorOf(form, id)).toContain('ne partagez pas de coordonnées')
    }
    expect(form.find('#prestation_address-error').exists()).toBe(false)
  })

  it('affiche les refus du serveur sous leur champ', async () => {
    createMissionMock.mockResolvedValue({
      success: false,
      errors: { prestation_address: ['Refus adresse'], validity_starts_on: ['Refus début'], lieu: ['Refus lieu'] },
    })
    const form = mountForm()
    await fillPrestation(form)
    await submit(form)

    expect(errorOf(form, 'prestation_address')).toBe('Refus adresse')
    expect(errorOf(form, 'validity_starts_on')).toBe('Refus début')
    expect(errorOf(form, 'lieu')).toBe('Refus lieu')
  })

  it('revenue à un produit, la mission redemande sa photo et n’envoie rien de la prestation', async () => {
    const form = mountForm()
    await fillPrestation(form)
    await choose(form, 'ugc-nature-product')

    expect(form.find('#prestation_address').exists()).toBe(false)
    expect(form.find('#lieu').exists()).toBe(false)
    await submit(form)
    expect(createMissionMock).not.toHaveBeenCalled()

    const input = form.find('[data-testid="product-photos-input"]')
    Object.defineProperty(input.element, 'files', { value: [new File(['x'], 'p.jpg', { type: 'image/jpeg' })] })
    await input.trigger('change')
    await submit(form)

    const payload = createMissionMock.mock.calls[0]![0]
    expect(Object.keys(payload).filter((key) => /prestation|validity|lieu|ugc_nature/.test(key))).toEqual([])
  })

  it('une ville saisie pour une prestation ne reste pas dans une mission standard', async () => {
    const form = mountForm()
    await fillPrestation(form)
    await setSelectValue(form, '#type_mission', 'publicite')
    await flushPromises()
    await form.find('#budget').setValue('100000')
    await form.find('#date_tournage').setValue('2027-01-20')
    await submit(form)

    expect(createMissionMock).not.toHaveBeenCalled()
    expect(errorOf(form, 'lieu')).toBe('Le lieu est obligatoire')
  })

  it('republie une mission prestation : tout est repris sauf les dates', async () => {
    const mission = {
      id: 'm1', titre: 'Soin visage offert', description: 'Nous cherchons 3 Faces.', profil_recherche: 'Beauté',
      nombre_faces_voulu: 3, type_mission: 'ugc', type_mission_autre: null, genre_voulu: 'femme',
      type_compensation: 'product', ugc_nature: 'prestation', nom_produit: 'Soin visage éclat', valeur_produit: 60000,
      nombre_videos: 2, montant_remuneration: null, prestation_description: 'Nettoyage et massage.',
      prestation_location: 'on_site', lieu: 'Cotonou, Haie Vive', prestation_address: 'Rue 12.104',
      validity_starts_on: '2026-11-01', validity_ends_on: '2026-11-20', date_limite_candidature: '2026-11-10',
    } as unknown as Mission
    const form = mountForm(buildRepublishValues(mission))
    await flushPromises()

    const valueOf = (id: string): string => (form.find(`#${id}`).element as HTMLInputElement).value
    expect((form.find('[data-testid="ugc-nature-prestation"]').element as HTMLInputElement).checked).toBe(true)
    expect((form.find('[data-testid="prestation-location-on_site"]').element as HTMLInputElement).checked).toBe(true)
    expect(valueOf('prestation_description')).toBe('Nettoyage et massage.')
    expect(valueOf('lieu')).toBe('Cotonou, Haie Vive')
    expect(valueOf('prestation_address')).toBe('Rue 12.104')
    for (const id of ['validity_starts_on', 'validity_ends_on', 'date_limite_candidature']) expect(valueOf(id)).toBe('')
  })
})
