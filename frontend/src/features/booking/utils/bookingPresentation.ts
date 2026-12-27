import {
  CLOSED_BY_DISPUTE_LABEL,
  PAY_RETURNED_DONE_TEXT,
  PAY_RETURNED_UPLOAD_TEXT,
  activeUpload,
  videoLabel,
  isClosedByDispute,
} from '@/components/ugc/ugc'
import {
  currentDispute,
  isDamageReported,
  isNotProvidedReported,
  isNotReceivedReported,
  isReceptionContested,
  isReceptionRecordedByAdmin,
} from '@/components/ugc/ugcDispute'
import { formatBusinessDateTime, formatBusinessDay, formatBusinessShortDateTime } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import {
  BookingStatus,
  CLOSED_WITHOUT_VIDEOS_LABEL,
  isClosedWithoutVideos,
  type Booking,
  type BookingFaceUserable,
  type BookingProducerUserable,
} from '../types'
import { BOOKING_BUSINESS_TIMEZONE, formatBookingDeadline } from './formatBookingDeadline'
import {
  PRESTATION_PERIOD_OVER_TITLE,
  visitClosingFaceText,
  formatPrestationDay,
  formatPrestationPeriod,
  isPrestationPeriodOver,
  prestationVisitPhase,
  visitOpensText,
  visitOverFaceText,
  type PrestationVisitPeriod,
  type PrestationVisitPhase,
} from '@/components/ugc/prestationPeriod'
import { expiredPriceReviewReason, isExpiredPriceReview, PRICE_REVIEW_LABEL } from '@/components/ugc/priceReview'
import { ofName } from '@/components/ugc/ugcDisputeText'

/**
 * Présentation de la page booking selon le statut ET le rôle de celui qui regarde
 * (lot C6) : titre, pastille, étapes et bloc « Et ensuite ? ». Fonctions pures :
 * toute la copie vit ici, la page ne fait que l'afficher.
 */

export type BookingRole = 'producer' | 'face'
export type PillTone = 'info' | 'warn' | 'ok' | 'mute' | 'danger'

export interface BookingPill {
  tone: PillTone
  label: string
}

/** Action annoncée par le titre quand son bouton vit dans une carte de la page. */
export type AnnouncedAction = 'receipt' | 'upload' | 'review' | 'photos'

export interface BookingNext {
  headline: string
  text: string
  /** Qui doit agir (ou ce qui vient ensuite). */
  who: string
  /** Échéance ISO à décompter dans la puce, si le backend en fournit une. */
  deadlineAt: string | null
  /** Fin de la puce : « 1 j 23 h pour contester » au lieu de « Reste 1 j 23 h ». */
  countdownSuffix?: string
  /** Titre court pour la barre du téléphone, quand `headline` y serait coupé. */
  shortHeadline?: string
  /** Le titre demande cette action : la barre du téléphone doit y mener, pas ouvrir le chat. */
  announces?: AnnouncedAction
}

export interface BookingSteps {
  labels: string[]
  /** Index de l'étape courante (0 = Demande). */
  current: number
  /** Le parcours s'est arrêté ici (refus, expiration, annulation, absence). */
  halted: boolean
}

export interface BookingView {
  title: string
  pill: BookingPill
  next: BookingNext
  steps: BookingSteps
}

const CASH_STEPS = ['Demande', 'Acceptation', 'Paiement', 'Tournage', 'Terminé']

const YOU_ACT = "À vous d'agir"
const FACE_ACTS = 'La Face doit agir'
const PRODUCER_ACTS = 'Le Producteur doit agir'

const DEAD_STATUSES: string[] = [
  BookingStatus.REFUSED,
  BookingStatus.EXPIRED,
  BookingStatus.CANCELLED_BY_PRODUCER,
  BookingStatus.CANCELLED_BY_FACE,
  BookingStatus.NO_SHOW,
]

/** « jeu. 23 oct. » dans le fuseau métier. */
export function formatShortDate(iso: string): string {
  return new Intl.DateTimeFormat('fr-FR', {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    timeZone: BOOKING_BUSINESS_TIMEZONE,
  }).format(new Date(iso))
}

/** « 1 j 2 h », « 3 h 40 », « 42 min » ; null une fois l'échéance passée. */
function formatDuration(deadlineIso: string, now: number): string | null {
  const ms = new Date(deadlineIso).getTime() - now
  if (!Number.isFinite(ms) || ms <= 0) return null

  const totalMinutes = Math.floor(ms / 60000)
  const days = Math.floor(totalMinutes / 1440)
  const hours = Math.floor((totalMinutes % 1440) / 60)
  const minutes = totalMinutes % 60

  if (days >= 1) return `${days} j ${hours} h`
  if (hours >= 1) return `${hours} h ${String(minutes).padStart(2, '0')}`
  return `${Math.max(minutes, 1)} min`
}

/** « Reste 1 j 2 h », « Reste 3 h 40 », « Reste 42 min » ; null une fois l'échéance passée. */
export function formatRemaining(deadlineIso: string, now: number): string | null {
  const duration = formatDuration(deadlineIso, now)
  return duration === null ? null : `Reste ${duration}`
}

/** Texte de la puce « Et ensuite ? » ; null sans échéance ou une fois passée. */
export function nextCountdownLabel(next: BookingNext, now: number): string | null {
  if (!next.deadlineAt) return null
  if (!next.countdownSuffix) return formatRemaining(next.deadlineAt, now)
  const duration = formatDuration(next.deadlineAt, now)
  return duration === null ? null : `${duration} ${next.countdownSuffix}`
}

function cap(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1)
}

/** Le compte de l'autre partie est supprimé. */
export function isOtherDeleted(booking: Booking, role: BookingRole): boolean {
  return (role === 'producer' ? booking.face : booking.producer)?.is_deleted === true
}

/** Prénom de la Face ou nom du Producteur, pour l'autre partie ; null si l'API ne le donne pas ou si son compte est supprimé. */
export function otherKnownName(booking: Booking, role: BookingRole): string | null {
  if (isOtherDeleted(booking, role)) return null
  const name = role === 'producer'
    ? (booking.face?.userable as BookingFaceUserable | undefined)?.prenom
    : (booking.producer?.userable as BookingProducerUserable | undefined)?.display_name
  return name?.trim() || null
}

export function faceFirstName(booking: Booking): string {
  return otherKnownName(booking, 'producer') ?? 'cette Face'
}

export function faceFullName(booking: Booking): string {
  const userable = booking.face?.userable as BookingFaceUserable | undefined
  const full = `${userable?.prenom ?? ''} ${userable?.nom ?? ''}`.trim()
  return full || userable?.username || 'Face'
}

export function producerName(booking: Booking): string {
  return otherKnownName(booking, 'face') ?? 'ce Producteur'
}

