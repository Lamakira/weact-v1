import { afterEach, describe, expect, it, vi } from 'vitest'
import { BookingStatus, type Booking } from '../../types'
import {
  bookingAmountLabels,
  bookingListAction,
  bookingListStatusLabel,
  bookingListSubtitle,
  buildBookingView,
  formatDeadlineLong,
  formatRemaining,
  nextCountdownLabel,
  otherKnownName,
  type BookingRole,
} from '../bookingPresentation'

function makeBooking(overrides: Record<string, unknown> = {}): Booking {
  return {
    id: 'uuid-1',
    status: 'pending',
    type_contenu: 'Publicité',
    date_debut: '2026-10-23T08:00:00+00:00',
    accepted_at: null,
    montant_face_recoit: 85000,
    montant_total_producteur: 110000,
    face: { userable: { prenom: 'Adjoua', nom: 'Kouassi' } },
    producer: { userable: { display_name: 'Tropical Bénin' } },
    can_rate: false,
    ...overrides,
  } as unknown as Booking
}

function title(overrides: Record<string, unknown>, role: BookingRole): string {
  return buildBookingView(makeBooking(overrides), role, new Date('2026-10-20T10:00:00Z').getTime()).title
}

describe('compte supprimé de l’autre partie', () => {
  const gone = { is_deleted: true, userable: { prenom: 'Utilisateur', nom: 'supprimé' } }

  it('son nom de remplacement n’entre dans aucune phrase', () => {
    expect(otherKnownName(makeBooking({ face: gone }), 'producer')).toBeNull()
    expect(title({ status: 'cancelled_by_face', face: gone }, 'producer')).toBe('Cette Face a annulé le booking')
    expect(title({ status: 'completed', producer: { is_deleted: true, userable: { display_name: 'Compte supprimé' } } }, 'face')).toBe(
      'Booking terminé avec ce Producteur',
    )
  })
})

describe('buildBookingView — titres selon le statut et le rôle', () => {
  it.each([
    [{ status: 'pending' }, 'producer', 'Demande envoyée à Adjoua'],
    [{ status: 'pending' }, 'face', 'Nouvelle demande de Tropical Bénin'],
    [{ status: 'accepted', payment_deadline: '2026-10-20T14:00:00+01:00' }, 'producer', 'Adjoua a accepté : payez avant 14:00'],
    [{ status: 'accepted' }, 'face', 'Booking accepté : en attente du paiement'],
    [{ status: 'paid' }, 'producer', 'Booking confirmé avec Adjoua'],
    [{ status: 'paid' }, 'face', 'Booking confirmé avec Tropical Bénin'],
    [{ status: 'confirmed_by_face' }, 'producer', 'Booking confirmé avec Adjoua'],
    [{ status: 'confirmed_by_producer' }, 'face', 'Booking confirmé avec Tropical Bénin'],
    [{ status: 'completed' }, 'producer', 'Booking terminé avec Adjoua'],
    [{ status: 'completed' }, 'face', 'Booking terminé avec Tropical Bénin'],
    [{ status: 'refused' }, 'producer', 'Adjoua a refusé la demande'],
    [{ status: 'refused' }, 'face', 'Demande refusée'],
    [{ status: 'expired' }, 'producer', "Demande expirée sans réponse d'Adjoua"],
    [{ status: 'expired', accepted_at: '2026-10-19T10:00:00Z' }, 'producer', 'Demande expirée : paiement non effectué'],
    [{ status: 'expired', accepted_at: '2026-10-19T10:00:00Z' }, 'face', 'Demande expirée : paiement non reçu'],
    [{ status: 'cancelled_by_producer' }, 'producer', 'Booking annulé'],
    [{ status: 'cancelled_by_producer' }, 'face', 'Booking annulé par Tropical Bénin'],
    [{ status: 'cancelled_by_face' }, 'producer', 'Adjoua a annulé le booking'],
    [{ status: 'cancelled_by_face' }, 'face', 'Vous avez annulé le booking'],
    [{ status: 'no_show' }, 'producer', "Absence d'Adjoua signalée"],
    [{ status: 'no_show' }, 'face', 'Votre absence a été signalée'],
    [{ status: 'commission_paid', type_contenu: 'UGC' }, 'producer', "Commission réglée\u00A0: en attente d'Adjoua"],
    [{ status: 'commission_paid', type_contenu: 'UGC' }, 'face', 'Nouvelle demande de Tropical Bénin'],
  ] as const)('%j vu par %s → « %s »', (overrides, role, expected) => {
    expect(title(overrides as Record<string, unknown>, role)).toBe(expected)
  })

  it('élision devant une voyelle dans les titres et « Et ensuite ? »', () => {
    const next = (overrides: Record<string, unknown>) =>
      buildBookingView(makeBooking(overrides), 'producer', new Date('2026-10-20T10:00:00Z').getTime()).next.headline
    const prestation = { type_contenu: 'UGC', ugc_nature: 'prestation', status: 'accepted', validity_ends_on: '2026-11-20', shipment: { tunnel_status: 'awaiting_visit' } }

    expect(title({ status: 'pending', producer: { userable: { display_name: 'Institut Belle' } } }, 'face')).toBe("Nouvelle demande d'Institut Belle")
    expect(next({ status: 'pending' })).toBe("En attente de la réponse d'Adjoua")
    expect(next({ status: 'no_show' })).toBe("Vous avez signalé l'absence d'Adjoua")
    expect(next(prestation)).toBe("Fixez le passage d'Adjoua")
  })

  it('période finie : annoncée sur la demande à accepter, pas tant que la commission reste à régler', () => {
    const next = (status: string) =>
      buildBookingView(
        makeBooking({ status, type_contenu: 'UGC', ugc_nature: 'prestation', validity_ends_on: '2026-10-19' }),
        'face',
        new Date('2026-10-20T10:00:00Z').getTime(),
      ).next.headline

    expect(next('commission_paid')).toBe('La période de validité est terminée')
    expect(next('pending')).toBe("Le Producteur doit d'abord régler la commission")
  })

  it('« payez avant » retombe sur une formule sans heure quand aucune échéance n’est fournie', () => {
    expect(title({ status: 'accepted' }, 'producer')).toBe('Adjoua a accepté : payez pour confirmer')
  })
})

describe('buildBookingView — pastille', () => {
  it('dit « Paiement sécurisé » pour un booking payé, aux deux rôles', () => {
    expect(buildBookingView(makeBooking({ status: 'paid' }), 'producer').pill).toEqual({ tone: 'ok', label: 'Paiement sécurisé' })
    expect(buildBookingView(makeBooking({ status: 'paid' }), 'face').pill).toEqual({ tone: 'ok', label: 'Paiement sécurisé' })
  })

  it('distingue qui doit agir sur un booking accepté', () => {
    expect(buildBookingView(makeBooking({ status: 'accepted' }), 'producer').pill.label).toBe('À payer')
    expect(buildBookingView(makeBooking({ status: 'accepted' }), 'face').pill.label).toBe('Paiement attendu')
  })
})

