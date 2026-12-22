import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { nextTick } from 'vue'
import { createTestingPinia } from '@pinia/testing'
import { createRouter, createWebHistory } from 'vue-router'
import MissionForm from '../MissionForm.vue'
import { getSelectOptions, setSelectValue } from '@/components/ui/__tests__/selectTestUtils'

// #318 : le formulaire lit les sanctions de fiabilité au choix de l'UGC ; aucune ici.
vi.mock('@/features/producer/services/ugcReliabilityApi', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ugcReliabilityApi: {
    getStanding: vi.fn().mockResolvedValue({ can_create: true, refusal: null, gaps_in_window: 0, warning: null, blocked_until: null, supplements: [] }),
    paySupplement: vi.fn(),
    getSupplementStatus: vi.fn(),
  },
}))

/**
 * Intégration MissionForm × UGC (story 1.4 AC1/2/3/5/7/8).
 * Mocks calqués sur MissionFormLocation.spec.ts + capture du payload via vi.hoisted
 * (le factory vi.mock est hoisté → il ne peut pas référencer une const non-hoistée).
 */
const { createMissionMock } = vi.hoisted(() => ({
  createMissionMock: vi.fn().mockResolvedValue({ success: true, data: { status: 'pending_payment' } }),
}))

vi.mock('../../composables/useMissionCreate', () => ({
  useMissionCreate: () => ({
    createMission: createMissionMock,
    isSubmitting: { value: false },
    error: { value: null },
    errorCode: { value: null },
  }),
}))