/** Nom court de « l'autre partie » tel qu'il apparaît dans les titres. */
export function otherShortName(booking: Booking, role: BookingRole): string {
  return role === 'producer' ? faceFirstName(booking) : producerName(booking)
}

function isUgc(booking: Booking): boolean {
  return booking.type_contenu === 'UGC'
}

/** Booking UGC avec rémunération : le Producteur règle le total, pas la seule commission. */
export function hasUgcPay(booking: Booking): boolean {
  return isUgc(booking) && booking.type_compensation === 'hybrid' && (booking.montant_remuneration ?? 0) > 0
}

/** Ce que le Producteur règle avant que la Face puisse accepter une demande UGC. */
export function ugcDue(booking: Booking) {
  return hasUgcPay(booking)
    ? {
        step: 'Paiement',
        the: 'le paiement',
        toSettle: 'Paiement à régler',
        waiting: 'En attente du paiement',
        settled: 'le paiement est réglé',
        done: 'Paiement réglé',
        credited: 'le paiement est crédité sur votre portefeuille WeAct',
        payCta: 'Payer',
      }
    : {
        step: 'Commission',
        the: 'la commission',
        toSettle: 'Commission à régler',
        waiting: 'En attente de la commission',
        settled: 'la commission est réglée',
        done: 'Commission réglée',
        credited: 'la commission est créditée sur votre portefeuille WeAct',
        payCta: 'Payer la commission',
      }
}

/** Booking prestation (#319) : la Face passe chez le Producteur ou le reçoit, rien n'est expédié. */
function isPrestationDeal(booking: Booking): boolean {
  return booking.ugc_nature === 'prestation'
}

/** Booking prestation accepté, la Face n'est pas encore passée (#319) : rien n'est expédié. */
function isAwaitingVisit(booking: Booking): boolean {
  return booking.shipment?.tunnel_status === 'awaiting_visit'
}

/** Période et clôture d'un booking prestation, pour la page et la carte de suivi. */
export function visitPeriod(booking: Booking): PrestationVisitPeriod {
  return { startsOn: booking.validity_starts_on, endsOn: booking.validity_ends_on, closesAt: booking.no_show_closes_at }
}

/** Où en est le passage attendu ; null quand aucun passage n'est attendu. */
export function visitPhase(booking: Booking, now: number): PrestationVisitPhase | null {
  return isAwaitingVisit(booking) ? prestationVisitPhase(visitPeriod(booking), new Date(now)) : null
}

/** La Face peut signaler une prestation non assurée : droit donné par l'API. */
const canReportNotProvided = (booking: Booking): boolean => booking.ugc_dispute?.not_provided?.allowed === true

/** Prestation dont la période de validité est finie : le serveur refuse l'acceptation. */
export function isPrestationOver(booking: Booking, now: number): boolean {
  return isPrestationDeal(booking) && isPrestationPeriodOver(booking.validity_ends_on, new Date(now))
}

/** « (du 22 décembre au 20 janvier) », ou rien sans période lisible. */
function validityPeriodSuffix(booking: Booking): string {
  if (!booking.validity_starts_on || !booking.validity_ends_on) return ''
  const period = formatPrestationPeriod(booking.validity_starts_on, booking.validity_ends_on)
  return period ? ` (${period.charAt(0).toLowerCase()}${period.slice(1)})` : ''
}

function stepsFor(booking: Booking): BookingSteps {
  const ugc = isUgc(booking)
  const labels = ugc ? ['Demande', ugcDue(booking).step, 'Acceptation', 'Livraison', 'Terminé'] : CASH_STEPS
  const status = booking.status

  if (DEAD_STATUSES.includes(status)) {
    const accepted = booking.accepted_at !== null
    let current = 1
    if (status === BookingStatus.NO_SHOW) {
      current = 3
    } else if (status === BookingStatus.EXPIRED) {
      current = !ugc && accepted ? 2 : 1
    } else if (status === BookingStatus.CANCELLED_BY_PRODUCER || status === BookingStatus.CANCELLED_BY_FACE) {
      current = ugc ? (accepted ? 3 : 1) : booking.was_paid ? 3 : accepted ? 2 : 1
    }
    return { labels, current, halted: true }
  }

  let current: number
  switch (status) {
    case BookingStatus.PENDING:
      current = 1
      break
    case BookingStatus.COMMISSION_PAID:
      current = 2
      break
    case BookingStatus.ACCEPTED:
      current = ugc ? 3 : 2
      break
    case BookingStatus.COMPLETED:
      // Au-delà de la dernière étape : toutes sont cochées.
      current = labels.length
      break
    default:
      // paid, in_progress, confirmed_by_face, confirmed_by_producer
      current = 3
  }

  return { labels, current, halted: false }
}

const hasOpenContest = (booking: Booking): boolean => isReceptionContested(currentDispute(booking.ugc_dispute))
const hasOpenReport = (booking: Booking): boolean => isNotReceivedReported(currentDispute(booking.ugc_dispute))
/** Produit abîmé signalé (#314) : délais arrêtés jusqu'à la décision. */
const hasOpenDamage = (booking: Booking): boolean => isDamageReported(currentDispute(booking.ugc_dispute))

/** Prestation non assurée signalée (#321) : le passage ne se confirme plus jusqu'à la décision. */
const hasOpenNotProvided = (booking: Booking): boolean => isNotProvidedReported(currentDispute(booking.ugc_dispute))

/** Titre d'un deal UGC expédié, selon l'état du tunnel ; un état inconnu garde celui de l'expédition. */
function ugcDeliveryTitle(booking: Booking, role: BookingRole, now: number): string {
  const other = otherShortName(booking, role)
  const producer = role === 'producer'
  if (hasOpenContest(booking)) return 'Réception contestée'
  if (hasOpenReport(booking)) return 'Produit non reçu signalé'
  if (hasOpenDamage(booking)) return 'Produit abîmé signalé'
  if (hasOpenNotProvided(booking)) return 'Prestation non assurée signalée'

  switch (booking.shipment?.tunnel_status) {
    case 'awaiting_visit': {
      const phase = visitPhase(booking, now)
      if (phase === 'over' || phase === 'closing') return 'Période de validité terminée\u00A0: passage non confirmé'
      return producer ? `${cap(other)} a accepté\u00A0: en attente de son passage` : 'Booking accepté\u00A0: en attente de votre passage'
    }
    case 'received':
      // Prestation (#320) : la confirmation de passage remplace la réception.
      if (isPrestationDeal(booking)) return producer ? `${cap(other)} a confirmé son passage` : 'Passage confirmé'
      // La Face n'a rien confirmé : c'est une décision sur un produit non reçu.
      if (isReceptionRecordedByAdmin(booking.ugc_dispute)) return 'Réception enregistrée par un administrateur'
      return producer ? `${cap(other)} a confirmé la réception` : 'Réception confirmée'
    case 'unboxing_in_review':
      return producer
        ? `${cap(other)} a envoyé sa vidéo ${videoLabel('unboxing', isPrestationDeal(booking))}`
        : `Vidéo ${videoLabel('unboxing', isPrestationDeal(booking))} envoyée`
    case 'avis_pending':
      return `Vidéo ${videoLabel('unboxing', isPrestationDeal(booking))} validée`
    case 'avis_in_review':
      return producer ? `${cap(other)} a envoyé sa vidéo Avis` : 'Vidéo Avis envoyée'
    case 'suspended':
      return 'Deal suspendu'
    default:
      return producer ? `Produit en route vers ${other}` : 'Booking accepté\u00A0: produit expédié'
  }
}