describe('paiement plus possible : aucun texte ne demande encore de payer', () => {
  const late = makeBooking({ status: 'accepted', payment_deadline: '2026-10-20T12:00:00+00:00' })
  const after = new Date('2026-10-20T12:00:00Z').getTime()
  const before = after - 1

  it.each([
    ['producer', 'Adjoua a accepté\u00A0: délai de paiement dépassé'],
    ['face', 'Booking accepté\u00A0: délai de paiement dépassé'],
  ] as const)('%s : titre, pastille et liste', (role, title) => {
    const view = buildBookingView(late, role, after)

    expect(view.title).toBe(title)
    expect(view.pill).toEqual({ tone: 'mute', label: 'Délai dépassé' })
    expect(bookingListSubtitle(late, role, after)).toBe('Délai de paiement dépassé')
    expect(bookingListStatusLabel(late, role, after)).toBe('Délai dépassé')
  })

  it('une milliseconde avant l’échéance, le Producteur doit encore payer', () => {
    expect(buildBookingView(late, 'producer', before).pill.label).toBe('À payer')
    expect(bookingListStatusLabel(late, 'producer', before)).toBe('À payer')
  })
})

describe('buildBookingView — étapes', () => {
  it('cash : Demande, Acceptation, Paiement, Tournage, Terminé', () => {
    const steps = buildBookingView(makeBooking({ status: 'accepted' }), 'producer').steps
    expect(steps.labels).toEqual(['Demande', 'Acceptation', 'Paiement', 'Tournage', 'Terminé'])
    expect(steps.current).toBe(2)
    expect(steps.halted).toBe(false)
  })

  it('UGC : Demande, Commission, Acceptation, Livraison, Terminé', () => {
    const view = buildBookingView(makeBooking({ status: 'commission_paid', type_contenu: 'UGC' }), 'face')
    expect(view.steps.labels).toEqual(['Demande', 'Commission', 'Acceptation', 'Livraison', 'Terminé'])
    expect(view.steps.current).toBe(2)
  })

  it.each([
    ['pending', 1],
    ['accepted', 2],
    ['paid', 3],
    ['confirmed_by_face', 3],
    ['completed', 5],
  ])('cash %s → étape %i', (status, expected) => {
    expect(buildBookingView(makeBooking({ status }), 'face').steps.current).toBe(expected)
  })

  it('un parcours arrêté reste sur son étape et est signalé', () => {
    const refused = buildBookingView(makeBooking({ status: 'refused' }), 'face').steps
    expect(refused.halted).toBe(true)
    expect(refused.current).toBe(1)

    const expiredUnpaid = buildBookingView(makeBooking({ status: 'expired', accepted_at: '2026-10-19T10:00:00Z' }), 'face').steps
    expect(expiredUnpaid.halted).toBe(true)
    expect(expiredUnpaid.current).toBe(2)
  })
})

describe('buildBookingView — « Et ensuite ? » d’un booking payé selon la date du tournage', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  it('avant le tournage : rendez-vous, prochaine étape le tournage', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-20T10:00:00Z'))
    const next = buildBookingView(makeBooking({ status: 'paid' }), 'producer').next
    expect(next.headline).toMatch(/^Rendez-vous /)
    expect(next.who).toBe('Prochaine étape : le tournage')
  })

  it('tournage commencé ou passé : plus de « rendez-vous », il faut confirmer la réalisation', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-24T10:00:00Z'))
    const producer = buildBookingView(makeBooking({ status: 'paid' }), 'producer').next
    expect(producer.headline).toMatch(/^Tournage du .*\u00a0: confirmez qu'il a eu lieu$/)
    expect(producer.who).toBe("À vous d'agir")
    const face = buildBookingView(makeBooking({ status: 'paid' }), 'face').next
    expect(face.text).toMatch(/^Confirmez la réalisation pour recevoir /)
  })
})

