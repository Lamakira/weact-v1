import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import PhysicalCharacteristicsForm from '../PhysicalCharacteristicsForm.vue'
import type { PhysicalCharacteristicsInfo } from '../../types'

describe('PhysicalCharacteristicsForm', () => {
  const mockPhysicalCharacteristicsInfo: PhysicalCharacteristicsInfo = {
    taille: 175,
    poids: 70,
    taille_tshirt: null,
    taille_veste: null,
    taille_pantalon: null,
    pointure: null,
    size_options: {
      tshirt: ['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL'],
      veste: ['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL'],
      pantalon: [34, 36, 38, 40],
      pointure: [35, 36, 37],
    },
  }

  const emptyPhysicalCharacteristicsInfo: PhysicalCharacteristicsInfo = {
    ...mockPhysicalCharacteristicsInfo,
    taille: null,
    poids: null,
  }

  beforeEach(() => {
    vi.clearAllMocks()
  })

  describe('tant que les données ne sont pas chargées', () => {
    const mountUnloaded = (error: string | null) =>
      mount(PhysicalCharacteristicsForm, {
        props: { physicalCharacteristicsInfo: null, isSaving: false, error },
      })

    it.each([null, 'Impossible de se connecter au serveur.'])(
      'ne peut rien enregistrer (erreur : %s)',
      async (error) => {
        const wrapper = mountUnloaded(error)

        await wrapper.find('form').trigger('submit')

        expect(wrapper.emitted('save')).toBeUndefined()
        expect(wrapper.get('[data-testid="save-button"]').attributes('disabled')).toBeDefined()
        for (const fields of wrapper.findAll('fieldset')) expect(fields.attributes('disabled')).toBeDefined()
      },
    )

    it('dit que le chargement est en cours', () => {
      const wrapper = mountUnloaded(null)

      expect(wrapper.get('[role="status"]').text()).toBe('Chargement de vos mensurations…')
      expect(wrapper.find('[data-testid="retry-button"]').exists()).toBe(false)
    })

    it('propose de réessayer après un échec, puis redevient enregistrable', async () => {
      const wrapper = mountUnloaded('Impossible de se connecter au serveur.')

      await wrapper.get('[data-testid="retry-button"]').trigger('click')
      expect(wrapper.emitted('retry')).toHaveLength(1)

      await wrapper.setProps({ physicalCharacteristicsInfo: mockPhysicalCharacteristicsInfo, error: null })
      await wrapper.find('form').trigger('submit')
      expect(wrapper.emitted('save')?.[0][0]).toMatchObject({ taille: 175, poids: 70 })
    })
  })

  it('un échec d\'enregistrement ne propose pas de recharger', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: { physicalCharacteristicsInfo: mockPhysicalCharacteristicsInfo, isSaving: false, error: 'Poids invalide' },
    })

    expect(wrapper.find('[data-testid="retry-button"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="save-button"]').attributes('disabled')).toBeUndefined()
  })

  it('renders form with initial values from props', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: mockPhysicalCharacteristicsInfo,
        isSaving: false,
        error: null,
      },
    })

    const tailleInput = wrapper.find('[data-testid="taille-input"]')
    const poidsInput = wrapper.find('[data-testid="poids-input"]')

    expect((tailleInput.element as HTMLInputElement).value).toBe('175')
    expect((poidsInput.element as HTMLInputElement).value).toBe('70')
  })

  it('renders empty form when physicalCharacteristicsInfo is null', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: null,
      },
    })

    const tailleInput = wrapper.find('[data-testid="taille-input"]')
    const poidsInput = wrapper.find('[data-testid="poids-input"]')

    expect((tailleInput.element as HTMLInputElement).value).toBe('')
    expect((poidsInput.element as HTMLInputElement).value).toBe('')
  })

  it('displays error message when error prop is set', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: 'La stature doit être entre 50 et 300 cm',
      },
    })

    const errorMessage = wrapper.find('[data-testid="error-message"]')
    expect(errorMessage.exists()).toBe(true)
    expect(errorMessage.text()).toContain('La stature doit être entre 50 et 300 cm')
  })

  it('does not display error when error prop is null', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: null,
      },
    })

    const errorMessage = wrapper.find('[data-testid="error-message"]')
    expect(errorMessage.exists()).toBe(false)
  })

  it('disables save button when saving', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: true,
        error: null,
      },
    })

    const saveButton = wrapper.find('[data-testid="save-button"]')
    expect(saveButton.attributes('disabled')).toBeDefined()
  })

  it('shows loading spinner when saving', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: true,
        error: null,
      },
    })

    const saveButton = wrapper.find('[data-testid="save-button"]')
    expect(saveButton.text()).toContain('Enregistrement...')
    expect(saveButton.find('svg.animate-spin').exists()).toBe(true)
  })

  it('shows "Enregistrer" text when not saving', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: null,
      },
    })

    const saveButton = wrapper.find('[data-testid="save-button"]')
    expect(saveButton.text()).toBe('Enregistrer')
  })

  it('has min and max attributes on taille input', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: null,
      },
    })

    const tailleInput = wrapper.find('[data-testid="taille-input"]')
    expect(tailleInput.attributes('min')).toBe('50')
    expect(tailleInput.attributes('max')).toBe('300')
    expect(tailleInput.attributes('type')).toBe('number')
  })

  it('has min and max attributes on poids input', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: null,
      },
    })

    const poidsInput = wrapper.find('[data-testid="poids-input"]')
    expect(poidsInput.attributes('min')).toBe('20')
    expect(poidsInput.attributes('max')).toBe('500')
    expect(poidsInput.attributes('type')).toBe('number')
  })

  it('emits save event with form data on submit', async () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: emptyPhysicalCharacteristicsInfo,
        isSaving: false,
        error: null,
      },
    })

    const tailleInput = wrapper.find('[data-testid="taille-input"]')
    const poidsInput = wrapper.find('[data-testid="poids-input"]')

    await tailleInput.setValue(180)
    await poidsInput.setValue(75)

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const emitted = wrapper.emitted('save')
    expect(emitted).toBeTruthy()
    expect(emitted?.[0][0]).toEqual({
      taille: 180,
      poids: 75,
      taille_tshirt: null,
      taille_veste: null,
      taille_pantalon: null,
      pointure: null,
    })
  })

  it('emits save event with null for empty values', async () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: mockPhysicalCharacteristicsInfo,
        isSaving: false,
        error: null,
      },
    })

    // Clear the inputs
    const tailleInput = wrapper.find('[data-testid="taille-input"]')
    const poidsInput = wrapper.find('[data-testid="poids-input"]')
    await tailleInput.setValue('')
    await poidsInput.setValue('')

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const emitted = wrapper.emitted('save')
    expect(emitted?.[0][0]).toEqual({
      taille: null,
      poids: null,
      taille_tshirt: null,
      taille_veste: null,
      taille_pantalon: null,
      pointure: null,
    })
  })

  it('updates form when physicalCharacteristicsInfo prop changes', async () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: null,
      },
    })

    // Initially empty
    expect((wrapper.find('[data-testid="taille-input"]').element as HTMLInputElement).value).toBe('')

    // Update props
    await wrapper.setProps({ physicalCharacteristicsInfo: mockPhysicalCharacteristicsInfo })
    await flushPromises()

    expect((wrapper.find('[data-testid="taille-input"]').element as HTMLInputElement).value).toBe(
      '175',
    )
    expect((wrapper.find('[data-testid="poids-input"]').element as HTMLInputElement).value).toBe(
      '70',
    )
  })

  it('has proper accessibility labels', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: null,
      },
    })

    expect(wrapper.find('label[for="taille"]').exists()).toBe(true)
    expect(wrapper.find('label[for="poids"]').exists()).toBe(true)

    expect(wrapper.find('#taille').exists()).toBe(true)
    expect(wrapper.find('#poids').exists()).toBe(true)
  })

  it('error message has role="alert" for accessibility', () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: null,
        isSaving: false,
        error: 'Une erreur',
      },
    })

    const errorMessage = wrapper.find('[data-testid="error-message"]')
    expect(errorMessage.attributes('role')).toBe('alert')
  })

  it('emits save with only taille when poids is empty', async () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: emptyPhysicalCharacteristicsInfo,
        isSaving: false,
        error: null,
      },
    })

    const tailleInput = wrapper.find('[data-testid="taille-input"]')
    await tailleInput.setValue(180)

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const emitted = wrapper.emitted('save')
    expect(emitted?.[0][0]).toEqual({
      taille: 180,
      poids: null,
      taille_tshirt: null,
      taille_veste: null,
      taille_pantalon: null,
      pointure: null,
    })
  })

  it('emits save with only poids when taille is empty', async () => {
    const wrapper = mount(PhysicalCharacteristicsForm, {
      props: {
        physicalCharacteristicsInfo: emptyPhysicalCharacteristicsInfo,
        isSaving: false,
        error: null,
      },
    })

    const poidsInput = wrapper.find('[data-testid="poids-input"]')
    await poidsInput.setValue(75)

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const emitted = wrapper.emitted('save')
    expect(emitted?.[0][0]).toEqual({
      taille: null,
      poids: 75,
      taille_tshirt: null,
      taille_veste: null,
      taille_pantalon: null,
      pointure: null,
    })
  })

  describe('Tailles de vêtement', () => {
    const mountForm = (info: PhysicalCharacteristicsInfo | null = mockPhysicalCharacteristicsInfo) =>
      mount(PhysicalCharacteristicsForm, {
        props: { physicalCharacteristicsInfo: info, isSaving: false, error: null },
        attachTo: document.body,
      })

    it('nomme le premier champ « Stature (cm) » et regroupe les tailles avec leur aide', () => {
      const wrapper = mountForm()

      expect(wrapper.get('label[for="taille"]').text()).toContain('Stature (cm)')
      const group = wrapper.get('[data-testid="clothing-sizes"]')
      expect(group.text()).toContain('Tailles de vêtement')
      expect(group.text()).toContain('Facultatif. Visible seulement par les producteurs connectés.')
    })

    it('lit les options depuis size_options de l\'API', () => {
      const wrapper = mountForm()

      const radios = wrapper.findAll('[data-testid="taille-tshirt-radiogroup"] [role="radio"]')
      expect(radios.map((radio) => radio.text())).toEqual(['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL'])
      const pantalon = wrapper.findAll('#taille-pantalon option').map((option) => option.text())
      expect(pantalon).toEqual(['Non renseignée', '34', '36', '38', '40'])
      const pointure = wrapper.findAll('#pointure option').map((option) => option.text())
      expect(pointure).toEqual(['Non renseignée', '35', '36', '37'])
    })

    it('expose T-shirt et Veste en radiogroup avec aria-checked', async () => {
      const wrapper = mountForm({ ...mockPhysicalCharacteristicsInfo, taille_tshirt: 'M' })

      const group = wrapper.get('[data-testid="taille-tshirt-radiogroup"]')
      expect(group.attributes('role')).toBe('radiogroup')
      expect(wrapper.get('[data-testid="taille-tshirt-option-M"]').attributes('aria-checked')).toBe('true')
      expect(wrapper.get('[data-testid="taille-tshirt-option-L"]').attributes('aria-checked')).toBe('false')
      expect(wrapper.get('[data-testid="taille-veste-radiogroup"]').attributes('role')).toBe('radiogroup')
    })

    it('choisit une taille au clic et la sauvegarde avec les six champs', async () => {
      const wrapper = mountForm()

      await wrapper.get('[data-testid="taille-tshirt-option-L"]').trigger('click')
      await wrapper.get('[data-testid="taille-veste-option-XS"]').trigger('click')
      await wrapper.get('#taille-pantalon').setValue('38')
      await wrapper.get('#pointure').setValue('36')
      await wrapper.find('form').trigger('submit')
      await flushPromises()

      expect(wrapper.emitted('save')?.[0][0]).toEqual({
        taille: 175,
        poids: 70,
        taille_tshirt: 'L',
        taille_veste: 'XS',
        taille_pantalon: 38,
        pointure: 36,
      })
    })

    it('efface la taille en recliquant le bouton choisi', async () => {
      const wrapper = mountForm({ ...mockPhysicalCharacteristicsInfo, taille_tshirt: 'M' })

      await wrapper.get('[data-testid="taille-tshirt-option-M"]').trigger('click')

      expect(wrapper.get('[data-testid="taille-tshirt-option-M"]').attributes('aria-checked')).toBe('false')
      await wrapper.find('form').trigger('submit')
      expect(wrapper.emitted('save')?.[0][0]).toMatchObject({ taille_tshirt: null })
    })

    it('montre « Effacer » seulement quand une valeur est choisie, et l\'utilise', async () => {
      const wrapper = mountForm()
      expect(wrapper.find('[data-testid="taille-veste-clear"]').exists()).toBe(false)

      await wrapper.get('[data-testid="taille-veste-option-S"]').trigger('click')
      const clear = wrapper.get('[data-testid="taille-veste-clear"]')
      expect(clear.text()).toBe('Effacer')
      expect(clear.attributes('aria-label')).toBe('Effacer la taille de veste')

      await clear.trigger('click')
      expect(wrapper.find('[data-testid="taille-veste-clear"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="taille-veste-option-S"]').attributes('aria-checked')).toBe('false')
    })

    it('donne un nom accessible distinct au bouton « Effacer » de chaque groupe', async () => {
      const wrapper = mountForm()
      await wrapper.get('[data-testid="taille-tshirt-option-M"]').trigger('click')
      await wrapper.get('[data-testid="taille-veste-option-S"]').trigger('click')

      expect(wrapper.get('[data-testid="taille-tshirt-clear"]').attributes('aria-label')).toBe('Effacer la taille de T-shirt')
      expect(wrapper.get('[data-testid="taille-veste-clear"]').attributes('aria-label')).toBe('Effacer la taille de veste')
    })

    it('efface pantalon et pointure avec « Non renseignée »', async () => {
      const wrapper = mountForm({
        ...mockPhysicalCharacteristicsInfo,
        taille_pantalon: 40,
        pointure: 36,
      })
      expect((wrapper.get('#taille-pantalon').element as HTMLSelectElement).value).toBe('40')

      await wrapper.get('#taille-pantalon').setValue('')
      await wrapper.get('#pointure').setValue('')
      await wrapper.find('form').trigger('submit')

      expect(wrapper.emitted('save')?.[0][0]).toMatchObject({ taille_pantalon: null, pointure: null })
    })

    it('navigue aux flèches : choisit et focalise la taille voisine', async () => {
      const wrapper = mountForm({ ...mockPhysicalCharacteristicsInfo, taille_tshirt: 'M' })

      await wrapper.get('[data-testid="taille-tshirt-option-M"]').trigger('keydown', { key: 'ArrowRight' })

      expect(wrapper.get('[data-testid="taille-tshirt-option-L"]').attributes('aria-checked')).toBe('true')
      expect(document.activeElement).toBe(wrapper.get('[data-testid="taille-tshirt-option-L"]').element)
      expect(wrapper.get('[data-testid="taille-tshirt-option-L"]').attributes('tabindex')).toBe('0')
      expect(wrapper.get('[data-testid="taille-tshirt-option-M"]').attributes('tabindex')).toBe('-1')
    })

    it('garde un seul bouton dans l\'ordre de tabulation sans valeur choisie', () => {
      const wrapper = mountForm()

      const tabbable = wrapper
        .findAll('[data-testid="taille-tshirt-radiogroup"] [role="radio"]')
        .filter((radio) => radio.attributes('tabindex') === '0')
      expect(tabbable).toHaveLength(1)
      expect(tabbable[0].text()).toBe('XS')
    })
  })
})
