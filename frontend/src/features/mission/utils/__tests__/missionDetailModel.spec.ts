import { describe, expect, it } from 'vitest'
import type { Mission, MissionSummary, MissionSummaryStep } from '../../types'
import {
  buildNextBlock,
  buildPaymentCard,
  formatCountdown,
  getCurrentStepIndex,
  getMissionSteps,
  resolvePrimaryAction,
  type DetailContext,
  type PaymentUiState,
} from '../missionDetailModel'

function makeSummary(step: MissionSummaryStep, overrides: Partial<MissionSummary> = {}): MissionSummary {
  return {
    step,
    candidatures: { pending: 0, accepted: 0, confirmed: 0, in_progress: 0, completed: 0, rejected: 0, cancelled: 0, expired: 0 },
    selection: { faces_wanted: 3, faces_selected: 3, faces_confirmed: 2, freed_places: 0 },
    payment: { status: null, expires_at: null, paid_at: null, montant_total_producteur: null },
    attendance: null,
    ugc_deliverables: null,
    ugc_shipments_to_send: 0,
    completion_blocker: null,
    faces_to_rate: 0,
    all_places_refunded: false,
    can_edit: false,
    ...overrides,
  }
}

function makeMission(overrides: Partial<Mission> = {}): Mission {
  return {
    id: 'mission-uuid',
    titre: 'Spot TV',
    date_tournage: '2026-10-23T09:00:00+00:00',
    date_limite_candidature: '2026-10-19T12:00:00+00:00',
    budget: 110000,
    nombre_faces_voulu: 3,
    type_mission: 'publicite',
    lieu: 'Cotonou',
    status: 'published',
    type_compensation: null,
    commission_ugc: null,
    commission_paid_at: null,
    montant_remuneration: null,
    ...overrides,
  } as Mission
}

const NO_PAYMENT: PaymentUiState = { canResume: false, resumable: false, initializationFailed: false }

function ctx(
  mission: Mission,
  summary: MissionSummary,
  payment: PaymentUiState = NO_PAYMENT,
  emailVerified = true,
): DetailContext {
  return { mission, summary, emailVerified, payment }
}

describe('étapes', () => {
  const STANDARD = makeMission()
  const UGC_PRODUIT_SEUL = makeMission({ type_mission: 'ugc' as never, type_compensation: 'product' })
  const UGC_PAYANT = makeMission({ type_mission: 'ugc' as never, type_compensation: 'hybrid' })

  it('mission standard : cinq étapes', () => {
    expect(getMissionSteps(STANDARD).map((s) => s.label)).toEqual([
      'Candidatures',
      'Paiement',
      'Confirmations',
      'Tournage',
      'Terminée',
    ])
  })

  it('UGC produit seul : la commission se règle avant la publication, elle reste une étape', () => {
    expect(getMissionSteps(UGC_PRODUIT_SEUL).map((s) => s.label)).toEqual([
      'Commission',
      'Candidatures',
      'Tunnel',
      'Terminée',
    ])
  })

  it('UGC payant : publiée sans commission, donc aucune étape « Commission »', () => {
    expect(getMissionSteps(UGC_PAYANT).map((s) => s.label)).toEqual(['Candidatures', 'Tunnel', 'Terminée'])
  })

  it.each([
    ['recruiting', 0],
    ['payment', 1],
    ['confirmations', 2],
    ['ready', 3],
    ['attendance', 3],
    ['completed', 5],
    ['draft', -1],
  ] as const)('mission standard : summary.step %s -> index %i', (step, index) => {
    expect(getCurrentStepIndex(step, getMissionSteps(STANDARD))).toBe(index)
  })

  it.each([
    ['commission', 0],
    // Retenue par la vérification de prix (#316) : la barre reste sur la commission, pas encore payable.
    ['price_review', 0],
    ['recruiting', 1],
    ['tunnel', 2],
    ['completed', 4],
    ['closed', -1],
    ['draft', -1],
  ] as const)('UGC produit seul : summary.step %s -> index %i', (step, index) => {
    expect(getCurrentStepIndex(step, getMissionSteps(UGC_PRODUIT_SEUL))).toBe(index)
  })

  it.each([
    ['recruiting', 0],
    ['tunnel', 1],
    ['completed', 3],
    ['draft', -1],
  ] as const)('UGC payant : summary.step %s -> index %i', (step, index) => {
    expect(getCurrentStepIndex(step, getMissionSteps(UGC_PAYANT))).toBe(index)
  })
})

