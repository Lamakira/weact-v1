import { computed, ref } from 'vue'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import { flushPromises, shallowMount } from '@vue/test-utils'
import ProducerCandidaturesSection from '../ProducerCandidaturesSection.vue'
import ProducerCandidatureCard from '../ProducerCandidatureCard.vue'
import UgcCandidaturePaymentOverlay from '../UgcCandidaturePaymentOverlay.vue'
import RateFaceDialog from '../RateFaceDialog.vue'
import MissionImageTermsBand from '@/features/imageContract/components/MissionImageTermsBand.vue'
import { UgcShipmentForm } from '@/components/ugc'
import { captureAnalyticsEvent } from '@/lib/analytics'

vi.mock('@/lib/analytics', () => ({ captureAnalyticsEvent: vi.fn() }))

const mockToastSuccess = vi.fn()
const mockToastError = vi.fn()
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({
    success: mockToastSuccess,
    error: mockToastError,
    info: vi.fn(),
    warning: vi.fn(),
    clear: vi.fn(),
  }),
}))

// Spies hissés hors des factories pour être capturables dans les tests
// (pattern FaceBookingDetailPage.spec.ts).
const mockRefresh = vi.fn()
const mockConfirmShipment = vi.fn()
const mockShipmentError = ref<string | null>(null)
const mockShipmentErrorCode = ref<string | null>(null)
const mockAcceptCandidature = vi.fn()
const mockAcceptError = ref<string | null>(null)
const mockAcceptErrorCode = ref<string | null>(null)
const mockAcceptSuccessMessage = ref<string | null>(null)
const mockReleaseCandidature = vi.fn()
const mockReleaseError = ref<string | null>(null)
const mockReleaseSuccessMessage = ref<string | null>(null)
const mockIsEmpty = ref(false)
const mockStatusFilter = ref('')

vi.mock('@/composables/useUgcShipment', () => ({
  useUgcShipment: () => ({
    isSubmitting: ref(false),
    error: mockShipmentError,
    errorCode: mockShipmentErrorCode,
    confirmShipment: mockConfirmShipment,
    clearError: vi.fn(),
  }),
}))

vi.mock('../../composables', () => ({
  useProducerCandidatures: () => ({
    candidatures: ref([
      {
        id: 'cand-1',
        status: 'confirmed',
        face: {
          display_name: 'Alice',
        },
      },
    ]),
    isLoading: ref(false),
    error: ref(null),
    currentPage: ref(1),
    lastPage: ref(1),
    total: ref(1),
    hasNextPage: ref(false),
    hasPrevPage: ref(false),
    isEmpty: mockIsEmpty,
    statusFilter: mockStatusFilter,
    fetchCandidatures: vi.fn(),
    nextPage: vi.fn(),
    prevPage: vi.fn(),
    goToPage: vi.fn(),
    setStatusFilter: vi.fn(),
    refresh: mockRefresh,
  }),
  useRejectCandidature: () => ({
    error: ref(null),
    successMessage: ref(null),
    rejectCandidature: vi.fn(),
    reset: vi.fn(),
  }),
  useAcceptCandidature: () => ({
    error: mockAcceptError,
    errorCode: mockAcceptErrorCode,
    successMessage: mockAcceptSuccessMessage,
    acceptCandidature: mockAcceptCandidature,
    reset: vi.fn(),
  }),
  useReleaseCandidature: () => ({
    error: mockReleaseError,
    successMessage: mockReleaseSuccessMessage,
    releaseCandidature: mockReleaseCandidature,
    reset: vi.fn(),
  }),
}))

vi.mock('@/features/mission/composables', () => ({
  useMissionPayment: () => ({
    isConfirming: ref(false),
    error: ref(null),
    pricing: computed(() => ({
      nombreFaces: 1,
      budgetParFace: 90000,
      sousTotal: 90000,
      commissionProducteur: 9000,
      montantTotal: 99000,
    })),
    selectedCount: ref(1),
    selectedFaces: ref([{ candidatureId: 'cand-1', label: 'Alice' }]),
    selectionLimitReached: ref(false),
    toggleSelection: vi.fn(),
    removeSelection: vi.fn(),
    isSelected: vi.fn(() => true),
    confirmAndPay: vi.fn(),
  }),
}))