/** « Et ensuite ? » d'un deal UGC en litige ou dont la réception est faite. Null avant : le colis est en route. */
function ugcDeliveryNext(booking: Booking, role: BookingRole): BookingNext | null {
  const other = otherShortName(booking, role)
  const tunnel = booking.shipment?.tunnel_status
  const upload = activeUpload(booking.shipment, booking.deliverables)
  const prestation = isPrestationDeal(booking)
  const video = upload ? videoLabel(upload.kind, prestation) : null
  const inReview = tunnel === 'unboxing_in_review'
    ? videoLabel('unboxing', prestation)
    : tunnel === 'avis_in_review' ? 'Avis' : null

  if (hasOpenReport(booking) || hasOpenDamage(booking) || hasOpenNotProvided(booking)) {
    return { headline: 'Décision en attente', text: '', who: "C'est à l'administrateur d'agir", deadlineAt: null }
  }

  if (role === 'face') {
    if (hasOpenContest(booking)) {
      return upload
        ? {
            headline: 'Envoyez votre vidéo',
            text: '',
            who: `Avant le ${formatBusinessShortDateTime(upload.deadlineAt)}`,
            deadlineAt: null,
            announces: 'upload',
          }
        : { headline: 'Décision en attente', text: '', who: "C'est à l'administrateur d'agir", deadlineAt: null }
    }
    if (upload) {
      return {
        headline: `Envoyez votre vidéo ${video}`,
        text: booking.face_pay_returned === true
          ? `Choisissez-la dans la carte de suivi. ${PAY_RETURNED_UPLOAD_TEXT}`
          : 'Choisissez-la dans la carte de suivi. Passé la date limite, votre compte est suspendu.',
        who: YOU_ACT,
        deadlineAt: upload.deadlineAt,
        announces: 'upload',
      }
    }
    if (inReview) {
      return {
        headline: `Le Producteur regarde votre vidéo ${inReview}`,
        text: 'Vous serez prévenu de sa réponse par notification et par e-mail.',
        who: PRODUCER_ACTS,
        deadlineAt: null,
      }
    }
  } else {
    if (hasOpenContest(booking)) {
      return { headline: 'Décision en attente', text: '', who: "C'est à l'administrateur d'agir", deadlineAt: null }
    }
    const coming = upload
      ? `${cap(other)} prépare sa vidéo ${video}, attendue avant le ${formatBusinessDateTime(upload.deadlineAt, 'long')}.`
      : ''
    const contest = booking.ugc_dispute?.contest
    const contestable = contest?.allowed
      ? { deadlineAt: contest.deadline_at, countdownSuffix: 'pour contester' }
      : { deadlineAt: null }
    if (inReview) {
      return {
        headline: `Validez la vidéo ${inReview}`,
        text: 'Regardez-la dans « Validation des livrables », puis validez-la ou demandez une retouche.',
        who: YOU_ACT,
        ...contestable,
        announces: 'review',
      }
    }
    if (contest?.allowed && tunnel !== 'suspended') {
      return {
        headline: 'Vérifiez les photos de réception',
        shortHeadline: 'Vérifiez les photos',
        text: coming,
        who: "C'est à vous de vérifier",
        ...contestable,
        announces: 'photos',
      }
    }
    if (upload) {
      return {
        headline: `${cap(other)} prépare sa vidéo ${video}`,
        text: `Attendue avant le ${formatBusinessDateTime(upload.deadlineAt, 'long')}. Vous serez prévenu dès son envoi.`,
        who: FACE_ACTS,
        deadlineAt: null,
      }
    }
  }

  if (tunnel === 'suspended') {
    return {
      headline: 'Deal suspendu',
      // Le Producteur ne lit jamais la raison d'une suspension (décision produit du 2026-11-12). Côté
      // Face, l'envoi reste « suspendu » après la levée : seul is_suspended dit l'état du compte.
      text: role === 'face' && booking.ugc_dispute?.is_suspended ? 'Votre compte UGC est suspendu.' : "Aucune vidéo n'est attendue pour le moment.",
      who: '',
      deadlineAt: null,
    }
  }
  return null
}

/** Échéance de paiement atteinte : le serveur refuse le paiement, la demande va expirer. */
function isPaymentLate(booking: Booking, now: number): boolean {
  return (
    booking.status === BookingStatus.ACCEPTED &&
    !isUgc(booking) &&
    !!booking.payment_deadline &&
    new Date(booking.payment_deadline).getTime() <= now
  )
}

function titleFor(booking: Booking, role: BookingRole, now: number): string {
  const other = otherShortName(booking, role)
  const ugc = isUgc(booking)
  const producer = role === 'producer'

  switch (booking.status) {
    case BookingStatus.PENDING:
      if (producer) return ugc ? `Demande à ${other} : ${ugcDue(booking).toSettle.toLowerCase()}` : `Demande envoyée à ${other}`
      return `Nouvelle demande ${ofName(other)}`
    case BookingStatus.COMMISSION_PAID:
      return producer ? `${ugcDue(booking).done}\u00A0: en attente ${ofName(other)}` : `Nouvelle demande ${ofName(other)}`
    case BookingStatus.ACCEPTED:
      if (ugc) {
        if (booking.shipment) return ugcDeliveryTitle(booking, role, now)
        return producer ? `${cap(other)} a accepté\u00A0: expédiez le produit` : "Booking accepté\u00A0: en attente de l'expédition"
      }
      if (isPaymentLate(booking, now)) {
        return `${producer ? `${cap(other)} a accepté` : 'Booking accepté'}\u00A0: délai de paiement dépassé`
      }
      if (producer) {
        const until = booking.payment_deadline
          ? new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit', timeZone: BOOKING_BUSINESS_TIMEZONE })
              .format(new Date(booking.payment_deadline))
          : null
        return until ? `${cap(other)} a accepté : payez avant ${until}` : `${cap(other)} a accepté : payez pour confirmer`
      }
      return 'Booking accepté : en attente du paiement'
    case BookingStatus.PAID:
    case BookingStatus.IN_PROGRESS:
    case BookingStatus.CONFIRMED_BY_FACE:
    case BookingStatus.CONFIRMED_BY_PRODUCER:
      return `Booking confirmé avec ${other}`
    case BookingStatus.COMPLETED:
      return `Booking terminé avec ${other}`
    case BookingStatus.REFUSED:
      return producer ? `${cap(other)} a refusé la demande` : 'Demande refusée'
    case BookingStatus.EXPIRED:
      if (ugc) return 'Demande expirée'
      if (booking.accepted_at !== null) {
        return producer ? 'Demande expirée : paiement non effectué' : 'Demande expirée : paiement non reçu'
      }
      return producer ? `Demande expirée sans réponse ${ofName(other)}` : 'Demande expirée sans réponse'
    case BookingStatus.CANCELLED_BY_PRODUCER:
      return producer ? 'Booking annulé' : `Booking annulé par ${other}`
    case BookingStatus.CANCELLED_BY_FACE:
      return producer ? `${cap(other)} a annulé le booking` : 'Vous avez annulé le booking'
    case BookingStatus.NO_SHOW:
      return producer ? `Absence ${ofName(other)} signalée` : 'Votre absence a été signalée'
    default:
      return 'Booking'
  }
}

