import { expiredPriceReviewReason, isExpiredPriceReview, isHeldForPriceReview } from '@/components/ugc/priceReview'
import { prestationCommissionNote } from '@/components/ugc/prestationCommission'
import { PRESTATION_PERIOD_OVER_TITLE, formatPrestationDay, isPrestationPeriodOver } from '@/components/ugc/prestationPeriod'
import { businessTodayIso, formatBusinessLastMoment } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import { getMissionActionState } from '../composables/missionActionState'
import { isPrestationMission, type Mission, type MissionSummary, type MissionSummaryStep } from '../types'

/**
 * Modèle de la page détail mission Producteur (lot C2) : étapes de la barre de
 * progression, action principale, bloc « Et ensuite ? » et carte Paiement. Fonctions
 * pures, alimentées par `GET /producer/missions/{id}` (`summary` du lot C1) : aucune
 * donnée n'est inventée côté client, et chaque action proposée existe côté backend.
 */

export interface StepDef {
  key: string
  label: string
}

const STANDARD_STEPS: StepDef[] = [
  { key: 'recruiting', label: 'Candidatures' },
  { key: 'payment', label: 'Paiement' },
  { key: 'confirmations', label: 'Confirmations' },
  { key: 'shooting', label: 'Tournage' },
  { key: 'completed', label: 'Terminée' },
]

/** UGC payant : publié sans commission, chaque place se règle à l'acceptation d'une Face. */
const PAID_UGC_STEPS: StepDef[] = [
  { key: 'recruiting', label: 'Candidatures' },
  { key: 'tunnel', label: 'Tunnel' },
  { key: 'completed', label: 'Terminée' },
]

/** UGC produit seul : la commission se règle avant la publication. */
const PRODUCT_UGC_STEPS: StepDef[] = [{ key: 'commission', label: 'Commission' }, ...PAID_UGC_STEPS]

export function isUgcMissionType(mission: Mission): boolean {
  // 'ugc' est hors de l'union TS `MissionTypeType` : comparaison volontairement en string.
  return (mission.type_mission as string) === 'ugc'
}

export function getMissionSteps(mission: Mission): StepDef[] {
  if (!isUgcMissionType(mission)) return STANDARD_STEPS
  return mission.type_compensation === 'hybrid' ? PAID_UGC_STEPS : PRODUCT_UGC_STEPS
}

/**
 * Index de l'étape courante dans `steps` (celles de `getMissionSteps`) ; -1 hors barre
 * (brouillon, UGC clôturée sans Face engagée), `steps.length` pour une mission terminée (toutes les étapes sont cochées).
 */
export function getCurrentStepIndex(step: MissionSummaryStep, steps: StepDef[]): number {
  if (step === 'completed') return steps.length
  // Vérification de prix (#316) : la barre reste sur l'étape de la commission, qui attend l'admin.
  const key = step === 'ready' || step === 'attendance' ? 'shooting' : step === 'price_review' ? 'commission' : step
  return steps.findIndex((s) => s.key === key)
}

// ---------------------------------------------------------------------------
// Formats
// ---------------------------------------------------------------------------

function parseDate(iso: string | null | undefined): Date | null {
  if (!iso) return null
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? null : date
}

/** « jeudi 17 octobre à 14h30 » (fuseau du navigateur). */
export function formatDeadlineLabel(iso: string | null | undefined): string | null {
  const date = parseDate(iso)
  if (!date) return null
  const day = new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' }).format(date)
  const hours = String(date.getHours()).padStart(2, '0')
  const minutes = String(date.getMinutes()).padStart(2, '0')
  return `${day} à ${hours}h${minutes}`
}

/** « jeu. 23 oct. » */
export function formatShortDate(iso: string | null | undefined): string | null {
  const date = parseDate(iso)
  if (!date) return null
  return new Intl.DateTimeFormat('fr-FR', { weekday: 'short', day: 'numeric', month: 'short' }).format(date)
}

