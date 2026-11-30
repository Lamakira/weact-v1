import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import CompensationToggle from '../CompensationToggle.vue'
import type { UgcCompensationType } from '../ugc'

const mountToggle = (modelValue: UgcCompensationType = 'product') =>
  mount(CompensationToggle, { props: { modelValue } })

describe('CompensationToggle', () => {
  it('renders both compensation options', () => {
    const wrapper = mountToggle()
    expect(wrapper.text()).toContain('Produit seul')
    expect(wrapper.text()).toContain('Produit + argent')
  })

  it('emits update:modelValue with "hybrid" when the hybrid option is clicked', async () => {
    const wrapper = mountToggle('product')

    await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')

    const emitted = wrapper.emitted('update:modelValue')
    expect(emitted).toBeTruthy()
    expect(emitted![0]).toEqual(['hybrid'])
  })

  it('marks the active option with the white/shadow state', () => {
    const wrapper = mountToggle('product')

    const productBtn = wrapper.find('[data-testid="compensation-product"]')
    const hybridBtn = wrapper.find('[data-testid="compensation-hybrid"]')

    expect(productBtn.classes()).toContain('bg-white')
    expect(productBtn.attributes('aria-pressed')).toBe('true')
    expect(hybridBtn.classes()).not.toContain('bg-white')
  })

  describe('option désactivée (disabledValues)', () => {
    const mountDisabled = () =>
      mount(CompensationToggle, { props: { modelValue: 'hybrid' as UgcCompensationType, disabledValues: ['product'] } })

    it('marque l\'option aria-disabled, avec le sous-titre « Indisponible » et une couleur grisée', () => {
      const productBtn = mountDisabled().find('[data-testid="compensation-product"]')

      expect(productBtn.attributes('aria-disabled')).toBe('true')
      expect(productBtn.text()).toContain('Indisponible')
      expect(productBtn.text()).not.toContain('2 vidéos fixes')
      expect(productBtn.find('span').classes()).toContain('text-gray-400')
    })

    it('n\'émet rien au clic sur l\'option désactivée, mais reste actif sur l\'autre', async () => {
      const wrapper = mountDisabled()

      await wrapper.find('[data-testid="compensation-product"]').trigger('click')
      expect(wrapper.emitted('update:modelValue')).toBeFalsy()

      await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')
      expect(wrapper.emitted('update:modelValue')![0]).toEqual(['hybrid'])
    })

    it('sans disabledValues, aucune option n\'est aria-disabled', () => {
      const wrapper = mountToggle('product')
      expect(wrapper.find('[data-testid="compensation-product"]').attributes('aria-disabled')).toBeUndefined()
      expect(wrapper.find('[data-testid="compensation-hybrid"]').attributes('aria-disabled')).toBeUndefined()
    })
  })
})