/** Booking UGC accepté : mêmes mots sur la pastille de la page et dans la liste. */
function ugcAcceptedLabel(booking: Booking): string {
  return isAwaitingVisit(booking) ? 'En attente de passage' : 'Livraison en cours'
}

function pillFor(booking: Booking, role: BookingRole, now: number): BookingPill {
  const producer = role === 'producer'
  const ugc = isUgc(booking)

  switch (booking.status) {
    case BookingStatus.PENDING:
      if (producer) return { tone: 'warn', label: ugc ? ugcDue(booking).toSettle : 'En attente de réponse' }
      return { tone: 'warn', label: 'Réponse attendue' }
    case BookingStatus.COMMISSION_PAID:
      return producer ? { tone: 'info', label: ugcDue(booking).done } : { tone: 'warn', label: 'Réponse attendue' }
    case BookingStatus.ACCEPTED:
      if (ugc) return { tone: 'info', label: ugcAcceptedLabel(booking) }
      if (isPaymentLate(booking, now)) return { tone: 'mute', label: 'Délai dépassé' }
      return producer ? { tone: 'warn', label: 'À payer' } : { tone: 'warn', label: 'Paiement attendu' }
    case BookingStatus.PAID:
    case BookingStatus.IN_PROGRESS:
      return { tone: 'ok', label: 'Paiement sécurisé' }
    case BookingStatus.CONFIRMED_BY_FACE:
      return producer ? { tone: 'warn', label: 'Confirmation attendue' } : { tone: 'ok', label: 'Confirmé par vous' }
    case BookingStatus.CONFIRMED_BY_PRODUCER:
      return producer ? { tone: 'ok', label: 'Confirmé par vous' } : { tone: 'warn', label: 'Confirmation attendue' }
    case BookingStatus.COMPLETED:
      return { tone: 'ok', label: 'Terminé' }
    case BookingStatus.REFUSED:
      return { tone: 'danger', label: 'Refusée' }
    case BookingStatus.EXPIRED:
      return { tone: 'mute', label: 'Expirée' }
    case BookingStatus.CANCELLED_BY_PRODUCER:
    case BookingStatus.CANCELLED_BY_FACE:
      return { tone: 'danger', label: 'Annulée' }
    case BookingStatus.NO_SHOW:
      return { tone: 'danger', label: 'Absence signalée' }
    default:
      return { tone: 'mute', label: booking.status_label }
  }
}

/** Période finie sans passage confirmé : ce que chacun peut encore attendre avant la clôture du booking. */
function visitOverNext(booking: Booking, role: BookingRole, phase: 'over' | 'closing'): BookingNext {
  const other = otherShortName(booking, role)
  const closesAt = booking.no_show_closes_at ?? null
  const isClosing = phase === 'closing'
  const deadlineAt = isClosing ? null : closesAt

  if (role === 'producer') {
    const closing = closesAt && !isClosing ? `sera clos le ${formatBusinessShortDateTime(closesAt)}` : isClosing ? 'va être clos' : 'sera clos'
    return {
      headline: PRESTATION_PERIOD_OVER_TITLE,
      text: `${isClosing ? 'Le' : `Sans signalement ${ofName(other)}, le`} booking ${closing}. L’argent payé pour ce booking vous sera rendu sur votre portefeuille WeAct.`,
      who: 'Clôture automatique',
      deadlineAt,
    }
  }

  const canReport = !isClosing && canReportNotProvided(booking)
  return {
    headline: PRESTATION_PERIOD_OVER_TITLE,
    text: isClosing ? visitClosingFaceText('booking') : visitOverFaceText('booking', other, closesAt, canReport),
    who: canReport ? YOU_ACT : 'Clôture automatique',
    deadlineAt,
  }
}