describe('action principale — mission standard', () => {
  it('recrutement avec des candidatures : « Choisir mes Faces »', () => {
    const summary = makeSummary('recruiting', {
      candidatures: { ...makeSummary('recruiting').candidatures, pending: 4 },
    })
    expect(resolvePrimaryAction(ctx(makeMission(), summary))).toEqual({
      key: 'select-faces',
      label: 'Choisir mes Faces',
      hint: 'Sélectionnez jusqu\'à 3 Faces',
    })
  })

  it('recrutement sans candidature, ou mission clôturée à la main : aucune action', () => {
    expect(resolvePrimaryAction(ctx(makeMission(), makeSummary('recruiting')))).toBeNull()
    const pending = { ...makeSummary('recruiting').candidatures, pending: 2 }
    expect(
      resolvePrimaryAction(ctx(makeMission({ status: 'closed' }), makeSummary('recruiting', { candidatures: pending }))),
    ).toBeNull()
  })

  it('paiement avec transaction vivante : « Reprendre le paiement » + montant', () => {
    const summary = makeSummary('payment', {
      payment: { status: 'pending', expires_at: null, paid_at: null, montant_total_producteur: 330000 },
    })
    const action = resolvePrimaryAction(
      ctx(makeMission({ status: 'pending_payment' }), summary, { ...NO_PAYMENT, canResume: true }),
    )
    expect(action?.key).toBe('resume-payment')
    expect(action?.label).toBe('Reprendre le paiement')
    expect(action?.hint).toContain('330')
  })

  it('paiement relançable (sans transaction vivante) : « Relancer le paiement »', () => {
    const action = resolvePrimaryAction(
      ctx(makeMission({ status: 'pending_payment' }), makeSummary('payment'), {
        canResume: true,
        resumable: true,
        initializationFailed: true,
      }),
    )
    expect(action?.label).toBe('Relancer le paiement')
  })

  it('paiement non repris (initialisation échouée, sélection consommée) : reconfirmer dans l’onglet Candidatures', () => {
    const action = resolvePrimaryAction(
      ctx(makeMission({ status: 'pending_payment' }), makeSummary('payment'), {
        canResume: false,
        resumable: false,
        initializationFailed: true,
      }),
    )
    expect(action?.key).toBe('reconfirm-selection')
  })

  it('paiement en cours d’évaluation : pas d’action inventée', () => {
    expect(resolvePrimaryAction(ctx(makeMission({ status: 'pending_payment' }), makeSummary('payment')))).toBeNull()
  })

  it('confirmations avec place libérée remplaçable : « Remplacer la place libérée »', () => {
    const summary = makeSummary('confirmations', {
      selection: { faces_wanted: 3, faces_selected: 3, faces_confirmed: 2, freed_places: 1 },
    })
    const mission = makeMission({ status: 'closed', can_replace_freed_place: true })
    expect(resolvePrimaryAction(ctx(mission, summary))?.label).toBe('Remplacer la place libérée')
    // Pluriel
    const two = makeSummary('confirmations', {
      selection: { faces_wanted: 3, faces_selected: 3, faces_confirmed: 1, freed_places: 2 },
    })
    expect(resolvePrimaryAction(ctx(mission, two))?.label).toBe('Remplacer les places libérées')
  })

  it('confirmations sans place libérée, ou non remplaçable : aucune action (le bloc explique qui agit)', () => {
    const mission = makeMission({ status: 'closed' })
    expect(resolvePrimaryAction(ctx(mission, makeSummary('confirmations')))).toBeNull()
    const freed = makeSummary('confirmations', {
      selection: { faces_wanted: 3, faces_selected: 3, faces_confirmed: 2, freed_places: 1 },
    })
    expect(resolvePrimaryAction(ctx({ ...mission, can_replace_freed_place: false }, freed))).toBeNull()
  })

  it('prêt : aucune action', () => {
    expect(resolvePrimaryAction(ctx(makeMission({ status: 'closed' }), makeSummary('ready')))).toBeNull()
  })

  it('jour du tournage : « Valider les présences » seulement s’il reste des présences à pointer', () => {
    const attendance = (pending: number) => ({
      opens_at: '2026-10-23T00:00:00+00:00',
      can_mark: true,
      pending,
      present: 0,
      absent: 0,
      disputed: 0,
    })
    const mission = makeMission({ status: 'closed' })
    expect(resolvePrimaryAction(ctx(mission, makeSummary('attendance', { attendance: attendance(3) })))).toMatchObject({
      key: 'validate-attendance',
      label: 'Valider les présences',
      hint: '3 Faces à pointer',
    })
    expect(resolvePrimaryAction(ctx(mission, makeSummary('attendance', { attendance: attendance(0) })))).toBeNull()
  })

  it('toutes les places remboursées : « Republier la mission » (standard)', () => {
    const action = resolvePrimaryAction(
      ctx(makeMission({ status: 'closed', has_paid_payment: true }), makeSummary('confirmations', { all_places_refunded: true })),
    )
    expect(action).toMatchObject({ key: 'republish', label: 'Republier la mission' })
  })

  it('places non remboursées : pas de republication', () => {
    const action = resolvePrimaryAction(
      ctx(makeMission({ status: 'closed', has_paid_payment: true }), makeSummary('confirmations', { all_places_refunded: false })),
    )
    expect(action?.key).not.toBe('republish')
  })

  it('terminée sans Face à noter : aucune action', () => {
    expect(resolvePrimaryAction(ctx(makeMission({ status: 'completed' }), makeSummary('completed')))).toBeNull()
  })

  it('terminée avec des Faces à noter : « Noter mes Faces », facultatif (standard et UGC)', () => {
    const action = resolvePrimaryAction(
      ctx(makeMission({ status: 'completed' }), makeSummary('completed', { faces_to_rate: 2 })),
    )
    expect(action).toMatchObject({ key: 'rate-faces', label: 'Noter mes Faces' })
    expect(action?.hint).toContain('2 Faces à noter')
    expect(action?.hint).toContain('facultatif')

    const ugc = resolvePrimaryAction(
      ctx(
        makeMission({ status: 'completed', type_mission: 'ugc' } as Partial<Mission>),
        makeSummary('completed', { faces_to_rate: 1 }),
      ),
    )
    expect(ugc?.key).toBe('rate-faces')
    expect(ugc?.hint).toContain('1 Face à noter')
  })
})

