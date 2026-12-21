import { describe, it, expect } from 'vitest'
import { deriveFaceHubState, formatRemaining, formatShortDate } from '../faceMissionHub'
import type { Mission, MissionCandidature } from '@/features/mission/types'
import { formatMoney } from '@/utils/money'

function mission(overrides: Partial<Mission> = {}): Mission {
  return {
    id: 'm1',
    titre: 'Spot TV',
    date_tournage: '2026-10-23',
    budget: 100000,
    lieu: 'Cotonou',
    ...overrides,
  } as Mission
}

function cand(overrides: Partial<MissionCandidature> = {}): MissionCandidature {
  return {
    id: 'c1',
    mission_id: 'm1',
    face_id: 'f1',
    status: 'pending',
    status_label: 'En attente',
    message_motivation: null,
    created_at: '2026-10-01T08:00:00Z',
    updated_at: '2026-10-01T08:00:00Z',
    ...overrides,
  }
}

const std = { isUgc: false, producerName: 'Tropical Bénin' }
const ugc = { isUgc: true, producerName: 'Tropical Bénin' }

describe('deriveFaceHubState — mission standard', () => {
  it('pending : candidature envoyée, étape Sélection, retrait possible', () => {
    const s = deriveFaceHubState(mission(), cand(), std)
    expect(s.steps).toEqual(['Candidature', 'Sélection', 'Confirmation', 'Tournage', 'Payée'])
    expect(s.currentStep).toBe(1)
    expect(s.pill).toEqual({ tone: 'info', label: 'Candidature envoyée' })
    expect(s.action.key).toBe('cancel')
    expect(s.stopped).toBe(false)
  })

  it('selection_payment_pending : ambre, « Le producteur finalise sa sélection »', () => {
    const s = deriveFaceHubState(mission(), cand({ display_status: 'selection_payment_pending' }), std)
    expect(s.pill).toEqual({ tone: 'warn', label: 'Sélection en cours de paiement' })
    expect(s.next.headline).toBe('Le producteur finalise sa sélection')
    expect(s.next.who).toBe('Le producteur doit agir')
  })

  it('accepted : confirmation directe avec échéance et compte à rebours', () => {
    const s = deriveFaceHubState(
      mission(),
      cand({ status: 'accepted', confirmation_deadline: '2026-10-22T08:51:00+00:00', montant_face_recoit: 85000 }),
      std,
    )
    expect(s.currentStep).toBe(2)
    expect(s.pill).toEqual({ tone: 'warn', label: 'À confirmer' })
    expect(s.action.key).toBe('confirm')
    expect(s.action.label).toBe('Confirmer ma participation')
    expect(s.action.sub).toContain('Avant le')
    expect(s.next.deadline).toBe('2026-10-22T08:51:00+00:00')
    expect(s.next.text).toContain(formatMoney())
  })

  it('accepted sans échéance : pas de sous-libellé ni de compte à rebours', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'accepted' }), std)
    expect(s.action.sub).toBe('')
    expect(s.next.deadline).toBeNull()
  })

  it('confirmed avec conversation : vert, Rendez-vous le …, chat ouvert', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'confirmed', conversation_id: 'conv-1' }), std)
    expect(s.currentStep).toBe(3)
    expect(s.pill).toEqual({ tone: 'ok', label: 'Confirmée' })
    expect(s.next.headline).toMatch(/^Rendez-vous le /)
    expect(s.action).toMatchObject({ key: 'chat', sub: 'Producteur : Tropical Bénin' })
    expect(s.chatOpen).toBe(true)
  })

  it('in_progress sans conversation : le chat reste verrouillé, action de repli', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'in_progress' }), std)
    expect(s.pill.tone).toBe('ok')
    expect(s.chatOpen).toBe(false)
    expect(s.action.key).toBe('browse')
  })

  it('completed : tout est accompli, payée', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'completed', conversation_id: 'c', montant_face_recoit: 90000 }), std)
    expect(s.currentStep).toBe(s.steps.length)
    expect(s.pill).toEqual({ tone: 'ok', label: 'Payée' })
    expect(s.next.text).toContain(formatMoney())
  })

  it('rejected : « Non retenue » grise, jamais verte, parcours interrompu', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'rejected', status_label: 'Refusée' }), std)
    expect(s.pill).toEqual({ tone: 'mute', label: 'Non retenue' })
    expect(s.stopped).toBe(true)
    expect(s.action.key).toBe('browse')
  })

  it('expired sans réponse du producteur : libellé du backend, étape Sélection', () => {
    const s = deriveFaceHubState(
      mission(),
      cand({ status: 'expired', display_status: 'expired', display_status_label: 'Sans réponse du producteur' }),
      std,
    )
    expect(s.pill).toEqual({ tone: 'mute', label: 'Sans réponse du producteur' })
    expect(s.currentStep).toBe(1)
    expect(s.next.headline).toBe('Le producteur n’a pas répondu')
  })

  it('expired après sélection : libellé « Expirée », étape Confirmation', () => {
    const s = deriveFaceHubState(
      mission(),
      cand({ status: 'expired', display_status: 'expired', display_status_label: 'Expirée' }),
      std,
    )
    expect(s.pill).toEqual({ tone: 'mute', label: 'Expirée' })
    expect(s.currentStep).toBe(2)
    expect(s.stopped).toBe(true)
  })

  it('place UGC libérée faute de vidéo : dit pourquoi, sans rien proposer à terminer', () => {
    const s = deriveFaceHubState(
      mission(),
      cand({ status: 'cancelled', shipment: { tunnel_status: 'suspended' } as MissionCandidature['shipment'] }),
      ugc,
    )

    expect(s.pill).toEqual({ tone: 'mute', label: 'Annulée' })
    expect(s.currentStep).toBe(3)
    expect(s.stopped).toBe(true)
    expect(s.action.key).toBe('browse')
    expect(s.next).toMatchObject({
      headline: 'Votre place a été libérée',
      text: 'Le délai pour envoyer vos vidéos est passé. D’autres missions vous attendent.',
    })
  })

  it('cancelled : grise, interrompue', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'cancelled' }), std)
    expect(s.pill).toEqual({ tone: 'mute', label: 'Annulée' })
    expect(s.stopped).toBe(true)
  })

  it('mission_closed : grise, pas d’annulation proposée', () => {
    const s = deriveFaceHubState(mission(), cand({ display_status: 'mission_closed' }), std)
    expect(s.pill.label).toBe('Mission clôturée')
    expect(s.action.key).toBe('browse')
  })
})