function nextFor(booking: Booking, role: BookingRole, now: number): BookingNext {
  const other = otherShortName(booking, role)
  const producer = role === 'producer'
  const ugc = isUgc(booking)
  const none = (headline: string, text: string, who: string): BookingNext => ({ headline, text, who, deadlineAt: null })

  if (!producer && booking.status === BookingStatus.COMMISSION_PAID && isPrestationOver(booking, now)) {
    return none('La période de validité est terminée', 'Ce booking ne peut plus être accepté.', 'Vous pouvez refuser la demande')
  }

  switch (booking.status) {
    case BookingStatus.PENDING: {
      if (ugc) {
        const deadlineAt = booking.ugc_commission_payment_deadline ?? null
        const due = ugcDue(booking)
        if (producer) {
          return {
            headline: `Réglez ${due.the} pour lancer la demande`,
            shortHeadline: `Réglez ${due.the}`,
            text: `La Face pourra accepter dès que ${due.settled}. Sans règlement avant l'échéance, la demande expire.`,
            who: YOU_ACT,
            deadlineAt,
          }
        }
        return {
          headline: `Le Producteur doit d'abord régler ${due.the}`,
          text: `Vous pourrez accepter dès que ${due.settled}. Vous recevrez une notification dès que la demande est prête.`,
          who: PRODUCER_ACTS,
          deadlineAt,
        }
      }
      const deadlineAt = booking.face_response_deadline ?? null
      const label = deadlineAt ? formatBookingDeadline(deadlineAt) : null
      if (producer) {
        return {
          headline: label ? `${cap(other)} a jusqu'au ${label} pour répondre` : `En attente de la réponse ${ofName(other)}`,
          text: "Si la Face accepte, vous aurez 24 h pour payer, au plus tard à 08 h le jour du tournage. La messagerie s'ouvre après le paiement.",
          who: FACE_ACTS,
          deadlineAt,
        }
      }
      return {
        headline: label ? `Répondez avant le ${label}` : 'Répondez à cette demande',
        text: "Après votre acceptation, le Producteur a 24 h pour payer, au plus tard à 08 h le jour du tournage. L'argent est bloqué en séquestre jusqu'au tournage.",
        who: YOU_ACT,
        deadlineAt,
      }
    }

    case BookingStatus.COMMISSION_PAID:
      if (producer) {
        return none(
          `${ugcDue(booking).done}\u00A0: la Face doit répondre`,
          `Vous recevrez une notification dès sa décision. Si la Face refuse, ${ugcDue(booking).credited}.`,
          FACE_ACTS,
        )
      }
      return none(
        'Répondez à cette demande',
        'Si vous acceptez, vous vous engagez sur les délais de livraison et de dépôt des vidéos.',
        YOU_ACT,
      )

    case BookingStatus.ACCEPTED: {
      if (ugc) {
        const delivery = ugcDeliveryNext(booking, role)
        if (delivery) return delivery
        const phase = visitPhase(booking, now)
        if (phase === 'over' || phase === 'closing') return visitOverNext(booking, role, phase)
        if (phase !== null) {
          const period = validityPeriodSuffix(booking)
          return producer
            ? none(`Fixez le passage ${ofName(other)}`, `Convenez du créneau dans la conversation, pendant la période de validité${period}.`, YOU_ACT)
            : phase === 'before' && booking.validity_starts_on
              ? none('Fixez votre passage', `Convenez du créneau avec ${other} dans la conversation. ${visitOpensText(booking.validity_starts_on)}`, YOU_ACT)
              : none('Fixez votre passage', `Convenez du créneau avec ${other} dans la conversation, pendant la période de validité${period}.`, YOU_ACT)
        }
        if (producer) {
          return booking.shipment
            ? none(`Le colis est en route vers ${other}`, 'La Face confirmera la réception avec des photos, puis déposera ses vidéos.', FACE_ACTS)
            : none(
                "Expédiez le produit",
                'Renseignez le transporteur et le numéro de suivi : la Face pourra ainsi suivre son colis.',
                YOU_ACT,
              )
        }
        return booking.shipment
          ? {
              headline: 'Confirmez la réception du produit',
              shortHeadline: 'Confirmez la réception',
              text: `${booking.shipment.shipped_at ? `Le colis est parti le ${formatBusinessDay(booking.shipment.shipped_at)}.` : ''}${
                booking.ugc_dispute?.report?.allowed ? " S'il n'est pas arrivé, signalez-le." : ''
              }`,
              who: "C'est à vous d'agir",
              deadlineAt: null,
              announces: 'receipt',
            }
          : none('Le Producteur prépare l\'envoi', 'Vous recevrez une notification dès l\'expédition du produit.', PRODUCER_ACTS)
      }
      const deadlineAt = booking.payment_deadline ?? null
      if (isPaymentLate(booking, now)) {
        return none('Délai de paiement dépassé', "Le paiement n'est plus possible : la demande va expirer.", 'La demande va expirer')
      }
      if (producer) {
        return {
          headline: 'Payez pour confirmer le booking',
          shortHeadline: 'Payez pour confirmer',
          text: `Sans paiement avant l'échéance, la demande expire et ${other} redevient disponible sur ces dates. La messagerie s'ouvre dès le paiement.`,
          who: YOU_ACT,
          deadlineAt,
        }
      }
      return {
        headline: deadlineAt ? `Le Producteur doit payer avant le ${formatBookingDeadline(deadlineAt)}` : 'Le Producteur doit payer',
        shortHeadline: 'Le Producteur doit payer',
        text: "Vous serez notifié dès le paiement. La messagerie s'ouvrira à ce moment-là.",
        who: PRODUCER_ACTS,
        deadlineAt,
      }
    }

    case BookingStatus.PAID:
    case BookingStatus.IN_PROGRESS: {
      const deadlineAt = booking.auto_completion_at ?? null
      const auto = deadlineAt ? ` Sans action de votre part, la clôture est automatique le ${formatShortDate(deadlineAt)}.` : ''
      // Tournage commencé (jour J ou passé) : on ne promet plus un « rendez-vous », on demande la
      // confirmation, sauf « en cours » : la page n'y propose pas encore de confirmer.
      const shootStarted = booking.date_debut ? new Date(booking.date_debut).getTime() <= now : false
      const toConfirm = shootStarted && booking.status === BookingStatus.PAID
      const headline = !booking.date_debut
        ? 'Booking confirmé'
        : toConfirm
          ? `Tournage du ${formatShortDate(booking.date_debut)}\u00a0: confirmez qu'il a eu lieu`
          : `${shootStarted ? 'Tournage du' : 'Rendez-vous'} ${formatShortDate(booking.date_debut)}`
      const shortHeadline = toConfirm ? 'Confirmez le tournage' : undefined
      const who = toConfirm ? YOU_ACT : 'Prochaine étape : le tournage'
      if (producer) {
        return {
          headline,
          shortHeadline,
          text: toConfirm
            ? `Confirmez la réalisation : le paiement est alors versé à ${other}. En cas d'absence, signalez-la.${auto}`
            : `Après le tournage, confirmez qu'il a eu lieu : le paiement est alors versé à ${other}.${auto}`,
          who,
          deadlineAt,
        }
      }
      return {
        headline,
        shortHeadline,
        text: toConfirm
          ? `Confirmez la réalisation pour recevoir ${formatMoney(booking.montant_face_recoit)} sur votre portefeuille.${auto}`
          : `${formatMoney(booking.montant_face_recoit)} sont bloqués en séquestre pour vous. Après le tournage, ils sont versés sur votre portefeuille.${auto}`,
        who,
        deadlineAt,
      }
    }

    case BookingStatus.CONFIRMED_BY_FACE: {
      const deadlineAt = booking.auto_completion_at ?? null
      if (producer) {
        return {
          headline: 'La Face a confirmé le tournage',
          text: 'Confirmez à votre tour pour verser le paiement, ou signalez une absence.',
          who: YOU_ACT,
          deadlineAt,
        }
      }
      return {
        headline: 'Vous avez confirmé le tournage',
        text: 'En attente de la confirmation du Producteur. Sans action de sa part, la clôture est automatique.',
        who: PRODUCER_ACTS,
        deadlineAt,
      }
    }

    case BookingStatus.CONFIRMED_BY_PRODUCER:
      if (producer) {
        return none(
          'Vous avez confirmé le tournage',
          'En attente de la confirmation de la Face. Le paiement lui est versé dès sa confirmation.',
          FACE_ACTS,
        )
      }
      return none('Le Producteur a confirmé le tournage', 'Confirmez à votre tour pour recevoir votre paiement.', YOU_ACT)

    case BookingStatus.COMPLETED:
      if (ugc) {
        const doneText = !producer && booking.face_pay_returned === true
          ? PAY_RETURNED_DONE_TEXT
          : 'Les vidéos ont été validées. Merci pour cette collaboration.'
        return none('Deal terminé', doneText, booking.can_rate ? 'Facultatif' : 'Terminé')
      }
      if (producer) {
        return none(
          "Merci, c'est terminé",
          `Le paiement a été versé à ${other}. Votre avis l'aide à décrocher d'autres bookings.`,
          booking.can_rate ? 'Facultatif' : 'Terminé',
        )
      }
      return none(
        `${formatMoney(booking.montant_face_recoit)} versés sur votre portefeuille`,
        'Vous pouvez les retirer depuis votre portefeuille. Votre avis aide le Producteur à être reconnu.',
        booking.can_rate ? 'Facultatif' : 'Terminé',
      )

    case BookingStatus.REFUSED:
      return producer
        ? none(
            `${cap(other)} a refusé la demande`,
            ugc ? `Si vous l'aviez réglé${hasUgcPay(booking) ? '' : 'e'}, ${ugcDue(booking).credited}. Vous pouvez contacter d'autres Faces.` : "Aucun paiement n'a été prélevé. Vous pouvez contacter d'autres Faces.",
            'Demande close',
          )
        : none('Vous avez refusé cette demande', 'Rien d\'autre à faire.', 'Demande close')

    case BookingStatus.EXPIRED: {
      // Demande retenue par l'admin (#316) puis close : la Face ne l'a jamais vue.
      if (producer && isExpiredPriceReview(booking)) {
        return none(
          'La demande a expiré',
          `${expiredPriceReviewReason(booking.price_review_status, 'demande')} Aucun montant n'a été engagé. Vous pouvez envoyer une nouvelle demande.`,
          'Demande close',
        )
      }
      let reason: string
      if (ugc) reason = "La demande n'a pas abouti dans les délais."
      else if (booking.accepted_at !== null) reason = producer ? "Le paiement n'a pas été effectué à temps." : "Le Producteur n'a pas payé à temps."
      else reason = producer ? `${cap(other)} n'a pas répondu à temps.` : "Vous n'avez pas répondu à temps."
      return none('La demande a expiré', `${reason} Aucun montant n'a été engagé.`, 'Demande close')
    }

    case BookingStatus.CANCELLED_BY_PRODUCER:
      return none(
        producer ? 'Vous avez annulé ce booking' : 'Le Producteur a annulé ce booking',
        'Le motif et le règlement éventuel figurent ci-dessous.',
        'Booking clos',
      )

    case BookingStatus.CANCELLED_BY_FACE:
      return none(
        producer ? `${cap(other)} a annulé ce booking` : 'Vous avez annulé ce booking',
        'Le motif et le règlement éventuel figurent ci-dessous.',
        'Booking clos',
      )

    case BookingStatus.NO_SHOW:
      return none(
        producer ? `Vous avez signalé l'absence ${ofName(other)}` : 'Votre absence a été signalée',
        'Le règlement suit la procédure indiquée ci-dessous.',
        'Règlement en cours',
      )

    default:
      return none('Booking', '', '')
  }
}

