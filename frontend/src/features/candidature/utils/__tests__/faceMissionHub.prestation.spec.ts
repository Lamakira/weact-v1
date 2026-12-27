import { describe, expect, it } from 'vitest'
import { deriveFaceHubState } from '../faceMissionHub'
import { candidatureNextStep } from '../candidaturePresentation'
import type { FaceCandidature } from '../../types'
import type { Shipment } from '@/components/ugc'
import type { Mission, MissionCandidature } from '@/features/mission/types'

/**
 * Étapes d'une place de mission prestation (#336) : le passage remplace le colis, puis viennent les vidéos.
 * Période du 11 janvier au 9 février 2027.
 */
const mission = {
  id: 'm1', titre: 'Soin', type_mission: 'ugc', type_compensation: 'product', ugc_nature: 'prestation',
  prestation_location: 'on_site', validity_starts_on: '2027-01-11', validity_ends_on: '2027-02-09',
} as unknown as Mission

const validatedOnSite = [{ kind: 'unboxing', validation_status: 'validated', validated_at: '2027-01-17T10:20:00Z' }]

function hub(shipment: Partial<Shipment> | null, now: string, overrides: Partial<MissionCandidature> = {}) {
  const candidature = {
    id: 'c1', status: 'confirmed', status_label: 'Confirmée', conversation_id: 'conv-1',
    shipment: shipment as Shipment | null, deliverables: validatedOnSite, ...overrides,
  } as unknown as MissionCandidature
  return deriveFaceHubState(mission, candidature, { isUgc: true, producerName: 'Spa Lumière', now: new Date(now) })
}

const waiting = { tunnel_status: 'awaiting_visit', tunnel_status_label: 'En attente de passage', recu_le: null } as Partial<Shipment>
const visited = (tunnel_status: string, extra: Partial<Shipment> = {}) =>
  ({ tunnel_status, tunnel_status_label: '', recu_le: '2027-01-14T10:20:00Z', ...extra }) as Partial<Shipment>
const current = (state: ReturnType<typeof hub>) => state.steps[state.currentStep]

describe('deriveFaceHubState : place prestation', () => {
  it('six étapes, dont le passage avant les vidéos', () => {
    expect(hub(waiting, '2027-01-12T10:00:00Z').steps).toEqual([
      'Candidature', 'Acceptée', 'Reconfirmée', 'Passage', 'Livrables', 'Terminée',
    ])
  })

  it.each([
    ['veille du premier jour, 23 h 59 au Bénin', '2027-01-10T22:59:00Z', undefined, 'primary'],
    ['premier jour, minuit au Bénin', '2027-01-10T23:00:00Z', 'visit', 'ghost'],
    ['dernier jour, 23 h 59 au Bénin', '2027-02-09T22:59:00Z', 'visit', 'ghost'],
    ['lendemain, minuit au Bénin', '2027-02-09T23:00:00Z', undefined, 'primary'],
  ])('%s : le passage ne se confirme que pendant la période', (_, now, barKey, chatKind) => {
    const state = hub(waiting, now)

    expect(current(state)).toBe('Passage')
    expect(state.barAction?.key).toBe(barKey)
    // Une seule action pleine à la fois.
    expect(state.action).toMatchObject({ key: 'chat', kind: chatKind })
  })

  it.each([
    [visited('received', { unboxing_deadline_at: '2027-01-17T10:20:00Z' }), 'Envoyez votre vidéo sur place'],
    [visited('unboxing_in_review'), 'Le producteur regarde votre vidéo sur place'],
    [visited('avis_pending', { avis_deadline_at: '2027-01-24T10:20:00Z' }), 'Envoyez votre vidéo Avis'],
    [visited('avis_in_review'), 'Le producteur regarde votre vidéo Avis'],
    [visited('suspended'), 'Deal suspendu'],
  ])('après le passage : étape Livrables, %#', (shipment, headline) => {
    const state = hub(shipment, '2027-01-15T10:00:00Z')

    expect(current(state)).toBe('Livrables')
    expect(state.next.headline).toBe(headline)
    expect(`${state.next.headline} ${state.next.text}`).not.toMatch(/unboxing|produit|livraison|colis/i)
  })

  it('place libérée après une suspension : arrêtée aux vidéos', () => {
    const state = hub(visited('suspended'), '2027-01-30T10:00:00Z', { status: 'cancelled' })

    expect(state.stopped).toBe(true)
    expect(current(state)).toBe('Livrables')
  })

  it('terminée sans argent : aucun versement annoncé', () => {
    const state = hub(visited('completed'), '2027-01-30T10:00:00Z', { status: 'completed' })

    expect(state.currentStep).toBe(6)
    expect(state.next.text).toBe('Vos vidéos sont validées.')
  })

  it('terminée et payée : le montant versé', () => {
    const state = hub(visited('completed'), '2027-01-30T10:00:00Z', { status: 'completed', montant_face_recoit: 36000 })

    expect(state.next.text.replace(/\s/g, ' ')).toBe('36 000 F CFA ont été versés sur votre portefeuille.')
  })
})

it('« Mes candidatures » : une place prestation n’attend jamais une expédition', () => {
  const candidature = {
    status: 'confirmed', status_label: 'Confirmée', shipment: null,
    mission: { type_compensation: 'product', ugc_nature: 'prestation' },
  } as unknown as FaceCandidature

  expect(candidatureNextStep(candidature)).toBe('Votre passage')
})

it('place à confirmer : toujours « confirmer », seule la pastille de la maquette dit « À reconfirmer » (#330)', () => {
  const state = hub(null, '2027-01-05T10:00:00Z', { status: 'accepted', reconfirm_deadline: '2027-01-07T08:40:00Z' })

  expect(state.pill.label).toBe('À reconfirmer')
  expect(state.action).toMatchObject({ key: 'reconfirm', label: 'Confirmer ma place' })
  expect(`${state.next.headline} ${state.next.text}`).not.toMatch(/reconfirm/i)
  expect(candidatureNextStep({
    status: 'accepted', status_label: 'Acceptée', mission: { type_compensation: 'product', ugc_nature: 'prestation' },
  } as unknown as FaceCandidature)).toBe('Confirmer votre place')
})

describe('place prestation fermée (#330)', () => {
  const place_closed = { title: 'Vous avez renoncé à votre place', text: 'Votre place est fermée depuis le 20 janvier. Aucune sanction ne s\'applique à votre compte.' }
  const closed = (shipment: Partial<Shipment> | null) => hub(shipment, '2027-01-22T10:00:00Z', { status: 'cancelled', place_closed })

  it('garde l’étape atteinte : passage attendu, vidéos en cours, ou place jamais confirmée', () => {
    expect(current(closed(waiting))).toBe('Passage')
    expect(current(closed(visited('suspended')))).toBe('Livrables')
    expect(current(closed(null))).toBe('Reconfirmée')
  })

  it('reprend le titre et la raison du serveur', () => {
    const state = closed(waiting)

    expect(state.stopped).toBe(true)
    expect(state.pill).toEqual({ tone: 'mute', label: 'Place fermée' })
    expect(state.next).toMatchObject({ headline: place_closed.title, text: place_closed.text, who: 'Place fermée' })
    expect(state.action.key).toBe('browse')
  })
})