vi.mock('@/features/auth/services/authApi', () => ({
  authApi: { resendVerificationEmail: vi.fn() },
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

// ProductPhotosUpload crée des préviews via URL.createObjectURL (absent de jsdom).
global.URL.createObjectURL = vi.fn(() => 'blob:mock-url')
global.URL.revokeObjectURL = vi.fn()

function makeImageFile(name = 'produit.jpg'): File {
  const file = new File(['x'], name, { type: 'image/jpeg' })
  Object.defineProperty(file, 'size', { value: 1024 })
  return file
}

/** Joint une photo produit valide via l'uploader (calque ProductPhotosUpload.spec). */
async function attachProductPhoto(wrapper: ReturnType<typeof mountForm>): Promise<void> {
  const input = wrapper.find('[data-testid="product-photos-input"]')
  Object.defineProperty(input.element, 'files', { value: [makeImageFile()], writable: true })
  await input.trigger('change')
  await flushPromises()
}

const router = createRouter({
  history: createWebHistory(),
  routes: [{ path: '/', component: { template: '<div />' } }],
})

// vee-validate submit validation needs a macrotask tick, not just microtask flushes.
const waitForValidation = async () => {
  await flushPromises()
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 10))
  await flushPromises()
}

const iso = (daysAhead: number): string => {
  const d = new Date()
  d.setDate(d.getDate() + daysAhead)
  return d.toISOString().slice(0, 10)
}

function mountForm({
  mode = 'create',
  initialValues = {},
  attachTo,
}: { mode?: 'create' | 'edit'; initialValues?: Record<string, unknown>; attachTo?: HTMLElement } = {}) {
  return mount(MissionForm, {
    attachTo,
    props: { mode, initialValues },
    global: {
      plugins: [router, createTestingPinia({ createSpy: vi.fn })],
      stubs: { NotificationBell: true },
    },
  })
}

/**
 * Fills the required fields visible in UGC mode (titre, description, profil, date limite).
 * lieu / date_tournage / durée sont MASQUÉS pour l'UGC (D-8.1.e) → ne pas tenter de les
 * remplir (`.setValue` throw sur élément absent). date_limite_candidature reste affiché.
 */
async function fillStandardFields(wrapper: ReturnType<typeof mountForm>) {
  await wrapper.find('#titre').setValue('Campagne sérum')
  await wrapper.find('#description').setValue('Description détaillée valide')
  await wrapper.find('#profil_recherche').setValue('Profil influenceuse beauté')
  await wrapper.find('#date_limite_candidature').setValue(iso(30))
}

/** Selects UGC + fills the UGC dotation fields, ready to submit. */
async function fillValidUgcForm(
  wrapper: ReturnType<typeof mountForm>,
  { hybrid = false }: { hybrid?: boolean } = {},
) {
  await setSelectValue(wrapper, '#type_mission', 'ugc')
  await flushPromises()
  await fillStandardFields(wrapper)
  await wrapper.find('#nom_produit').setValue('Sérum éclat')
  await wrapper.find('#valeur_produit').setValue('25000')

  if (hybrid) {
    await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
    await flushPromises()
    await wrapper.find('#nombre_videos').setValue('3')
    await wrapper.find('#montant_remuneration').setValue('15000')
  }
  // Photos produit obligatoires (1-2) à la création depuis la décision PO 2026-07-07.
  await attachProductPhoto(wrapper)
  await flushPromises()
}

describe('MissionForm — UGC integration', () => {
  beforeEach(async () => {
    createMissionMock.mockClear()
    createMissionMock.mockResolvedValue({ success: true, data: { status: 'pending_payment' } })
    await router.push('/')
    await router.isReady()
  })

  it('1. mode create : le select type_mission expose une option "ugc"', () => {
    const wrapper = mountForm({ mode: 'create' })
    const options = getSelectOptions(wrapper, '#type_mission')
    const ugcOption = options.find((o) => o.value === 'ugc')
    expect(ugcOption).toBeDefined()
    expect(ugcOption!.label).toBe('UGC')
  })

  it('2. mode edit : le select type_mission n\'expose PAS "ugc" (blast-radius, D-1.4.c)', () => {
    const wrapper = mountForm({ mode: 'edit' })
    const options = getSelectOptions(wrapper, '#type_mission')
    expect(options.some((o) => o.value === 'ugc')).toBe(false)
  })

  it('3. sélection UGC → bloc dotation + récap visibles, budget + hint + champs de tournage masqués', async () => {
    const wrapper = mountForm({ mode: 'create' })

    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-dotation-fields"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="commission-breakdown"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="budget-input"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="pricing-hint"]').exists()).toBe(false)
    // Champs de tournage masqués pour l'UGC (D-8.1.e), date limite conservée (AC1)
    expect(wrapper.find('[data-testid="lieu-select"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="duree-select"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="date-tournage-input"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="date-limite-input"]').exists()).toBe(true)
  })

  it('4. en UGC PRODUIT-SEUL, le CTA affiche "Payer la commission"', async () => {
    const wrapper = mountForm({ mode: 'create' })

    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()

    expect(wrapper.find('[data-testid="submit-button"]').text()).toContain('Payer la commission')
  })

  it('4b. en UGC HYBRIDE, le CTA repasse à "Publier la mission" (publication gratuite, commission sur le cash à l\'acceptation)', async () => {
    const wrapper = mountForm({ mode: 'create' })

    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()
    await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
    await flushPromises()

    const cta = wrapper.find('[data-testid="submit-button"]').text()
    expect(cta).toContain('Publier la mission')
    expect(cta).not.toContain('Payer la commission')
  })

  it('5. UGC product verrouille "2 vidéos" ; hybrid révèle nombre_videos + rémunération', async () => {
    const wrapper = mountForm({ mode: 'create' })

    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()

    expect(wrapper.text()).toContain('2 vidéos')
    expect(wrapper.find('#nombre_videos').exists()).toBe(false)
    expect(wrapper.find('#montant_remuneration').exists()).toBe(false)

    await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('#nombre_videos').exists()).toBe(true)
    expect(wrapper.find('#montant_remuneration').exists()).toBe(true)
  })

  it('5b. UGC création sans photo : bouton actif, focus sur l’ajout, erreur effacée par une photo', async () => {
    const wrapper = mountForm({ mode: 'create', attachTo: document.body })

    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()
    await fillStandardFields(wrapper)
    await wrapper.find('#nom_produit').setValue('Sérum éclat')
    await wrapper.find('#valeur_produit').setValue('25000')
    await flushPromises()

    expect(wrapper.find('[data-testid="submit-button"]').attributes('disabled')).toBeUndefined()

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(wrapper.get('[data-testid="add-product-photo"]').element)

    await attachProductPhoto(wrapper)

    expect(wrapper.find('[data-testid="product-photos-error"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('5d. champs invalides et aucune photo : l’erreur photo s’affiche aussi', async () => {
    const wrapper = mountForm({ mode: 'create', attachTo: document.body })
    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="product-photos-error"]').exists()).toBe(true)
    expect(document.activeElement).toBe(wrapper.get('#titre').element)
    wrapper.unmount()
  })

  it('5e. erreur de champ renvoyée par le serveur : focus sur ce champ', async () => {
    createMissionMock.mockResolvedValue({ success: false, errors: { valeur_produit: ['Valeur refusée'] } })
    const wrapper = mountForm({ mode: 'create', attachTo: document.body })
    await fillValidUgcForm(wrapper)

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock).toHaveBeenCalledTimes(1)
    expect(document.activeElement).toBe(wrapper.get('#valeur_produit').element)
    wrapper.unmount()
  })

  it('5f. pendant l’envoi par la page (champs désactivés) : le focus attend leur réactivation', async () => {
    const wrapper = mountForm({ mode: 'edit', attachTo: document.body })
    await wrapper.setProps({ isSubmitting: true })

    await wrapper.find('form').trigger('submit')
    await waitForValidation()
    expect(document.activeElement).toBe(document.body)

    await wrapper.setProps({ isSubmitting: false })
    await flushPromises()

    expect(document.activeElement).toBe(wrapper.get('#titre').element)
    wrapper.unmount()
  })

  it('5c. UGC création sans photo : soumission bloquée + erreur française sous l\'uploader', async () => {
    const wrapper = mountForm({ mode: 'create' })

    await setSelectValue(wrapper, '#type_mission', 'ugc')
    await flushPromises()
    await fillStandardFields(wrapper)
    await wrapper.find('#nom_produit').setValue('Sérum éclat')
    await wrapper.find('#valeur_produit').setValue('25000')
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="product-photos-error"]').text()).toContain(
      'Au moins une photo du produit est requise.',
    )
  })

  it('6. soumission UGC product → payload SANS budget ni champs hybrides', async () => {
    const wrapper = mountForm({ mode: 'create' })

    await fillValidUgcForm(wrapper)
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock).toHaveBeenCalledTimes(1)
    const payload = createMissionMock.mock.calls[0][0]
    expect(payload).toMatchObject({
      type_mission: 'ugc',
      type_compensation: 'product',
      nom_produit: 'Sérum éclat',
      valeur_produit: 25000,
    })
    expect(payload).not.toHaveProperty('budget')
    expect(payload).not.toHaveProperty('nombre_videos')
    expect(payload).not.toHaveProperty('montant_remuneration')
    // Champs de tournage jamais envoyés pour l'UGC (D-8.1.e, AC2)
    expect(payload).not.toHaveProperty('date_tournage')
    expect(payload).not.toHaveProperty('lieu')
    expect(payload).not.toHaveProperty('duree')
    expect(wrapper.emitted('success')).toBeTruthy()
  })

  it('7. soumission UGC hybride → payload avec nombre_videos + montant_remuneration', async () => {
    const wrapper = mountForm({ mode: 'create' })

    await fillValidUgcForm(wrapper, { hybrid: true })
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock).toHaveBeenCalledTimes(1)
    const payload = createMissionMock.mock.calls[0][0]
    expect(payload).toMatchObject({
      type_mission: 'ugc',
      type_compensation: 'hybrid',
      valeur_produit: 25000,
      nombre_videos: 3,
      montant_remuneration: 15000,
    })
    expect(payload).not.toHaveProperty('budget')
    // Champs de tournage jamais envoyés pour l'UGC (D-8.1.e, AC2)
    expect(payload).not.toHaveProperty('date_tournage')
    expect(payload).not.toHaveProperty('lieu')
    expect(payload).not.toHaveProperty('duree')
  })

  it('8. mode create type standard : pas de champs UGC, CTA "Publier la mission", budget présent', () => {
    const wrapper = mountForm({ mode: 'create' })

    expect(wrapper.find('[data-testid="ugc-dotation-fields"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="commission-breakdown"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="budget-input"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="submit-button"]').text()).toContain('Publier la mission')
  })

  it('9. une erreur 422 sur un champ UGC est mappée inline (validFields étendu — AC7)', async () => {
    createMissionMock.mockResolvedValue({
      success: false,
      errors: { valeur_produit: ['Valeur produit invalide côté serveur'] },
    })
    const wrapper = mountForm({ mode: 'create' })

    await fillValidUgcForm(wrapper)
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-testid="valeur_produit-error"]').text()).toContain(
      'Valeur produit invalide côté serveur',
    )
  })

  it('9b. preuve de prix (#315) : le lien part avec la mission, une erreur 422 s’affiche sous le bloc', async () => {
    createMissionMock.mockResolvedValue({
      success: false,
      errors: { price_proofs: ['Vous pouvez joindre au plus 5 preuves de prix, fichiers et liens réunis.'] },
    })
    const wrapper = mountForm({ mode: 'create' })

    await fillValidUgcForm(wrapper)
    await wrapper.find('[data-testid="price-proof-add-link"]').trigger('click')
    await wrapper.find('[data-testid="price-proof-link-input"]').setValue('https://boutique.bj/tarifs')
    await wrapper.find('[data-testid="price-proof-link-confirm"]').trigger('click')
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock.mock.calls[0]![0]).toMatchObject({ price_proof_links: ['https://boutique.bj/tarifs'] })
    expect(wrapper.find('[data-testid="price-proof-error"]').text()).toBe(
      'Vous pouvez joindre au plus 5 preuves de prix, fichiers et liens réunis.',
    )
  })

  it('10. une erreur 422 sur type_compensation est affichée sous le toggle (AC7)', async () => {
    createMissionMock.mockResolvedValue({
      success: false,
      errors: { type_compensation: ['Type de compensation invalide côté serveur'] },
    })
    const wrapper = mountForm({ mode: 'create' })

    await fillValidUgcForm(wrapper)
    await wrapper.find('form').trigger('submit')
    await waitForValidation()

    expect(createMissionMock).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-testid="type_compensation-error"]').text()).toContain(
      'Type de compensation invalide côté serveur',
    )
  })
})