/**
 * Demande UGC sans preuve de prix retenue par l'admin (#316), vue par le Producteur : en attente
 * de vérification ou refusée. La Face ne la voit pas ; rien ne change pour elle.
 */
function heldPriceReview(booking: Booking, role: BookingRole): 'pending' | 'refused' | null {
  if (role !== 'producer' || booking.status !== BookingStatus.PENDING) return null
  const status = booking.price_review_status
  return status === 'pending' || status === 'refused' ? status : null
}

export function buildBookingView(booking: Booking, role: BookingRole, now: number = Date.now()): BookingView {
  // Le statut du booking dit « annulé par… » : aucune des deux parties n'a annulé.
  if (isClosedByDispute(booking.shipment)) {
    return {
      title: 'Booking clos par litige',
      pill: { tone: 'mute', label: CLOSED_BY_DISPUTE_LABEL },
      next: {
        headline: 'Booking clos par litige',
        text: 'Un administrateur a tranché le litige. Vous n’avez plus rien à faire sur ce booking.',
        who: 'Booking clos',
        deadlineAt: null,
      },
      steps: stepsFor(booking),
    }
  }

  // Face partie sans livrer ses vidéos : le statut dit « annulé par la Face », personne n'a annulé.
  if (isClosedWithoutVideos(booking)) {
    return {
      title: 'Booking clos\u00A0: vidéos non livrées',
      pill: { tone: 'mute', label: 'Clos' },
      next: {
        headline: 'Booking clos',
        text: role === 'producer'
          ? 'Les vidéos n’ont pas été livrées. L’argent payé pour ce booking vous a été rendu sur votre portefeuille WeAct.'
          : 'Les vidéos n’ont pas été livrées à temps. Vous n’avez plus rien à faire sur ce booking.',
        who: 'Booking clos',
        deadlineAt: null,
      },
      steps: stepsFor(booking),
    }
  }

  const review = heldPriceReview(booking, role)
  if (review !== null) {
    const other = otherShortName(booking, role)
    return {
      title: review === 'pending' ? `Demande à ${other} : à vérifier par l’admin` : `Demande à ${other} : refusée par l’admin`,
      pill: { tone: review === 'pending' ? 'warn' : 'danger', label: PRICE_REVIEW_LABEL[review] },
      next: review === 'pending'
        ? {
            headline: 'Un administrateur vérifie votre demande',
            text: `Vous serez prévenu par e-mail dès qu’il a tranché. Ensuite seulement, vous réglez ${ugcDue(booking).the}.`,
            who: 'Vérification en cours',
            deadlineAt: null,
          }
        : {
            headline: 'Corrigez votre demande',
            text: 'Avec une preuve de prix, la demande renvoyée part sans attendre. Sans preuve, un administrateur la vérifie de nouveau.',
            who: YOU_ACT,
            deadlineAt: booking.price_review_expires_at ?? null,
          },
      steps: stepsFor(booking),
    }
  }

  return {
    title: titleFor(booking, role, now),
    pill: pillFor(booking, role, now),
    next: nextFor(booking, role, now),
    steps: stepsFor(booking),
  }
}

/** Passage attendu : le jour où il s'ouvre, ou la période finie. */
function visitSubtitle(booking: Booking, now: number): string {
  const phase = visitPhase(booking, now)
  if (phase === 'before' && booking.validity_starts_on) {
    return `Passage possible à partir du ${formatPrestationDay(booking.validity_starts_on)}`
  }
  return phase === 'over' || phase === 'closing' ? 'Période de validité terminée' : 'En attente de passage'
}

