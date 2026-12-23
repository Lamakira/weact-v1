import { describe, expect, it } from 'vitest'
import type { FaceCandidature } from '../../types'
import { candidatureFaceStatusLabel, candidatureFacts } from '../candidaturePresentation'

/** « Mes candidatures » d'une mission prestation (#334) : la Face reçoit une prestation, pas un produit. */
function receives(mission: Partial<FaceCandidature['mission']>, overrides: Partial<FaceCandidature> = {}): string | undefined {
  const candidature = {
    status: 'pending',
    status_label: 'En attente',
    mission: { titre: 'Soin', type_compensation: 'product', ugc_nature: 'prestation', nom_produit: 'Soin visage éclat 60 min', montant_remuneration: null, ...mission },
    producer: { display_name: 'Spa Lumière' },
    ...overrides,
  } as FaceCandidature
  return candidatureFacts(candidature).find((fact) => fact.key === 'receives')?.value.replace(/\s/g, ' ')
}

describe('candidatureFacts : mission prestation', () => {
  it('nomme la prestation, avec le montant en UGC payant', () => {
    expect(receives({})).toBe('Prestation : Soin visage éclat 60 min')
    expect(receives({ type_compensation: 'hybrid', montant_remuneration: 40000 })).toBe('Prestation : Soin visage éclat 60 min + 40 000 F CFA')
  })

  it('argent rendu au Producteur', () => {
    expect(receives({ montant_remuneration: 40000 }, { face_pay_returned: true })).toBe('Prestation : Soin visage éclat 60 min (argent rendu au Producteur)')
  })
})

it('« Mes candidatures » : une place fermée ne se lit pas « Annulée »', () => {
  const candidature = {
    status: 'cancelled', status_label: 'Annulée', mission: { type_compensation: 'product', ugc_nature: 'prestation' },
    place_closed: { title: 'Vous avez renoncé à votre place', text: 'Votre place est fermée depuis le 20 janvier.' },
  } as unknown as FaceCandidature

  expect(candidatureFaceStatusLabel(candidature)).toBe('Place fermée')
})