describe('buildBookingView — « Et ensuite ? »', () => {
  it('Face, demande en attente : à elle d’agir, avec l’échéance de réponse', () => {
    const next = buildBookingView(
      makeBooking({ status: 'pending', face_response_deadline: '2026-10-21T07:00:00+00:00' }),
      'face',
    ).next
    expect(next.headline).toMatch(/^Répondez avant le /)
    expect(next.who).toBe("À vous d'agir")
    expect(next.deadlineAt).toBe('2026-10-21T07:00:00+00:00')
  })

  it('Producer, demande en attente : la Face doit agir', () => {
    const next = buildBookingView(
      makeBooking({ status: 'pending', face_response_deadline: '2026-10-21T07:00:00+00:00' }),
      'producer',
    ).next
    expect(next.headline).toMatch(/^Adjoua a jusqu'au /)
    expect(next.who).toBe('La Face doit agir')
  })

  const BEFORE_DEADLINE = new Date('2026-10-20T11:59:00Z').getTime()

  it('Producer, booking accepté : à lui de payer avant l’échéance de paiement', () => {
    const next = buildBookingView(
      makeBooking({ status: 'accepted', payment_deadline: '2026-10-20T12:00:00+00:00' }),
      'producer',
      BEFORE_DEADLINE,
    ).next
    expect(next.who).toBe("À vous d'agir")
    expect(next.deadlineAt).toBe('2026-10-20T12:00:00+00:00')
  })

  it('Face, booking accepté : le Producteur doit agir', () => {
    const next = buildBookingView(
      makeBooking({ status: 'accepted', payment_deadline: '2026-10-20T12:00:00+00:00' }),
      'face',
      BEFORE_DEADLINE,
    ).next
    expect(next.who).toBe('Le Producteur doit agir')
  })

  it.each(['face', 'producer'] as const)('%s, délai de paiement atteint : plus personne n’est invité à payer', (role) => {
    const next = buildBookingView(
      makeBooking({ status: 'accepted', payment_deadline: '2026-10-20T12:00:00+00:00' }),
      role,
      new Date('2026-10-20T12:00:00Z').getTime(),
    ).next
    expect(next).toMatchObject({ headline: 'Délai de paiement dépassé', who: 'La demande va expirer', deadlineAt: null })
  })

  it('UGC en attente : la commission du Producteur, avec son échéance', () => {
    const next = buildBookingView(
      makeBooking({ status: 'pending', type_contenu: 'UGC', ugc_commission_payment_deadline: '2026-10-22T10:00:00+00:00' }),
      'producer',
    ).next
    expect(next.headline).toContain('commission')
    expect(next.deadlineAt).toBe('2026-10-22T10:00:00+00:00')
  })

  it('payé : la date de clôture automatique alimente le décompte quand elle existe', () => {
    const next = buildBookingView(makeBooking({ status: 'paid', auto_completion_at: '2026-10-30T00:00:00+00:00' }), 'producer').next
    expect(next.deadlineAt).toBe('2026-10-30T00:00:00+00:00')
    expect(next.text).toContain('clôture est automatique')

    const noDate = buildBookingView(makeBooking({ status: 'paid' }), 'producer').next
    expect(noDate.deadlineAt).toBeNull()
    expect(noDate.text).not.toContain('clôture est automatique')
  })

  it('Face, booking payé : annonce le montant mis en séquestre pour elle', () => {
    // Avant le tournage (fixé le 23 oct. 2026) : après, le texte invite à confirmer la réalisation.
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-20T10:00:00Z'))
    try {
      const next = buildBookingView(makeBooking({ status: 'paid' }), 'face').next
      expect(next.text).toMatch(/85\s000\sF\sCFA sont bloqués en séquestre/)
    } finally {
      vi.useRealTimers()
    }
  })

  it('Face, double confirmation : celle qui doit confirmer à son tour', () => {
    expect(buildBookingView(makeBooking({ status: 'confirmed_by_producer' }), 'face').next.who).toBe("À vous d'agir")
    expect(buildBookingView(makeBooking({ status: 'confirmed_by_producer' }), 'producer').next.who).toBe('La Face doit agir')
    expect(buildBookingView(makeBooking({ status: 'confirmed_by_face' }), 'producer').next.who).toBe("À vous d'agir")
  })

  it('un booking clos n’a plus d’échéance', () => {
    for (const status of ['completed', 'refused', 'expired', 'cancelled_by_face', 'cancelled_by_producer', 'no_show']) {
      expect(buildBookingView(makeBooking({ status }), 'face').next.deadlineAt).toBeNull()
    }
  })
})

describe('formatRemaining', () => {
  const now = new Date('2026-10-20T10:00:00Z').getTime()

  it('formate jours + heures, heures + minutes et minutes', () => {
    expect(formatRemaining('2026-10-21T12:00:00Z', now)).toBe('Reste 1 j 2 h')
    expect(formatRemaining('2026-10-20T13:40:00Z', now)).toBe('Reste 3 h 40')
    expect(formatRemaining('2026-10-20T10:42:00Z', now)).toBe('Reste 42 min')
  })

  it('renvoie null une fois l’échéance passée', () => {
    expect(formatRemaining('2026-10-20T09:59:00Z', now)).toBeNull()
  })
})

describe('bookingListSubtitle', () => {
  it('ne dit plus « Demande de booking » partout', () => {
    expect(bookingListSubtitle(makeBooking({ status: 'pending' }), 'producer')).toBe('En attente de sa réponse')
    expect(bookingListSubtitle(makeBooking({ status: 'pending' }), 'face')).toBe('À vous de répondre')
    expect(bookingListSubtitle(makeBooking({ status: 'accepted' }), 'producer')).toBe('À payer')
    expect(bookingListSubtitle(makeBooking({ status: 'accepted' }), 'face')).toBe('En attente du paiement')
    expect(bookingListSubtitle(makeBooking({ status: 'paid' }), 'face')).toBe('Confirmé, paiement sécurisé')
    expect(bookingListSubtitle(makeBooking({ status: 'completed' }), 'face')).toBe('Terminé')
    expect(bookingListSubtitle(makeBooking({ status: 'expired' }), 'face')).toBe('Demande expirée')
  })
})

describe('formatDeadlineLong', () => {
  it('formate une échéance « ven. 23 oct. à 14h00 » dans le fuseau métier (UTC+1)', () => {
    expect(formatDeadlineLong('2026-10-23T13:00:00Z')).toBe('ven. 23 oct. à 14h00')
    expect(formatDeadlineLong('2026-10-23T07:05:00+00:00')).toBe('ven. 23 oct. à 08h05')
  })
})

describe('bookingListAction (lot D7)', () => {
  const now = new Date('2026-10-20T10:00:00Z').getTime()
  const action = (overrides: Record<string, unknown>, role: BookingRole) =>
    bookingListAction(makeBooking(overrides), role, now)

  it('requires_my_action=false (serveur) : aucune action ni échéance, même sur un UGC « à payer » en apparence', () => {
    const elapsed = { status: 'pending', type_contenu: 'UGC', ugc_commission_payment_deadline: '2026-10-18T10:00:00Z' }
    expect(action({ ...elapsed, requires_my_action: false }, 'producer')).toBeNull()
    expect(action({ ...elapsed, requires_my_action: true }, 'producer')).toEqual({
      label: 'Payer la commission',
      deadline: 'Payer la commission avant le dim. 18 oct. à 11h00',
    })
  })

  it('Producteur, UGC avec rémunération : « Payer », jamais « la commission »', () => {
    const paid = { type_contenu: 'UGC', type_compensation: 'hybrid', montant_remuneration: 20000 }
    expect(
      action({ ...paid, status: 'pending', ugc_commission_payment_deadline: '2026-10-22T09:30:00Z' }, 'producer'),
    ).toEqual({ label: 'Payer', deadline: 'Payer avant le jeu. 22 oct. à 10h30' })

    for (const status of ['pending', 'commission_paid', 'refused']) {
      for (const role of ['producer', 'face'] as const) {
        const booking = makeBooking({ ...paid, status })
        const view = JSON.stringify(buildBookingView(booking, role, now)) + bookingListStatusLabel(booking, role)
        expect(view, `${status} vu par ${role}`).not.toMatch(/commission/i)
      }
    }
  })

  it('Producteur, UGC sans rémunération : une commission rendue est un crédit sur le portefeuille', () => {
    for (const status of ['commission_paid', 'refused']) {
      const { next } = buildBookingView(makeBooking({ status, type_contenu: 'UGC' }), 'producer', now)
      expect(next.text).toContain('la commission')
      expect(next.text).toContain('créditée sur votre portefeuille WeAct')
    }
  })

  it('Face : répondre à une demande cash, avec son échéance', () => {
    expect(action({ status: 'pending', can_accept: true, face_response_deadline: '2026-10-23T13:00:00Z' }, 'face')).toEqual({
      label: 'Répondre',
      deadline: 'Répondre avant le ven. 23 oct. à 14h00',
    })
  })

  it('Face : pas d’action quand la policy refuse (délai écoulé) ou pour un UGC dont la commission n’est pas réglée', () => {
    expect(action({ status: 'pending', can_accept: false }, 'face')).toBeNull()
    expect(action({ status: 'pending', type_contenu: 'UGC', can_accept: false }, 'face')).toBeNull()
  })

  it('Face : répondre à une demande UGC dont la commission est réglée (sans échéance exposée)', () => {
    expect(action({ status: 'commission_paid', type_contenu: 'UGC', can_accept: true }, 'face')).toEqual({
      label: 'Répondre',
      deadline: null,
    })
    expect(action({ status: 'commission_paid', type_contenu: 'UGC', can_accept: true }, 'producer')).toBeNull()
  })

  it('Producer : payer un booking accepté (échéance de paiement) ou la commission UGC', () => {
    expect(action({ status: 'accepted', can_pay: true, payment_deadline: '2026-10-21T10:00:00Z' }, 'producer')).toEqual({
      label: 'Payer',
      deadline: 'Payer avant le mer. 21 oct. à 11h00',
    })
    expect(action({ status: 'accepted', can_pay: false }, 'producer')).toBeNull()
    expect(
      action({ status: 'pending', type_contenu: 'UGC', ugc_commission_payment_deadline: '2026-10-22T09:30:00Z' }, 'producer'),
    ).toEqual({ label: 'Payer la commission', deadline: 'Payer la commission avant le jeu. 22 oct. à 10h30' })
    expect(action({ status: 'accepted', can_pay: true }, 'face')).toBeNull()
  })

  it('confirmer la fin : booking payé une fois le tournage commencé, ou déjà confirmé par l’autre partie', () => {
    const started = '2026-10-19T00:00:00Z'
    const future = '2026-10-25T00:00:00Z'
    expect(action({ status: 'paid', date_debut: started }, 'face')?.label).toBe('Confirmer la fin')
    expect(action({ status: 'paid', date_debut: started }, 'producer')?.label).toBe('Confirmer la fin')
    expect(action({ status: 'paid', date_debut: future }, 'face')).toBeNull()
    expect(action({ status: 'confirmed_by_face' }, 'producer')?.label).toBe('Confirmer la fin')
    expect(action({ status: 'confirmed_by_face' }, 'face')).toBeNull()
    expect(action({ status: 'confirmed_by_producer' }, 'face')?.label).toBe('Confirmer la fin')
    expect(action({ status: 'confirmed_by_producer' }, 'producer')).toBeNull()
  })

  it('tunnel UGC : réception et vidéo côté Face, expédition et validation côté Producer', () => {
    const ugc = (shipment: unknown) => ({ status: 'accepted', type_contenu: 'UGC', shipment })

    expect(action(ugc({ tunnel_status: 'shipped' }), 'face')?.label).toBe('Confirmer la réception')
    expect(action(ugc({ tunnel_status: 'received' }), 'face')?.label).toBe('Envoyer la vidéo')
    expect(action(ugc({ tunnel_status: 'avis_pending' }), 'face')?.label).toBe('Envoyer la vidéo')
    expect(action(ugc({ tunnel_status: 'unboxing_in_review' }), 'face')).toBeNull()
    expect(action(ugc(undefined), 'face')).toBeNull()

    expect(action(ugc(undefined), 'producer')?.label).toBe("Confirmer l'expédition")
    expect(action(ugc({ tunnel_status: 'unboxing_in_review' }), 'producer')?.label).toBe('Valider la vidéo')
    expect(action(ugc({ tunnel_status: 'avis_in_review' }), 'producer')?.label).toBe('Valider la vidéo')
    expect(action(ugc({ tunnel_status: 'shipped' }), 'producer')).toBeNull()
  })

  it('Face : contester une absence ou une annulation tardive dans le délai', () => {
    const open = { settlement_due_at: '2026-10-21T10:00:00Z' }
    expect(action({ status: 'no_show', ...open }, 'face')).toEqual({
      label: 'Contester',
      deadline: 'Contester avant le mer. 21 oct. à 11h00',
    })
    expect(action({ status: 'cancelled_by_producer', ...open }, 'face')?.label).toBe('Contester')
    expect(action({ status: 'no_show', ...open }, 'producer')).toBeNull()
    expect(action({ status: 'no_show', settlement_due_at: '2026-10-20T09:00:00Z' }, 'face')).toBeNull()
    expect(action({ status: 'no_show', ...open, disputed_at: '2026-10-20T08:00:00Z' }, 'face')).toBeNull()
    expect(action({ status: 'no_show', settlement_due_at: null }, 'face')).toBeNull()
  })

  it('aucune action pour les statuts clos', () => {
    for (const status of ['completed', 'refused', 'expired', 'cancelled_by_face']) {
      expect(action({ status }, 'face')).toBeNull()
      expect(action({ status }, 'producer')).toBeNull()
    }
  })
})

describe('bookingAmountLabels : libellés du montant selon le statut et le rôle', () => {
  type Tone = 'due' | 'paid' | 'planned'

  // Un cas par statut : un statut oublié ici fait échouer le test d'exhaustivité.
  const PRODUCER: Record<string, [string, string, Tone]> = {
    pending: ['À payer', 'Total à payer', 'due'],
    accepted: ['À payer', 'Total à payer', 'due'],
    commission_paid: ['À payer', 'Total à payer', 'due'],
    paid: ['Votre paiement', 'Total payé', 'paid'],
    in_progress: ['Votre paiement', 'Total payé', 'paid'],
    confirmed_by_face: ['Votre paiement', 'Total payé', 'paid'],
    confirmed_by_producer: ['Votre paiement', 'Total payé', 'paid'],
    completed: ['Votre paiement', 'Total payé', 'paid'],
    no_show: ['Votre paiement', 'Total payé', 'paid'],
    refused: ['Montant prévu', 'Non payé', 'planned'],
    expired: ['Montant prévu', 'Non payé', 'planned'],
    cancelled_by_producer: ['Montant prévu', 'Non payé', 'planned'],
    cancelled_by_face: ['Montant prévu', 'Non payé', 'planned'],
  }

  const FACE: Record<string, [string, Tone]> = {
    pending: ['Vous recevrez', 'due'],
    accepted: ['Vous recevrez', 'due'],
    commission_paid: ['Vous recevrez', 'due'],
    paid: ['Vous recevrez', 'due'],
    in_progress: ['Vous recevrez', 'due'],
    confirmed_by_face: ['Vous recevrez', 'due'],
    confirmed_by_producer: ['Vous recevrez', 'due'],
    completed: ['Vous avez reçu', 'paid'],
    no_show: ['Montant prévu', 'planned'],
    refused: ['Montant prévu', 'planned'],
    expired: ['Montant prévu', 'planned'],
    cancelled_by_producer: ['Montant prévu', 'planned'],
    cancelled_by_face: ['Montant prévu', 'planned'],
  }

  const labels = (overrides: Record<string, unknown>, role: BookingRole) =>
    bookingAmountLabels(makeBooking(overrides), role)

  it('les tables couvrent exactement tous les statuts connus', () => {
    const all = Object.values(BookingStatus).sort()
    expect(Object.keys(PRODUCER).sort()).toEqual(all)
    expect(Object.keys(FACE).sort()).toEqual(all)
  })

  it.each(Object.entries(PRODUCER))('Producteur, statut %s, sans was_paid', (status, [title, total, tone]) => {
    expect(labels({ status }, 'producer')).toEqual({ title, total, tone })
    expect(labels({ status, was_paid: false }, 'producer')).toEqual({ title, total, tone })
  })

  it.each(Object.keys(PRODUCER))('Producteur, statut %s, was_paid vrai : payé', (status) => {
    expect(labels({ status, was_paid: true }, 'producer')).toEqual({
      title: 'Votre paiement',
      total: 'Total payé',
      tone: 'paid',
    })
  })

  it.each(Object.keys(PRODUCER))('Producteur, statut %s, règlement en attente sans was_paid : payé', (status) => {
    expect(labels({ status, settlement_due_at: '2026-10-20T09:00:00Z' }, 'producer')).toEqual({
      title: 'Votre paiement',
      total: 'Total payé',
      tone: 'paid',
    })
  })

  it.each(['refused', 'expired', 'cancelled_by_producer', 'cancelled_by_face'])(
    'Producteur, statut clos %s, paiement tenté mais non confirmé : « Total prévu », jamais « Non payé »',
    (status) => {
      expect(labels({ status, fedapay_transaction_id: 4242 }, 'producer')).toEqual({
        title: 'Montant prévu',
        total: 'Total prévu',
        tone: 'planned',
      })
    },
  )

  it('Producteur, statut en cours de paiement avec transaction FedaPay : reste « À payer »', () => {
    expect(labels({ status: 'accepted', fedapay_transaction_id: 4242 }, 'producer').tone).toBe('due')
  })

  it.each(Object.entries(FACE))('Face, statut %s, sans litige', (status, [total, tone]) => {
    expect(labels({ status }, 'face')).toEqual({ title: 'Votre rémunération', total, tone })
    expect(labels({ status, was_paid: true }, 'face')).toEqual({ title: 'Votre rémunération', total, tone })
  })

  it.each(['refused', 'expired', 'cancelled_by_producer', 'cancelled_by_face', 'no_show'])(
    'Face, statut clos %s, litige tranché en sa faveur : « Vous avez reçu »',
    (status) => {
      expect(
        labels({ status, dispute_resolved_at: '2026-10-25T10:00:00Z', dispute_outcome: 'favor_face' }, 'face'),
      ).toEqual({ title: 'Votre rémunération', total: 'Vous avez reçu', tone: 'paid' })
    },
  )

  it.each(['cancelled_by_producer', 'no_show'])(
    'Face, statut clos %s, litige tranché en faveur du Producteur : « Montant prévu »',
    (status) => {
      expect(
        labels({ status, dispute_resolved_at: '2026-10-25T10:00:00Z', dispute_outcome: 'favor_producer' }, 'face'),
      ).toEqual({ title: 'Votre rémunération', total: 'Montant prévu', tone: 'planned' })
    },
  )

  it('Face, issue favor_face sans date de résolution : « Montant prévu »', () => {
    expect(labels({ status: 'no_show', dispute_resolved_at: null, dispute_outcome: 'favor_face' }, 'face').total).toBe(
      'Montant prévu',
    )
  })

  it('Face, litige favor_face sur un booking non clos : inchangé', () => {
    expect(
      labels({ status: 'paid', dispute_resolved_at: '2026-10-25T10:00:00Z', dispute_outcome: 'favor_face' }, 'face')
        .total,
    ).toBe('Vous recevrez')
  })
})

describe('buildBookingView : deal UGC expédié', () => {
  const ugc = (tunnel: string, extra: Record<string, unknown> = {}): Record<string, unknown> => ({
    status: 'accepted',
    type_contenu: 'UGC',
    shipment: {
      tunnel_status: tunnel,
      shipped_at: '2026-12-08T08:30:00+00:00',
      recu_le: '2026-12-14T09:20:00+00:00',
      unboxing_deadline_at: '2026-12-21T09:20:00+00:00',
      avis_deadline_at: '2026-12-28T09:20:00+00:00',
    },
    ...extra,
  })
  const contestable = { ugc_dispute: { contest: { allowed: true, deadline_at: '2026-12-17T09:20:00+00:00', blocked_reason: null }, disputes: [] } }
  const recordedByAdmin = { ugc_dispute: { contest: { allowed: false, deadline_at: null, blocked_reason: 'recorded_by_admin' }, disputes: [] } }

  it.each([
    ['shipped', {}, 'producer', 'Produit en route vers Adjoua'],
    ['shipped', {}, 'face', 'Booking accepté\u00A0: produit expédié'],
    ['received', {}, 'producer', 'Adjoua a confirmé la réception'],
    ['received', recordedByAdmin, 'producer', 'Réception enregistrée par un administrateur'],
    ['received', {}, 'face', 'Réception confirmée'],
    ['unboxing_in_review', {}, 'producer', 'Adjoua a envoyé sa vidéo Unboxing'],
    ['avis_pending', {}, 'face', 'Vidéo Unboxing validée'],
    ['avis_in_review', {}, 'face', 'Vidéo Avis envoyée'],
    ['suspended', {}, 'producer', 'Deal suspendu'],
  ] as const)('%s vu par le rôle : %#', (tunnel, extra, role, expected) => {
    expect(title(ugc(tunnel, extra), role)).toBe(expected)
  })

  it('vidéo à valider pendant que la contestation est possible : valider d’abord, le délai reste affiché', () => {
    const { next } = buildBookingView(makeBooking(ugc('unboxing_in_review', contestable)), 'producer')

    expect(next.headline).toBe('Validez la vidéo Unboxing')
    expect(nextCountdownLabel(next, Date.parse('2026-12-15T10:20:00Z'))).toBe('1 j 23 h pour contester')
    expect(nextCountdownLabel(next, Date.parse('2026-12-17T10:20:00Z'))).toBeNull()
  })

  it('deal suspendu : le Producteur lit un texte neutre, sans la raison', () => {
    const { next } = buildBookingView(makeBooking(ugc('suspended', contestable)), 'producer')

    expect(next.headline).toBe('Deal suspendu')
    expect(next.text).toBe("Aucune vidéo n'est attendue pour le moment.")
  })

  it.each([
    [true, 'Votre compte UGC est suspendu.'],
    [false, "Aucune vidéo n'est attendue pour le moment."],
  ])('deal suspendu, compte de la Face suspendu : %s', (is_suspended, text) => {
    const { next } = buildBookingView(makeBooking(ugc('suspended', { ugc_dispute: { disputes: [], is_suspended } })), 'face')

    expect(next).toMatchObject({ headline: 'Deal suspendu', text })
  })

  it('sans contestation possible, le Producteur attend la vidéo', () => {
    const { next } = buildBookingView(makeBooking(ugc('received')), 'producer')

    expect(next.headline).toBe('Adjoua prépare sa vidéo Unboxing')
    expect(next.deadlineAt).toBeNull()
  })

  it('la Face voit sa vidéo à envoyer et son délai', () => {
    const { next } = buildBookingView(makeBooking(ugc('received')), 'face')

    expect(next.headline).toBe('Envoyez votre vidéo Unboxing')
    expect(next.deadlineAt).toBe('2026-12-21T09:20:00+00:00')
  })

  describe('argent rendu au Producteur (face_pay_returned)', () => {
    const OLD_UPLOAD = 'Choisissez-la dans la carte de suivi. Passé la date limite, votre compte est suspendu.'
    const UNPAID_UPLOAD =
      'Choisissez-la dans la carte de suivi. Cette vidéo ne sera pas payée\u00A0: l\'argent a été rendu au Producteur.'
    const OLD_DONE = 'Les vidéos ont été validées. Merci pour cette collaboration.'
    const DONE = 'Vous avez terminé en retard\u00A0: l\'argent a été rendu au Producteur, rien ne vous est versé.'

    it('Face, vidéo attendue : la vidéo ne sera pas payée, sans menace de suspension', () => {
      const { next } = buildBookingView(makeBooking(ugc('received', { face_pay_returned: true })), 'face')

      expect(next.text).toBe(UNPAID_UPLOAD)
      expect(next.text).not.toContain('suspendu')
    })

    it.each([false, undefined])('Face, vidéo attendue, face_pay_returned %s : texte inchangé', (value) => {
      const { next } = buildBookingView(makeBooking(ugc('received', { face_pay_returned: value })), 'face')

      expect(next.text).toBe(OLD_UPLOAD)
    })

    it('Face, deal terminé : « rien ne vous est versé », titre inchangé', () => {
      const { next } = buildBookingView(makeBooking({ ...ugc('avis_in_review'), status: 'completed', face_pay_returned: true }), 'face')

      expect(next.headline).toBe('Deal terminé')
      expect(next.text).toBe(DONE)
    })

    it('Producteur, deal terminé : texte actuel, rien sur l\'argent rendu ni la suspension', () => {
      const { next } = buildBookingView(makeBooking({ ...ugc('avis_in_review'), status: 'completed', face_pay_returned: true }), 'producer')

      expect(next.text).toBe(OLD_DONE)
    })

    it('Face, deal terminé, face_pay_returned faux : texte inchangé', () => {
      const { next } = buildBookingView(makeBooking({ ...ugc('avis_in_review'), status: 'completed', face_pay_returned: false }), 'face')

      expect(next.text).toBe(OLD_DONE)
    })
  })
})

describe('booking UGC clos sans les vidéos (Face partie, commission rendue)', () => {
  const closed = (): Record<string, unknown> => ({
    status: 'cancelled_by_face',
    type_contenu: 'UGC',
    accepted_at: '2026-11-02T09:00:00+00:00',
    cancellation_reason: 'Vidéos non livrées',
    shipment: { tunnel_status: 'suspended', shipped_at: '2026-11-03T11:00:00+00:00', recu_le: '2026-11-04T16:00:00+00:00' },
    ugc_dispute: { disputes: [], is_suspended: false },
  })

  it.each(['face', 'producer'] as const)('%s : booking clos, personne n’a annulé', (role) => {
    const view = buildBookingView(makeBooking(closed()), role)

    expect(view.title).toBe('Booking clos\u00A0: vidéos non livrées')
    expect(view.pill).toEqual({ tone: 'mute', label: 'Clos' })
    expect(view.next.who).toBe('Booking clos')
    expect(`${view.title} ${view.pill.label} ${view.next.headline} ${view.next.text}`).not.toMatch(/annul|susp/i)
    expect(bookingListSubtitle(makeBooking(closed()), role)).toBe('Booking clos')
    expect(bookingListStatusLabel(makeBooking(closed()), role)).toBe('Clos, vidéos non livrées')
    expect(bookingListAction(makeBooking(closed()), role)).toBeNull()
  })

  it('le Producteur lit que l’argent lui est rendu', () => {
    expect(buildBookingView(makeBooking(closed()), 'producer').next.text).toBe(
      'Les vidéos n’ont pas été livrées. L’argent payé pour ce booking vous a été rendu sur votre portefeuille WeAct.',
    )
  })

  it('la Face lit qu’elle n’a plus rien à faire', () => {
    expect(buildBookingView(makeBooking(closed()), 'face').next.text).toBe(
      'Les vidéos n’ont pas été livrées à temps. Vous n’avez plus rien à faire sur ce booking.',
    )
  })

  // #312 : clos par la suppression du compte de la Face, produit reçu ou pas encore envoyé.
  it.each([
    ['produit reçu', { tunnel_status: 'received', shipped_at: '2026-11-03T11:00:00+00:00', recu_le: '2026-11-04T16:00:00+00:00' }],
    ['produit pas encore envoyé', null],
  ])('Producteur, compte de la Face supprimé (%s) : booking clos, argent rendu', (_label, shipment) => {
    const booking = makeBooking({ ...closed(), shipment })
    const view = buildBookingView(booking, 'producer')

    expect(view.title).toBe('Booking clos\u00A0: vidéos non livrées')
    expect(view.pill).toEqual({ tone: 'mute', label: 'Clos' })
    expect(view.next.text).toBe(
      'Les vidéos n’ont pas été livrées. L’argent payé pour ce booking vous a été rendu sur votre portefeuille WeAct.',
    )
    expect(bookingListSubtitle(booking, 'producer')).toBe('Booking clos')
    expect(bookingListStatusLabel(booking, 'producer')).toBe('Clos, vidéos non livrées')
    expect(bookingListAction(booking, 'producer')).toBeNull()
  })

  // #322 : prestation sans passage, close 48 h après la période ; l'envoi reste en attente de passage.
  it.each(['face', 'producer'] as const)('%s : prestation sans passage, booking clos sans action', (role) => {
    const booking = makeBooking({
      ...closed(),
      ugc_nature: 'prestation',
      shipment: { tunnel_status: 'awaiting_visit', shipped_at: null, recu_le: null },
    })
    const view = buildBookingView(booking, role)

    expect(view.title).toBe('Booking clos\u00A0: vidéos non livrées')
    expect(view.pill).toEqual({ tone: 'mute', label: 'Clos' })
    expect(`${view.title} ${view.next.headline} ${view.next.text}`).not.toMatch(/passage|annul|susp/i)
    expect(bookingListSubtitle(booking, role)).toBe('Booking clos')
    expect(bookingListStatusLabel(booking, role)).toBe('Clos, vidéos non livrées')
    expect(bookingListAction(booking, role)).toBeNull()
  })

  it('une autre annulation par la Face garde son texte', () => {
    expect(title({ ...closed(), cancellation_reason: 'schedule_conflict' }, 'face')).toBe('Vous avez annulé le booking')
  })
})

describe('buildBookingView — demande UGC retenue par l’admin (#316)', () => {
  const view = (price_review_status: string) =>
    buildBookingView(makeBooking({ type_contenu: 'UGC', price_review_status }), 'producer', new Date('2026-10-20T10:00:00Z').getTime())

  it('en attente : rien à payer, l’administrateur vérifie', () => {
    const current = view('pending')
    expect(current.title).toBe('Demande à Adjoua : à vérifier par l’admin')
    expect(current.pill).toEqual({ tone: 'warn', label: 'À vérifier par l’admin' })
    expect(current.next.headline).toBe('Un administrateur vérifie votre demande')
    expect(current.next.deadlineAt).toBeNull()
  })

  it('refusée : au Producteur de corriger', () => {
    const current = view('refused')
    expect(current.title).toBe('Demande à Adjoua : refusée par l’admin')
    expect(current.pill).toEqual({ tone: 'danger', label: 'Refusée' })
    expect(current.next.headline).toBe('Corrigez votre demande')
  })

  it('refusée : l’échéance pour renvoyer alimente le décompte', () => {
    const booking = makeBooking({ type_contenu: 'UGC', price_review_status: 'refused', price_review_expires_at: '2026-11-03T10:00:00+00:00' })
    expect(buildBookingView(booking, 'producer').next.deadlineAt).toBe('2026-11-03T10:00:00+00:00')
  })

  it.each([
    ['pending', 'La vérification de votre demande n\'était pas terminée à temps.'],
    ['refused', 'Votre demande refusée n\'a pas été corrigée et renvoyée à temps.'],
  ])('expirée pendant la vérification (%s) : statut « Expirée » et sa raison, au Producteur seulement', (price_review_status, reason) => {
    const expired = makeBooking({ status: 'expired', type_contenu: 'UGC', price_review_status })
    const current = buildBookingView(expired, 'producer')

    expect(current.title).toBe('Demande expirée')
    expect(current.pill).toEqual({ tone: 'mute', label: 'Expirée' })
    expect(current.next.text).toBe(`${reason} Aucun montant n'a été engagé. Vous pouvez envoyer une nouvelle demande.`)
    expect(bookingListStatusLabel(expired, 'producer')).toBe('Expiré')
    expect(bookingListAction(expired, 'producer')).toBeNull()
    expect(buildBookingView(expired, 'face').next.text).toBe("La demande n'a pas abouti dans les délais. Aucun montant n'a été engagé.")
  })

  it('la Face ne voit jamais cet état', () => {
    const current = buildBookingView(makeBooking({ type_contenu: 'UGC', price_review_status: 'pending' }), 'face')
    expect(current.pill.label).not.toBe('À vérifier par l’admin')
  })
})

describe('booking UGC prestation (#320) : passage et vidéo sur place', () => {
  const prestation = (shipment: Record<string, unknown>, extra: Record<string, unknown> = {}) =>
    makeBooking({ status: 'accepted', type_contenu: 'UGC', ugc_nature: 'prestation', shipment, ...extra })
  const at = new Date('2026-12-26T10:00:00Z').getTime()

  it('titre : passage confirmé, puis la vidéo sur place, jamais Unboxing ni réception', () => {
    const received = prestation({ tunnel_status: 'received', recu_le: '2026-12-23T10:20:00+00:00', unboxing_deadline_at: '2026-12-26T10:20:00+00:00' })
    expect(buildBookingView(received, 'producer', at).title).toBe('Adjoua a confirmé son passage')
    expect(buildBookingView(received, 'face', at).title).toBe('Passage confirmé')

    const inReview = prestation({ tunnel_status: 'unboxing_in_review', recu_le: '2026-12-23T10:20:00+00:00' })
    expect(buildBookingView(inReview, 'producer', at).title).toBe('Adjoua a envoyé sa vidéo sur place')
    expect(buildBookingView(inReview, 'face', at).title).toBe('Vidéo sur place envoyée')

    const avis = prestation({ tunnel_status: 'avis_pending', recu_le: '2026-12-23T10:20:00+00:00', avis_deadline_at: '2027-01-02T10:00:00+00:00' })
    expect(buildBookingView(avis, 'face', at).title).toBe('Vidéo sur place validée')
  })

  it('le Producteur valide « la vidéo sur place »', () => {
    const inReview = prestation({ tunnel_status: 'unboxing_in_review', recu_le: '2026-12-23T10:20:00+00:00' })
    expect(buildBookingView(inReview, 'producer', at).next.headline).toBe('Validez la vidéo sur place')
  })

  it('liste : en attente de passage, puis passage confirmé ; la Face a « Confirmer mon passage » à faire', () => {
    expect(bookingListSubtitle(prestation({ tunnel_status: 'awaiting_visit', recu_le: null }), 'face', at)).toBe('En attente de passage')
    expect(bookingListSubtitle(prestation({ tunnel_status: 'received', recu_le: '2026-12-23T10:20:00+00:00' }), 'producer', at)).toBe('Passage confirmé')
    expect(bookingListAction(prestation({ tunnel_status: 'awaiting_visit', recu_le: null }), 'face', at)?.label).toBe('Confirmer mon passage')
    expect(bookingListAction(prestation({ tunnel_status: 'awaiting_visit', recu_le: null }), 'producer', at)).toBeNull()
  })

  it.each(['face', 'producer'] as const)('prestation non assurée signalée, vue par %s : décision en attente, plus rien à faire', (role) => {
    const booking = prestation(
      { tunnel_status: 'awaiting_visit', recu_le: null },
      { ugc_dispute: { contest: null, disputes: [{ id: 'd1', type: 'prestation_not_provided', status: 'open' }] } },
    )
    const view = buildBookingView(booking, role, at)

    expect(view.title).toBe('Prestation non assurée signalée')
    expect(view.next).toEqual({ headline: 'Décision en attente', text: '', who: "C'est à l'administrateur d'agir", deadlineAt: null })
    expect(bookingListAction(booking, role, at)).toBeNull()
  })

  it('signalement retiré : le passage se confirme de nouveau', () => {
    const booking = prestation(
      { tunnel_status: 'awaiting_visit', recu_le: null },
      { ugc_dispute: { contest: null, disputes: [{ id: 'd1', type: 'prestation_not_provided', status: 'withdrawn' }] } },
    )
    expect(buildBookingView(booking, 'face', at).next.headline).toBe('Fixez votre passage')
    expect(bookingListAction(booking, 'face', at)?.label).toBe('Confirmer mon passage')
  })

  it('délais arrêtés par « produit abîmé » : aucune vidéo à envoyer depuis la liste', () => {
    const booking = makeBooking({ status: 'accepted', type_contenu: 'UGC', shipment: { tunnel_status: 'received', deadlines_paused: true } })
    expect(bookingListAction(booking, 'face', at)).toBeNull()
  })
})

describe('booking UGC prestation : avant, pendant et après la période de validité', () => {
  const right = (allowed: boolean) => ({ allowed, deadline_at: '2026-12-30T23:00:00+00:00', blocked_reason: allowed ? null : 'already_used' })
  const booking = (extra: Record<string, unknown> = {}) =>
    makeBooking({
      status: 'accepted',
      type_contenu: 'UGC',
      ugc_nature: 'prestation',
      validity_starts_on: '2026-12-22',
      validity_ends_on: '2026-12-28',
      no_show_closes_at: '2026-12-30T23:00:00+00:00',
      shipment: { tunnel_status: 'awaiting_visit' },
      ugc_dispute: { contest: null, not_provided: right(true), disputes: [] },
      ...extra,
    })
  const before = new Date('2026-12-21T22:30:00Z').getTime()
  const during = new Date('2026-12-21T23:30:00Z').getTime()
  const after = new Date('2026-12-28T23:30:00Z').getTime()
  const closing = new Date('2026-12-30T23:00:00Z').getTime()

  it('pastille de la page : les mots de la liste, aux deux rôles', () => {
    for (const role of ['face', 'producer'] as const) {
      expect(buildBookingView(booking(), role, during).pill).toEqual({ tone: 'info', label: 'En attente de passage' })
      expect(buildBookingView(booking(), role, during).pill.label).toBe(bookingListStatusLabel(booking(), role, during))
    }
    expect(buildBookingView(booking({ ugc_nature: 'product', shipment: { tunnel_status: 'shipped' } }), 'face', during).pill.label).toBe('Livraison en cours')
  })

  it('avant le premier jour : le jour où le passage se confirme, aucune action dans la liste', () => {
    const next = buildBookingView(booking(), 'face', before).next
    expect(next.headline).toBe('Fixez votre passage')
    expect(next.text).toContain('Vous pourrez confirmer votre passage à partir du 22 décembre.')
    expect(bookingListAction(booking(), 'face', before)).toBeNull()
    expect(bookingListSubtitle(booking(), 'face', before)).toBe('Passage possible à partir du 22 décembre')
  })

  it('pendant la période : rien ne change', () => {
    expect(buildBookingView(booking(), 'face', during).next.text).toBe(
      'Convenez du créneau avec Tropical Bénin dans la conversation, pendant la période de validité (du 22 décembre au 28 décembre).',
    )
    expect(bookingListAction(booking(), 'face', during)).toEqual({ label: 'Confirmer mon passage', deadline: null })
    expect(bookingListSubtitle(booking(), 'face', during)).toBe('En attente de passage')
  })

  it('après le dernier jour, Face : signaler jusqu’à la clôture, sinon booking clos et accès suspendu', () => {
    const view = buildBookingView(booking(), 'face', after)
    expect(view.title).toBe('Période de validité terminée\u00A0: passage non confirmé')
    expect(view.next).toEqual({
      headline: 'La période de validité est terminée',
      text: "Si Tropical Bénin n'a pas assuré la prestation, vous pouvez le signaler jusqu'au 30 décembre 2026. Sinon, le booking sera clos et votre accès à l'UGC suspendu 7\u00A0jours.",
      who: "À vous d'agir",
      deadlineAt: '2026-12-30T23:00:00+00:00',
    })
    expect(bookingListAction(booking(), 'face', after)).toEqual({
      label: 'Signaler un problème',
      deadline: 'Signaler avant le jeu. 31 déc. à 00h00',
    })
    expect(bookingListSubtitle(booking(), 'face', after)).toBe('Période de validité terminée')
  })

  it('après le dernier jour, Face qui a déjà retiré son signalement : la clôture, sans action promise', () => {
    const used = booking({ ugc_dispute: { contest: null, not_provided: right(false), disputes: [{ id: 'd1', type: 'prestation_not_provided', status: 'withdrawn' }] } })
    const next = buildBookingView(used, 'face', after).next
    expect(next.text).toBe("Le booking sera clos le 31 décembre à 00:00 et votre accès à l'UGC suspendu 7\u00A0jours.")
    expect(next.who).not.toBe("À vous d'agir")
    expect(bookingListAction(used, 'face', after)).toBeNull()
  })

  it('après le dernier jour, Producteur : la date de clôture et ce qu’il récupère', () => {
    const view = buildBookingView(booking(), 'producer', after)
    expect(view.title).toBe('Période de validité terminée\u00A0: passage non confirmé')
    expect(view.next.headline).toBe('La période de validité est terminée')
    expect(view.next.text).toBe(
      "Sans signalement d'Adjoua, le booking sera clos le 31 décembre à 00:00. L’argent payé pour ce booking vous sera rendu sur votre portefeuille WeAct.",
    )
    expect(bookingListAction(booking(), 'producer', after)).toBeNull()
  })

  it('à partir de la clôture : plus rien à signaler, le booking va être clos', () => {
    const next = buildBookingView(booking(), 'face', closing).next
    expect(next.text).toBe("Le booking va être clos et votre accès à l'UGC suspendu 7\u00A0jours.")
    expect(next.deadlineAt).toBeNull()
    expect(bookingListAction(booking(), 'face', closing)).toBeNull()
  })

  it('jamais « Fixez » ni « Confirmer » une fois la période finie', () => {
    for (const role of ['face', 'producer'] as const) {
      const view = buildBookingView(booking(), role, after)
      expect(`${view.title} ${view.next.headline} ${view.next.text}`).not.toMatch(/Fixez|Convenez/)
    }
  })

  it('un booking accepté hors UGC ne change pas', () => {
    const cash = makeBooking({ status: 'accepted', payment_deadline: '2026-12-30T10:00:00Z', can_pay: true })
    expect(buildBookingView(cash, 'producer', after).pill.label).toBe('À payer')
  })
})

