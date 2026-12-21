import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

// The view schedules work at mount (useScrollReveal's 50ms init timer): every
// wrapper is unmounted after each test (enableAutoUnmount in test-setup.ts).
import type { Ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import type { User } from '@/features/auth/types'
import { publicApi } from '@/features/public/services/publicApi'
import PublicFaceProfileView from '../PublicFaceProfileView.vue'
import * as publicFacesApi from '@/features/public/services/publicFacesApi'
import type { PublicFaceProfile } from '@/features/public/services/publicFacesApi'

// Shared, controllable access state so individual tests can drive a bookable
// (producer_with_access + available + priced) view to exercise the booking flow.
const accessHolder = vi.hoisted(
  () =>
    ({ accessLevel: null, fullProfile: null, isLoadingFullProfile: null }) as {
      accessLevel: Ref<string> | null
      fullProfile: Ref<Record<string, unknown> | null> | null
      isLoadingFullProfile: Ref<boolean> | null
    },
)

// Mock route params - mutable for different test scenarios
const mockParams: Record<string, string> = { username: 'adjoua' }
const mockQuery: Record<string, string> = {}
// Mutable so a test can put the view under the producer frontier
// (/producer/faces/:username) and exercise the frontier-aware back link.
let mockFullPath = '/faces/adjoua'
const mockRouter = {
  push: vi.fn(),
}

vi.mock('vue-router', () => ({
  useRoute: () => ({
    params: mockParams,
    query: mockQuery,
    get fullPath() {
      return mockFullPath
    },
  }),
  useRouter: () => mockRouter,
  RouterLink: {
    name: 'RouterLink',
    template: '<a :href="to" v-bind="$attrs"><slot /></a>',
    props: ['to'],
  },
}))

vi.mock('@vueuse/core', () => ({
  useTitle: vi.fn(),
}))

vi.mock('@/features/public/services/publicFacesApi', async () => {
  const actual = await vi.importActual<typeof publicFacesApi>(
    '@/features/public/services/publicFacesApi'
  )
  return {
    ...actual,
    fetchPublicFaceProfile: vi.fn(),
  }
})

// Disponibilités vues par un Producteur : l'API est simulée, le calendrier a ses propres tests.
vi.mock('@/features/agenda/services/agendaApi', () => ({
  agendaApi: {
    getAgenda: vi.fn(),
    updateUnavailableDays: vi.fn(),
    getFaceAvailability: vi.fn().mockResolvedValue({
      data: { from: '2026-11-01', to: '2026-11-30', today: '2026-11-08', unavailable_days: [] },
    }),
  },
}))

vi.mock('@/components/ui/skeleton', () => ({
  Skeleton: { template: '<div class="skeleton"></div>' },
}))

vi.mock('@/components/report/ReportButton.vue', () => ({
  default: {
    template: '<button data-testid="report-button">{{ label }}</button>',
    props: ['reportableType', 'reportableId', 'label'],
  },
}))

// Mock usePublicFaceAccess (uses Pinia's useAuthStore) — returns shared refs so tests can drive state.
vi.mock('@/features/public/composables/usePublicFaceAccess', async () => {
  const { ref } = await import('vue')
  accessHolder.accessLevel = ref('guest')
  accessHolder.fullProfile = ref(null)
  accessHolder.isLoadingFullProfile = ref(false)
  return {
    usePublicFaceAccess: () => ({
      accessLevel: accessHolder.accessLevel,
      fullProfile: accessHolder.fullProfile,
      isLoadingFullProfile: accessHolder.isLoadingFullProfile,
    }),
  }
})

// Mock publicApi (for reviews)
vi.mock('@/features/public/services/publicApi', () => ({
  publicApi: {
    getFaceReviews: vi.fn().mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
  },
}))

// Mock sub-components to avoid deep rendering
vi.mock('@/features/public/components/ProfilePhotoSection.vue', () => ({
  default: {
    template: '<div data-testid="profile-photo-section"></div>',
    props: ['photoUrl', 'prenom', 'isAvailable', 'hasAlbumPhotos', 'albumPhotosCount', 'showAlbumLock'],
  },
}))
vi.mock('@/features/public/components/ProfileInfoSection.vue', () => ({
  default: {
    template: '<div data-testid="profile-info-section">{{ prenom }}</div>',
    props: ['prenom', 'ville', 'categories', 'niches', 'averageRating', 'ratingsCount', 'hasVideos', 'videosCount', 'accessLevel'],
  },
}))
vi.mock('@/features/public/components/LockedContentTeaser.vue', () => ({
  default: {
    template: '<div data-testid="locked-content-teaser">{{ title }}</div>',
    props: ['icon', 'title', 'description', 'ctaText', 'ctaLink'],
  },
}))
vi.mock('@/features/candidature/components/CandidateVideosSection.vue', () => ({
  default: { template: '<div data-testid="videos-section"></div>', props: ['candidate'] },
}))
vi.mock('@/features/candidature/components/CandidatePhotoGallery.vue', () => ({
  default: { template: '<div></div>', props: ['candidateId'] },
}))
vi.mock('@/features/candidature/components/CandidateInfoSection.vue', () => ({
  default: { template: '<div></div>', props: ['candidate'] },
}))
vi.mock('@/features/candidature/components/CandidateExperiencesSection.vue', () => ({
  default: { template: '<div data-testid="experiences-section"></div>', props: ['experiences'] },
}))
vi.mock('@/features/candidature/components/CandidateResumeSummary.vue', () => ({
  default: {
    template: '<div data-testid="candidate-resume-summary"></div>',
    props: ['candidate', 'tarifHoraire', 'tarifJournalier'],
  },
}))
vi.mock('@/components/RatingDisplay.vue', () => ({
  default: { template: '<div></div>', props: ['rating', 'count'] },
}))
vi.mock('@/components/ReviewsList.vue', () => ({
  default: { template: '<div data-testid="reviews-list"></div>', props: ['reviews', 'isLoading'] },
}))
vi.mock('@/features/booking/components/BookingFormSheet.vue', () => ({
  __esModule: true,
  default: {
    template: '<div data-testid="booking-form-sheet" :data-clothing-sizes="JSON.stringify(clothingSizes)"></div>',
    props: ['isOpen', 'faceId', 'faceName', 'tarifHoraire', 'tarifJournalier', 'clothingSizes'],
  },
}))

// Mock lucide-vue-next
vi.mock('lucide-vue-next', () => {
  const m = (name: string) => ({
    name,
    template: `<svg data-testid="${name}-icon"></svg>`,
    props: ['size', 'class'],
  })
  return {
    ChevronLeft: m('ChevronLeft'),
    ChevronRight: m('ChevronRight'),
    AlertCircle: m('AlertCircle'),
    RefreshCw: m('RefreshCw'),
    UserX: m('UserX'),
    FileText: m('FileText'),
    Banknote: m('Banknote'),
    Megaphone: m('Megaphone'),
    Lock: m('Lock'),
    CalendarPlus: m('CalendarPlus'),
  }
})

const mockProfile: PublicFaceProfile = {
  id: 1,
  username: 'adjoua',
  prenom: 'Adjoua',
  nom: 'Dossou',
  ville: 'Cotonou',
  categories: [{ value: 'acteur', label: 'Acteur' }],
  is_available: true,
  profile_photo_thumbnail_url: null,
  average_rating: 4.5,
  niches: [{ value: 'publicite', label: 'Publicité' }],
  profile_photo_url: 'https://example.com/photo.jpg',
  ratings_count: 12,
  has_album_photos: true,
  album_photos_count: 5,
  has_presentation_video: true,
}

function mountView() {
  return mount(PublicFaceProfileView, {
    global: {
      stubs: {
        RouterLink: {
          template: '<a v-bind="$attrs" :href="to"><slot /></a>',
          props: ['to'],
          inheritAttrs: false,
        },
      },
    },
  })
}

describe('PublicFaceProfileView (Integration)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    mockParams.username = 'adjoua'
    mockFullPath = '/faces/adjoua'
    Object.keys(mockQuery).forEach((key) => delete mockQuery[key])
    if (accessHolder.accessLevel) accessHolder.accessLevel.value = 'guest'
    if (accessHolder.fullProfile) accessHolder.fullProfile.value = null
  })

  afterEach(() => {
    // Clean up dynamically added meta tags
    document
      .querySelectorAll('meta[property^="og:"], meta[name="description"]')
      .forEach((el) => el.remove())
  })

  it('loads and renders face profile on success', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="face-profile"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Adjoua')
    expect(publicFacesApi.fetchPublicFaceProfile).toHaveBeenCalledWith('adjoua')
  })

  it('shows not found state on 404 response', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: false,
      notFound: true,
      error: 'Face non trouvée',
    })

    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="not-found-state"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Face non trouvée')
    expect(wrapper.find('[data-testid="face-profile"]').exists()).toBe(false)
  })

  it('shows error state with retry button on API error', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: false,
      error: 'Une erreur est survenue. Veuillez réessayer.',
    })

    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="error-state"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="retry-button"]').exists()).toBe(true)
  })

  it('shows a booking CTA in guest mode', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="booking-cta"]').exists()).toBe(true)
  })

  it('has breadcrumb navigation with proper ARIA', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    const nav = wrapper.find('nav[aria-label="Breadcrumb"]')
    expect(nav.exists()).toBe(true)

    const backLink = wrapper.find('[data-testid="back-to-list"]')
    expect(backLink.exists()).toBe(true)
    expect(backLink.text()).toContain('Retour aux talents')
    expect(backLink.attributes('href')).toBe('/faces')
  })

  it('preserves the originating list page in the back link', async () => {
    mockQuery.returnTo = '/faces?page=5&search=Adjoua'

    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="back-to-list"]').attributes('href')).toBe('/faces?page=5&search=Adjoua')
  })

  it('under the producer frontier, back link preserves the producer list page', async () => {
    mockFullPath = '/producer/faces/adjoua?returnTo=%2Fproducer%2Ffaces%3Fpage%3D2'
    mockQuery.returnTo = '/producer/faces?page=2'

    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="back-to-list"]').attributes('href')).toBe('/producer/faces?page=2')
  })

  it('under the producer frontier, a cross-frontier /faces returnTo is rejected (open-redirect guard)', async () => {
    mockFullPath = '/producer/faces/adjoua?returnTo=%2Ffaces%3Fpage%3D5'
    mockQuery.returnTo = '/faces?page=5'

    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    // Falls back to the current (producer) frontier's list, never the public one.
    expect(wrapper.find('[data-testid="back-to-list"]').attributes('href')).toBe('/producer/faces')
  })

  it('renders profile info section in success state', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    const infoSection = wrapper.find('[data-testid="profile-info-section"]')
    expect(infoSection.exists()).toBe(true)
  })

  it('renders profile photo section in success state', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    const photoSection = wrapper.find('[data-testid="profile-photo-section"]')
    expect(photoSection.exists()).toBe(true)
  })

  it('prefers the large variant for the hero photo', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: {
        ...mockProfile,
        profile_photo_large_url: 'https://example.com/large.webp',
        profile_photo_medium_url: 'https://example.com/medium.webp',
      },
    })

    const wrapper = mountView()
    await flushPromises()

    const photoSection = wrapper.findComponent('[data-testid="profile-photo-section"]')
    expect(photoSection.props('photoUrl')).toBe('https://example.com/large.webp')
  })

  it('falls back to medium then original for the hero photo without large variant', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: {
        ...mockProfile,
        profile_photo_large_url: null,
        profile_photo_medium_url: 'https://example.com/medium.webp',
      },
    })

    const wrapper = mountView()
    await flushPromises()

    const photoSection = wrapper.findComponent('[data-testid="profile-photo-section"]')
    expect(photoSection.props('photoUrl')).toBe('https://example.com/medium.webp')
  })

  it('sets SEO meta tags when face is loaded', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    mountView()
    await flushPromises()

    const descMeta = document.querySelector('meta[name="description"]')
    expect(descMeta).not.toBeNull()
    expect(descMeta?.getAttribute('content')).toContain('Adjoua')
    expect(descMeta?.getAttribute('content')).toContain('Acteur')
    expect(descMeta?.getAttribute('content')).toContain('Cotonou')

    const ogTitle = document.querySelector('meta[property="og:title"]')
    expect(ogTitle).not.toBeNull()
    expect(ogTitle?.getAttribute('content')).toContain('Adjoua')
    expect(ogTitle?.getAttribute('content')).toContain('Acteur')

    const ogDesc = document.querySelector('meta[property="og:description"]')
    expect(ogDesc).not.toBeNull()

    const ogImage = document.querySelector('meta[property="og:image"]')
    expect(ogImage).not.toBeNull()
    expect(ogImage?.getAttribute('content')).toBe('https://example.com/photo.jpg')
  })

  it('renders the public resume summary in success state', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })

    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="candidate-resume-summary"]').exists()).toBe(true)
  })
})