describe('action principale — mission UGC', () => {
  const ugc = (overrides: Partial<Mission> = {}) =>
    makeMission({ type_mission: 'ugc', type_compensation: 'product', commission_ugc: 2500, ...overrides } as Partial<Mission>)

  it('commission à régler : « Payer la commission »', () => {
    const action = resolvePrimaryAction(ctx(ugc({ status: 'pending_payment' }), makeSummary('commission')))
    expect(action).toMatchObject({ key: 'pay-commission', label: 'Payer la commission' })
    expect(action?.hint).toContain('2')
  })

  it('commission : pas d’action sans e-mail vérifié (même règle que la liste)', () => {
    expect(
      resolvePrimaryAction(ctx(ugc({ status: 'pending_payment' }), makeSummary('commission'), NO_PAYMENT, false)),
    ).toBeNull()
  })

  it('tunnel avec livrables à valider : « Voir les livrables »', () => {
    const summary = makeSummary('tunnel', { ugc_deliverables: { to_review: 2, validated: 0, retouche_requested: 0 } })
    expect(resolvePrimaryAction(ctx(ugc({ status: 'closed' }), summary))).toMatchObject({
      key: 'review-deliverables',
      label: 'Voir les livrables',
      hint: '2 à valider',
    })
  })

  it('tunnel sans livrable à valider, recrutement, terminée : aucune action', () => {
    const none = { to_review: 0, validated: 1, retouche_requested: 0 }
    expect(resolvePrimaryAction(ctx(ugc({ status: 'closed' }), makeSummary('tunnel', { ugc_deliverables: none })))).toBeNull()
    expect(resolvePrimaryAction(ctx(ugc(), makeSummary('recruiting')))).toBeNull()
    expect(resolvePrimaryAction(ctx(ugc({ status: 'completed' }), makeSummary('completed')))).toBeNull()
  })
})

