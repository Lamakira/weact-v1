import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import UgcEngagementModal from '../UgcEngagementModal.vue'
import ChronoRing from '../ChronoRing.vue'

function mountModal(props: Partial<InstanceType<typeof UgcEngagementModal>['$props']> = {}) {
  return mount(UgcEngagementModal, {
    props: {
      isOpen: true,
      nombreVideos: 2,
      ...props,
    },
    global: {
      stubs: {
        Teleport: true,
      },
    },
  })
}

describe('UgcEngagementModal, booking prestation', () => {
  const prestation = { isPrestation: true, producerName: 'Spa Lumière', nomProduit: 'Soin visage éclat' }
  const read = (props: Parameters<typeof mountModal>[0]) => mountModal(props).text().replace(/\s+/g, ' ')

  it('décrit le passage, jamais un colis', () => {
    const wrapper = mountModal({ ...prestation, typeCompensation: 'product', nombreVideos: 2 })
    const text = wrapper.text().replace(/\s+/g, ' ')

    expect(text).toContain('Prestation : Soin visage éclat')
    expect(text).toContain('UGC prestation seule Aucun montant en argent : vous recevez la prestation (Soin visage éclat).')
    expect(text).toContain('Vous fixez le créneau avec Spa Lumière dans la conversation, ouverte dès que vous acceptez.')
    expect(text).toContain('Sur place, confirmez votre passage avec 1 ou 2 photos : le délai démarre.')
    expect(text).toContain('Vidéo sur place : à livrer sous 3 jours')
    expect(text).toContain('Vidéo Avis : à livrer sous 7 jours après la validation de la vidéo sur place')
    expect(text).toContain(
      'Ne pas confirmer votre passage pendant la période de validité, ou dépasser un délai sans livrer, entraîne la suspension automatique de votre compte.',
    )
    expect(text).not.toMatch(/produit|unboxing|expédi|colis|—/i)
    expect(wrapper.findAllComponents(ChronoRing).map((ring) => [ring.props('label'), ring.attributes('aria-label')])).toEqual([
      ['3', 'Délai de la vidéo sur place\u00A0: 3 jours, non démarré'],
      ['7', 'Délai de la vidéo Avis\u00A0: 7 jours, non démarré'],
    ])
  })

  it('payant : le montant, en plus de la prestation', () => {
    const text = read({ ...prestation, typeCompensation: 'hybrid', montantFaceRecoit: 36000 })

    expect(text).toContain('36 000 F CFAen plus de la prestation : Soin visage éclat')
    expect(text).not.toMatch(/prestation seule/i)
  })
})

describe('UgcEngagementModal', () => {
  it('renders nothing when closed', () => {
    const wrapper = mountModal({ isOpen: false })

    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
  })

  it('renders the engagement content when open', () => {
    const wrapper = mountModal({ nomProduit: 'Tenue Shade Fit' })

    expect(wrapper.find('[role="dialog"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Accepter ce deal UGC')
    expect(wrapper.text()).not.toContain('—')
    expect(wrapper.text()).toContain('Tenue Shade Fit')
    expect(wrapper.text()).toContain('Vidéo Unboxing : à livrer sous 7 jours')
    expect(wrapper.text()).toContain('Vidéo Avis : à livrer sous 14 jours')
  })

  it('renders two ChronoRing at progress 0 with labels 7 and 14', () => {
    const wrapper = mountModal()

    const rings = wrapper.findAllComponents(ChronoRing)
    expect(rings).toHaveLength(2)
    expect(rings[0]!.props('progress')).toBe(0)
    expect(rings[0]!.props('label')).toBe('7')
    expect(rings[1]!.props('progress')).toBe(0)
    expect(rings[1]!.props('label')).toBe('14')
  })

  it('shows the extras line only when nombreVideos exceeds 2', () => {
    const withExtras = mountModal({ nombreVideos: 4 })
    expect(withExtras.text()).not.toContain('—')
    expect(withExtras.find('[data-testid="ugc-engagement-extras"]').exists()).toBe(true)
    expect(withExtras.text()).toContain('+ 2 vidéo(s) supplémentaire(s)')

    const withoutExtras = mountModal({ nombreVideos: 2 })
    expect(withoutExtras.find('[data-testid="ugc-engagement-extras"]').exists()).toBe(false)

    const withNull = mountModal({ nombreVideos: null })
    expect(withNull.find('[data-testid="ugc-engagement-extras"]').exists()).toBe(false)
  })

  it('shows the automatic suspension warning', () => {
    const wrapper = mountModal()

    const warning = wrapper.find('[data-testid="ugc-engagement-warning"]')
    expect(warning.exists()).toBe(true)
    expect(warning.text()).toContain('suspension automatique')
  })

  it('emits confirm from the CTA and cancel from the cancel button and Escape', async () => {
    const wrapper = mountModal()

    await wrapper.find('[data-testid="ugc-engagement-confirm"]').trigger('click')
    expect(wrapper.emitted('confirm')).toHaveLength(1)

    const cancelButton = wrapper
      .findAll('button')
      .find((button) => button.text() === 'Annuler')
    expect(cancelButton).toBeDefined()
    await cancelButton!.trigger('click')
    expect(wrapper.emitted('cancel')).toHaveLength(1)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    expect(wrapper.emitted('cancel')).toHaveLength(2)
  })

  it('disables the confirm CTA while submitting', () => {
    const wrapper = mountModal({ isSubmitting: true })

    const confirmButton = wrapper.find('[data-testid="ugc-engagement-confirm"]')
    expect(confirmButton.attributes('disabled')).toBeDefined()
  })

  it('does not emit cancel while submitting (button, Escape)', async () => {
    const wrapper = mountModal({ isSubmitting: true })

    const cancelButton = wrapper
      .findAll('button')
      .find((button) => button.text() === 'Annuler')
    expect(cancelButton!.attributes('disabled')).toBeDefined()
    await cancelButton!.trigger('click')

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))

    expect(wrapper.emitted('cancel')).toBeUndefined()
  })

  it('shows the net cash amount for a hybrid deal (lot D9)', () => {
    const wrapper = mountModal({
      typeCompensation: 'hybrid',
      montantFaceRecoit: 8500,
      nomProduit: 'Tenue Shade Fit',
    })

    const money = wrapper.find('[data-testid="ugc-engagement-money"]')
    expect(money.exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-engagement-money-amount"]').text().replace(/\s/g, ' ')).toContain('8')
    expect(wrapper.find('[data-testid="ugc-engagement-money-amount"]').text()).toMatch(/F\sCFA/)
    expect(wrapper.find('[data-testid="ugc-engagement-money-product-only"]').exists()).toBe(false)
  })

  it('shows « Produit seul » with the product for a product-only deal (lot D9)', () => {
    const wrapper = mountModal({
      typeCompensation: 'product',
      montantFaceRecoit: 0,
      nomProduit: 'Tenue Shade Fit',
    })

    const productOnly = wrapper.find('[data-testid="ugc-engagement-money-product-only"]')
    expect(productOnly.text()).toBe('Produit seul')
    expect(wrapper.find('[data-testid="ugc-engagement-money"]').text()).toContain('Tenue Shade Fit')
    expect(wrapper.find('[data-testid="ugc-engagement-money-amount"]').exists()).toBe(false)
  })

  it('shows no money recap when the compensation type is not provided (mission usage unchanged)', () => {
    const wrapper = mountModal({ nomProduit: 'Tenue Shade Fit' })

    expect(wrapper.find('[data-testid="ugc-engagement-money"]').exists()).toBe(false)
  })
})