describe('PublicFaceProfileView — blocs vides et signalement', () => {
  const mockReview = { id: 'r1', rating: 5, comment: 'Super' }
  const reviewsPage = (data: unknown[]) => ({
    data,
    meta: { current_page: 1, last_page: 1, total: data.length },
  })

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    mockParams.username = 'adjoua'
    mockFullPath = '/faces/adjoua'
    if (accessHolder.accessLevel) accessHolder.accessLevel.value = 'guest'
    if (accessHolder.fullProfile) accessHolder.fullProfile.value = null
    vi.mocked(publicApi.getFaceReviews).mockResolvedValue(reviewsPage([]) as never)
  })

  function loadProfile(extra: Record<string, unknown> = {}) {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: { ...mockProfile, id: 'face-uuid', ...extra } as unknown as PublicFaceProfile,
    })
  }

  function loginAsFace(faceId: string) {
    const authStore = useAuthStore()
    authStore.token = 'token'
    authStore.user = {
      id: 7,
      email: 'face@example.com',
      userable_type: 'Face',
      userable_id: 1,
      userable: { id: faceId, username: 'adjoua' },
    } as unknown as User
    accessHolder.accessLevel!.value = 'face_user'
  }

  it('visiteur : masque les blocs vidéo, expériences et avis quand ils sont vides', async () => {
    loadProfile()
    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="videos-section"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="experiences-section"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Avis et évaluations')
    expect(wrapper.find('[data-testid="reviews-list"]').exists()).toBe(false)
  })

  it('visiteur : chaque bloc réapparaît dès qu\'il a du contenu', async () => {
    vi.mocked(publicApi.getFaceReviews).mockResolvedValue(reviewsPage([mockReview]) as never)
    loadProfile({
      presentation_video_url: 'https://example.com/v.mp4',
      experiences: [{ id: 'e1', titre: 'Pub' }],
    })
    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="videos-section"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="experiences-section"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Avis et évaluations')
  })

  it('visiteur : le bloc vidéos apparaît avec seulement des vidéos de portfolio', async () => {
    loadProfile({
      videos: [
        { id: 'v1', type: 'acting', video_url: 'https://x/a.mp4', thumbnail_url: null, position: 1 },
      ],
    })
    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="videos-section"]').exists()).toBe(true)
  })

  it('visiteur : les URL HD de la présentation et du portfolio arrivent jusqu\'à la section vidéos', async () => {
    loadProfile({
      presentation_video_url: 'https://x/p-light.mp4',
      presentation_video_hd_url: 'https://x/p.mp4',
      videos: [
        { id: 'v1', type: 'acting', video_url: 'https://x/a-light.mp4', video_hd_url: 'https://x/a.mp4', thumbnail_url: null, position: 1 },
      ],
    })
    const wrapper = mountView()
    await flushPromises()

    const candidate = wrapper.findComponent('[data-testid="videos-section"]').props('candidate') as {
      presentation_video_url: string
      presentation_video_hd_url: string | null
      videos: Array<{ video_url: string; video_hd_url: string | null }>
    }
    expect(candidate.presentation_video_url).toBe('https://x/p-light.mp4')
    expect(candidate.presentation_video_hd_url).toBe('https://x/p.mp4')
    expect(candidate.videos[0]).toMatchObject({ video_url: 'https://x/a-light.mp4', video_hd_url: 'https://x/a.mp4' })
  })

  it('la Face propriétaire garde les blocs vides', async () => {
    loginAsFace('face-uuid')
    loadProfile()
    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="videos-section"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="experiences-section"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Avis et évaluations')
  })

  it('une autre Face est traitée comme un visiteur (blocs vides masqués)', async () => {
    loginAsFace('autre-face')
    loadProfile()
    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="videos-section"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="experiences-section"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Avis et évaluations')
  })

  it('« Signaler ce profil » est en bas de page, aligné à droite, après le dernier bloc', async () => {
    vi.mocked(publicApi.getFaceReviews).mockResolvedValue(reviewsPage([mockReview]) as never)
    loadProfile({ presentation_video_url: 'https://example.com/v.mp4' })
    const wrapper = mountView()
    await flushPromises()

    const report = wrapper.find('[data-testid="report-button"]')
    expect(report.text()).toBe('Signaler ce profil')
    expect(report.element.parentElement?.classList.contains('justify-end')).toBe(true)

    const container = wrapper.find('[data-testid="face-profile"]').element
    const reviewsBlock = wrapper.find('[data-testid="reviews-list"]').element.parentElement!
    const wrap = report.element.parentElement!
    expect(
      reviewsBlock.compareDocumentPosition(wrap) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy()
    // Dernier bloc du contenu du profil (hors bandeau de réservation téléporté)
    const last = Array.from(container.children).filter((c) => c.nodeType === 1)
    expect(last.some((c) => c === wrap || c.contains(wrap))).toBe(true)
  })

  it('« Signaler ce profil » suit le dernier bloc affiché quand les autres sont masqués', async () => {
    loadProfile()
    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="report-button"]').text()).toBe('Signaler ce profil')
    expect(wrapper.find('[data-testid="reviews-list"]').exists()).toBe(false)
  })
})