describe('« Et ensuite ? »', () => {
  it('paiement : compte à rebours sur payment.expires_at et à vous d’agir', () => {
    const summary = makeSummary('payment', {
      payment: { status: 'pending', expires_at: '2026-10-20T16:05:00+00:00', paid_at: null, montant_total_producteur: 330000 },
    })
    const block = buildNextBlock(ctx(makeMission({ status: 'pending_payment' }), summary))
    expect(block.headline).toBe('Payez votre sélection')
    expect(block.text).toContain('Vos 3 Faces')
    expect(block.who).toBe('À vous d\'agir')
    expect(block.deadlineAt).toBe('2026-10-20T16:05:00+00:00')
    expect(block.deadlineLabel).toMatch(/^avant le .+ à \d{2}h\d{2}$/)
  })

  it('confirmations : nombre de Faces confirmées sur sélectionnées, les Faces doivent agir', () => {
    const block = buildNextBlock(ctx(makeMission({ status: 'closed' }), makeSummary('confirmations')))
    expect(block.headline).toBe('2 Faces sur 3 ont confirmé')
    expect(block.who).toBe('Les Faces doivent agir')
    expect(block.deadlineAt).toBeNull()
  })

  it('confirmations avec place libérée : date de remboursement et à vous d’agir', () => {
    const summary = makeSummary('confirmations', {
      selection: { faces_wanted: 3, faces_selected: 3, faces_confirmed: 2, freed_places: 1 },
    })
    const block = buildNextBlock(
      ctx(makeMission({ status: 'closed', freed_places_refund_at: '2026-10-23T08:00:00+00:00' }), summary),
    )
    expect(block.headline).toBe('Une place s\'est libérée')
    expect(block.text).toContain('crédité sur votre wallet')
    expect(block.who).toBe('À vous d\'agir')
    expect(block.deadlineAt).toBe('2026-10-23T08:00:00+00:00')
  })

  it('prêt : rendez-vous le jour du tournage', () => {
    const block = buildNextBlock(ctx(makeMission({ status: 'closed' }), makeSummary('ready')))
    expect(block.headline).toMatch(/^Rendez-vous le /)
    expect(block.text).toContain('Cotonou')
    expect(block.who).toBe('Prochaine étape : le tournage')
  })

  it('présences à pointer : à vous d’agir', () => {
    const summary = makeSummary('attendance', {
      attendance: { opens_at: null, can_mark: true, pending: 2, present: 0, absent: 0, disputed: 0 },
    })
    const block = buildNextBlock(ctx(makeMission({ status: 'closed' }), summary))
    expect(block.headline).toBe('Pointez les présences')
    expect(block.who).toBe('À vous d\'agir')
  })

  it('présences renseignées : affiche la raison de blocage de la clôture quand elle existe', () => {
    const summary = makeSummary('attendance', {
      attendance: { opens_at: null, can_mark: true, pending: 0, present: 2, absent: 1, disputed: 0 },
      completion_blocker: 'Une absence est encore dans sa fenêtre de contestation de 72 h.',
    })
    const block = buildNextBlock(ctx(makeMission({ status: 'pending_attendance_validation' }), summary))
    expect(block.text).toBe('Une absence est encore dans sa fenêtre de contestation de 72 h.')
    expect(block.who).toBe('En attente')
  })

  it('recrutement : candidatures reçues et date de fermeture', () => {
    const summary = makeSummary('recruiting', {
      candidatures: { ...makeSummary('recruiting').candidatures, pending: 5 },
    })
    const block = buildNextBlock(ctx(makeMission(), summary))
    expect(block.headline).toBe('Choisissez vos Faces')
    expect(block.text).toContain('5 candidatures reçues')
    expect(block.text).toContain('Les candidatures ferment le')
    expect(block.who).toBe('À vous d\'agir')
  })

  it('recrutement sans candidature : en attente', () => {
    const block = buildNextBlock(ctx(makeMission(), makeSummary('recruiting')))
    expect(block.headline).toBe('En attente de candidatures')
    expect(block.who).toBe('Les Faces peuvent postuler')
  })

  it('UGC : commission, livrables à valider, tunnel en cours', () => {
    const base = { type_mission: 'ugc', type_compensation: 'product', commission_ugc: 2500 } as Partial<Mission>
    const toPay = buildNextBlock(ctx(makeMission({ ...base, status: 'pending_payment' }), makeSummary('commission')))
    expect(toPay.headline).toBe('Réglez la commission pour publier')
    expect(toPay.text).toContain('créditée sur votre portefeuille WeAct si aucune Face ne confirme avant la date limite')
    const review = makeSummary('tunnel', { ugc_deliverables: { to_review: 1, validated: 0, retouche_requested: 0 } })
    const reviewBlock = buildNextBlock(ctx(makeMission({ ...base, status: 'closed' }), review))
    expect(reviewBlock.headline).toBe('1 livrable à valider')
    expect(reviewBlock.who).toBe('À vous d\'agir')
    const running = makeSummary('tunnel', { ugc_deliverables: { to_review: 0, validated: 2, retouche_requested: 0 } })
    const runningBlock = buildNextBlock(ctx(makeMission({ ...base, status: 'closed' }), running))
    expect(runningBlock.headline).toBe('Le tunnel est en cours')
    expect(runningBlock.text).toContain('2 livrables validés')
    expect(runningBlock.who).toBe('Les Faces doivent agir')
  })

  it("UGC prestation : la commission à régler est rendue si aucune Face ne vient", () => {
    const mission = makeMission({
      type_mission: 'ugc', type_compensation: 'product', ugc_nature: 'prestation', commission_ugc: 3000, status: 'pending_payment',
    } as Partial<Mission>)
    const { text } = buildNextBlock(ctx(mission, makeSummary('commission')))
    expect(text.replace(/\s/g, ' ')).toBe(
      "Votre mission sera visible des Faces dès le paiement de la commission (3 000 F CFA). WeAct garde la commission dès qu'une Face est venue. Si aucune Face ne vient, les 3 000 F CFA vous sont rendus en crédit sur votre portefeuille WeAct.",
    )
  })

  it.each(['recruiting', 'tunnel'] as const)('UGC, %s : une Face déjà engagée passe avant les candidatures', (step) => {
    const mission = makeMission({ type_mission: 'ugc', type_compensation: 'hybrid' } as Partial<Mission>)
    const withPending = { candidatures: { ...makeSummary(step).candidatures, pending: 4 } }
    const toSend = buildNextBlock(ctx(mission, makeSummary(step, { ...withPending, ugc_shipments_to_send: 1 })))
    expect(toSend.headline).toBe('1 produit à envoyer')
    expect(toSend.text).toContain('la Face l\'attend pour commencer')
    expect(toSend.who).toBe('À vous d\'agir')
    expect(buildNextBlock(ctx(mission, makeSummary(step, { ugc_shipments_to_send: 2 }))).headline).toBe('2 produits à envoyer')

    const review = makeSummary(step, {
      ugc_shipments_to_send: 1,
      ugc_deliverables: { to_review: 1, validated: 0, retouche_requested: 0 },
    })
    expect(buildNextBlock(ctx(mission, review)).headline).toBe('1 livrable à valider')
    expect(resolvePrimaryAction(ctx(mission, review))?.key).toBe('review-deliverables')
  })

  it.each([
    ['done', 'Commission remboursée'],
    ['requested', 'Remboursement en cours'],
    [null, 'Commission payée'],
  ] as const)('UGC produit seul : statut de la commission (%s)', (commission_refund, label) => {
    const mission = makeMission({
      type_mission: 'ugc', type_compensation: 'product', commission_ugc: 2500, status: 'closed',
      commission_paid_at: '2026-12-07T10:00:00+00:00', commission_refund,
    } as Partial<Mission>)
    expect(buildPaymentCard(mission, makeSummary('closed')).status.label).toBe(label)
  })

  it('terminée', () => {
    expect(buildNextBlock(ctx(makeMission({ status: 'completed' }), makeSummary('completed'))).headline).toBe('Mission terminée')
  })

  it('terminée, tout est noté : « payées » en standard, jamais en UGC (une Face peut finir sans être payée)', () => {
    const textOf = (overrides: Partial<Mission>) =>
      buildNextBlock(ctx(makeMission({ status: 'completed', ...overrides }), makeSummary('completed'))).text
    expect(textOf({})).toBe('La mission est terminée. Les Faces présentes ont été payées.')
    expect(textOf({ type_mission: 'ugc', type_compensation: 'hybrid' } as Partial<Mission>)).toBe('La mission est terminée.')
  })

  it('toutes les places remboursées : « Et ensuite ? » l\'annonce et suggère de republier', () => {
    const block = buildNextBlock(
      ctx(makeMission({ status: 'closed', has_paid_payment: true }), makeSummary('confirmations', { all_places_refunded: true })),
    )
    expect(block.headline).toBe('Toutes les places ont été remboursées')
    expect(block.text).toContain('Republiez la mission')
    expect(block.who).toBe('À vous d\'agir')
  })

  it('terminée avec des Faces à noter : la notation est présentée comme facultative', () => {
    const block = buildNextBlock(ctx(makeMission({ status: 'completed' }), makeSummary('completed', { faces_to_rate: 3 })))
    expect(block.headline).toBe('Mission terminée')
    expect(block.text).toContain('noter vos 3 Faces')
    expect(block.text).toContain('facultatif')
    expect(block.who).toBe('Rien d\'obligatoire')
  })
})

