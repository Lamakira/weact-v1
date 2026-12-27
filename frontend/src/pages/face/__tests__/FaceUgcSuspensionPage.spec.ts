import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import FaceUgcSuspensionPage from '../FaceUgcSuspensionPage.vue'
import type { UgcSuspensionStatus } from '@/components/ugc'

// Mock vue-router
const mockRouter = { push: vi.fn() }
vi.mock('vue-router', () => ({
  useRouter: () => mockRouter,
  RouterLink: { template: '<a><slot /></a>', props: ['to'] },
}))

// Mock the composable with reactive refs
const mockIsSuspended = ref(false)
const mockSuspension = ref<UgcSuspensionStatus | null>(null)
const mockIsLoading = ref(false)
const mockError = ref<string | null>(null)
const mockFetchStatus = vi.fn()
// [5.4] action state + actions
const mockIsActing = ref(false)
const mockActionError = ref<string | null>(null)
const mockResume = vi.fn().mockResolvedValue(true)
const mockAppeal = vi.fn().mockResolvedValue(true)

vi.mock('@/composables/useUgcSuspension', () => ({
  useUgcSuspension: () => ({
    isSuspended: mockIsSuspended,
    suspension: mockSuspension,
    isLoading: mockIsLoading,
    error: mockError,
    fetchStatus: mockFetchStatus,
    isActing: mockIsActing,
    actionError: mockActionError,
    resume: mockResume,
    appeal: mockAppeal,
  }),
}))

function bookingSuspension(overrides: Partial<UgcSuspensionStatus> = {}): UgcSuspensionStatus {
  return {
    reason: 'avis_deadline_missed',
    reason_label: 'Avis non livré dans les délais',
    suspended_at: '2026-06-18T09:00:00+00:00',
    reactivation_deadline: '2026-07-18T09:00:00+00:00',
    appeal_status: 'none',
    deal: {
      owner_kind: 'booking',
      owner_uuid: 'booking-uuid-1',
      product_name: 'Sneakers Shade Fit',
      missed_deadline_at: '2026-06-18T03:00:00+00:00',
        closed_by_dispute: false,
    },
    ...overrides,
  }
}