describe('deriveFaceHubState — mission UGC', () => {
  it('utilise les étapes UGC', () => {
    expect(deriveFaceHubState(mission(), cand(), ugc).steps).toEqual([
      'Candidature',
      'Acceptée',
      'Reconfirmée',
      'Livrables',
      'Terminée',
    ])
  })

  it('accepted : reconfirmation avec reconfirm_deadline', () => {
    const s = deriveFaceHubState(
      mission(),
      cand({ status: 'accepted', reconfirm_deadline: '2026-10-22T08:51:00+00:00', confirmation_deadline: null }),
      ugc,
    )
    expect(s.action.key).toBe('reconfirm')
    expect(s.next.deadline).toBe('2026-10-22T08:51:00+00:00')
    expect(s.currentStep).toBe(2)
  })

  it('confirmed sans expédition : le producteur prépare l’envoi', () => {
    const waiting = deriveFaceHubState(mission(), cand({ status: 'confirmed' }), ugc)
    expect(waiting.next.headline).toBe('Le producteur prépare l’envoi')
  })

  const parcel = (tunnel_status: string, overrides: Record<string, unknown> = {}) =>
    ({
      id: 's1',
      tunnel_status,
      shipped_at: '2026-12-04T14:10:00Z',
      recu_le: '2026-12-10T08:00:00Z',
      unboxing_deadline_at: '2026-12-17T08:00:00Z',
      avis_deadline_at: null,
      ...overrides,
    }) as unknown as MissionCandidature['shipment']
  const validated = [
    { id: 'v1', kind: 'unboxing', validation_status: 'validated', validated_at: '2026-12-12T08:00:00Z' },
  ] as unknown as MissionCandidature['deliverables']

  // [étape, envoi, titre, qui agit, bouton de la barre du téléphone]
  it.each([
    ['colis en route', parcel('shipped'), 'Confirmez la réception du produit', 'C’est à vous d’agir', 'Produit reçu'],
    ['Unboxing attendu', parcel('received'), 'Envoyez votre vidéo Unboxing', 'À vous d’agir', 'Choisir une vidéo'],
    ['Unboxing à valider', parcel('unboxing_in_review'), 'Le producteur regarde votre vidéo Unboxing', 'Le producteur doit agir', 'Ouvrir le chat'],
    ['Avis attendu', parcel('avis_pending', { avis_deadline_at: '2026-12-20T08:00:00Z' }), 'Envoyez votre vidéo Avis', 'À vous d’agir', 'Choisir une vidéo'],
    ['Avis à valider', parcel('avis_in_review'), 'Le producteur regarde votre vidéo Avis', 'Le producteur doit agir', 'Ouvrir le chat'],
    ['deal suspendu', parcel('suspended'), 'Deal suspendu', '', 'Ouvrir le chat'],
    ['étape inconnue', parcel('etape_inconnue'), 'Livraison et vidéos en cours', '', 'Ouvrir le chat'],
  ])('%s : le titre et le bouton de la barre parlent de la même action', (_, shipment, headline, who, button) => {
    const s = deriveFaceHubState(
      mission(),
      cand({ status: 'confirmed', conversation_id: 'conv-1', shipment, deliverables: validated }),
      ugc,
    )
    expect(s.next.headline).toBe(headline)
    expect(s.next.who).toBe(who)
    expect((s.barAction ?? s.action).label).toBe(button)
    // Ordinateur : l'action a déjà son bouton dans la carte de suivi, celui du haut reste le chat.
    expect(s.action.label).toBe('Ouvrir le chat')
  })

  it.each([
    [true, 'Votre compte UGC est suspendu.'],
    [false, 'Aucune vidéo n’est attendue pour le moment.'],
  ])('deal suspendu, compte de la Face suspendu : %s', (is_suspended, text) => {
    const dispute = { disputes: [], is_suspended } as unknown as MissionCandidature['ugc_dispute']
    const s = deriveFaceHubState(mission(), cand({ status: 'confirmed', shipment: parcel('suspended'), ugc_dispute: dispute }), ugc)

    expect(s.next).toMatchObject({ headline: 'Deal suspendu', text })
  })
})