describe('PublicFaceProfileView — UGC booking redirect (story 1.6)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockParams.username = 'adjoua'
    mockFullPath = '/faces/adjoua'
    Object.keys(mockQuery).forEach((key) => delete mockQuery[key])
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })
    // Drive a bookable state so BookingFormSheet renders.
    if (accessHolder.accessLevel) accessHolder.accessLevel.value = 'producer_with_access'
    if (accessHolder.fullProfile) {
      accessHolder.fullProfile.value = {
        id: 1,
        prenom: 'Adjoua',
        is_available: true,
        tarif_journalier: 50000,
        tarif_horaire: 10000,
      }
    }
  })

  async function emitBookingSuccess(typeContenu: string): Promise<void> {
    const wrapper = mountView()
    await flushPromises()
    const sheet = wrapper.findComponent('[data-testid="booking-form-sheet"]')
    expect(sheet.exists()).toBe(true)
    sheet.vm.$emit('success', { id: 'booking-uuid-1', type_contenu: typeContenu })
    await flushPromises()
  }

  it('redirects a UGC booking to its detail page with ?pay=1', async () => {
    await emitBookingSuccess('UGC')
    expect(mockRouter.push).toHaveBeenCalledWith({
      name: 'producer-booking-detail',
      params: { id: 'booking-uuid-1' },
      query: { pay: '1' },
    })
  })

  it('transmet les tailles de la Face au formulaire de booking pour un Producer', async () => {
    accessHolder.fullProfile!.value = {
      id: 1,
      prenom: 'Adjoua',
      is_available: true,
      tarif_journalier: 50000,
      tarif_horaire: 10000,
      taille_tshirt: 'M',
      taille_veste: null,
      taille_pantalon: 40,
      pointure: 42,
    }
    const wrapper = mountView()
    await flushPromises()
    const sheet = wrapper.findComponent('[data-testid="booking-form-sheet"]')
    expect(JSON.parse(sheet.attributes('data-clothing-sizes') ?? 'null')).toEqual({
      taille_tshirt: 'M',
      taille_veste: null,
      taille_pantalon: 40,
      pointure: 42,
    })
  })

  it('redirects a cash booking to its detail page (not the dashboard)', async () => {
    await emitBookingSuccess('Publicité')
    expect(mockRouter.push).toHaveBeenCalledWith({
      name: 'producer-booking-detail',
      params: { id: 'booking-uuid-1' },
    })
    expect(mockRouter.push).not.toHaveBeenCalledWith('/producer')
  })

  it('affiche le nom complet fourni par l\'API pour un Producer connecté, le prénom seul pour un invité (lot B13)', async () => {
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: { ...mockProfile, nom: 'Dossou' },
    })
    const producerView = mountView()
    await flushPromises()
    expect(producerView.find('[data-testid="profile-info-section"]').text()).toBe('Adjoua Dossou')
    producerView.unmount()

    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: { ...mockProfile, nom: undefined },
    })
    const guestView = mountView()
    await flushPromises()
    expect(guestView.find('[data-testid="profile-info-section"]').text()).toBe('Adjoua')
    guestView.unmount()
  })
})

