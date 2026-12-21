import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import UgcBookingFields from '../UgcBookingFields.vue'
import type { UgcCompensationType } from '@/components/ugc'

const mountFields = (props: Record<string, unknown> = {}) =>
  mount(UgcBookingFields, {
    props: {
      compensationType: 'product' as UgcCompensationType,
      nomProduit: '',
      valeurProduit: undefined,
      nombreVideos: undefined,
      montantRemuneration: undefined,
      ...props,
    },
  })

describe('UgcBookingFields', () => {
  it('product mode shows the locked "2 vidéos" card and hides the remuneration field', () => {
    const wrapper = mountFields({ compensationType: 'product' })

    expect(wrapper.text()).toContain('2 vidéos')
    expect(wrapper.text()).toContain('1 Unboxing + 1 Avis')
    // No editable video count, no Face remuneration field in product mode
    expect(wrapper.find('#nombre_videos').exists()).toBe(false)
    expect(wrapper.find('#montant_remuneration').exists()).toBe(false)
  })

  it('hybrid mode exposes an editable video count and the Face remuneration field', () => {
    const wrapper = mountFields({ compensationType: 'hybrid' })

    expect(wrapper.find('#nombre_videos').exists()).toBe(true)
    expect(wrapper.find('#montant_remuneration').exists()).toBe(true)
    expect(wrapper.text()).toContain('Montant de la rémunération Face')
  })

  it('emits update:valeurProduit when the merchant value is typed', async () => {
    const wrapper = mountFields()

    await wrapper.find('#valeur_produit').setValue('45000')

    const emitted = wrapper.emitted('update:valeurProduit')
    expect(emitted).toBeTruthy()
    expect(emitted![0]).toEqual([45000])
  })

  it('emits update:compensationType when the toggle changes', async () => {
    const wrapper = mountFields({ compensationType: 'product' })

    await wrapper.find('[data-testid="compensation-hybrid"]').trigger('click')

    const emitted = wrapper.emitted('update:compensationType')
    expect(emitted).toBeTruthy()
    expect(emitted![0]).toEqual(['hybrid'])
  })

  describe('Face en « UGC payants uniquement »', () => {
    const paidOnly = { paidOnly: true, paidOnlyMinAmount: 5000, faceName: 'Kossi', compensationType: 'hybrid' }

    it('désactive « Produit seul » et affiche l\'encadré d\'information', () => {
      const wrapper = mountFields(paidOnly)

      expect(wrapper.find('[data-testid="compensation-product"]').attributes('aria-disabled')).toBe('true')
      const notice = wrapper.find('[data-testid="ugc-paid-only-notice"]')
      expect(notice.exists()).toBe(true)
      expect(notice.text().replace(/\s/g, ' ')).toContain(
        'Kossi accepte uniquement les UGC payants : ajoutez une rémunération d\'au moins 5 000 F CFA.',
      )
    })

    it('n\'émet pas de changement de type de compensation au clic sur « Produit seul »', async () => {
      const wrapper = mountFields(paidOnly)

      await wrapper.find('[data-testid="compensation-product"]').trigger('click')

      expect(wrapper.emitted('update:compensationType')).toBeFalsy()
    })

    it('affiche l\'aide « Minimum … » sous le montant, remplacée par l\'erreur quand il y en a une', () => {
      const wrapper = mountFields(paidOnly)
      expect(wrapper.find('[data-testid="ugc-paid-only-min-hint"]').text().replace(/\s/g, ' ')).toBe(
        'Minimum 5 000 F CFA pour cette Face',
      )

      const withError = mountFields({ ...paidOnly, montantRemunerationError: 'Le montant minimum pour cette Face est de 5 000 F CFA.' })
      expect(withError.find('[data-testid="ugc-paid-only-min-hint"]').exists()).toBe(false)
    })

    it('affiche l\'erreur serveur sur type_compensation', () => {
      const wrapper = mountFields({ ...paidOnly, compensationTypeError: 'Cette Face accepte uniquement les UGC payants.' })

      expect(wrapper.find('[data-testid="compensation-type-error"]').text()).toContain(
        'Cette Face accepte uniquement les UGC payants.',
      )
    })

    it('sans la préférence : ni encadré, ni aide, ni option désactivée', () => {
      const wrapper = mountFields({ compensationType: 'hybrid' })

      expect(wrapper.find('[data-testid="ugc-paid-only-notice"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="ugc-paid-only-min-hint"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="compensation-product"]').attributes('aria-disabled')).toBeUndefined()
    })
  })

  describe('rappel des tailles de la Face', () => {
    const allSizes = { taille_tshirt: 'M', taille_veste: 'L', taille_pantalon: 40, pointure: 42 }

    it('affiche toutes les tailles, valeurs en gras', () => {
      const wrapper = mountFields({ faceName: 'Kossi', clothingSizes: allSizes })

      const block = wrapper.get('[data-testid="ugc-face-sizes"]')
      expect(block.text().replace(/\s+/g, ' ')).toBe('Tailles de Kossi : T-shirt M · Veste L · Pantalon 40 · Pointure 42')
      expect(block.findAll('strong').map((s) => s.text())).toEqual(['M', 'L', '40', '42'])
    })

    it('n\'affiche que les tailles renseignées', () => {
      const wrapper = mountFields({
        faceName: 'Kossi',
        clothingSizes: { taille_tshirt: 'M', taille_veste: null, taille_pantalon: null, pointure: 42 },
      })

      const text = wrapper.get('[data-testid="ugc-face-sizes"]').text().replace(/\s+/g, ' ')
      expect(text).toBe('Tailles de Kossi : T-shirt M · Pointure 42')
    })

    it('n\'affiche rien sans aucune taille', () => {
      expect(mountFields({ faceName: 'Kossi' }).find('[data-testid="ugc-face-sizes"]').exists()).toBe(false)
      expect(
        mountFields({
          clothingSizes: { taille_tshirt: null, taille_veste: null, taille_pantalon: null, pointure: null },
        }).find('[data-testid="ugc-face-sizes"]').exists(),
      ).toBe(false)
    })
  })

  it('preuve de prix (#315) : bloc présent, relaie les fichiers et l’erreur du serveur', async () => {
    const pdf = new File(['%PDF-'], 'devis.pdf', { type: 'application/pdf' })
    const wrapper = mountFields({ priceProofFiles: [pdf], priceProofError: 'Chaque PDF ne doit pas dépasser 10 Mo.' })

    expect(wrapper.find('[data-testid="price-proof-field"]').text()).toContain('devis.pdf')
    expect(wrapper.find('[data-testid="price-proof-error"]').text()).toBe('Chaque PDF ne doit pas dépasser 10 Mo.')
    await wrapper.find('[data-testid="price-proof-remove"]').trigger('click')
    expect(wrapper.emitted('update:priceProofFiles')![0]).toEqual([[]])
  })
})