describe('mission UGC clôturée sans Face engagée (#290)', () => {
  it("ne dit plus que le tunnel est en cours, ni que le Producteur l'a clôturée", () => {
    const mission = makeMission({ status: 'closed', type_mission: 'ugc' as never })
    const summary = makeSummary('closed')

    expect(buildNextBlock(ctx(mission, summary))).toMatchObject({
      headline: 'Mission clôturée',
      text: "Elle ne reçoit plus de candidatures et aucune Face n'y est engagée.",
      who: 'Rien à faire',
    })
    expect(resolvePrimaryAction(ctx(mission, summary))).toBeNull()
  })
})

describe('compte à rebours', () => {
  const now = new Date('2026-10-20T10:00:00+00:00')

  it('formate jours / heures / minutes', () => {
    expect(formatCountdown('2026-10-22T02:00:00+00:00', now)).toBe('Reste 1 j 16 h')
    expect(formatCountdown('2026-10-20T14:22:00+00:00', now)).toBe('Reste 4 h 22')
    expect(formatCountdown('2026-10-20T10:12:00+00:00', now)).toBe('Reste 12 min')
  })

  it('échéance dépassée ou absente', () => {
    expect(formatCountdown('2026-10-20T09:00:00+00:00', now)).toBe('Échéance atteinte')
    expect(formatCountdown(null, now)).toBeNull()
    expect(formatCountdown('pas une date', now)).toBeNull()
  })
})