describe('PublicFaceProfileView — disponibilités de la Face', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockParams.username = 'adjoua'
    mockFullPath = '/faces/adjoua'
    Object.keys(mockQuery).forEach((key) => delete mockQuery[key])
    vi.mocked(publicFacesApi.fetchPublicFaceProfile).mockResolvedValue({
      success: true,
      profile: mockProfile,
    })
  })

  it('affiche le calendrier de disponibilités pour un Producteur avec accès au profil', async () => {
    if (accessHolder.accessLevel) accessHolder.accessLevel.value = 'producer_with_access'
    if (accessHolder.fullProfile) {
      accessHolder.fullProfile.value = { id: 1, prenom: 'Adjoua', is_available: true, tarif_journalier: 50000, tarif_horaire: 10000 }
    }
    const wrapper = mountView()
    await flushPromises()

    const calendar = wrapper.find('[data-testid="face-availability-calendar"]')
    expect(calendar.exists()).toBe(true)
    expect(calendar.text()).toContain('Disponibilités')
  })

  it('ne l\'affiche pas à un visiteur non connecté', async () => {
    if (accessHolder.accessLevel) accessHolder.accessLevel.value = 'guest'
    if (accessHolder.fullProfile) accessHolder.fullProfile.value = null
    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="face-profile"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="face-availability-calendar"]').exists()).toBe(false)
  })
})
