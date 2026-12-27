import { afterEach, describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { AxiosError } from 'axios'
import { createMemoryHistory, createRouter } from 'vue-router'
import UgcPriceReviewNotice from '../UgcPriceReviewNotice.vue'
import UgcPriceReviewResubmitDialog from '../UgcPriceReviewResubmitDialog.vue'
import { isExpiredPriceReview, isHeldForPriceReview, priceReviewIntentFrom, splitResubmitError } from '../priceReview'

/** Demande UGC sans preuve de prix, côté Producteur (#316, maquette P2). */
const norm = (text: string) => text.replace(/[\u00A0\u202F]/g, ' ').replace(/\s+/g, ' ').trim()

afterEach(() => {
  document.body.innerHTML = ''
})

describe('UgcPriceReviewNotice', () => {
  it('en attente : explique la vérification et propose une preuve ou l’annulation', async () => {
    const wrapper = mount(UgcPriceReviewNotice, {
      props: { status: 'pending', audience: 'Aïcha ne voit votre demande qu’après.', title: 'Soin visage éclat 60 min', subtitle: 'Booking prestation · Aïcha Dossou' },
    })

    expect(wrapper.get('h3').text()).toBe('Soin visage éclat 60 min')
    expect(wrapper.get('[data-testid="price-review-pill"]').text()).toBe('À vérifier par l’admin')
    expect(norm(wrapper.get('[data-testid="price-review-text"]').text())).toBe(
      'Vous n’avez pas joint de preuve de prix. Un administrateur vérifie la valeur déclarée, en général sous 24 h. Aïcha ne voit votre demande qu’après.',
    )
    expect(wrapper.find('[data-testid="price-review-note"]').exists()).toBe(false)

    await wrapper.get('[data-testid="price-review-add-proof"]').trigger('click')
    await wrapper.get('[data-testid="price-review-cancel"]').trigger('click')
    expect(wrapper.emitted('add-proof')).toHaveLength(1)
    expect(wrapper.emitted('cancel')).toHaveLength(1)
    expect(wrapper.get('[data-testid="price-review-cancel"]').text()).toBe('Annuler la demande')
  })

  it('refusée : montre le motif de l’administrateur et « Corriger et renvoyer »', async () => {
    const wrapper = mount(UgcPriceReviewNotice, {
      props: { status: 'refused', audience: '', note: 'La valeur ne correspond pas aux tarifs publiés.' },
    })

    expect(wrapper.get('[data-testid="price-review-pill"]').text()).toBe('Refusée')
    expect(norm(wrapper.get('[data-testid="price-review-note"]').text())).toBe(
      'Motif de l’administrateur « La valeur ne correspond pas aux tarifs publiés. »',
    )
    expect(wrapper.text()).toContain('Corrigez la valeur ou ajoutez une preuve de prix, puis renvoyez la demande.')
    expect(wrapper.find('[data-testid="price-review-add-proof"]').exists()).toBe(false)

    await wrapper.get('[data-testid="price-review-resubmit"]').trigger('click')
    expect(wrapper.emitted('resubmit')).toHaveLength(1)
  })

  it('dans une liste : les actions mènent à la page de la demande, sans pastille en double', async () => {
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/producer/bookings/:id', name: 'producer-booking-detail', component: { template: '<div />' } }] })
    const to = (intent: string) => ({ name: 'producer-booking-detail', params: { id: 'b-1' }, query: { price_review: intent } })
    const wrapper = mount(UgcPriceReviewNotice, {
      props: { status: 'pending', audience: 'Aïcha ne voit votre demande qu’après.', hidePill: true, links: { addProof: to('add-proof'), resubmit: to('resubmit'), cancel: to('cancel') } },
      global: { plugins: [router] },
    })
    await router.isReady()

    expect(wrapper.find('[data-testid="price-review-pill"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="price-review-add-proof"]').attributes('href')).toBe('/producer/bookings/b-1?price_review=add-proof')
    expect(wrapper.get('[data-testid="price-review-cancel"]').attributes('href')).toBe('/producer/bookings/b-1?price_review=cancel')
  })

  it.each([
    // Minuit au Bénin : l'échéance tombe après le dernier jour, c'est lui qui se lit.
    ['pending', '2026-12-28T23:00:00+00:00', 'La demande reste ouverte jusqu’au 28 décembre 2026. Sans validation d’ici là, elle sera close.'],
    ['refused', '2026-12-28T23:00:00+00:00', 'À renvoyer jusqu’au 28 décembre 2026. Ensuite, la demande sera close et ne pourra plus être corrigée.'],
    ['refused', '2026-12-28T09:30:00+00:00', 'À renvoyer jusqu’au 28 décembre 2026 à 10:30. Ensuite, la demande sera close et ne pourra plus être corrigée.'],
  ] as const)('%s, échéance %s : dit jusqu’à quand, au Bénin', (status, expiresAt, expected) => {
    const wrapper = mount(UgcPriceReviewNotice, { props: { status, audience: '', expiresAt } })
    expect(norm(wrapper.get('[data-testid="price-review-expiry"]').text())).toBe(expected)
  })

  it('sans date limite connue : rien n’est annoncé', () => {
    const wrapper = mount(UgcPriceReviewNotice, { props: { status: 'pending', audience: '', expiresAt: null } })
    expect(wrapper.find('[data-testid="price-review-expiry"]').exists()).toBe(false)
  })

  it('sans annulation possible : le bouton n’apparaît pas', () => {
    const wrapper = mount(UgcPriceReviewNotice, { props: { status: 'pending', audience: '', canCancel: false } })
    expect(wrapper.find('[data-testid="price-review-cancel"]').exists()).toBe(false)
  })
})

describe('UgcPriceReviewResubmitDialog', () => {
  function mountDialog(props: Record<string, unknown> = {}) {
    return mount(UgcPriceReviewResubmitDialog, {
      attachTo: document.body,
      props: { isOpen: false, mode: 'resubmit', subtitle: 'Soin visage éclat 60 min', value: 150000, description: 'Soin complet.', isSubmitting: false, failure: null, ...props },
    })
  }

  const body = () => document.body
  const field = <T extends Element>(testid: string) => body().querySelector<T>(`[data-testid="${testid}"]`)

  it('renvoie la nouvelle valeur et la description, et annonce la commission recalculée', async () => {
    const wrapper = mountDialog()
    await wrapper.setProps({ isOpen: true })

    const value = field<HTMLInputElement>('price-review-value')!
    expect(value.value).toBe('150000')
    value.value = '45 000'
    value.dispatchEvent(new Event('input'))
    await flushPromises()
    // 5 % de 45 000 = 2 250, sous le plancher de 2 500.
    expect(norm(field('price-review-commission')!.textContent ?? '')).toBe('Commission UGC : 2 500 F CFA, calculée sur cette valeur.')
    expect(norm(field('price-review-outcome')!.textContent ?? '')).toBe(
      'Sans preuve, un administrateur vérifie de nouveau votre demande avant de l’envoyer.',
    )

    const description = field<HTMLTextAreaElement>('price-review-description')!
    description.value = 'Soin complet, 60 min.'
    description.dispatchEvent(new Event('input'))
    field<HTMLButtonElement>('price-review-submit')!.click()
    await flushPromises()

    expect(wrapper.emitted('submit')![0]![0]).toEqual({
      valeur_produit: 45000,
      description: 'Soin complet, 60 min.',
      price_proof_files: [],
      price_proof_links: [],
    })
  })

  it('montée déjà ouverte (action choisie depuis la liste) : les champs sont remplis', () => {
    mountDialog({ isOpen: true, mode: 'add-proof' })

    expect(field<HTMLInputElement>('price-review-value')!.value).toBe('150000')
    expect(field<HTMLTextAreaElement>('price-review-description')!.value).toBe('Soin complet.')
  })

  it('refuse une valeur illisible sans rien envoyer', async () => {
    const wrapper = mountDialog({ description: null })
    await wrapper.setProps({ isOpen: true })

    expect(field('price-review-description')).toBeNull()
    const value = field<HTMLInputElement>('price-review-value')!
    value.value = 'cent mille'
    value.dispatchEvent(new Event('input'))
    field<HTMLButtonElement>('price-review-submit')!.click()
    await flushPromises()

    expect(wrapper.emitted('submit')).toBeUndefined()
    expect(body().textContent).toContain('Indiquez la valeur en F CFA, en chiffres.')
  })

  it('« Ajouter une preuve de prix » exige une preuve', async () => {
    const wrapper = mountDialog({ mode: 'add-proof' })
    await wrapper.setProps({ isOpen: true })

    expect(body().querySelector('h2')!.textContent).toBe('Ajouter une preuve de prix')
    field<HTMLButtonElement>('price-review-submit')!.click()
    await flushPromises()

    expect(wrapper.emitted('submit')).toBeUndefined()
    expect(body().textContent).toContain('Joignez au moins une preuve de prix.')
  })

  it.each([
    ['booking', 'La description de la prestation est obligatoire.'],
    ['mission', 'La description est obligatoire.'],
  ])('description vidée (%s) : refusée sous son champ, sans rien envoyer', async (kind, message) => {
    const wrapper = mountDialog({ kind })
    await wrapper.setProps({ isOpen: true })

    const description = field<HTMLTextAreaElement>('price-review-description')!
    description.value = '   '
    description.dispatchEvent(new Event('input'))
    field<HTMLButtonElement>('price-review-submit')!.click()
    await flushPromises()

    expect(wrapper.emitted('submit')).toBeUndefined()
    expect(norm(body().querySelector('#price-review-description-error')!.textContent ?? '')).toBe(message)
    expect(description.getAttribute('aria-invalid')).toBe('true')
    expect(description.getAttribute('aria-describedby')).toBe('price-review-description-error')
    expect(document.activeElement).toBe(description)
  })

  it('erreur « description » du serveur : au même endroit, le focus y va', async () => {
    const wrapper = mountDialog()
    await wrapper.setProps({ isOpen: true })
    await wrapper.setProps({ descriptionError: 'La description de la prestation est obligatoire.' })
    await flushPromises()

    expect(norm(body().querySelector('#price-review-description-error')!.textContent ?? '')).toBe('La description de la prestation est obligatoire.')
    expect(field('price-review-failure')).toBeNull()
    expect(document.activeElement).toBe(field('price-review-description'))
  })

  it('mission prestation : deux descriptions distinctes, celle de la prestation jamais vide', async () => {
    const wrapper = mountDialog({ kind: 'mission', description: 'Nous cherchons 3 Faces.', prestationDescription: 'Soin complet.' })
    await wrapper.setProps({ isOpen: true })
    const labels = [...body().querySelectorAll('label')].map((label) => norm(label.textContent ?? ''))
    expect(labels).toEqual(expect.arrayContaining(['Description de la mission', 'Description de la prestation']))

    const prestation = field<HTMLTextAreaElement>('price-review-prestation-description')!
    prestation.value = ' '
    prestation.dispatchEvent(new Event('input'))
    field<HTMLButtonElement>('price-review-submit')!.click()
    await flushPromises()
    expect(wrapper.emitted('submit')).toBeUndefined()
    expect(norm(body().querySelector('#price-review-prestation-description-error')!.textContent ?? '')).toBe('La description de la prestation est obligatoire.')
    expect(document.activeElement).toBe(prestation)

    prestation.value = 'Soin complet, 60 min.'
    prestation.dispatchEvent(new Event('input'))
    field<HTMLButtonElement>('price-review-submit')!.click()
    await flushPromises()
    expect(wrapper.emitted('submit')![0]![0]).toEqual({
      prestation_description: 'Soin complet, 60 min.',
      price_proof_files: [],
      price_proof_links: [],
    })
  })

  it('montre l’échec de l’envoi', async () => {
    const wrapper = mountDialog()
    await wrapper.setProps({ isOpen: true, failure: 'La demande n’a pas pu être renvoyée. Réessayez.' })

    expect(field('price-review-failure')!.textContent).toContain('La demande n’a pas pu être renvoyée. Réessayez.')
  })
})

describe('priceReview', () => {
  it('seules une demande en attente ou refusée sont retenues', () => {
    expect(isHeldForPriceReview({ price_review_status: 'pending' })).toBe(true)
    expect(isHeldForPriceReview({ price_review_status: 'refused' })).toBe(true)
    expect(isHeldForPriceReview({ price_review_status: 'approved' })).toBe(false)
    expect(isHeldForPriceReview({ price_review_status: null })).toBe(false)
    expect(isHeldForPriceReview({})).toBe(false)
  })

  it('une demande close garde son état de vérification, mais n’est plus retenue', () => {
    for (const price_review_status of ['pending', 'refused'] as const) {
      for (const status of ['pending', 'draft', 'pending_payment']) {
        expect(isHeldForPriceReview({ status, price_review_status })).toBe(true)
        expect(isExpiredPriceReview({ status, price_review_status })).toBe(false)
      }
      for (const status of ['expired', 'closed']) {
        expect(isHeldForPriceReview({ status, price_review_status })).toBe(false)
        expect(isExpiredPriceReview({ status, price_review_status })).toBe(true)
      }
      expect(isExpiredPriceReview({ status: 'cancelled_by_producer', price_review_status })).toBe(false)
    }
    expect(isExpiredPriceReview({ status: 'closed', price_review_status: 'approved' })).toBe(false)
    expect(isExpiredPriceReview({ status: 'expired', price_review_status: null })).toBe(false)
  })

  it('erreur de renvoi : la description à son champ, le reste en bas de la fenêtre', () => {
    const error = (details: Record<string, string[]>) =>
      new AxiosError('422', undefined, undefined, undefined, { status: 422, statusText: '', headers: {}, config: {} as never, data: { error: { details } } })

    expect(splitResubmitError(error({ description: ['Obligatoire.'] }), 'Repli')).toEqual({ description: 'Obligatoire.', failure: null })
    expect(splitResubmitError(error({ description: ['Obligatoire.'], valeur_produit: ['Trop basse.'] }), 'Repli')).toEqual({ description: 'Obligatoire.', failure: 'Trop basse.' })
    expect(splitResubmitError(new Error('x'), 'Repli').description).toBeNull()
    expect(splitResubmitError(new Error('x'), 'Repli').failure).not.toBeNull()
  })

  it('lit l’action demandée depuis la liste', () => {
    expect(priceReviewIntentFrom('add-proof')).toBe('add-proof')
    expect(priceReviewIntentFrom('resubmit')).toBe('resubmit')
    expect(priceReviewIntentFrom('cancel')).toBe('cancel')
    expect(priceReviewIntentFrom('pay')).toBeNull()
    expect(priceReviewIntentFrom(undefined)).toBeNull()
  })
})
