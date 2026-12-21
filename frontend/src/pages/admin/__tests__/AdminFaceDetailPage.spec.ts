import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AdminFaceData } from '@/features/admin/services/adminFacesApi'
import AdminFaceDetailPage from '../AdminFaceDetailPage.vue'

const mockFetchFace = vi.fn()
const mockUpdateFace = vi.fn()
const mockToggleActive = vi.fn()
const mockDeleteFace = vi.fn()
const mockToastSuccess = vi.fn()
const mockToastError = vi.fn()
const mockToastWarning = vi.fn()
const mockToastInfo = vi.fn()

let faceRef = ref<AdminFaceData | null>(null)
let isLoadingRef = ref(false)
let errorRef = ref<string | null>(null)

vi.mock('@/features/admin/composables/useAdminFaces', () => ({
  useAdminFaces: () => ({
    face: faceRef,
    isLoading: isLoadingRef,
    error: errorRef,
    fetchFace: mockFetchFace,
    updateFace: mockUpdateFace,
    toggleActive: mockToggleActive,
    deleteFace: mockDeleteFace,
  }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    success: mockToastSuccess,
    error: mockToastError,
    warning: mockToastWarning,
    info: mockToastInfo,
  }),
}))

function makeFace(overrides: Partial<AdminFaceData> = {}): AdminFaceData {
  return {
    id: 1,
    nom: 'Doe',
    prenom: 'Jane',
    username: 'jane-doe',
    bio: 'Bio test',
    ville: 'Cotonou',
    pays: 'Bénin',
    whatsapp_number: '+22997000000',
    categories: [{ value: 'acteur', label: 'Acteur' }],
    niches: [{ value: 'beaute', label: 'Beauté' }],
    is_available: true,
    is_exclusive: false,
    subscription_tier: 'elite',
    exclusive_slots_taken: 1,
    exclusive_slots_max: 4,
    profile_completion_percentage: 80,
    profile_completion_missing: [],
    profile_completion_is_complete: false,
    average_rating: 4.5,
    ratings_count: 12,
    profile_photo_url: null,
    thumbnail_url: null,
    presentation_video_url: null,
    presentation_video_thumbnail_url: null,
    taille: null,
    poids: null,
    tarif_horaire: null,
    tarif_journalier: null,
    formatted_tarif_horaire: null,
    formatted_tarif_journalier: null,
    formatted_location: 'Cotonou, Bénin',
    photos: [],
    experiences: [],
    photos_count: 0,
    experiences_count: 0,
    created_at: '2026-04-05T12:00:00Z',
    updated_at: '2026-04-05T12:00:00Z',
    email: 'jane@example.com',
    is_active: true,
    ...overrides,
  }
}

async function mountPage(face: AdminFaceData) {
  faceRef.value = face
  isLoadingRef.value = false
  errorRef.value = null

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/faces', name: 'admin-faces-list', component: { template: '<div>List</div>' } },
      { path: '/admin/faces/:id', name: 'admin-face-detail', component: AdminFaceDetailPage },
    ],
  })

  await router.push('/admin/faces/1')
  await router.isReady()

  const wrapper = mount(AdminFaceDetailPage, {
    global: {
      plugins: [router],
      stubs: {
        ConfirmModal: {
          name: 'ConfirmModal',
          props: ['isOpen', 'title', 'message', 'confirmText', 'variant'],
          emits: ['confirm', 'cancel'],
          template: '<div><slot /></div>',
        },
        AdminFaceSubscriptionSection: {
          template: '<div data-testid="admin-face-subscription-section-stub" />',
        },
      },
    },
  })

  await flushPromises()

  return { wrapper, router }
}