describe('ProducerCandidaturesSection', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    // clearAllMocks ne purge ni les implémentations ni les refs hissées :
    // sans ces resets, mockImplementation/errorCode du test ALREADY_SHIPPED
    // fuiraient vers tout test ajouté après lui.
    mockConfirmShipment.mockReset()
    mockShipmentError.value = null
    mockShipmentErrorCode.value = null
    mockAcceptCandidature.mockReset()
    mockAcceptError.value = null
    mockAcceptErrorCode.value = null
    mockIsEmpty.value = false
    mockStatusFilter.value = ''
    mockAcceptSuccessMessage.value = null
    mockReleaseCandidature.mockReset()
    mockReleaseError.value = null
    mockReleaseSuccessMessage.value = null
    mockToastSuccess.mockReset()
    mockToastError.mockReset()
  })

  it('cite le statut filtré entre guillemets français', () => {
    mockIsEmpty.value = true
    mockStatusFilter.value = 'pending'
    const wrapper = shallowMount(ProducerCandidaturesSection, {
      props: { missionId: 'mission-uuid-under-test', missionBudget: 90000, missionStatus: 'published', nombreFacesVoulu: 2 },
      global: { stubs: { Teleport: true } },
    })

    expect(wrapper.text()).toMatch(/Aucune candidature avec le statut «\u00A0[^"]+\u00A0» ?trouvée\./)
  })

  it('keeps selection controls visible for the FIX-19.3 retry flow on pending missions', () => {
    const wrapper = shallowMount(ProducerCandidaturesSection, {
      props: {
        missionId: 'mission-uuid-under-test',
        missionBudget: 90000,
        missionStatus: 'pending_payment',
        nombreFacesVoulu: 2,
        allowRetrySelection: true,
      },
      global: {
        stubs: {
          Teleport: true,
        },
      },
    })

    expect(wrapper.text()).toContain('Sélectionnez les faces à retenir')
    expect(wrapper.find('mission-selection-summary-stub').exists()).toBe(true)
  })

  it('keeps retry controls hidden for pending missions when no retry path is enabled', () => {
    const wrapper = shallowMount(ProducerCandidaturesSection, {
      props: {
        missionId: 'mission-uuid-under-test',
        missionBudget: 90000,
        missionStatus: 'pending_payment',
        nombreFacesVoulu: 2,
        allowRetrySelection: false,
      },
      global: {
        stubs: {
          Teleport: true,
        },
      },
    })

    expect(wrapper.text()).not.toContain('Sélectionnez les faces à retenir')
    expect(wrapper.find('mission-selection-summary-stub').exists()).toBe(false)
  })

  describe('conditions d\'image de la mission (incrément 2)', () => {
    const imageTerms = {
      finalite: 'Publicité',
      supports: [{ value: 'social', label: 'Réseaux sociaux' }],
      territoire: { value: 'benin', label: 'Bénin' },
      duree_annees: 1,
      producer_signed_at: '2026-11-04T10:00:00Z',
      producer_signed_name: 'Jean Producteur',
    }

    it('transmet les conditions à la bande et à chaque carte', () => {
      const wrapper = shallowMount(ProducerCandidaturesSection, {
        props: { missionId: 'mission-uuid-under-test', imageTerms },
        global: { stubs: { Teleport: true } },
      })

      expect(wrapper.findComponent(MissionImageTermsBand).props('terms')).toEqual(imageTerms)
      expect(wrapper.findComponent(ProducerCandidatureCard).props('imageTerms')).toEqual(imageTerms)
    })

    it('sans conditions : la bande ne reçoit rien', () => {
      const wrapper = shallowMount(ProducerCandidaturesSection, {
        props: { missionId: 'mission-uuid-under-test' },
        global: { stubs: { Teleport: true } },
      })

      expect(wrapper.findComponent(MissionImageTermsBand).props('terms') ?? null).toBeNull()
      expect(wrapper.findComponent(ProducerCandidatureCard).props('imageTerms') ?? null).toBeNull()
    })
  })

  describe('UGC shipment modal (story 3.2)', () => {
    function mountUgcSection() {
      return shallowMount(ProducerCandidaturesSection, {
        props: {
          missionId: 'mission-uuid-under-test',
          missionBudget: 90000,
          missionStatus: 'closed',
          isUgcMission: true,
          ugcProductName: 'Sneakers Shade Fit',
        },
        global: {
          stubs: {
            Teleport: true,
          },
        },
      })
    }

    async function openModal(wrapper: ReturnType<typeof mountUgcSection>) {
      wrapper.findComponent(ProducerCandidatureCard).vm.$emit('confirm-shipment')
      await flushPromises()
    }

    it('opens the shipment modal when a card emits confirm-shipment', async () => {
      const wrapper = mountUgcSection()

      expect(wrapper.find('[data-testid="shipment-modal"]').exists()).toBe(false)

      await openModal(wrapper)

      const modal = wrapper.find('[data-testid="shipment-modal"]')
      expect(modal.exists()).toBe(true)
      expect(modal.text()).toContain('Vous envoyez à Alice')
      expect(modal.text()).toContain('Sneakers Shade Fit')
    })

    it('confirms the shipment and refreshes the list on success', async () => {
      mockConfirmShipment.mockResolvedValue({ id: 'shipment-uuid-1', tunnel_status: 'shipped' })
      const wrapper = mountUgcSection()
      await openModal(wrapper)

      const payload = { transporteur: 'Gozem', numero_suivi: 'GZM-1' }
      wrapper.findComponent(UgcShipmentForm).vm.$emit('submit', payload)
      await flushPromises()

      expect(mockConfirmShipment).toHaveBeenCalledWith('candidature', 'cand-1', payload)
      expect(mockRefresh).toHaveBeenCalledTimes(1)
      expect(wrapper.find('[data-testid="shipment-modal"]').exists()).toBe(false)
    })

    it('refreshes the list when confirmation fails with ALREADY_SHIPPED', async () => {
      mockConfirmShipment.mockImplementation(async () => {
        mockShipmentError.value = "L'expédition de ce deal a déjà été confirmée."
        mockShipmentErrorCode.value = 'ALREADY_SHIPPED'
        return null
      })
      const wrapper = mountUgcSection()
      await openModal(wrapper)

      wrapper.findComponent(UgcShipmentForm).vm.$emit('submit', { transporteur: 'DHL', numero_suivi: 'T-1' })
      await flushPromises()

      // D-3.2.e : toast info + fermeture + refresh (la liste refetchée porte le shipment).
      expect(mockRefresh).toHaveBeenCalledTimes(1)
      expect(wrapper.find('[data-testid="shipment-modal"]').exists()).toBe(false)
    })
  })

  describe('UGC accept (8.3)', () => {
    const ProducerCandidatureCardStub = {
      name: 'ProducerCandidatureCard',
      template: '<div class="producer-candidature-card-stub"></div>',
      props: ['candidature', 'selectionMode', 'isSelected', 'isUgcMission', 'ugcCompensationType'],
      emits: ['reject', 'accept', 'release', 'toggle-selection', 'confirm-shipment'],
      methods: {
        resetRejecting() {},
        resetAccepting() {},
        resetReleasing() {},
      },
    }

    function mountUgcProductSection() {
      return shallowMount(ProducerCandidaturesSection, {
        props: {
          missionId: 'mission-uuid-under-test',
          missionBudget: 0,
          missionStatus: 'published',
          isUgcMission: true,
          ugcCompensationType: 'product',
        },
        global: {
          stubs: {
            Teleport: true,
            ProducerCandidatureCard: ProducerCandidatureCardStub,
          },
        },
      })
    }

    it('disables the cash selection panel on a UGC product-only mission (selection-mode off)', () => {
      const wrapper = mountUgcProductSection()

      expect(wrapper.text()).not.toContain('Sélectionnez les faces à retenir')
      expect(wrapper.find('mission-selection-summary-stub').exists()).toBe(false)
    })

    it('accepts a candidature and refreshes the list when a card emits accept', async () => {
      mockAcceptCandidature.mockResolvedValue({ data: { id: 'cand-1' }, message: 'Candidature acceptée' })
      const wrapper = mountUgcProductSection()

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()

      expect(mockAcceptCandidature).toHaveBeenCalledWith('cand-1')
      expect(mockRefresh).toHaveBeenCalledTimes(1)
    })

    it('envoie candidature_acceptee (produit_seul) au succès de l\'acceptation', async () => {
      mockAcceptCandidature.mockResolvedValue({ data: { id: 'cand-1' }, message: 'Candidature acceptée' })
      const wrapper = mountUgcProductSection()

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()

      expect(captureAnalyticsEvent).toHaveBeenCalledTimes(1)
      expect(captureAnalyticsEvent).toHaveBeenCalledWith('candidature_acceptee', { type: 'produit_seul' })
    })

    it('n\'envoie rien quand l\'acceptation échoue', async () => {
      mockAcceptCandidature.mockResolvedValue(null)
      const wrapper = mountUgcProductSection()

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()

      expect(captureAnalyticsEvent).not.toHaveBeenCalled()
    })

    it('refreshes the list when an accept fails with MISSION_FULL (capacity resync, AC9)', async () => {
      mockAcceptCandidature.mockImplementation(async () => {
        mockAcceptError.value = 'Toutes les places de cette mission sont déjà pourvues.'
        mockAcceptErrorCode.value = 'MISSION_FULL'
        return null
      })
      const wrapper = mountUgcProductSection()

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()

      expect(mockAcceptCandidature).toHaveBeenCalledWith('cand-1')
      // AC9 : sur MISSION_FULL la liste est rafraîchie (resync capacité / auto-clôture).
      expect(mockRefresh).toHaveBeenCalledTimes(1)
    })

    it('does not refresh on a non-capacity accept error (the AC9 gate is real)', async () => {
      mockAcceptCandidature.mockImplementation(async () => {
        mockAcceptError.value = "Vous n'êtes pas autorisé à effectuer cette action."
        mockAcceptErrorCode.value = null // 403 ownership / autre — hors MISSION_FULL/ALREADY_ACCEPTED
        return null
      })
      const wrapper = mountUgcProductSection()

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()

      expect(mockAcceptCandidature).toHaveBeenCalledWith('cand-1')
      // Sans gate, ce test échouerait : le refresh ne doit PAS partir sur une erreur non-capacité.
      expect(mockRefresh).not.toHaveBeenCalled()
    })

    it('releases a candidature and refreshes the list when a card emits release (9-2)', async () => {
      mockReleaseCandidature.mockResolvedValue({
        data: { candidature_status: 'cancelled', message: 'Place libérée' },
      })
      const wrapper = mountUgcProductSection()

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('release', 'cand-1')
      await flushPromises()

      expect(mockReleaseCandidature).toHaveBeenCalledWith('cand-1')
      expect(mockRefresh).toHaveBeenCalledTimes(1)
      // La mission a pu se rouvrir : la page la recharge (#299).
      expect(wrapper.emitted('capacity-changed')).toHaveLength(1)
    })

    function mountUgcReleaseSection(ugcCompensationType: string) {
      return shallowMount(ProducerCandidaturesSection, {
        props: {
          missionId: 'mission-uuid-under-test',
          missionBudget: 0,
          missionStatus: 'published',
          isUgcMission: true,
          ugcCompensationType,
        },
        global: {
          stubs: {
            Teleport: true,
            ProducerCandidatureCard: ProducerCandidatureCardStub,
          },
        },
      })
    }

    it('product-only release toast drops the refund claim (honest copy, D-9.2.c)', async () => {
      // Le backend renvoie un message INCONDITIONNEL mentionnant le remboursement ;
      // en produit-seul aucun escrow n'est remboursé → le front doit l'élider.
      mockReleaseCandidature.mockImplementation(async () => {
        mockReleaseSuccessMessage.value = 'La place a été libérée et le règlement remboursé.'
        return { data: { candidature_status: 'cancelled', message: mockReleaseSuccessMessage.value } }
      })
      const wrapper = mountUgcReleaseSection('product')

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('release', 'cand-1')
      await flushPromises()

      expect(mockToastSuccess).toHaveBeenCalledTimes(1)
      expect(mockToastSuccess.mock.calls[0][0]).toBe('La place a été libérée.')
      expect(mockToastSuccess.mock.calls[0][0]).not.toContain('remboursé')
      expect(mockRefresh).toHaveBeenCalledTimes(1)
    })

    it('hybrid release toast keeps the backend refund message', async () => {
      mockReleaseCandidature.mockImplementation(async () => {
        mockReleaseSuccessMessage.value = 'La place a été libérée et le règlement remboursé.'
        return { data: { candidature_status: 'cancelled', message: mockReleaseSuccessMessage.value } }
      })
      const wrapper = mountUgcReleaseSection('hybrid')

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('release', 'cand-1')
      await flushPromises()

      expect(mockToastSuccess).toHaveBeenCalledTimes(1)
      expect(mockToastSuccess.mock.calls[0][0]).toContain('remboursé')
      expect(mockRefresh).toHaveBeenCalledTimes(1)
    })

    it('does not refresh and surfaces an error toast when a release fails (AC3)', async () => {
      mockReleaseCandidature.mockImplementation(async () => {
        mockReleaseError.value = 'Seule une candidature acceptée peut être libérée.'
        return null
      })
      const wrapper = mountUgcReleaseSection('product')

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('release', 'cand-1')
      await flushPromises()

      expect(mockReleaseCandidature).toHaveBeenCalledWith('cand-1')
      expect(mockToastError).toHaveBeenCalledWith('Seule une candidature acceptée peut être libérée.')
      // AC3 : la liste n'est pas faussement vidée sur échec.
      expect(mockRefresh).not.toHaveBeenCalled()
    })
  })

  describe('UGC hybrid accept overlay (8.5)', () => {
    const ProducerCandidatureCardStub = {
      name: 'ProducerCandidatureCard',
      template: '<div class="producer-candidature-card-stub"></div>',
      props: ['candidature', 'selectionMode', 'isSelected', 'isUgcMission', 'ugcCompensationType'],
      emits: ['reject', 'accept', 'release', 'toggle-selection', 'confirm-shipment'],
      methods: {
        resetRejecting() {},
        resetAccepting() {},
        resetReleasing() {},
      },
    }

    function mountUgcHybridSection() {
      return shallowMount(ProducerCandidaturesSection, {
        props: {
          missionId: 'mission-uuid-under-test',
          missionBudget: 0,
          missionStatus: 'published',
          isUgcMission: true,
          ugcCompensationType: 'hybrid',
          missionMontantRemuneration: 15000,
        },
        global: {
          stubs: {
            Teleport: true,
            ProducerCandidatureCard: ProducerCandidatureCardStub,
          },
        },
      })
    }

    it('opens the FedaPay payment overlay (and does NOT free-accept) on a hybrid accept', async () => {
      const wrapper = mountUgcHybridSection()

      // Pas d'overlay tant qu'aucune candidature n'est ciblée.
      expect(wrapper.findComponent(UgcCandidaturePaymentOverlay).exists()).toBe(false)

      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()

      const overlay = wrapper.findComponent(UgcCandidaturePaymentOverlay)
      expect(overlay.exists()).toBe(true)
      expect(overlay.props('candidatureId')).toBe('cand-1')
      expect(overlay.props('faceName')).toBe('Alice')
      expect(overlay.props('montantRemuneration')).toBe(15000)
      // Hybride : l'accept gratuit produit-seul n'est JAMAIS appelé.
      expect(mockAcceptCandidature).not.toHaveBeenCalled()
      // Compté par l'événement de paiement, pas ici.
      expect(captureAnalyticsEvent).not.toHaveBeenCalled()
    })

    it('exposes openCandidaturePayment so the page can reopen the règlement overlay after a failed return (« Réessayer le paiement »)', async () => {
      const wrapper = mountUgcHybridSection()
      await flushPromises()
      expect(wrapper.findComponent(UgcCandidaturePaymentOverlay).exists()).toBe(false)

      ;(wrapper.vm as unknown as { openCandidaturePayment: (id: string) => void }).openCandidaturePayment('cand-1')
      await flushPromises()

      const overlay = wrapper.findComponent(UgcCandidaturePaymentOverlay)
      expect(overlay.exists()).toBe(true)
      expect(overlay.props('candidatureId')).toBe('cand-1')
      expect(overlay.props('faceName')).toBe('Alice')
    })

    it('closes the overlay when it emits update:modelValue=false', async () => {
      const wrapper = mountUgcHybridSection()
      wrapper.findComponent(ProducerCandidatureCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()
      expect(wrapper.findComponent(UgcCandidaturePaymentOverlay).exists()).toBe(true)

      wrapper.findComponent(UgcCandidaturePaymentOverlay).vm.$emit('update:modelValue', false)
      await flushPromises()

      expect(wrapper.findComponent(UgcCandidaturePaymentOverlay).exists()).toBe(false)
    })
  })

  describe('mission pleine : ajout de place (missionFull)', () => {
    const FullCardStub = {
      name: 'ProducerCandidatureCard',
      template: '<div class="producer-candidature-card-stub"></div>',
      props: ['candidature', 'selectionMode', 'isSelected', 'isUgcMission', 'ugcCompensationType'],
      emits: ['reject', 'accept', 'release', 'toggle-selection', 'confirm-shipment'],
      methods: { resetRejecting() {}, resetAccepting: vi.fn(), resetReleasing() {} },
    }

    function mountFull(missionFull: boolean) {
      return shallowMount(ProducerCandidaturesSection, {
        props: {
          missionId: 'mission-uuid-under-test',
          missionBudget: 0,
          missionStatus: 'published',
          isUgcMission: true,
          ugcCompensationType: 'product',
          missionFull,
        },
        global: { stubs: { Teleport: true, ProducerCandidatureCard: FullCardStub } },
      })
    }

    it('missionFull : « Accepter » émet request-add-place sans appeler l\'API d\'acceptation', async () => {
      const wrapper = mountFull(true)

      wrapper.findComponent(FullCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()

      expect(wrapper.emitted('request-add-place')).toEqual([[{ id: 'cand-1', faceName: 'Alice' }]])
      expect(mockAcceptCandidature).not.toHaveBeenCalled()
      expect(mockRefresh).not.toHaveBeenCalled()
    })

    it('mission non pleine : comportement inchangé (acceptation directe)', async () => {
      mockAcceptCandidature.mockResolvedValue({ data: { id: 'cand-1' }, message: 'Candidature acceptée' })
      const wrapper = mountFull(false)

      wrapper.findComponent(FullCardStub).vm.$emit('accept', 'cand-1')
      await flushPromises()

      expect(wrapper.emitted('request-add-place')).toBeUndefined()
      expect(mockAcceptCandidature).toHaveBeenCalledWith('cand-1')
      // La page relit la mission (places prises, clôture à capacité).
      expect(wrapper.emitted('capacity-changed')).toHaveLength(1)
    })

    it('expose acceptCandidature (utilisé par la page après l\'ajout de place)', async () => {
      mockAcceptCandidature.mockResolvedValue({ data: { id: 'cand-1' }, message: 'Candidature acceptée' })
      const wrapper = mountFull(false)

      await (wrapper.vm as unknown as { acceptCandidature: (id: string) => Promise<void> }).acceptCandidature('cand-1')

      expect(mockAcceptCandidature).toHaveBeenCalledWith('cand-1')
      expect(mockRefresh).toHaveBeenCalledTimes(1)
    })
  })

  describe('notation facultative des Faces (lot C8)', () => {
    const CardStub = {
      name: 'ProducerCandidatureCard',
      template: '<div class="producer-candidature-card-stub"></div>',
      props: ['candidature'],
      emits: ['rate'],
      methods: { resetRejecting() {}, resetAccepting() {}, resetReleasing() {} },
    }

    function mountSection() {
      return shallowMount(ProducerCandidaturesSection, {
        props: { missionId: 'mission-uuid-under-test', missionBudget: 90000, missionStatus: 'completed' },
        global: { stubs: { Teleport: true, ProducerCandidatureCard: CardStub } },
      })
    }

    it('ouvre le dialogue de notation pour la Face de la carte, sans appel API tant qu\'on ne note pas', async () => {
      const wrapper = mountSection()
      expect(wrapper.findComponent(RateFaceDialog).props('candidatureId')).toBeNull()

      wrapper.findComponent(CardStub).vm.$emit('rate', 'cand-1')
      await flushPromises()

      const dialog = wrapper.findComponent(RateFaceDialog)
      expect(dialog.props('candidatureId')).toBe('cand-1')
      expect(dialog.props('faceName')).toBe('Alice')
      expect(mockRefresh).not.toHaveBeenCalled()
    })

    it('une note envoyée ferme le dialogue, rafraîchit la liste et prévient la page', async () => {
      const wrapper = mountSection()
      wrapper.findComponent(CardStub).vm.$emit('rate', 'cand-1')
      await flushPromises()

      wrapper.findComponent(RateFaceDialog).vm.$emit('rated', 'cand-1', { score: 5, comment: null, created_at: null })
      await flushPromises()

      expect(mockToastSuccess).toHaveBeenCalledWith('Merci, votre note a été enregistrée.')
      expect(mockRefresh).toHaveBeenCalledTimes(1)
      expect(wrapper.emitted('rated')).toHaveLength(1)
      expect(wrapper.findComponent(RateFaceDialog).props('candidatureId')).toBeNull()
    })

    it('« Plus tard » ferme le dialogue sans rien noter', async () => {
      const wrapper = mountSection()
      wrapper.findComponent(CardStub).vm.$emit('rate', 'cand-1')
      await flushPromises()

      wrapper.findComponent(RateFaceDialog).vm.$emit('close')
      await flushPromises()

      expect(wrapper.findComponent(RateFaceDialog).props('candidatureId')).toBeNull()
      expect(wrapper.emitted('rated')).toBeUndefined()
    })
  })
})
