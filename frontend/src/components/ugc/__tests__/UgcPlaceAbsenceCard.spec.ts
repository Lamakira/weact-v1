import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import UgcPlaceAbsenceCard from '../UgcPlaceAbsenceCard.vue'

/** Place prestation close sans passage (#338, maquette F5), sur place et à domicile. */
function sentence(producerName: string, atHome: boolean): string {
  const card = mount(UgcPlaceAbsenceCard, {
    props: {
      producerName, atHome, validityEndsOn: '2027-01-05',
      suspendedAt: '2027-01-07T23:00:00Z', reactivationDeadline: '2027-01-14T23:00:00Z',
    },
    global: { stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] } } },
  })
  return card.text().replace(/\s+/g, ' ')
}

describe('UgcPlaceAbsenceCard', () => {
  it('sur place, la Face devait venir', () => {
    expect(sentence('Spa Lumière', false)).toContain('Vous n’avez pas confirmé de passage chez Spa Lumière avant le 5 janvier')
    expect(sentence('', false)).toContain('de passage chez le Producteur avant')
  })

  it('à domicile, c’est le Producteur qui passe', () => {
    expect(sentence('Spa Lumière', true)).toContain('Vous n’avez pas confirmé le passage de Spa Lumière avant le 5 janvier')
    expect(sentence('Institut Éclat', true)).toContain('le passage d\'Institut Éclat avant')
    expect(sentence('', true)).toContain('le passage du Producteur avant')
  })
})