describe('carte Paiement', () => {
  it('standard : en attente / en séquestre / versé', () => {
    const pending = buildPaymentCard(
      makeMission(),
      makeSummary('payment', { payment: { status: 'pending', expires_at: null, paid_at: null, montant_total_producteur: 330000 } }),
    )
    expect(pending.status).toEqual({ label: 'En attente de paiement', tone: 'warn' })
    expect(pending.rows.map((r) => r.label)).toContain('Total à payer')

    const paid = { status: 'paid', expires_at: null, paid_at: '2026-10-19T10:00:00+00:00', montant_total_producteur: 330000 }
    expect(buildPaymentCard(makeMission(), makeSummary('confirmations', { payment: paid })).status.label).toBe('En séquestre')
    const done = buildPaymentCard(makeMission(), makeSummary('completed', { payment: paid }))
    expect(done.status.label).toBe('Versé aux Faces')
    expect(done.rows.map((r) => r.label)).toContain('Total payé')
  })

  it('standard remboursé : « Total payé » (la pastille dit « Remboursé »), jamais « Total à payer »', () => {
    const refunded = { status: 'refunded', expires_at: null, paid_at: '2026-10-19T10:00:00+00:00', montant_total_producteur: 330000 }
    const card = buildPaymentCard(makeMission(), makeSummary('confirmations', { payment: refunded }))

    expect(card.status).toEqual({ label: 'Remboursé', tone: 'mute' })
    expect(card.rows.map((r) => r.label)).toContain('Total payé')
    expect(card.rows.map((r) => r.label)).not.toContain('Total à payer')
  })

  it('standard sans paiement : après la sélection', () => {
    const card = buildPaymentCard(makeMission(), makeSummary('recruiting'))
    expect(card.status.label).toBe('Après votre sélection')
    expect(card.rows.find((r) => r.label === 'Faces sélectionnées')?.value).toBe('3 / 3')
  })

  it('UGC : commission à régler / payée', () => {
    const base = { type_mission: 'ugc', type_compensation: 'product', commission_ugc: 2500 } as Partial<Mission>
    expect(buildPaymentCard(makeMission({ ...base, status: 'pending_payment' }), makeSummary('commission')).status.label).toBe(
      'Commission à régler',
    )
    expect(
      buildPaymentCard(makeMission({ ...base, commission_paid_at: '2026-10-19T10:00:00+00:00' }), makeSummary('recruiting')).status.label,
    ).toBe('Commission payée')
  })

  it.each(['pending', 'refused'] as const)('UGC retenue par la vérification de prix (%s) : rien à régler avant la validation', (review) => {
    const base = { type_mission: 'ugc', type_compensation: 'product', commission_ugc: 2500 } as Partial<Mission>
    const card = buildPaymentCard(makeMission({ ...base, status: 'pending_payment', price_review_status: review }), makeSummary('commission'))
    expect(card.status).toEqual({ label: 'Après vérification', tone: 'mute' })
  })

  it.each([
    ['pending', 'La vérification de votre mission n\'était pas terminée à temps.'],
    ['refused', 'Votre mission refusée n\'a pas été corrigée et renvoyée à temps.'],
  ] as const)('UGC clôturée pendant la vérification (%s) : la raison, ni « Après vérification » ni commission à régler', (review, reason) => {
    const mission = makeMission({ type_mission: 'ugc', type_compensation: 'product', commission_ugc: 2500, status: 'closed', price_review_status: review } as unknown as Partial<Mission>)
    const summary = makeSummary('closed')

    expect(buildPaymentCard(mission, summary).status).toEqual({ label: 'Aucun montant réglé', tone: 'mute' })
    const next = buildNextBlock(ctx(mission, summary))
    expect(next.headline).toBe('Mission clôturée avant sa publication')
    expect(next.text).toBe(`${reason} Aucun montant n'a été engagé. Vous pouvez publier une nouvelle mission.`)
  })

  it('UGC refusée : l’échéance pour renvoyer est annoncée', () => {
    const mission = makeMission({ type_mission: 'ugc', status: 'pending_payment', price_review_status: 'refused', price_review_expires_at: '2099-01-02T10:00:00+00:00' } as unknown as Partial<Mission>)
    expect(buildNextBlock(ctx(mission, makeSummary('commission'))).deadlineAt).toBe('2099-01-02T10:00:00+00:00')
  })

  it('UGC refusée : une échéance à minuit se lit par son dernier jour', () => {
    const mission = makeMission({ type_mission: 'ugc', status: 'pending_payment', price_review_status: 'refused', price_review_expires_at: '2099-01-02T23:00:00+00:00' } as unknown as Partial<Mission>)
    expect(buildNextBlock(ctx(mission, makeSummary('commission'))).deadlineLabel).toBe("jusqu'au 2 janvier 2099")
  })

  // Forme mesurée sur l'API : une mission UGC payante est publiée sans commission ni MissionPayment
  // (`summary.payment` entièrement nul) ; chaque place se règle à l'acceptation d'une Face.
  describe('UGC payant', () => {
    const paidUgc = {
      type_mission: 'ugc',
      type_compensation: 'hybrid',
      commission_ugc: null,
      commission_paid_at: null,
      montant_remuneration: 50000,
      is_accepting_candidatures: true,
    } as unknown as Partial<Mission>

    function places(overrides: Partial<NonNullable<MissionSummary['ugc_places']>> = {}): NonNullable<MissionSummary['ugc_places']> {
      return { locked: 0, released: 0, refunded: 0, cout_par_face: 55000, total_regle: 0, ...overrides }
    }

    function rowsOf(card: ReturnType<typeof buildPaymentCard>): Record<string, string> {
      return Object.fromEntries(card.rows.map((r) => [r.label, r.value.replace(/\s/g, ' ')]))
    }

    it('une place réglée sur trois : en séquestre, total réglé, rien « à régler »', () => {
      const card = buildPaymentCard(
        makeMission(paidUgc),
        makeSummary('recruiting', { ugc_places: places({ locked: 1, total_regle: 55000 }) }),
      )

      expect(card.status).toEqual({ label: 'En séquestre', tone: 'info' })
      expect(rowsOf(card)).toEqual({
        'Cash par Face': '50 000 F CFA',
        'Coût total par Face': '55 000 F CFA',
        'Places réglées': '1 / 3',
        'Total réglé': '55 000 F CFA',
      })
      expect(JSON.stringify(card)).not.toMatch(/à régler/i)
    })

    it('aucune place réglée : dit ce qui sera à payer, à l\'acceptation', () => {
      const card = buildPaymentCard(makeMission(paidUgc), makeSummary('recruiting', { ugc_places: places() }))

      expect(card.status).toEqual({ label: 'À régler à l\'acceptation', tone: 'mute' })
      expect(rowsOf(card)).toMatchObject({ 'Places réglées': '0 / 3', 'À régler pour 3 Faces': '165 000 F CFA' })
      expect(card.rows.map((r) => r.label)).not.toContain('Total réglé')
    })

    it('candidatures fermées mais une candidature encore à examiner : la place reste à régler', () => {
      const pending = { ...makeSummary('recruiting').candidatures, pending: 1 }
      const mission = makeMission({ ...paidUgc, is_accepting_candidatures: false })

      expect(
        buildPaymentCard(mission, makeSummary('recruiting', { candidatures: pending, ugc_places: places() })).status.label,
      ).toBe('À régler à l\'acceptation')
    })

    it('plus aucune Face à accepter et rien de réglé : aucune somme réclamée', () => {
      for (const mission of [
        makeMission({ ...paidUgc, is_accepting_candidatures: false }),
        makeMission({ ...paidUgc, status: 'completed', is_accepting_candidatures: false }),
      ]) {
        const card = buildPaymentCard(mission, makeSummary('recruiting', { ugc_places: places() }))
        expect(card.status).toEqual({ label: 'Aucune place réglée', tone: 'mute' })
        expect(JSON.stringify(card)).not.toMatch(/à régler/i)
      }
    })

    it('toutes les places versées : « Versé aux Faces » ; une seule encore bloquée : « En séquestre »', () => {
      const mission = makeMission({ ...paidUgc, status: 'completed', is_accepting_candidatures: false })
      const released = makeSummary('completed', { ugc_places: places({ released: 3, total_regle: 165000 }) })
      const mixed = makeSummary('completed', { ugc_places: places({ released: 2, locked: 1, total_regle: 165000 }) })

      expect(buildPaymentCard(mission, released).status).toEqual({ label: 'Versé aux Faces', tone: 'ok' })
      expect(buildPaymentCard(mission, mixed).status).toEqual({ label: 'En séquestre', tone: 'info' })
    })

    it('place remboursée : elle n\'est plus comptée comme réglée, le total payé reste affiché', () => {
      const summary = makeSummary('tunnel', { ugc_places: places({ refunded: 1, total_regle: 55000 }) })
      const closed = buildPaymentCard(makeMission({ ...paidUgc, status: 'closed', is_accepting_candidatures: false }), summary)

      expect(closed.status).toEqual({ label: 'Remboursé', tone: 'mute' })
      expect(rowsOf(closed)).toMatchObject({ 'Places réglées': '0 / 3', 'Places remboursées': '1', 'Total réglé': '55 000 F CFA' })
      expect(buildPaymentCard(makeMission(paidUgc), summary).status.label).toBe('À régler à l\'acceptation')
    })

    it('paiement arrivé trop tard et rendu en entier : remboursé, sans « Total réglé »', () => {
      const summary = makeSummary('closed', { ugc_places: places({ refunded: 1, total_regle: 0 }) })
      const card = buildPaymentCard(makeMission({ ...paidUgc, status: 'closed', is_accepting_candidatures: false }), summary)

      expect(card.status).toEqual({ label: 'Remboursé', tone: 'mute' })
      expect(rowsOf(card)).toMatchObject({ 'Places réglées': '0 / 3', 'Places remboursées': '1' })
      expect(rowsOf(card)).not.toHaveProperty('Total réglé')
    })

    it('jamais « Commission à régler », même si l\'API ne renvoie pas encore `ugc_places`', () => {
      const card = buildPaymentCard(makeMission(paidUgc), makeSummary('recruiting'))

      expect(card.status).toEqual({ label: 'À l\'acceptation de chaque Face', tone: 'mute' })
      expect(card.rows.map((r) => r.label)).toEqual(['Cash par Face'])
    })
  })
})
