import { describe, expect, it } from 'vitest'
import type { PrestationPlaceTracking, ProducerCandidature } from '../../types'
import { producerPlaceView } from '../producerPlace'

/** Places d'une mission prestation, textes de la maquette P2 (#341). Période du 11 janvier au 9 février 2027. */
const JAN_6 = new Date('2027-01-06T10:00:00Z')

function place(tracking: Partial<PrestationPlaceTracking>, overrides: Record<string, unknown> = {}): ProducerCandidature {
  return {
    id: 'c1', status: 'confirmed', status_label: 'Confirmée', created_at: '2027-01-02T10:00:00Z',
    place: { accepted_at: '2027-01-05T08:40:00Z', confirmed_at: '2027-01-05T09:00:00Z', renounce_until: '2027-02-02', visit_until: '2027-02-09', closed: null, ...tracking },
    ...overrides,
  } as unknown as ProducerCandidature
}
const shipment = (step: string, label: string, extra = {}) => ({
  tunnel_status: step, tunnel_status_label: label, recu_le: '2027-01-14T10:20:00Z', unboxing_deadline_at: '2027-01-17T10:20:00Z', avis_deadline_at: null, ...extra,
})

describe('producerPlaceView', () => {
  it('candidature reçue', () => {
    expect(producerPlaceView(place({ accepted_at: null, confirmed_at: null }, { status: 'pending' }), JAN_6)).toEqual({
      label: 'En attente', kind: 'pending', lines: ['Candidature reçue le 2 janvier'],
    })
  })

  it('à reconfirmer : l’échéance de la Face, sauf si le contrat la dit déjà', () => {
    const accepted = place({ confirmed_at: null }, { status: 'accepted', reconfirm_deadline: '2027-01-07T08:40:00Z' })

    expect(producerPlaceView(accepted, JAN_6)).toEqual({
      label: 'À reconfirmer', kind: 'dispute', lines: ['Acceptée le 5 janvier', 'Doit confirmer sa place avant le 7 janvier à 09:40'],
    })
    expect(producerPlaceView(accepted, JAN_6, { deadlineShownElsewhere: true })?.lines).toEqual(['Acceptée le 5 janvier'])
  })

  it('en attente de passage : avant la période, pendant, après', () => {
    expect(producerPlaceView(place({}), JAN_6)).toEqual({
      label: 'En attente de passage', kind: 'accepted', lines: ['Place confirmée le 5 janvier', 'Peut renoncer sans sanction jusqu\'au 2 février'],
    })
    const started = place({}, { release_period_started: { starts_on: '2027-01-11', ends_on: '2027-02-09', closes_on: '2027-02-12' } })
    expect(producerPlaceView(started, new Date('2027-01-20T10:00:00Z'))?.lines[1]).toBe('Peut passer jusqu\'au 9 février')
    // Le 9 février finit à 23:00 UTC au Bénin.
    expect(producerPlaceView(started, new Date('2027-02-09T22:59:59Z'))?.lines[1]).toBe('Peut passer jusqu\'au 9 février')
    expect(producerPlaceView(started, new Date('2027-02-09T23:00:00Z'))?.lines[1]).toBe('Période terminée le 9 février, aucun passage confirmé')
  })

  it('passage confirmé, puis chaque vidéo', () => {
    expect(producerPlaceView(place({}, { shipment: shipment('received', 'Passage confirmé') }), JAN_6)).toEqual({
      label: 'Passage confirmé', kind: 'delivered', lines: ['Passée le 14 janvier à 11:20', 'Vidéo sur place attendue avant le 17 janvier à 11:20'],
    })
    expect(producerPlaceView(place({}, { shipment: shipment('avis_pending', 'Avis attendu', { avis_deadline_at: '2027-01-25T09:00:00Z' }) }), JAN_6)?.lines[1])
      .toBe('Avis attendu avant le 25 janvier à 10:00')
    expect(producerPlaceView(place({}, { status: 'completed', shipment: shipment('completed', 'Terminé') }), JAN_6))
      .toEqual({ label: 'Terminé', kind: 'completed', lines: ['Passée le 14 janvier à 11:20'] })
  })

  it('place close : le texte du serveur, et la place libérée quand elle est rouverte', () => {
    const closed = { kind: 'renounced', text: 'A renoncé le 20 janvier', reopening: 'Clôture des candidatures passée\u00A0: la place reste fermée', is_open: false }

    expect(producerPlaceView(place({ closed }, { status: 'cancelled' }), JAN_6)).toEqual({ label: 'Place fermée', kind: 'closed', lines: [closed.text, closed.reopening] })
    expect(producerPlaceView(place({ closed: { ...closed, reopening: 'Place rouverte aux candidatures jusqu\'au 4 janvier', is_open: true } }, { status: 'cancelled' }), JAN_6)?.label).toBe('Place libérée')
    expect(producerPlaceView(place({ closed: { kind: 'other', text: null, reopening: null, is_open: false } }, { status: 'cancelled' }), JAN_6)?.lines).toEqual([])
  })

  it('produit, candidature refusée ou retirée : la carte garde son statut', () => {
    expect(producerPlaceView({ ...place({}), place: undefined }, JAN_6)).toBeNull()
    expect(producerPlaceView(place({ accepted_at: null, confirmed_at: null }, { status: 'cancelled' }), JAN_6)).toBeNull()
    expect(producerPlaceView(place({}, { status: 'rejected' }), JAN_6)).toBeNull()
  })
})