describe('FaceUgcSuspensionPage', () => {
  beforeEach(() => {
    mockIsSuspended.value = false
    mockSuspension.value = null
    mockIsLoading.value = false
    mockError.value = null
    mockIsActing.value = false
    mockActionError.value = null
    vi.clearAllMocks()
    mockResume.mockResolvedValue(true)
    mockAppeal.mockResolvedValue(true)
  })

  it('fetches the suspension status on mount', async () => {
    mount(FaceUgcSuspensionPage)
    await flushPromises()

    expect(mockFetchStatus).toHaveBeenCalledOnce()
  })

  it('renders the 10A screen when suspended: banner + why + how', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension()

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-suspension-page"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Compte suspendu')

    const why = wrapper.get('[data-testid="ugc-suspension-why"]')
    expect(why.text()).toContain('Avis non livré dans les délais')
    expect(why.text()).toContain('Sneakers Shade Fit')

    const how = wrapper.get('[data-testid="ugc-suspension-how"]')
    expect(how.text()).toContain('1')
    expect(how.text()).toContain('2')
    expect(how.text()).toContain('3')
    expect(how.text()).toContain('possible jusqu\'au')
    expect(how.text()).toContain('la suspension est levée automatiquement le')
    expect(how.text()).not.toContain('J+30')
    expect(how.text()).not.toContain('24 h')
    expect(why.text()).toContain('Missions UGC bloquées')
    expect(why.text()).toContain('Vos candidatures UGC en attente ont été retirées')
    expect(why.text()).not.toContain('Abonnement bloqué')
  })

  it('resumes then routes a booking deal to the booking detail page', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension()

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    await wrapper.get('[data-testid="ugc-suspension-terminer"]').trigger('click')
    await flushPromises()

    // [5.4] resume() runs BEFORE navigation (D-5.4.a)
    expect(mockResume).toHaveBeenCalledOnce()
    expect(mockRouter.push).toHaveBeenCalledWith({
      name: 'face-booking-detail',
      params: { id: 'booking-uuid-1' },
    })
  })

  it('resumes then routes a candidature deal to the mission detail page', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension({
      deal: {
        owner_kind: 'candidature',
        owner_uuid: 'mission-uuid-1',
        product_name: 'Sneakers Shade Fit',
        missed_deadline_at: '2026-06-18T03:00:00+00:00',
        closed_by_dispute: false,
      },
    })

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    await wrapper.get('[data-testid="ugc-suspension-terminer"]').trigger('click')
    await flushPromises()

    expect(mockResume).toHaveBeenCalledOnce()
    expect(mockRouter.push).toHaveBeenCalledWith({
      name: 'face-mission-detail',
      params: { id: 'mission-uuid-1' },
    })
  })

  it('does NOT navigate when resume fails (422)', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension()
    mockResume.mockResolvedValue(false)

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    await wrapper.get('[data-testid="ugc-suspension-terminer"]').trigger('click')
    await flushPromises()

    expect(mockResume).toHaveBeenCalledOnce()
    expect(mockRouter.push).not.toHaveBeenCalled()
  })

  it('calls appeal() when the "Faire appel" CTA is clicked', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension({ appeal_status: 'none' })

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    await wrapper.get('[data-testid="ugc-suspension-appeal"]').trigger('click')
    await flushPromises()

    expect(mockAppeal).toHaveBeenCalledOnce()
  })

  it('shows the pending appeal block (no appeal button) when appeal_status is pending', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension({ appeal_status: 'pending' })

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-suspension-appeal-pending"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-suspension-appeal"]').exists()).toBe(false)
  })

  it('shows the rejected appeal note (no appeal button) when appeal_status is rejected', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension({ appeal_status: 'rejected' })

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    const note = wrapper.find('[data-testid="ugc-suspension-appeal-rejected"]')
    expect(note.exists()).toBe(true)
    expect(note.text()).toContain('Appel rejeté')
    expect(wrapper.find('[data-testid="ugc-suspension-appeal"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-suspension-appeal-pending"]').exists()).toBe(false)
  })

  it('renders the inline action error region when actionError is set', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension()
    mockActionError.value = 'La fenêtre de régularisation (30 jours) est dépassée.'

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    const region = wrapper.get('[data-testid="ugc-suspension-action-error"]')
    expect(region.text()).toContain('La fenêtre de régularisation (30 jours) est dépassée.')
    expect(region.attributes('role')).toBe('alert')
  })

  it('hides the "Terminer" CTA and shows generic copy when the deal is null', async () => {
    mockIsSuspended.value = true
    mockSuspension.value = bookingSuspension({ deal: null })

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-suspension-terminer"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="ugc-suspension-why"]').text()).toContain(
      "Un livrable UGC n'a pas été livré dans les délais.",
    )
  })

  it('ne propose plus de terminer un deal clos par litige et dit quand la suspension prend fin', async () => {
    mockIsSuspended.value = true
    const suspension = bookingSuspension({ appeal_status: 'rejected' })
    mockSuspension.value = { ...suspension, deal: { ...suspension.deal!, closed_by_dispute: true } }

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    expect(wrapper.find('[data-testid="ugc-suspension-terminer"]').exists()).toBe(false)
    expect(wrapper.text()).not.toMatch(/terminez la mission|terminer la mission/i)
    const how = wrapper.get('[data-testid="ugc-suspension-how"]').text()
    expect(how).toContain('Un administrateur a clos ce deal après un litige\u00A0: vous ne pouvez plus envoyer votre vidéo.')
    expect(how).toContain('la suspension est levée automatiquement le 18 juillet 2026')
    expect(wrapper.get('[data-testid="ugc-suspension-appeal-rejected"]').text()).toContain('Appel rejeté')
    // Reste un recours : le support.
    expect(wrapper.find('[data-testid="ugc-suspension-support"]').exists()).toBe(true)
  })

  it('laisse faire appel sur un deal clos par litige, étapes numérotées sans trou', async () => {
    mockIsSuspended.value = true
    const suspension = bookingSuspension()
    mockSuspension.value = { ...suspension, deal: { ...suspension.deal!, closed_by_dispute: true } }

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    const numbers = wrapper.findAll('[data-testid="ugc-suspension-step-number"]').map((n) => n.text())
    expect(numbers).toEqual(['1', '2'])
    expect(wrapper.find('[data-testid="ugc-suspension-appeal"]').exists()).toBe(true)
  })

  it('dit pourquoi une prestation sans passage est suspendue et ne propose pas de la terminer (#322)', async () => {
    mockIsSuspended.value = true
    const base = bookingSuspension()
    mockSuspension.value = bookingSuspension({
      reason: 'visit_not_confirmed',
      reason_label: 'Passage non confirmé pendant la période de validité',
      deal: {
        ...base.deal!,
        product_name: 'Soin visage éclat 60 min',
        missed_deadline_at: '2027-01-05T23:00:00+00:00',
        face_pay_returned: false,
      },
    })

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain("Vous n'avez pas confirmé votre passage à temps.")
    expect(wrapper.text()).not.toContain('en pause')
    expect(wrapper.text()).not.toContain('deadline UGC')
    const why = wrapper.get('[data-testid="ugc-suspension-why"]').text()
    expect(why).toContain('Passage non confirmé pendant la période de validité')
    expect(why).toContain('Soin visage éclat 60 min · Aucun passage confirmé pendant la période de validité.')
    expect(why).not.toMatch(/deadline dépassée|livrable/i)

    const how = wrapper.get('[data-testid="ugc-suspension-how"]').text()
    expect(how).toContain('Ce booking est clos\u00A0: vous n’avez plus rien à faire dessus.')
    expect(how).not.toContain('litige')
    expect(wrapper.find('[data-testid="ugc-suspension-terminer"]').exists()).toBe(false)
    expect(wrapper.text()).not.toMatch(/terminez la mission|terminer la mission/i)
    const numbers = wrapper.findAll('[data-testid="ugc-suspension-step-number"]').map((n) => n.text())
    expect(numbers).toEqual(['1', '2'])
    expect(wrapper.find('[data-testid="ugc-suspension-appeal"]').exists()).toBe(true)
  })

  it('renders the neutral state for a non-suspended Face with a dashboard link', async () => {
    mockIsSuspended.value = false
    mockSuspension.value = null

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    const neutral = wrapper.get('[data-testid="ugc-suspension-not-suspended"]')
    expect(neutral.text()).toContain("Votre compte n'est pas suspendu.")
    expect(wrapper.find('[data-testid="ugc-suspension-page"]').exists()).toBe(false)

    await wrapper.get('[data-testid="ugc-suspension-dashboard"]').trigger('click')
    expect(mockRouter.push).toHaveBeenCalledWith({ name: 'face-dashboard' })
  })

  describe('argent rendu au Producteur (face_pay_returned)', () => {
    const OLD_TEXT = 'Terminez la mission en retard'

    function suspensionWith(payReturned: boolean | undefined, closed = false) {
      const base = bookingSuspension()
      return bookingSuspension({
        deal: { ...base.deal!, closed_by_dispute: closed, face_pay_returned: payReturned },
      })
    }

    it('affiche l\'encart avant le clic et relie le bouton par aria-describedby', async () => {
      mockIsSuspended.value = true
      mockSuspension.value = suspensionWith(true)

      const wrapper = mount(FaceUgcSuspensionPage)
      await flushPromises()

      const note = wrapper.get('[data-testid="ugc-suspension-unpaid"]')
      expect(note.text()).toContain(
        'Ce deal ne sera plus payé\u00A0: l\'argent a été rendu au Producteur. Si vous le terminez, votre suspension est levée dès qu\'il valide votre vidéo Avis.',
      )
      expect(note.classes()).toEqual(expect.arrayContaining(['border-amber-200', 'bg-amber-50', 'text-amber-800']))
      const button = wrapper.get('[data-testid="ugc-suspension-terminer"]')
      expect(button.attributes('aria-describedby')).toBe(note.attributes('id'))
      expect(wrapper.text()).toContain(OLD_TEXT)
    })

    it('ne change rien quand face_pay_returned est faux ou absent', async () => {
      mockIsSuspended.value = true
      for (const value of [false, undefined]) {
        mockSuspension.value = suspensionWith(value)
        const wrapper = mount(FaceUgcSuspensionPage)
        await flushPromises()
        expect(wrapper.find('[data-testid="ugc-suspension-unpaid"]').exists()).toBe(false)
        expect(wrapper.get('[data-testid="ugc-suspension-terminer"]').attributes('aria-describedby')).toBeUndefined()
      }
    })

    it('n\'affiche pas l\'encart quand la reprise est impossible (deal clos par litige)', async () => {
      mockIsSuspended.value = true
      mockSuspension.value = suspensionWith(true, true)

      const wrapper = mount(FaceUgcSuspensionPage)
      await flushPromises()

      expect(wrapper.find('[data-testid="ugc-suspension-unpaid"]').exists()).toBe(false)
    })
  })

  it('renders the error state and refetches on retry', async () => {
    mockError.value = 'Erreur réseau'

    const wrapper = mount(FaceUgcSuspensionPage)
    await flushPromises()

    expect(wrapper.get('[data-testid="ugc-suspension-error"]').text()).toContain('Erreur réseau')

    await wrapper.get('[data-testid="ugc-suspension-retry"]').trigger('click')
    // once on mount + once on retry
    expect(mockFetchStatus).toHaveBeenCalledTimes(2)
  })

  describe("place d'une mission prestation sans passage (#338, maquette F5)", () => {
    function placeSuspension(overrides: Partial<UgcSuspensionStatus> = {}): UgcSuspensionStatus {
      return {
        reason: 'visit_not_confirmed',
        reason_label: 'Passage non confirmé pendant la période de validité',
        suspended_at: '2027-02-11T23:00:00+00:00',
        reactivation_deadline: '2027-02-18T23:00:00+00:00',
        appeal_status: 'none',
        deal: {
          owner_kind: 'candidature',
          owner_uuid: 'mission-uuid-1',
          product_name: 'Soin visage éclat 60 min',
          missed_deadline_at: '2027-02-09T23:00:00+00:00',
          closed_by_dispute: false,
          producer_name: 'Spa Lumière',
          validity_ends_on: '2027-02-09',
        },
        ...overrides,
      }
    }

    async function mountPage(overrides: Partial<UgcSuspensionStatus> = {}) {
      mockIsSuspended.value = true
      mockSuspension.value = placeSuspension(overrides)
      const wrapper = mount(FaceUgcSuspensionPage)
      await flushPromises()
      return wrapper
    }

    it('dit la raison, la date de levée et ce qui continue', async () => {
      const wrapper = await mountPage()
      const card = wrapper.get('[data-testid="ugc-place-absence"]')
      const text = card.text()

      expect(card.get('h2').text()).toBe('Votre accès aux missions UGC est suspendu')
      expect(text).toContain('Jusqu’au 19 février 2027')
      expect(text).toContain('Suspendu 7\u00A0jours')
      expect(text).toContain(
        'Vous n’avez pas confirmé de passage chez Spa Lumière avant le 9 février, fin de la période de validité. Votre place est fermée.',
      )
      expect(card.findAll('li').map((item) => item.text())).toEqual([
        'Vos candidatures UGC en attente sont retirées.',
        'La suspension se lève toute seule le 19 février.',
        'Vos bookings et vos autres missions continuent normalement.',
      ])
    })

    it('ne parle ni de booking clos, ni de missions en pause, ni de reprise en retard', async () => {
      const wrapper = await mountPage()

      expect(wrapper.text()).not.toMatch(/booking est clos|en pause|terminer la mission|terminez la mission/i)
      expect(wrapper.find('[data-testid="ugc-suspension-why"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="ugc-suspension-how"]').exists()).toBe(false)
    })

    it('mène à ses candidatures et garde le support et l’appel', async () => {
      const wrapper = await mountPage()

      const link = wrapper.getComponent('[data-testid="ugc-place-absence-missions"]')
      expect(link.text()).toBe('Voir mes missions')
      expect((link as unknown as { props: (key: string) => unknown }).props('to')).toEqual({ name: 'face-candidatures' })
      expect(wrapper.find('[data-testid="ugc-suspension-support"]').exists()).toBe(true)

      await wrapper.get('[data-testid="ugc-suspension-appeal"]').trigger('click')
      expect(mockAppeal).toHaveBeenCalledOnce()
    })

    it('reste lisible sans nom de Producteur', async () => {
      const base = placeSuspension()
      const wrapper = await mountPage({ deal: { ...base.deal!, producer_name: '' } })

      expect(wrapper.text()).toContain('passage chez le Producteur avant le 9 février')
    })
  })
})