/** « Reste 14 h 22 », « Reste 1 j 16 h », « Reste 12 min » ; null sans échéance valide. */
export function formatCountdown(iso: string | null | undefined, now: Date): string | null {
  const target = parseDate(iso)
  if (!target) return null
  const totalMinutes = Math.floor((target.getTime() - now.getTime()) / 60_000)
  if (totalMinutes <= 0) return 'Échéance atteinte'
  const days = Math.floor(totalMinutes / 1440)
  const hours = Math.floor((totalMinutes % 1440) / 60)
  const minutes = totalMinutes % 60
  if (days > 0) return `Reste ${days} j ${hours} h`
  if (hours > 0) return `Reste ${hours} h ${String(minutes).padStart(2, '0')}`
  return `Reste ${minutes} min`
}

function plural(count: number, one: string, many: string): string {
  return count > 1 ? many : one
}

// ---------------------------------------------------------------------------
// Action principale
// ---------------------------------------------------------------------------

export type PrimaryActionKey =
  | 'select-faces'
  | 'resume-payment'
  | 'reconfirm-selection'
  | 'replace-freed-place'
  | 'validate-attendance'
  | 'pay-commission'
  | 'review-deliverables'
  | 'rate-faces'
  | 'republish'

export interface PrimaryAction {
  key: PrimaryActionKey
  label: string
  hint: string | null
}

export interface PaymentUiState {
  /** Un paiement en attente peut être repris (transaction vivante ou ligne relançable). */
  canResume: boolean
  /** Ligne de paiement sans transaction vivante : « Relancer » plutôt que « Reprendre ». */
  resumable: boolean
  /** Initialisation du paiement échouée (FIX-19.3) : la sélection se reconfirme. */
  initializationFailed: boolean
}

export interface DetailContext {
  mission: Mission
  summary: MissionSummary
  emailVerified: boolean
  payment: PaymentUiState
}

export function resolvePrimaryAction(ctx: DetailContext): PrimaryAction | null {
  const { mission, summary, payment } = ctx
  const isUgc = isUgcMissionType(mission)
  const state = getMissionActionState(mission, ctx.emailVerified)

  // Lot C8 : mission terminée → noter ses Faces (facultatif) tant qu'il en reste à noter.
  if (summary.step === 'completed') {
    const toRate = summary.faces_to_rate
    if (toRate <= 0) return null
    return {
      key: 'rate-faces',
      label: 'Noter mes Faces',
      hint: `${toRate} ${plural(toRate, 'Face à noter', 'Faces à noter')} · facultatif`,
    }
  }

  // Lot C9 : toutes les places remboursées → la seule suite utile est de republier la mission.
  if (summary.all_places_refunded) {
    return {
      key: 'republish',
      label: 'Republier la mission',
      hint: 'Mêmes informations, nouvelles dates',
    }
  }

  if (isUgc) {
    if (summary.step === 'commission' && state.canPayCommission) {
      const commission = mission.commission_ugc ?? 0
      return {
        key: 'pay-commission',
        label: 'Payer la commission',
        hint: commission > 0 ? formatMoney(commission) : null,
      }
    }
    if ((summary.ugc_deliverables?.to_review ?? 0) > 0) {
      const count = summary.ugc_deliverables?.to_review ?? 0
      return { key: 'review-deliverables', label: 'Voir les livrables', hint: `${count} à valider` }
    }
    return null
  }

  switch (summary.step) {
    case 'recruiting': {
      if (mission.status !== 'published' || summary.candidatures.pending === 0) return null
      return {
        key: 'select-faces',
        label: 'Choisir mes Faces',
        hint: `Sélectionnez jusqu'à ${summary.selection.faces_wanted} ${plural(summary.selection.faces_wanted, 'Face', 'Faces')}`,
      }
    }
    case 'payment': {
      if (payment.canResume) {
        const total = summary.payment.montant_total_producteur
        return {
          key: 'resume-payment',
          label: payment.resumable ? 'Relancer le paiement' : 'Reprendre le paiement',
          hint: total !== null ? formatMoney(total) : null,
        }
      }
      if (payment.initializationFailed) {
        return { key: 'reconfirm-selection', label: 'Reconfirmer ma sélection', hint: null }
      }
      return null
    }
    case 'confirmations':
    case 'ready': {
      if (summary.selection.freed_places > 0 && mission.can_replace_freed_place === true) {
        return {
          key: 'replace-freed-place',
          label: summary.selection.freed_places > 1 ? 'Remplacer les places libérées' : 'Remplacer la place libérée',
          hint: null,
        }
      }
      return null
    }
    case 'attendance': {
      const attendance = summary.attendance
      if (attendance?.can_mark && attendance.pending > 0) {
        return {
          key: 'validate-attendance',
          label: 'Valider les présences',
          hint: `${attendance.pending} ${plural(attendance.pending, 'Face à pointer', 'Faces à pointer')}`,
        }
      }
      return null
    }
    default:
      return null
  }
}