describe('deriveFaceHubState — argent rendu au Producteur (face_pay_returned)', () => {
  const received = {
    id: 's1',
    tunnel_status: 'received',
    shipped_at: '2026-12-04T14:10:00Z',
    recu_le: '2026-12-10T08:00:00Z',
    unboxing_deadline_at: '2026-12-17T08:00:00Z',
    avis_deadline_at: null,
  } as unknown as MissionCandidature['shipment']
  const OLD_UPLOAD = 'Choisissez-la dans la carte de suivi. Passé la date limite, votre compte est suspendu.'

  it('vidéo attendue : le texte dit que la vidéo ne sera pas payée, sans parler de suspension', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'confirmed', shipment: received, face_pay_returned: true }), ugc)
    expect(s.next.text).toBe(
      'Choisissez-la dans la carte de suivi. Cette vidéo ne sera pas payée\u00A0: l\'argent a été rendu au Producteur.',
    )
    expect(s.next.text).not.toContain('suspendu')
  })

  it.each([false, undefined])('vidéo attendue, face_pay_returned %s : texte inchangé', (value) => {
    const s = deriveFaceHubState(mission(), cand({ status: 'confirmed', shipment: received, face_pay_returned: value }), ugc)
    expect(s.next.text).toBe(OLD_UPLOAD)
  })

  it('terminée : « rien ne vous est versé » à la place du montant versé, la note facultative suit', () => {
    const done = { status: 'completed', montant_face_recoit: 27000, can_rate: true, face_pay_returned: true } as const
    const s = deriveFaceHubState(mission(), cand(done), ugc)
    expect(s.next.text).toBe(
      'Vous avez terminé en retard\u00A0: l\'argent a été rendu au Producteur, rien ne vous est versé. Noter le producteur est facultatif : votre avis aide les autres Faces à choisir leurs missions.',
    )
    expect(s.next.text).not.toContain('27')
    expect(s.next.text).not.toContain('portefeuille')
  })

  it('terminée sans note possible : seule la phrase d\'argent rendu', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'completed', face_pay_returned: true }), ugc)
    expect(s.next.text).toBe(
      'Vous avez terminé en retard\u00A0: l\'argent a été rendu au Producteur, rien ne vous est versé.',
    )
  })

  it('terminée, face_pay_returned faux : montant versé comme avant', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'completed', montant_face_recoit: 27000, face_pay_returned: false }), ugc)
    expect(s.next.text).toContain('ont été versés sur votre portefeuille.')
    expect(s.next.text).not.toContain('argent a été rendu')
  })
})

describe('deriveFaceHubState — signature du contrat d\'image', () => {
  it('mustSign : l\'action de confirmation devient « Lire, signer et confirmer » (mission standard)', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'accepted' }), { ...std, mustSign: true })
    expect(s.action.key).toBe('confirm')
    expect(s.action.label).toBe('Lire, signer et confirmer')
  })

  it('mustSign : idem pour la reconfirmation UGC', () => {
    const s = deriveFaceHubState(mission(), cand({ status: 'accepted' }), { ...ugc, mustSign: true })
    expect(s.action.key).toBe('reconfirm')
    expect(s.action.label).toBe('Lire, signer et confirmer')
  })

  it('sans mustSign : libellés d\'origine', () => {
    expect(deriveFaceHubState(mission(), cand({ status: 'accepted' }), std).action.label).toBe('Confirmer ma participation')
    expect(deriveFaceHubState(mission(), cand({ status: 'accepted' }), ugc).action.label).toBe('Reconfirmer ma participation')
  })
})

describe('formatRemaining', () => {
  const now = new Date('2026-10-20T10:00:00Z')

  it('jours + heures', () => {
    expect(formatRemaining('2026-10-22T02:30:00Z', now)).toBe('Reste 1 j 16 h')
  })
  it('heures + minutes', () => {
    expect(formatRemaining('2026-10-20T13:40:00Z', now)).toBe('Reste 3 h 40')
  })
  it('minutes seules', () => {
    expect(formatRemaining('2026-10-20T10:12:00Z', now)).toBe('Reste 12 min')
  })
  it('échéance passée', () => {
    expect(formatRemaining('2026-10-20T09:00:00Z', now)).toBe('Échéance dépassée')
  })
})

describe('formatShortDate', () => {
  it('formate sans décalage de fuseau', () => {
    expect(formatShortDate('2026-10-23')).toMatch(/23/)
    expect(formatShortDate('2026-10-23')).toMatch(/oct/)
  })
  it('retourne une chaîne vide pour une valeur absente', () => {
    expect(formatShortDate(null)).toBe('')
  })
})