describe('AdminFaceDetailPage', () => {
  beforeEach(() => {
    faceRef = ref<AdminFaceData | null>(null)
    isLoadingRef = ref(false)
    errorRef = ref<string | null>(null)
    mockFetchFace.mockReset()
    mockUpdateFace.mockReset()
    mockToggleActive.mockReset()
    mockDeleteFace.mockReset()
    mockToastSuccess.mockReset()
    mockToastError.mockReset()
    mockToastWarning.mockReset()
    mockToastInfo.mockReset()
  })

  it('shows the exclusivity pill and the slot counter in read-only mode when the face is exclusive', async () => {
    const { wrapper } = await mountPage(makeFace({ is_exclusive: true, exclusive_slots_taken: 3 }))

    const badge = wrapper.get('[data-testid="exclusive-badge"]')

    expect(badge.text()).toContain('En tête de la page 1')
    expect(wrapper.get('[data-testid="exclusive-slots"]').text()).toBe('3 / 4 places prises')
    expect(wrapper.text()).toContain('Exclusivité Élite')
  })

  it('shows a grey "Non" pill and the slot counter when the face is not exclusive', async () => {
    const { wrapper } = await mountPage(makeFace({ is_exclusive: false, exclusive_slots_taken: 2 }))

    expect(wrapper.get('[data-testid="exclusive-badge"]').text()).toBe('Non')
    expect(wrapper.get('[data-testid="exclusive-slots"]').text()).toBe('2 / 4 places prises')
  })

  it('shows a grey "Non" pill on a flagged face that is no longer Élite', async () => {
    const { wrapper } = await mountPage(makeFace({ is_exclusive: true, subscription_tier: 'pro' }))

    const badge = wrapper.get('[data-testid="exclusive-badge"]')
    expect(badge.text()).toBe('Non')
    expect(badge.classes()).toContain('bg-gray-100')
  })

  it('keeps the retired labels out of the edit form', async () => {
    const { wrapper } = await mountPage(makeFace({ is_exclusive: true }))
    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    expect(wrapper.text()).not.toContain('En vedette')
    expect(wrapper.text()).not.toContain('Mise en avant')
  })

  it('enables the checkbox with the slot counter as help text for an Elite face', async () => {
    const { wrapper } = await mountPage(makeFace({ exclusive_slots_taken: 2 }))
    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    const checkbox = wrapper.get('[data-testid="edit-exclusive"]')
    expect(checkbox.attributes('disabled')).toBeUndefined()
    expect(wrapper.get('[data-testid="exclusive-help"]').text()).toBe(
      'Place la Face en tête de la page 1. 2 / 4 places prises.',
    )
    const helpId = wrapper.get('[data-testid="exclusive-help"]').attributes('id')
    expect(checkbox.attributes('aria-describedby')).toContain(helpId)
    expect(wrapper.get('label[for="edit-exclusive"]').text()).toContain('Exclusivité Élite')
  })

  it.each([
    ['free', 'Découverte'],
    ['starter', 'Starter'],
    ['pro', 'Pro'],
  ] as const)('disables the checkbox for a %s face and names its tier', async (tier, label) => {
    const { wrapper } = await mountPage(makeFace({ subscription_tier: tier }))
    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    expect(wrapper.get('[data-testid="edit-exclusive"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="exclusive-help"]').text()).toBe(
      `Réservée aux Faces Élite. Cette Face est ${label}.`,
    )
  })

  it('disables the checkbox when the 4 slots are taken and the face does not hold one', async () => {
    const { wrapper } = await mountPage(makeFace({ exclusive_slots_taken: 4 }))
    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    expect(wrapper.get('[data-testid="edit-exclusive"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="exclusive-help"]').text()).toBe(
      'Les 4 places sont prises. Retirez d\u2019abord l\u2019exclusivité d\u2019une autre Face.',
    )
  })

  it('lets a face that holds a slot uncheck it even when the 4 slots are taken', async () => {
    mockUpdateFace.mockResolvedValue({ success: true, message: 'ok' })
    const { wrapper } = await mountPage(makeFace({ is_exclusive: true, exclusive_slots_taken: 4 }))
    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    const checkbox = wrapper.get('[data-testid="edit-exclusive"]')
    expect(checkbox.attributes('disabled')).toBeUndefined()
    await checkbox.setValue(false)
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    expect(mockUpdateFace).toHaveBeenCalledWith('1', { is_exclusive: false })
  })

  it('shows the server is_exclusive error under the checkbox and keeps the other edits', async () => {
    mockUpdateFace.mockResolvedValue({
      success: false,
      message: 'Les données fournies sont invalides.',
      errors: { is_exclusive: ['Les 4 places d\u2019exclusivité Élite sont prises. Retirez d\u2019abord une exclusivité.'] },
    })
    const { wrapper } = await mountPage(makeFace())
    await wrapper.get('[data-testid="edit-button"]').trigger('click')
    await wrapper.get('[data-testid="edit-exclusive"]').setValue(true)
    await wrapper.get('[data-testid="edit-prenom"]').setValue('Nouveau prénom')
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    const error = wrapper.get('[data-testid="exclusive-error"]')
    expect(error.text()).toContain('Les 4 places')
    expect(error.attributes('aria-live')).toBe('polite')
    expect((wrapper.get('[data-testid="edit-prenom"]').element as HTMLInputElement).value).toBe('Nouveau prénom')
    expect((wrapper.get('[data-testid="edit-exclusive"]').element as HTMLInputElement).checked).toBe(true)
  })

  it('turns the counter to 4 / 4 on EXCLUSIVITY_SLOTS_FULL without reloading, and keeps what was typed', async () => {
    mockUpdateFace.mockResolvedValue({
      success: false,
      message: 'Les données fournies ne sont pas valides',
      code: 'EXCLUSIVITY_SLOTS_FULL',
      errors: { is_exclusive: ['Les 4 places d\u2019exclusivité Élite sont prises. Retirez d\u2019abord une exclusivité.'] },
    })
    const { wrapper } = await mountPage(makeFace({ exclusive_slots_taken: 3 }))
    mockFetchFace.mockClear()
    await wrapper.get('[data-testid="edit-button"]').trigger('click')
    await wrapper.get('[data-testid="edit-exclusive"]').setValue(true)
    await wrapper.get('[data-testid="edit-prenom"]').setValue('Nouveau prénom')
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="edit-exclusive"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="exclusive-help"]').text()).toBe(
      'Les 4 places sont prises. Retirez d\u2019abord l\u2019exclusivité d\u2019une autre Face.',
    )
    expect(wrapper.get('[data-testid="exclusive-help"]').attributes('aria-live')).toBe('polite')
    expect(wrapper.get('[data-testid="exclusive-error"]').text()).toBe('')
    expect(wrapper.text()).not.toContain('Rechargez la fiche')
    expect(wrapper.text()).not.toContain('Une autre Face vient de prendre')
    expect(mockFetchFace).not.toHaveBeenCalled()
    expect((wrapper.get('[data-testid="edit-prenom"]').element as HTMLInputElement).value).toBe('Nouveau prénom')
    expect(wrapper.find('[data-testid="save-button"]').exists()).toBe(true)
  })

  it('unticks the refused exclusivity so a retry does not resend it', async () => {
    mockUpdateFace
      .mockResolvedValueOnce({
        success: false,
        message: 'Les données fournies ne sont pas valides',
        code: 'EXCLUSIVITY_SLOTS_FULL',
        errors: { is_exclusive: ['Les 4 places d\u2019exclusivité Élite sont prises. Retirez d\u2019abord une exclusivité.'] },
      })
      .mockResolvedValueOnce({ success: true, message: 'ok' })
    const { wrapper } = await mountPage(makeFace({ exclusive_slots_taken: 3 }))
    await wrapper.get('[data-testid="edit-button"]').trigger('click')
    await wrapper.get('[data-testid="edit-exclusive"]').setValue(true)
    await wrapper.get('[data-testid="edit-prenom"]').setValue('Nouveau prénom')
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    expect((wrapper.get('[data-testid="edit-exclusive"]').element as HTMLInputElement).checked).toBe(false)

    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    expect(mockUpdateFace).toHaveBeenLastCalledWith('1', { prenom: 'Nouveau prénom' })
  })

  it('accorde « Stature » au féminin quand elle manque', async () => {
    const { wrapper } = await mountPage(makeFace({ taille: null }))

    expect(wrapper.text()).toMatch(/Stature\s*Non renseignée/)
  })

  it('labels the disabled exclusivity box without an opacity class and aligns the availability box at the start', async () => {
    const { wrapper } = await mountPage(makeFace({ exclusive_slots_taken: 4 }))
    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    const exclusiveLabel = wrapper.get('label[for="edit-exclusive"]')
    expect(wrapper.get('[data-testid="edit-exclusive"]').attributes('disabled')).toBeDefined()
    expect(exclusiveLabel.classes()).toContain('cursor-not-allowed')
    expect(exclusiveLabel.classes().filter((c) => c.startsWith('opacity-'))).toEqual([])
    expect(wrapper.get('[data-testid="edit-availability"]').element.closest('label')?.classList.contains('self-start')).toBe(true)
  })

  it('keeps the server message when the grant is refused for another reason (lock held)', async () => {
    mockUpdateFace.mockResolvedValue({
      success: false,
      message: 'Les données fournies ne sont pas valides',
      code: 'VALIDATION_ERROR',
      errors: { is_exclusive: ['Une autre exclusivité Élite est en cours d\'attribution. Réessayez dans un instant.'] },
    })
    const { wrapper } = await mountPage(makeFace({ exclusive_slots_taken: 3 }))
    await wrapper.get('[data-testid="edit-button"]').trigger('click')
    await wrapper.get('[data-testid="edit-exclusive"]').setValue(true)
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="exclusive-error"]').text()).toBe(
      'Une autre exclusivité Élite est en cours d\'attribution. Réessayez dans un instant.',
    )
  })

  it('includes is_exclusive in the update payload when the checkbox changes', async () => {
    mockUpdateFace.mockResolvedValue({
      success: true,
      message: 'Profil Face mis à jour avec succès',
    })

    const { wrapper } = await mountPage(makeFace({ is_exclusive: false }))

    await wrapper.get('[data-testid="edit-button"]').trigger('click')
    await wrapper.get('[data-testid="edit-exclusive"]').setValue(true)
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    expect(mockUpdateFace).toHaveBeenCalledWith('1', { is_exclusive: true })
    expect(mockToastSuccess).toHaveBeenCalled()
  })

  it('renders pays as a select dropdown in edit mode', async () => {
    const { wrapper } = await mountPage(makeFace())

    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    const paysField = wrapper.get('[data-testid="edit-pays"]')

    expect(paysField.element.tagName).toBe('SELECT')
    expect((paysField.element as HTMLSelectElement).value).toBe('Bénin')
  })

  it('preserves a legacy free-text pays value in the admin dropdown', async () => {
    const legacyPays = 'Benin Republic'
    const { wrapper } = await mountPage(makeFace({ pays: legacyPays, formatted_location: legacyPays }))

    await wrapper.get('[data-testid="edit-button"]').trigger('click')

    const paysField = wrapper.get('[data-testid="edit-pays"]')
    const optionValues = Array.from((paysField.element as HTMLSelectElement).options).map((option) => option.value)

    expect((paysField.element as HTMLSelectElement).value).toBe(legacyPays)
    expect(optionValues).toContain(legacyPays)
  })

  it('displays email with mailto link when face has email', async () => {
    const { wrapper } = await mountPage(makeFace({ email: 'jane@example.com' }))

    const section = wrapper.get('[data-testid="personal-info-section"]')
    const emailLink = section.find('a[href="mailto:jane@example.com"]')

    expect(emailLink.exists()).toBe(true)
    expect(emailLink.text()).toBe('jane@example.com')
  })

  it('displays dash when face has no email', async () => {
    const { wrapper } = await mountPage(makeFace({ email: undefined }))

    const section = wrapper.get('[data-testid="personal-info-section"]')
    const emailLink = section.find('a[href^="mailto:"]')

    expect(emailLink.exists()).toBe(false)

    const emailDts = section.findAll('dt').filter((dt) => dt.text().includes('Email'))
    expect(emailDts.length).toBe(1)
    const dd = emailDts[0].element.parentElement!.querySelector('dd')!
    expect(dd.textContent?.trim()).toBe('—')
  })

  it('keeps email visible after a successful save', async () => {
    mockUpdateFace.mockImplementation(async () => {
      faceRef.value = makeFace({
        prenom: 'Janette',
        email: 'jane@example.com',
      })

      return {
        success: true,
        message: 'Profil Face mis à jour avec succès',
      }
    })

    const { wrapper } = await mountPage(makeFace({ email: 'jane@example.com' }))

    await wrapper.get('[data-testid="edit-button"]').trigger('click')
    await wrapper.get('[data-testid="edit-prenom"]').setValue('Janette')
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    const section = wrapper.get('[data-testid="personal-info-section"]')
    const emailLink = section.find('a[href="mailto:jane@example.com"]')

    expect(emailLink.exists()).toBe(true)
    expect(section.text()).toContain('Janette')
  })

  it('does not clear ville when only toggling featured on a non-Benin profile', async () => {
    mockUpdateFace.mockResolvedValue({
      success: true,
      message: 'Profil Face mis à jour avec succès',
    })

    const { wrapper } = await mountPage(
      makeFace({
        pays: 'France',
        ville: 'Paris',
        is_exclusive: false,
      }),
    )

    await wrapper.get('[data-testid="edit-button"]').trigger('click')
    await wrapper.get('[data-testid="edit-exclusive"]').setValue(true)
    await wrapper.get('[data-testid="save-button"]').trigger('click')
    await flushPromises()

    expect(mockUpdateFace).toHaveBeenCalledWith('1', { is_exclusive: true })
  })

  it('liste les vidéos du portfolio et marque la vidéo verrouillée', async () => {
    const { wrapper } = await mountPage(
      makeFace({
        videos: [
          { id: 'u1', type: 'ugc', video_url: 'https://x/u1.mp4', thumbnail_url: null, position: 1 },
          { id: 'a1', type: 'acting', video_url: 'https://x/a1.mp4', thumbnail_url: 'https://x/a1.jpg', position: 1 },
          { id: 'a2', type: 'acting', video_url: 'https://x/a2.mp4', thumbnail_url: null, position: 2, is_locked: true, lock_reason: 'tier' },
        ],
      }),
    )

    const box = wrapper.get('[data-testid="portfolio-videos"]')
    expect(box.text()).toContain('Vidéos du portfolio')
    expect(box.get('[data-testid="portfolio-video-0"]').text()).toContain("Vidéo d'acting")
    expect(box.get('[data-testid="portfolio-video-1"]').text()).toContain("Vidéo d'acting 2")
    expect(box.get('[data-testid="portfolio-video-1"]').text()).toContain('Non visible : palier actuel')
    expect(box.get('[data-testid="portfolio-video-2"]').text()).toContain('Vidéo UGC')
    expect(box.get('[data-testid="portfolio-video-0"]').text()).not.toContain('Non visible')
    expect(wrapper.find('[data-testid="acting-video"]').exists()).toBe(false)
  })

  it('la fenêtre admin lit la version légère et bascule sur l\'original HD (portfolio et présentation)', async () => {
    const { wrapper } = await mountPage(
      makeFace({
        presentation_video_url: 'https://x/p-light.mp4',
        presentation_video_hd_url: 'https://x/p.mp4',
        videos: [
          { id: 'a1', type: 'acting', video_url: 'https://x/a1-light.mp4', video_hd_url: 'https://x/a1.mp4', thumbnail_url: null, position: 1 },
        ],
      }),
    )

    await wrapper.get('[data-testid="portfolio-video-0"] button').trigger('click')
    let modal = document.body.querySelector('[data-testid="video-modal"]') as HTMLElement
    expect(modal.querySelector('video')?.getAttribute('src')).toBe('https://x/a1-light.mp4')
    ;(modal.querySelector('[data-testid="video-hd-toggle"]') as HTMLButtonElement).click()
    await flushPromises()
    expect(modal.querySelector('video')?.getAttribute('src')).toBe('https://x/a1.mp4')
    ;(modal.querySelector('button') as HTMLButtonElement).click()
    await flushPromises()

    await wrapper.get('[data-testid="presentation-video"] button').trigger('click')
    modal = document.body.querySelector('[data-testid="video-modal"]') as HTMLElement
    expect(modal.querySelector('video')?.getAttribute('src')).toBe('https://x/p-light.mp4')
    ;(modal.querySelector('[data-testid="video-hd-toggle"]') as HTMLButtonElement).click()
    await flushPromises()
    expect(modal.querySelector('video')?.getAttribute('src')).toBe('https://x/p.mp4')
  })

  it('la fenêtre admin sans version HD lit src sans bouton HD', async () => {
    const { wrapper } = await mountPage(
      makeFace({
        videos: [{ id: 'a1', type: 'acting', video_url: 'https://x/a1.mp4', thumbnail_url: null, position: 1 }],
      }),
    )

    await wrapper.get('[data-testid="portfolio-video-0"] button').trigger('click')
    const modal = document.body.querySelector('[data-testid="video-modal"]') as HTMLElement
    expect(modal.querySelector('video')?.getAttribute('src')).toBe('https://x/a1.mp4')
    expect(modal.querySelector('[data-testid="video-hd-toggle"]')).toBeNull()
  })

  it("affiche l'état vide quand il n'y a aucune vidéo de portfolio", async () => {
    const { wrapper } = await mountPage(makeFace({ videos: [] }))

    expect(wrapper.get('[data-testid="portfolio-videos"]').text()).toContain('Pas de vidéo')
  })

  describe('suppression du compte', () => {
    const message =
      'Les informations personnelles de Awa Test seront effacées et la connexion à ce compte sera impossible. Ses paiements restent dans la comptabilité, sans son nom. Cette action est irréversible.'

    async function confirmDeletion() {
      const { wrapper, router } = await mountPage(makeFace({ prenom: 'Awa', nom: 'Test' }))
      await wrapper.get('[data-testid="delete-button"]').trigger('click')
      const modal = wrapper.findAllComponents({ name: 'ConfirmModal' }).find((m) => m.props('variant') === 'danger')!
      return { wrapper, router, modal }
    }

    it('shows what is erased and what stays before deleting', async () => {
      const { modal } = await confirmDeletion()

      expect(modal.props()).toMatchObject({
        isOpen: true,
        title: 'Supprimer ce compte\u00A0?',
        message,
        confirmText: 'Supprimer le compte',
      })
      expect(mockDeleteFace).not.toHaveBeenCalled()
    })

    it('goes back to the list once the account is deleted', async () => {
      mockDeleteFace.mockResolvedValue({ success: true, message: 'Compte supprimé' })
      const { router, modal } = await confirmDeletion()

      modal.vm.$emit('confirm')
      await flushPromises()

      expect(mockToastSuccess).toHaveBeenCalledWith('Compte supprimé')
      expect(router.currentRoute.value.name).toBe('admin-faces-list')
    })

    it('keeps the reason given by the server on screen when the deletion is refused', async () => {
      const reason = 'Un litige UGC est ouvert sur un deal de ce compte\u00A0: tranchez-le avant de supprimer le profil.'
      mockDeleteFace.mockResolvedValue({ success: false, message: reason })
      const { wrapper, router, modal } = await confirmDeletion()

      modal.vm.$emit('confirm')
      await flushPromises()

      expect(wrapper.get('[data-testid="delete-error"]').element.textContent).toContain(reason)
      expect(wrapper.get('[data-testid="delete-error"]').attributes('role')).toBe('alert')
      expect(wrapper.get('[data-testid="delete-button"]').attributes('disabled')).toBeUndefined()
      expect(router.currentRoute.value.name).toBe('admin-face-detail')
      expect(mockToastSuccess).not.toHaveBeenCalled()
    })
  })

  describe('compte déjà supprimé', () => {
    const actions = ['toggle-active-button', 'edit-button', 'delete-button']

    it('says the account is deleted instead of offering to change it', async () => {
      const { wrapper } = await mountPage(makeFace({ anonymized_at: '2026-12-01T10:00:00Z', is_active: true }))

      expect(wrapper.get('[data-testid="account-deleted"]').text()).toBe('Compte supprimé')
      for (const action of [...actions, 'status-badge']) {
        expect(wrapper.find(`[data-testid="${action}"]`).exists()).toBe(false)
      }
    })

    it('keeps the actions on an account that is not deleted', async () => {
      const { wrapper } = await mountPage(makeFace({ anonymized_at: null, is_active: false }))

      expect(wrapper.find('[data-testid="account-deleted"]').exists()).toBe(false)
      for (const action of [...actions, 'status-badge']) {
        expect(wrapper.find(`[data-testid="${action}"]`).exists()).toBe(true)
      }
    })
  })
})