/** Sous-titre court d'une ligne de la liste des bookings (carte). */
export function bookingListSubtitle(booking: Booking, role: BookingRole, now: number = Date.now()): string {
  if (isClosedByDispute(booking.shipment) || isClosedWithoutVideos(booking)) return 'Booking clos'
  const review = heldPriceReview(booking, role)
  if (review !== null) return review === 'pending' ? 'Vérification de la valeur en cours' : 'À corriger et renvoyer'
  const producer = role === 'producer'
  const ugc = isUgc(booking)

  switch (booking.status) {
    case BookingStatus.PENDING:
      if (ugc) return producer ? ugcDue(booking).toSettle : ugcDue(booking).waiting
      return producer ? 'En attente de sa réponse' : 'À vous de répondre'
    case BookingStatus.COMMISSION_PAID:
      return producer ? 'En attente de sa réponse' : 'À vous de répondre'
    case BookingStatus.ACCEPTED:
      if (ugc && isAwaitingVisit(booking)) return visitSubtitle(booking, now)
      if (ugc && isPrestationDeal(booking) && booking.shipment) return 'Passage confirmé'
      if (ugc) return booking.shipment ? 'Produit expédié' : "En attente de l'expédition"
      if (isPaymentLate(booking, now)) return 'Délai de paiement dépassé'
      return producer ? 'À payer' : 'En attente du paiement'
    case BookingStatus.PAID:
    case BookingStatus.IN_PROGRESS:
      return 'Confirmé, paiement sécurisé'
    case BookingStatus.CONFIRMED_BY_FACE:
      return producer ? 'À confirmer de votre côté' : 'Vous avez confirmé'
    case BookingStatus.CONFIRMED_BY_PRODUCER:
      return producer ? 'Vous avez confirmé' : 'À confirmer de votre côté'
    case BookingStatus.COMPLETED:
      return 'Terminé'
    case BookingStatus.REFUSED:
      return 'Demande refusée'
    case BookingStatus.EXPIRED:
      return 'Demande expirée'
    case BookingStatus.CANCELLED_BY_PRODUCER:
    case BookingStatus.CANCELLED_BY_FACE:
      return 'Booking annulé'
    case BookingStatus.NO_SHOW:
      return 'Absence signalée'
    default:
      return 'Booking'
  }
}

/**
 * Libellé de statut d'une ligne de la liste, du point de vue de la personne qui lit (lot F4) :
 * « Confirmé par vous », « Refusé par vous »… Un booking est masculin (comme la pastille de la
 * page booking). L'administration garde BookingStatusLabel tel quel.
 */
export function bookingListStatusLabel(booking: Booking, role: BookingRole, now: number = Date.now()): string {
  if (isClosedByDispute(booking.shipment)) return CLOSED_BY_DISPUTE_LABEL
  if (isClosedWithoutVideos(booking)) return CLOSED_WITHOUT_VIDEOS_LABEL
  const review = heldPriceReview(booking, role)
  if (review !== null) return PRICE_REVIEW_LABEL[review]
  const producer = role === 'producer'
  const ugc = isUgc(booking)

  switch (booking.status) {
    case BookingStatus.PENDING:
      if (producer) return ugc ? ugcDue(booking).toSettle : 'En attente de réponse'
      return ugc ? ugcDue(booking).waiting : 'À répondre par vous'
    case BookingStatus.COMMISSION_PAID:
      return producer ? ugcDue(booking).done : 'À répondre par vous'
    case BookingStatus.ACCEPTED:
      if (ugc) return ugcAcceptedLabel(booking)
      if (isPaymentLate(booking, now)) return 'Délai dépassé'
      return producer ? 'À payer' : 'Paiement attendu'
    case BookingStatus.PAID:
      return 'Paiement sécurisé'
    case BookingStatus.IN_PROGRESS:
      return 'En cours'
    case BookingStatus.CONFIRMED_BY_FACE:
      return producer ? 'À confirmer par vous' : 'Confirmé par vous'
    case BookingStatus.CONFIRMED_BY_PRODUCER:
      return producer ? 'Confirmé par vous' : 'À confirmer par vous'
    case BookingStatus.COMPLETED:
      return 'Terminé'
    case BookingStatus.REFUSED:
      // Seule la Face refuse une demande.
      return producer ? 'Refusé par la Face' : 'Refusé par vous'
    case BookingStatus.EXPIRED:
      return 'Expiré'
    case BookingStatus.CANCELLED_BY_PRODUCER:
      return producer ? 'Annulé par vous' : 'Annulé par le Producteur'
    case BookingStatus.CANCELLED_BY_FACE:
      return producer ? 'Annulé par la Face' : 'Annulé par vous'
    case BookingStatus.NO_SHOW:
      return 'Absence signalée'
    default:
      return booking.status_label
  }
}

function plural(n: number, word: string): string {
  return `${n} ${word}${n > 1 ? 's' : ''}`
}

/** Montant d'une ligne de la liste + sa légende ; « Produit seul » ou « UGC prestation seule » quand aucun argent ne circule. */
export function bookingListAmount(booking: Booking, role: BookingRole): { text: string; caption: string } {
  const producer = role === 'producer'
  const amount = producer ? booking.montant_total_producteur : booking.montant_face_recoit
  const alone = isPrestationDeal(booking) ? 'UGC prestation seule' : 'Produit seul'
  if (!producer && isUgc(booking) && booking.face_pay_returned === true) {
    return { text: alone, caption: 'argent rendu au Producteur' }
  }
  if (isUgc(booking) && amount <= 0) return { text: alone, caption: 'sans argent' }
  if (producer) return { text: formatMoney(amount), caption: 'vous payez' }
  if (!isUgc(booking)) return { text: formatMoney(amount), caption: 'vous recevez' }
  return { text: formatMoney(amount), caption: isPrestationDeal(booking) ? 'UGC payant' : 'produit + argent' }
}

/** Faits d'un booking UGC (« Produit : coffret Bissap » ou « Prestation : soin visage », « 2 vidéos ») ; vide pour un booking cash. */
export function bookingUgcFacts(booking: Booking): { product: string | null; videos: string | null } {
  if (!isUgc(booking)) return { product: null, videos: null }
  return {
    product: booking.nom_produit ? `${isPrestationDeal(booking) ? 'Prestation' : 'Produit'} : ${booking.nom_produit}` : null,
    videos: booking.nombre_videos ? plural(booking.nombre_videos, 'vidéo') : null,
  }
}