// ---------------------------------------------------------------------------
// « Et ensuite ? »
// ---------------------------------------------------------------------------

export interface NextBlockContent {
  headline: string
  text: string
  /** Qui doit agir (« À vous d'agir », « Les Faces doivent agir »…). */
  who: string
  /** Échéance ISO alimentant le compte à rebours ; null sans échéance. */
  deadlineAt: string | null
  /** « avant le lundi 20 octobre à 16h05 » ; null sans échéance. */
  deadlineLabel: string | null
}

function block(
  headline: string,
  text: string,
  who: string,
  deadlineAt: string | null = null,
): NextBlockContent {
  const label = formatDeadlineLabel(deadlineAt)
  return { headline, text, who, deadlineAt: label ? deadlineAt : null, deadlineLabel: label ? `avant le ${label}` : null }
}

const WHO_YOU = 'À vous d\'agir'
const WHO_FACES = 'Les Faces doivent agir'

export function buildNextBlock(ctx: DetailContext): NextBlockContent {
  const { mission, summary } = ctx
  const isUgc = isUgcMissionType(mission)
  const { selection, candidatures } = summary
  const shootDate = formatShortDate(mission.date_tournage)

  // Mission UGC sans preuve de prix retenue par l'admin (#316) : ni commission, ni publication avant sa validation.
  const held = isUgc && isHeldForPriceReview(mission) ? mission.price_review_status : null
  if (held === 'pending') {
    return block(
      'Un administrateur vérifie votre mission',
      'Vous serez prévenu par e-mail dès qu\'il a tranché. Les Faces ne voient pas la mission avant.',
      'Vérification en cours',
    )
  }
  if (held === 'refused') {
    const expiresAt = mission.price_review_expires_at ?? null
    const next = block(
      'Corrigez votre mission',
      'Avec une preuve de prix, la mission renvoyée part sans attendre. Sans preuve, un administrateur la vérifie de nouveau.',
      WHO_YOU,
      expiresAt,
    )
    return expiresAt && next.deadlineLabel ? { ...next, deadlineLabel: `jusqu'au ${formatBusinessLastMoment(expiresAt)}` } : next
  }
  if (isUgc && isExpiredPriceReview(mission)) {
    return block(
      'Mission clôturée avant sa publication',
      `${expiredPriceReviewReason(mission.price_review_status, 'mission')} Aucun montant n'a été engagé. Vous pouvez publier une nouvelle mission.`,
      'Rien à faire',
    )
  }

  if (summary.step === 'draft') {
    return block(
      'Brouillon',
      summary.can_edit
        ? 'Cette mission n\'est pas encore visible des Faces. Complétez-la depuis « Plus » puis « Modifier ».'
        : 'Cette mission n\'est pas encore visible des Faces.',
      WHO_YOU,
    )
  }

  if (summary.step === 'completed') {
    const toRate = summary.faces_to_rate
    if (toRate > 0) {
      return block(
        'Mission terminée',
        `La mission est terminée. Vous pouvez, si vous le souhaitez, noter ${toRate > 1 ? `vos ${toRate} Faces` : 'votre Face'} : c'est facultatif.`,
        'Rien d\'obligatoire',
      )
    }
    // UGC : pas de présence, et une Face peut avoir fini sans être payée (produit seul, ou argent rendu après un retard).
    return block(
      'Mission terminée',
      isUgc ? 'La mission est terminée.' : 'La mission est terminée. Les Faces présentes ont été payées.',
      'Rien à faire',
    )
  }

  if (summary.all_places_refunded) {
    return block(
      'Toutes les places ont été remboursées',
      'Aucune Face n\'a confirmé sa participation : le budget des places est de retour sur votre wallet. Republiez la mission avec de nouvelles dates pour retrouver des Faces ; l\'ancienne mission reste clôturée avec son historique de paiement.',
      WHO_YOU,
    )
  }

  if (isUgc) {
    if (summary.step === 'commission') {
      const commission = mission.commission_ugc ?? 0
      const refund = isPrestationMission(mission)
        ? prestationCommissionNote(commission)
        : 'Elle est créditée sur votre portefeuille WeAct si aucune Face ne confirme avant la date limite.'
      return block(
        'Réglez la commission pour publier',
        commission > 0
          ? `Votre mission sera visible des Faces dès le paiement de la commission (${formatMoney(commission)}). ${refund}`
          : 'Votre mission sera visible des Faces dès le paiement de la commission.',
        WHO_YOU,
      )
    }
    // Avant les candidatures : une Face déjà engagée attend le Producteur, même si la mission recrute encore.
    const toReview = summary.ugc_deliverables?.to_review ?? 0
    if (toReview > 0) {
      return block(
        `${toReview} ${plural(toReview, 'livrable à valider', 'livrables à valider')}`,
        'Validez la vidéo, demandez une retouche ou rejetez-la : la Face attend votre décision.',
        WHO_YOU,
      )
    }
    const toSend = summary.ugc_shipments_to_send
    if (toSend > 0) {
      return block(
        `${toSend} ${plural(toSend, 'produit à envoyer', 'produits à envoyer')}`,
        `Envoyez le produit, puis confirmez l'envoi depuis l'onglet Candidatures : ${plural(toSend, 'la Face l\'attend', 'les Faces l\'attendent')} pour commencer.`,
        WHO_YOU,
      )
    }
    if (summary.step === 'recruiting') {
      const pending = candidatures.pending
      return pending > 0
        ? block(
            `${pending} ${plural(pending, 'candidature à examiner', 'candidatures à examiner')}`,
            'Acceptez les Faces qui vous conviennent depuis l\'onglet Candidatures.',
            WHO_YOU,
          )
        : block(
            'En attente de candidatures',
            'Les Faces peuvent postuler à votre mission.',
            'Les Faces peuvent postuler',
          )
    }
    if (summary.step === 'closed') {
      return block(
        'Mission clôturée',
        'Elle ne reçoit plus de candidatures et aucune Face n\'y est engagée.',
        'Rien à faire',
      )
    }
    // tunnel
    const validated = summary.ugc_deliverables?.validated ?? 0
    if (isPrestationMission(mission)) {
      const progress = validated > 0 ? `${validated} ${plural(validated, 'vidéo validée', 'vidéos validées')} pour l'instant. ` : ''
      if (isPrestationPeriodOver(mission.validity_ends_on)) {
        return block(
          PRESTATION_PERIOD_OVER_TITLE,
          `${progress}Les Faces venues finissent de livrer leurs vidéos. Suivez chaque place dans l'onglet Candidatures.`,
          WHO_FACES,
        )
      }
      const startsOn = mission.validity_starts_on
      return block(
        startsOn && businessTodayIso() < startsOn
          ? `Les passages commencent le ${formatPrestationDay(startsOn)}`
          : 'Les passages sont en cours',
        // « confirment leur passage » vaut aussi à domicile, où c'est le Producteur qui se déplace.
        `${progress}Les Faces confirment leur passage pendant la période, puis livrent leurs vidéos. Suivez chaque place dans l'onglet Candidatures.`,
        WHO_FACES,
      )
    }
    return block(
      'Le tunnel est en cours',
      validated > 0
        ? `${validated} ${plural(validated, 'livrable validé', 'livrables validés')} pour l'instant. Les Faces reçoivent le produit puis déposent leurs vidéos.`
        : 'Les Faces reçoivent le produit puis déposent leurs vidéos. Suivez chacune d\'elles dans l\'onglet Candidatures.',
      WHO_FACES,
    )
  }

  switch (summary.step) {
    case 'recruiting': {
      if (mission.status === 'closed') {
        return block(
          'Candidatures clôturées',
          'Vous avez clôturé les candidatures. Rouvrez la mission depuis « Plus » pour en recevoir de nouvelles.',
          WHO_YOU,
        )
      }
      const limit = formatShortDate(mission.date_limite_candidature)
      const closing = limit ? ` Les candidatures ferment le ${limit}.` : ''
      return candidatures.pending > 0
        ? block(
            'Choisissez vos Faces',
            `${candidatures.pending} ${plural(candidatures.pending, 'candidature reçue', 'candidatures reçues')}. Sélectionnez jusqu'à ${selection.faces_wanted} ${plural(selection.faces_wanted, 'Face', 'Faces')} puis payez : les Faces ne sont prévenues qu'après le paiement.${closing}`,
            WHO_YOU,
          )
        : block(
            'En attente de candidatures',
            `Aucune candidature pour le moment.${closing || ' Les Faces peuvent postuler à votre mission.'}`,
            'Les Faces peuvent postuler',
          )
    }
    case 'payment':
      return block(
        'Payez votre sélection',
        `Vos ${selection.faces_selected} ${plural(selection.faces_selected, 'Face', 'Faces')} ne sont prévenues qu'après le paiement. Sans paiement avant l'échéance, la sélection est annulée et vous pouvez en refaire une.`,
        WHO_YOU,
        summary.payment.expires_at,
      )
    case 'confirmations': {
      if (selection.freed_places > 0) {
        const refund = formatDeadlineLabel(mission.freed_places_refund_at)
        return block(
          selection.freed_places > 1 ? `${selection.freed_places} places se sont libérées` : 'Une place s\'est libérée',
          `Donnez-la à une candidate non retenue, sans frais supplémentaires${refund ? `, avant le ${refund}` : ''}. Sans remplaçante confirmée à cette date, le budget de la place est crédité sur votre wallet.`,
          WHO_YOU,
          mission.freed_places_refund_at ?? null,
        )
      }
      return block(
        `${selection.faces_confirmed} ${plural(selection.faces_confirmed, 'Face', 'Faces')} sur ${selection.faces_selected} ${plural(selection.faces_confirmed, 'a confirmé', 'ont confirmé')}`,
        'Les Faces ont chacune un délai pour confirmer. Sans confirmation, la place se libère : vous pourrez la donner à une candidate non retenue ou être remboursé.',
        WHO_FACES,
      )
    }
    case 'ready': {
      if (selection.freed_places > 0) {
        return block(
          selection.freed_places > 1 ? `${selection.freed_places} places se sont libérées` : 'Une place s\'est libérée',
          'Donnez-la à une candidate non retenue, sans frais supplémentaires. Sans remplaçante confirmée avant le tournage, le budget de la place est crédité sur votre wallet.',
          WHO_YOU,
          mission.freed_places_refund_at ?? null,
        )
      }
      return block(
        shootDate ? `Rendez-vous le ${shootDate}` : 'Tout le monde a confirmé',
        `${selection.faces_confirmed} ${plural(selection.faces_confirmed, 'Face a confirmé', 'Faces ont confirmé')} leur participation.${mission.lieu ? ` Tournage : ${mission.lieu}.` : ''} Les présences se valident à partir du jour du tournage.`,
        'Prochaine étape : le tournage',
      )
    }
    case 'attendance': {
      const attendance = summary.attendance
      if (attendance?.can_mark && attendance.pending > 0) {
        return block(
          'Pointez les présences',
          'Chaque Face présente est payée à la validation. Une Face déclarée absente a 72 h pour contester ; sans contestation, sa place vous est remboursée.',
          WHO_YOU,
        )
      }
      return block(
        'Présences renseignées',
        summary.completion_blocker ?? 'Toutes les présences sont renseignées. Vous pouvez terminer la mission depuis « Plus ».',
        summary.completion_blocker ? 'En attente' : WHO_YOU,
      )
    }
    default:
      return block('Mission en cours', 'Suivez l\'avancement depuis les onglets de cette page.', 'Rien à faire')
  }
}

