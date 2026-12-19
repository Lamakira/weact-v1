import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import PriceProofList from '../PriceProofList.vue'
import type { PriceProof } from '../ugc'

const pdf: PriceProof = {
  id: 'p-1',
  kind: 'file',
  name: 'carte-des-soins-2026.pdf',
  mime_type: 'application/pdf',
  url: 'https://api.weact.bj/api/v1/price-proofs/p-1?expires=1&signature=abc',
  created_at: '2026-12-18T10:00:00+00:00',
}
const photo: PriceProof = { ...pdf, id: 'p-2', name: 'carte.jpg', mime_type: 'image/jpeg', url: 'https://api.weact.bj/api/v1/price-proofs/p-2?signature=def' }
const link: PriceProof = { ...pdf, id: 'p-3', kind: 'link', name: 'https://spa-lumiere.bj/tarifs', mime_type: null, url: 'https://spa-lumiere.bj/tarifs' }

describe('PriceProofList', () => {
  it('montre chaque preuve avec son type et qui l’a ajoutée, ouverte dans un nouvel onglet', () => {
    const wrapper = mount(PriceProofList, { props: { proofs: [pdf, photo, link], ownerName: 'Spa Lumière' } })

    const rows = wrapper.findAll('[data-testid="price-proof-link"]')
    expect(rows).toHaveLength(3)
    expect(rows[0]!.text()).toContain('carte-des-soins-2026.pdf')
    expect(rows[0]!.text()).toContain('PDF · ajoutée par Spa Lumière')
    expect(rows[1]!.text()).toContain('Photo · ajoutée par Spa Lumière')
    expect(rows[2]!.text()).toContain('Lien · ajouté par Spa Lumière')
    expect(rows[0]!.attributes('href')).toBe(pdf.url)
    expect(rows[2]!.attributes('href')).toBe('https://spa-lumiere.bj/tarifs')
    for (const row of rows) {
      expect(row.attributes('target')).toBe('_blank')
      expect(row.attributes('rel')).toBe('noopener noreferrer nofollow')
    }
    expect(wrapper.text()).toContain('Preuve de prix')
  })

  it('ne rend rien sans preuve (deals créés avant la preuve de prix)', () => {
    const wrapper = mount(PriceProofList, { props: { proofs: [] } })

    expect(wrapper.html()).toBe('<!--v-if-->')
  })

  it('sans nom de Producteur, n’affiche que le type', () => {
    const wrapper = mount(PriceProofList, { props: { proofs: [pdf], title: '' } })

    expect(wrapper.find('[data-testid="price-proof-link"]').text()).toContain('PDF')
    expect(wrapper.text()).not.toContain('ajoutée par')
    expect(wrapper.text()).not.toContain('Preuve de prix')
  })
})