/** « jeu. 23 oct. à 14h00 » dans le fuseau métier (échéances des cartes de la liste). */
export function formatDeadlineLong(iso: string): string {
  const time = new Intl.DateTimeFormat('fr-FR', {
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
    timeZone: BOOKING_BUSINESS_TIMEZONE,
  })
    .format(new Date(iso))
    .replace(':', 'h')
  return `${formatShortDate(iso)} à ${time}`
}

/**
 * Action principale d'une ligne de la liste des bookings (lot D7) : ce que l'utilisateur doit
 * faire MAINTENANT, selon son rôle et le statut — miroir du filtre « À traiter » du backend
 * (Booking::toProcess). Elle MÈNE à la page du booking, où l'action se fait ; aucune mutation
 * depuis la liste. `deadline` : phrase d'échéance complète, quand le backend en fournit une.
 */
export interface BookingListAction {
  label: string
  deadline: string | null
}

export function bookingListAction(booking: Booking, role: BookingRole, now: number = Date.now()): BookingListAction | null {
  if (isClosedByDispute(booking.shipment) || isClosedWithoutVideos(booking)) return null
  // Source unique : le serveur (Booking::toProcess) dit si une action est attendue (fenêtre encore ouverte…).
  if (booking.requires_my_action === false) return null
  // Demande retenue par l'admin (#316) : rien à payer ; une demande refusée se corrige.
  const review = heldPriceReview(booking, role)
  if (review !== null) return review === 'refused' ? { label: 'Corriger et renvoyer', deadline: null } : null
  const producer = role === 'producer'
  const ugc = isUgc(booking)
  const act = (label: string, deadlinePrefix?: string, deadlineIso?: string | null): BookingListAction => ({
    label,
    deadline: deadlinePrefix && deadlineIso ? `${deadlinePrefix} ${formatDeadlineLong(deadlineIso)}` : null,
  })
  const tunnel = booking.shipment?.tunnel_status
  const shootStarted = booking.date_debut ? new Date(booking.date_debut).getTime() <= now : false

  switch (booking.status) {
    case BookingStatus.PENDING:
      if (producer && ugc) {
        const { payCta } = ugcDue(booking)
        return act(payCta, `${payCta} avant le`, booking.ugc_commission_payment_deadline)
      }
      if (!producer && !ugc && booking.can_accept) {
        return act('Répondre', 'Répondre avant le', booking.face_response_deadline)
      }
      return null

    case BookingStatus.COMMISSION_PAID:
      return !producer && booking.can_accept ? act('Répondre') : null

    case BookingStatus.ACCEPTED:
      if (ugc) {
        if (producer) {
          if (!booking.shipment) return act("Confirmer l'expédition")
          return tunnel === 'unboxing_in_review' || tunnel === 'avis_in_review' ? act('Valider la vidéo') : null
        }
        if (tunnel === 'shipped') return act('Confirmer la réception')
        // Prestation (#320) : la Face confirme son passage, pendant la période de validité.
        if (tunnel === 'awaiting_visit') {
          if (hasOpenNotProvided(booking)) return null
          const phase = visitPhase(booking, now)
          if (phase === 'open') return act('Confirmer mon passage')
          // Période finie : il ne reste qu'à signaler une prestation non assurée, jusqu'à la clôture.
          return phase === 'over' && canReportNotProvided(booking)
            ? act('Signaler un problème', 'Signaler avant le', booking.no_show_closes_at)
            : null
        }
        // Délais arrêtés par « produit abîmé » (#314) : aucune vidéo n'est attendue.
        if (booking.shipment?.deadlines_paused) return null
        return tunnel === 'received' || tunnel === 'avis_pending' ? act('Envoyer la vidéo') : null
      }
      return producer && booking.can_pay ? act('Payer', 'Payer avant le', booking.payment_deadline) : null

    case BookingStatus.PAID:
      return shootStarted ? act('Confirmer la fin') : null

    case BookingStatus.CONFIRMED_BY_FACE:
      return producer ? act('Confirmer la fin') : null

    case BookingStatus.CONFIRMED_BY_PRODUCER:
      return producer ? null : act('Confirmer la fin')

    case BookingStatus.NO_SHOW:
    case BookingStatus.CANCELLED_BY_PRODUCER: {
      const due = booking.settlement_due_at
      const open = !!due && new Date(due).getTime() > now && !booking.disputed_at && !booking.dispute_resolved_at
      return !producer && open ? act('Contester', 'Contester avant le', due) : null
    }

    default:
      return null
  }
}

export interface BookingAmountLabels {
  title: string
  total: string
  /** due = reste à payer / à recevoir ; paid = réglé ; planned = montant prévu, jamais réglé. */
  tone: 'due' | 'paid' | 'planned'
}

const PAID_STATUSES: string[] = [
  BookingStatus.PAID,
  BookingStatus.IN_PROGRESS,
  BookingStatus.CONFIRMED_BY_FACE,
  BookingStatus.CONFIRMED_BY_PRODUCER,
  BookingStatus.COMPLETED,
  BookingStatus.NO_SHOW,
]

const CLOSED_STATUSES: string[] = [
  BookingStatus.REFUSED,
  BookingStatus.EXPIRED,
  BookingStatus.CANCELLED_BY_PRODUCER,
  BookingStatus.CANCELLED_BY_FACE,
  BookingStatus.NO_SHOW,
]

/** Booking clos (refus, expiration, annulation, absence) : le parcours est arrêté. */
export function isBookingClosed(booking: Booking): boolean {
  return CLOSED_STATUSES.includes(booking.status)
}

/**
 * Libellés du bloc d'argent d'un booking cash : « À payer » / « Vous recevrez » seulement tant
 * que l'argent est à venir ; payé, terminé ou clos, le texte dit ce qui s'est passé.
 */
export function bookingAmountLabels(booking: Booking, role: BookingRole): BookingAmountLabels {
  const closed = isBookingClosed(booking)

  if (role === 'producer') {
    const paid = PAID_STATUSES.includes(booking.status) || booking.was_paid === true || !!booking.settlement_due_at
    if (paid) return { title: 'Votre paiement', total: 'Total payé', tone: 'paid' }
    if (closed) {
      // Un paiement tenté a pu aboutir après l'annulation puis être recrédité : pas de « Non payé » affirmé.
      return { title: 'Montant prévu', total: booking.fedapay_transaction_id ? 'Total prévu' : 'Non payé', tone: 'planned' }
    }
    return { title: 'À payer', total: 'Total à payer', tone: 'due' }
  }

  const title = 'Votre rémunération'
  const received =
    booking.status === BookingStatus.COMPLETED ||
    (closed && !!booking.dispute_resolved_at && booking.dispute_outcome === 'favor_face')
  if (received) return { title, total: 'Vous avez reçu', tone: 'paid' }
  if (closed) return { title, total: 'Montant prévu', tone: 'planned' }
  return { title, total: 'Vous recevrez', tone: 'due' }
}