// ---------------------------------------------------------------------------
// Carte Paiement
// ---------------------------------------------------------------------------

export type Tone = 'info' | 'warn' | 'ok' | 'mute'

export interface PaymentCardRow {
  label: string
  value: string
}

export interface PaymentCardContent {
  rows: PaymentCardRow[]
  status: { label: string; tone: Tone }
}

/**
 * Mission UGC payante : publiée gratuitement, puis chaque place se règle à l'acceptation d'une Face.
 * Elle n'a jamais de commission de publication : `commission_paid_at` y reste nul pour toujours et ne
 * dit rien du paiement, lu ici dans `summary.ugc_places`.
 */
function buildPaidUgcPaymentCard(mission: Mission, summary: MissionSummary): PaymentCardContent {
  const rows: PaymentCardRow[] = [{ label: 'Cash par Face', value: formatMoney(mission.montant_remuneration ?? 0) }]
  const places = summary.ugc_places
  if (places) rows.push({ label: 'Coût total par Face', value: formatMoney(places.cout_par_face) })
  if (mission.status === 'draft') return { rows, status: { label: 'Non publiée', tone: 'mute' } }
  if (!places) return { rows, status: { label: 'À l\'acceptation de chaque Face', tone: 'mute' } }

  const wanted = summary.selection.faces_wanted
  const paid = places.locked + places.released
  rows.push({ label: 'Places réglées', value: `${paid} / ${wanted}` })
  if (places.refunded > 0) rows.push({ label: 'Places remboursées', value: String(places.refunded) })
  if (places.total_regle > 0) rows.push({ label: 'Total réglé', value: formatMoney(places.total_regle) })

  if (places.locked > 0) return { rows, status: { label: 'En séquestre', tone: 'info' } }
  if (places.released > 0) return { rows, status: { label: 'Versé aux Faces', tone: 'ok' } }

  // Rien de réglé : une somme n'est annoncée que si une Face peut encore être acceptée.
  const canStillAccept =
    mission.status === 'published' && (mission.is_accepting_candidatures || summary.candidatures.pending > 0)
  if (canStillAccept) {
    rows.push({
      label: `À régler pour ${wanted} ${plural(wanted, 'Face', 'Faces')}`,
      value: formatMoney(places.cout_par_face * wanted),
    })
    return { rows, status: { label: 'À régler à l\'acceptation', tone: 'mute' } }
  }
  return { rows, status: { label: places.refunded > 0 ? 'Remboursé' : 'Aucune place réglée', tone: 'mute' } }
}

export function buildPaymentCard(mission: Mission, summary: MissionSummary): PaymentCardContent {
  const rows: PaymentCardRow[] = []

  if (isUgcMissionType(mission)) {
    if (mission.type_compensation === 'hybrid') return buildPaidUgcPaymentCard(mission, summary)

    const commission = mission.commission_ugc ?? 0
    if (commission > 0) rows.push({ label: 'Commission', value: formatMoney(commission) })
    // Demande retenue par l'admin ou refusée (#316) : la commission ne se règle qu'après la vérification.
    if (isHeldForPriceReview(mission)) return { rows, status: { label: 'Après vérification', tone: 'mute' } }
    if (isExpiredPriceReview(mission)) return { rows, status: { label: 'Aucun montant réglé', tone: 'mute' } }
    if (mission.status === 'draft') return { rows, status: { label: 'Non publiée', tone: 'mute' } }
    if (mission.commission_refund === 'done') return { rows, status: { label: 'Commission remboursée', tone: 'mute' } }
    if (mission.commission_refund === 'requested') {
      return { rows, status: { label: 'Remboursement en cours', tone: 'info' } }
    }
    return mission.commission_paid_at
      ? { rows, status: { label: 'Commission payée', tone: 'ok' } }
      : { rows, status: { label: 'Commission à régler', tone: 'warn' } }
  }

  rows.push({ label: 'Budget par Face', value: formatMoney(mission.budget) })
  rows.push({
    label: 'Faces sélectionnées',
    value: `${summary.selection.faces_selected} / ${summary.selection.faces_wanted}`,
  })

  const total = summary.payment.montant_total_producteur
  if (total !== null) {
    rows.push({ label: summary.payment.status === 'paid' || summary.payment.status === 'refunded' ? 'Total payé' : 'Total à payer', value: formatMoney(total) })
  }

  switch (summary.payment.status) {
    case 'pending':
      return { rows, status: { label: 'En attente de paiement', tone: 'warn' } }
    case 'paid':
      return summary.step === 'completed'
        ? { rows, status: { label: 'Versé aux Faces', tone: 'ok' } }
        : { rows, status: { label: 'En séquestre', tone: 'info' } }
    case 'failed':
      return { rows, status: { label: 'Paiement échoué', tone: 'warn' } }
    case 'refunded':
      return { rows, status: { label: 'Remboursé', tone: 'mute' } }
    default:
      return { rows, status: { label: 'Après votre sélection', tone: 'mute' } }
  }
}
