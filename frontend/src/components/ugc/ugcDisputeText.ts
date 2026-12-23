import { formatBusinessDateTime, formatBusinessDay } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import {
  isNotReceivedReported,
  isPrestationDispute,
  UGC_DISPUTE_ALREADY_OPEN,
  UGC_DISPUTE_ALREADY_OPEN_TEXT,
  isReceptionRecordedByAdmin,
  type UgcDispute,
  type UgcDisputeContest,
  type UgcDisputedDeal,
  type UgcDisputeParty,
} from './ugcDispute'
import { isClosedByDispute, type Shipment } from './ugc'

/**
 * Toute la copie du litige UGC côté Face et Producteur. Les composants ne font que l'afficher.
 * Aucun montant ni aucune date n'est calculé ici : ils viennent de l'API.
 */

/** Morceau de phrase ; `strong` est affiché en gras. */
export type TextPart = string | { strong: string }

/** Où en est le deal : il peut finir, se suspendre ou se clore après la décision. */
export type DisputeDealState = 'active' | 'overdue' | 'suspended' | 'ended' | 'closed'

export interface DisputeReader {
  role: UgcDisputeParty
  /** L'autre partie : prénom de la Face, ou nom du Producteur ; null si l'API ne le donne pas. */
  otherName: string | null
  /** Le compte de l'autre partie est supprimé. */
  isOtherDeleted?: boolean
  dealState: DisputeDealState
  /** Nom du deal dans les phrases : « Le booking est clos. », « La place est close. » (mission prestation, #340). */
  dealNoun: 'booking' | 'deal' | 'place'
  /** Vidéo attendue de la Face ; null quand rien n'est à envoyer. */
  uploadDeadlineAt: string | null
  /** Rémunération que la Face attendait ; 0 ou null en produit seul. */
  expectedAmount: number | null
  /** Réception du produit, voir `disputeReception`. */
  reception?: DisputeReception | null
  /** Face seulement : son compte est suspendu, par ce deal ou un autre. */
  isSuspended?: boolean
  /** Délais arrêtés par un signalement « produit abîmé » (#314) : la vidéo attendue et le temps qui l'attend. */
  pausedVideo?: PausedVideo | null
  /** Prestation : période de validité finie, le booking ou la place va être clos faute de passage. */
  isPeriodOver?: boolean
}

export interface PausedVideo {
  /** « Vidéo Unboxing ». */
  label: string
  /** Temps qui restait au signalement, en secondes (API). */
  remainingSeconds: number
}

export interface DisputeReception {
  at: string
  /** Date limite de la vidéo Unboxing ; null dès qu'elle est envoyée. */
  unboxingDeadlineAt: string | null
}

const NBSP = ' '
/** « Le booking est clos. », « La place est close. » */
const isClosedText = (noun: DisputeReader['dealNoun']): string => (noun === 'place' ? 'La place est close.' : `Le ${noun} est clos.`)
const NOTHING_CHANGES = `Le deal était déjà terminé${NBSP}: rien ne change.`

/** `isDealActive` : le statut du booking ou de la candidature permet encore d'avancer. */
export function disputeDealState(shipment: Shipment | null | undefined, isDealActive: boolean): DisputeDealState {
  if (isClosedByDispute(shipment)) return 'closed'
  if (!isDealActive || shipment?.tunnel_status === 'completed') return 'ended'
  // Place prestation : le Producteur lit « Délai dépassé », jamais que la Face est suspendue (#341).
  if (shipment?.tunnel_status === 'overdue') return 'overdue'
  return shipment?.tunnel_status === 'suspended' ? 'suspended' : 'active'
}

/** « d'Aïcha », « de Nala » : élision devant une voyelle (ni h ni y, trop souvent prononcés). */
export function ofName(name: string): string {
  return `${/^[aàâäeéèêëiîïoôöuùûüœæ]/i.test(name) ? "d'" : 'de '}${name}`
}

/** L'autre partie dans une phrase ; sans nom connu, son rôle avec l'article qui convient. */
export function otherParty({ role, otherName }: Pick<DisputeReader, 'role' | 'otherName'>): {
  /** En tête de phrase. */
  subject: string
  inline: string
  to: string
  of: string
} {
  if (otherName) return { subject: otherName, inline: otherName, to: `à ${otherName}`, of: ofName(otherName) }
  return role === 'producer'
    ? { subject: 'La Face', inline: 'la Face', to: 'à la Face', of: 'de la Face' }
    : { subject: 'Le Producteur', inline: 'le Producteur', to: 'au Producteur', of: 'du Producteur' }
}

/** Pourquoi la réception ne peut pas être contestée ; null si l'écran le montre déjà autrement. */
export function contestBlockedText(contest: UgcDisputeContest | null | undefined): string | null {
  if (!contest || contest.allowed) return null
  switch (contest.blocked_reason) {
    case 'window_expired':
      return contest.deadline_at
        ? `Le délai pour contester la réception est terminé depuis le ${formatBusinessDateTime(contest.deadline_at, 'long')}.`
        : 'Le délai pour contester la réception est terminé.'
    case 'recorded_by_admin':
      return 'Réception enregistrée par un administrateur après le litige. Elle ne peut pas être contestée.'
    case UGC_DISPUTE_ALREADY_OPEN:
      return UGC_DISPUTE_ALREADY_OPEN_TEXT
    default:
      return null
  }
}

export interface DisputeStatement {
  title: string
  text: TextPart[]
}

/**
 * Durée lue par la Face pendant la pause : « 5 j 6 h » (court) ou « 5 jours et 6 heures » (long).
 * Sous une heure, en minutes.
 */
export function formatPausedDuration(seconds: number, style: 'short' | 'long' = 'short'): string {
  const days = Math.floor(seconds / 86400)
  const hours = Math.floor((seconds % 86400) / 3600)
  const minutes = Math.max(1, Math.floor(seconds / 60))
  const unit = (count: number, word: string, short: string): string =>
    style === 'short' ? `${count}${NBSP}${short}` : `${count}${NBSP}${word}${count > 1 ? 's' : ''}`
  const parts = [days > 0 ? unit(days, 'jour', 'j') : null, hours > 0 ? unit(hours, 'heure', 'h') : null].filter(
    (part): part is string => part !== null,
  )
  if (parts.length === 0) return unit(minutes, 'minute', 'min')
  return parts.join(style === 'short' ? ' ' : ' et ')
}

/** Titre et phrase principale de la carte du litige. */
export function disputeStatement(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
  const statement = statementByType(dispute, reader)
  if (!dispute.face_gone_refund) return statement
  // La Face a supprimé son compte : le deal n'a pas continué, le booking est clos et remboursé.
  return {
    title: statement.title,
    text: [
      `Le booking est clos${NBSP}: la Face a supprimé son compte. `,
      { strong: formatMoney(dispute.face_gone_refund) },
      ' ont été crédités sur votre portefeuille.',
    ],
  }
}

function statementByType(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
  if (dispute.type === 'product_not_received') return notReceivedStatement(dispute, reader)
  if (dispute.type === 'product_damaged') return damagedStatement(dispute, reader)
  if (dispute.type === 'false_visit_confirmation') return falseVisitStatement(dispute, reader)
  if (dispute.type === 'prestation_not_provided') return notProvidedStatement(dispute, reader)
  // Un type ou un état sans copie propre reste lisible par ses libellés serveur.
  if (dispute.type !== 'reception_contested') return { title: dispute.type_label, text: [] }

  const isProducer = reader.role === 'producer'
  switch (dispute.status) {
    case 'open':
      return isProducer
        ? {
            title: 'Un administrateur examine votre contestation',
            text: ['Vous recevrez sa décision par notification et par e-mail.'],
          }
        : {
            title: `${otherParty(reader).subject} conteste votre réception`,
            text: [
              `Motif${NBSP}: «${NBSP}${dispute.reason_label}${NBSP}». Un administrateur compare les photos et va trancher.`,
            ],
          }
    case 'withdrawn':
      return isProducer
        ? {
            title: 'Vous avez retiré votre contestation',
            text: ['Le litige est fermé. Vous ne pouvez plus contester cette réception.'],
          }
        : {
            title: `${otherParty(reader).subject} a retiré sa contestation`,
            text: [`Le litige est fermé.${reader.dealState === 'active' ? ' Vos délais restent les mêmes.' : ''}`],
          }
    case 'resolved':
      return resolvedStatement(dispute, reader)
    default:
      return { title: dispute.type_label, text: [] }
  }
}

function resolvedStatement(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
  const isProducer = reader.role === 'producer'
  const won = dispute.outcome === (isProducer ? 'favor_producer' : 'favor_face')
  const title = won
    ? 'Un administrateur vous a donné raison'
    : `Un administrateur a donné raison ${otherParty(reader).to}`

  if (dispute.outcome === 'favor_producer') {
    // Une décision pour le Producteur clôt toujours un deal en cours.
    if (reader.dealState !== 'closed') return { title, text: [NOTHING_CHANGES] }
    return { title, text: isProducer ? producerBalance(dispute, reader) : faceClosing(reader) }
  }

  const confirmed = 'La réception est confirmée'
  if (reader.dealState === 'suspended') return { title, text: [`${confirmed}. Le deal est suspendu.`] }
  if (reader.dealState !== 'active') return { title, text: [`${confirmed}.`] }
  return {
    title,
    text: [
      `${confirmed} et le deal continue. `,
      isProducer ? 'Vous pouvez de nouveau valider la vidéo Avis.' : 'Vos délais restent les mêmes.',
    ],
  }
}

function faceClosing(reader: DisputeReader): TextPart[] {
  const closed = `${isClosedText(reader.dealNoun)} `
  return reader.expectedAmount
    ? [`${closed}Les ${formatMoney(reader.expectedAmount)} prévus ne vous seront pas versés.`]
    : [`${closed}Vous n'avez plus de vidéo à envoyer.`]
}

/** Ce que devient la place d'une mission après la décision ; null hors mission ou sans clôture. */
export function disputePlaceText(dispute: UgcDispute, reader: DisputeReader): string | null {
  const { place } = dispute
  if (!place || reader.dealState !== 'closed') return null
  return place.reopened
    ? `La place ${otherParty(reader).of} est rouverte${NBSP}: d'autres Faces peuvent postuler${place.apply_until ? ` jusqu'au ${formatBusinessDay(place.apply_until)}` : ''}.`
    : `La place ${otherParty(reader).of} est libérée. La mission ne reçoit plus de candidatures.`
}

function producerBalance(dispute: UgcDispute, reader: DisputeReader): TextPart[] {
  const { amounts } = dispute
  const sentences: TextPart[][] = []

  if (amounts) {
    const on = dispute.resolved_at ? ` le ${formatBusinessDay(dispute.resolved_at)}` : ''
    // De l'argent rendu sans rien de gardé : c'est la commission d'un produit seul.
    const isPaid = amounts.kept !== null
    if (amounts.refunded > 0) {
      const sum = { strong: formatMoney(amounts.refunded) }
      sentences.push(
        isPaid
          ? [sum, ` ont été crédités sur votre portefeuille${on}.`]
          : ['Votre commission de ', sum, ` a été créditée sur votre portefeuille${on}.`],
      )
    }
    if (amounts.already_refunded > 0) {
      const sum = { strong: formatMoney(amounts.already_refunded) }
      sentences.push(
        isPaid
          ? ['Les ', sum, ' vous avaient déjà été rendus.']
          : ['Votre commission de ', sum, ' vous avait déjà été rendue.'],
      )
    }
    if (amounts.kept && amounts.paid !== null) {
      const sum = { strong: formatMoney(amounts.kept) }
      // Tout ce qui a été payé est gardé : c'est la commission d'un produit seul.
      sentences.push(
        amounts.kept === amounts.paid
          ? ['La commission de ', sum, " n'est pas rendue."]
          : ['WeAct garde ', sum, ` sur les ${formatMoney(amounts.paid)} payés.`],
      )
    }
  }

  const placeText = disputePlaceText(dispute, reader)
  if (placeText) sentences.push([placeText])

  if (amounts && amounts.paid === null) {
    sentences.push([publicationCommissionText(dispute)])
  }

  if (sentences.length === 0) sentences.push([isClosedText(reader.dealNoun)])
  return sentences.flatMap((sentence, index) => (index === 0 ? sentence : [' ', ...sentence]))
}

/** Mission sans rémunération : ce que devient sa commission de publication, qu'aucune décision ne rend. */
function publicationCommissionText(dispute: UgcDispute): string {
  if (!isPrestationDispute(dispute)) return "La commission de la mission couvre toutes les places, elle n'est donc pas rendue."
  return dispute.type === 'false_visit_confirmation'
    ? "La commission de publication vous sera rendue si aucune Face n'est venue sur cette mission."
    : `WeAct garde la commission de publication${NBSP}: la prestation n'a pas été assurée.`
}

/** Réception enregistrée par décision : date limite de l'Unboxing, tant qu'il n'est pas envoyé. */
export function recordedUploadDeadline(deal: UgcDisputedDeal): string | null {
  return isReceptionRecordedByAdmin(deal.ugc_dispute)
    ? (disputeReception(deal.shipment)?.unboxingDeadlineAt ?? null)
    : null
}

/** Fenêtre « Produit reçu » : confirmer ferme aussi le signalement ouvert. Le délai de 7 jours est dit par UgcReceptionNextSteps, dans la même fenêtre. */
export function receiptConfirmationText(dispute: UgcDispute | null): string {
  const closing = isNotReceivedReported(dispute) ? `${NBSP}: le litige se fermera` : ''
  return `Joignez 1 à 2 photos du produit reçu, puis confirmez${closing}. Cette action est définitive.`
}

/** Réception à donner au lecteur du litige ; null tant que le produit n'est pas reçu. */
export function disputeReception(shipment: Shipment | null | undefined): DisputeReception | null {
  if (!shipment?.recu_le) return null
  return {
    at: shipment.recu_le,
    unboxingDeadlineAt: shipment.tunnel_status === 'received' ? shipment.unboxing_deadline_at : null,
  }
}

function notReceivedStatement(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
  const isProducer = reader.role === 'producer'
  switch (dispute.status) {
    case 'open':
      return isProducer
        ? {
            title: `${otherParty(reader).subject} signale ne pas avoir reçu le produit`,
            text: [`Signalé le ${formatBusinessDateTime(dispute.opened_at, 'long')}. Un administrateur va trancher.`],
          }
        : {
            title: 'Un administrateur examine votre signalement',
            text: ['Vous recevrez sa décision par notification et par e-mail.'],
          }
    case 'withdrawn':
      return {
        title: `${isProducer ? `${otherParty(reader).subject} a` : 'Vous avez'} confirmé la réception du produit`,
        text: ['Le litige sur le produit non reçu est fermé.'],
      }
    case 'resolved':
      return dispute.outcome === 'favor_producer'
        ? recordedReceptionStatement(reader)
        : notReceivedClosing(dispute, reader)
    default:
      return { title: dispute.type_label, text: [] }
  }
}

/** Raison à la Face : une décision pour elle clôt toujours un deal en cours. */
function notReceivedClosing(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
  const isProducer = reader.role === 'producer'
  const title = isProducer
    ? `Un administrateur a donné raison ${otherParty(reader).to}`
    : 'Un administrateur vous a donné raison'
  if (reader.dealState !== 'closed') return { title, text: [NOTHING_CHANGES] }

  const closed = isClosedText(reader.dealNoun)
  if (!isProducer) {
    // Un autre deal a pu suspendre la Face : la phrase ne la rassure que si c'est vrai.
    const notSuspended = reader.isSuspended === false ? " et votre compte n'est pas suspendu" : ''
    return { title, text: [`${closed} Vous n'avez pas de vidéo à envoyer${notSuspended}.`] }
  }
  const balance = producerBalance(dispute, reader)
  return { title, text: balance[0] === closed ? balance : [`${closed} `, ...balance] }
}

/** Raison au Producteur : la réception est enregistrée, l'Unboxing est dû à partir de là. */
function recordedReceptionStatement(reader: DisputeReader): DisputeStatement {
  const isProducer = reader.role === 'producer'
  const { reception } = reader
  const title = isProducer ? 'Un administrateur vous a donné raison' : 'Un administrateur a enregistré la réception'
  if (!reception) return { title, text: [NOTHING_CHANGES] }

  const recorded = `La réception est enregistrée au ${formatBusinessDay(reception.at)}.`
  const deadline = reception.unboxingDeadlineAt
    ? { strong: formatBusinessDateTime(reception.unboxingDeadlineAt, 'long') }
    : null
  if (isProducer) {
    return {
      title,
      text: deadline
        ? [`${recorded} ${otherParty(reader).subject} a jusqu'au `, deadline, ' pour envoyer sa vidéo Unboxing.']
        : [recorded],
    }
  }
  return { title, text: deadline ? ['Envoyez votre vidéo Unboxing avant le ', deadline, '.'] : [recorded] }
}

/** Produit abîmé ou différent, signalé par la Face (#314). */
function damagedStatement(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
  const isProducer = reader.role === 'producer'
  const other = otherParty(reader)
  switch (dispute.status) {
    case 'open':
      return isProducer
        ? {
            title: `${other.subject} signale un produit abîmé ou différent`,
            text: [
              `Motif${NBSP}: «${NBSP}${dispute.reason_label}${NBSP}». Un administrateur compare ses photos et les vôtres, puis tranche. Ses délais sont arrêtés pendant ce temps.`,
            ],
          }
        : {
            title: 'Votre signalement est en cours',
            text: [`Un administrateur examine votre photo et celles ${other.of}. Vous recevrez sa décision par notification et par e-mail.`],
          }
    case 'withdrawn':
      return isProducer
        ? { title: `${other.subject} a retiré son signalement`, text: ['Le litige est fermé et le deal continue.'] }
        : {
            title: 'Vous avez retiré votre signalement',
            text: [`Le litige est fermé.${reader.dealState === 'active' ? ' Vos délais ont repris.' : ''}`],
          }
    case 'resolved':
      return dispute.outcome === 'favor_producer' ? damageRejectedStatement(reader) : notReceivedClosing(dispute, reader)
    default:
      return { title: dispute.type_label, text: [] }
  }
}

const UNDER_REVIEW: DisputeStatement = {
  title: 'Un administrateur examine votre signalement',
  text: ['Vous recevrez sa décision par notification et par e-mail.'],
}

/** Fausse confirmation de passage, signalée par le Producteur d'une prestation (#321). */
function falseVisitStatement(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
  const isProducer = reader.role === 'producer'
  const other = otherParty(reader)
  switch (dispute.status) {
    case 'open':
      return isProducer
        ? UNDER_REVIEW
        : {
            title: `${other.subject} signale une fausse confirmation de passage`,
            text: [
              `Motif${NBSP}: «${NBSP}${dispute.reason_label}${NBSP}». Un administrateur compare vos photos et va trancher.`,
            ],
          }
    case 'withdrawn':
      return isProducer
        ? { title: 'Vous avez retiré votre signalement', text: ['Le litige est fermé. Le passage reste confirmé.'] }
        : {
            title: `${other.subject} a retiré son signalement`,
            text: [`Le litige est fermé.${reader.dealState === 'active' ? ' Vos délais restent les mêmes.' : ''}`],
          }
    case 'resolved': {
      if (dispute.outcome === 'favor_producer') return resolvedStatement(dispute, reader)
      const title = isProducer ? `Un administrateur a donné raison ${other.to}` : 'Un administrateur vous a donné raison'
      const confirmed = 'Le passage reste confirmé'
      if (reader.dealState === 'overdue') return { title, text: [`${confirmed}. Le délai pour envoyer la vidéo est dépassé.`] }
      if (reader.dealState === 'suspended') return { title, text: [`${confirmed}. Le deal est suspendu.`] }
      if (reader.dealState !== 'active') return { title, text: [`${confirmed}.`] }
      return {
        title,
        text: [
          `${confirmed} et le deal continue. `,
          isProducer ? 'Vous pouvez de nouveau valider la vidéo Avis.' : 'Vos délais restent les mêmes.',
        ],
      }
    }
    default:
      return { title: dispute.type_label, text: [] }
  }
}

/** Prestation non assurée, signalée par la Face (#321). */
function notProvidedStatement(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
  const isProducer = reader.role === 'producer'
  const other = otherParty(reader)
  switch (dispute.status) {
    case 'open':
      return isProducer
        ? {
            title: `${other.subject} signale une prestation non assurée`,
            text: [
              `Motif${NBSP}: «${NBSP}${dispute.reason_label}${NBSP}». Un administrateur vérifie avec vous deux, puis tranche.`,
            ],
          }
        : UNDER_REVIEW
    case 'withdrawn':
      return {
        title: isProducer ? `${other.subject} a retiré son signalement` : 'Vous avez retiré votre signalement',
        // Retrait après la période : le booking est clos, ou va l'être.
        text: [reader.dealState === 'active' && !reader.isPeriodOver ? 'Le litige est fermé et le deal continue.' : 'Le litige est fermé.'],
      }
    case 'resolved': {
      if (dispute.outcome === 'favor_face') return notReceivedClosing(dispute, reader)
      const title = isProducer ? 'Un administrateur vous a donné raison' : `Un administrateur a donné raison ${other.to}`
      if (reader.dealState !== 'active') return { title, text: [NOTHING_CHANGES] }
      return {
        title,
        // Après la période : la page dit la clôture à venir, le deal ne continue pas.
        text: [
          reader.isPeriodOver
            ? "Aucun passage n'est enregistré et la période de validité est terminée."
            : "Le deal continue. Aucun passage n'est enregistré.",
        ],
      }
    }
    default:
      return { title: dispute.type_label, text: [] }
  }
}

/** Raison au Producteur : le deal reprend avec le temps qui restait à la Face au signalement. */
function damageRejectedStatement(reader: DisputeReader): DisputeStatement {
  const isProducer = reader.role === 'producer'
  const title = isProducer ? 'Un administrateur vous a donné raison' : `Un administrateur a donné raison ${otherParty(reader).to}`
  if (reader.dealState !== 'active') return { title, text: [NOTHING_CHANGES] }

  const deadline = reader.uploadDeadlineAt ? { strong: formatBusinessDateTime(reader.uploadDeadlineAt, 'long') } : null
  if (isProducer) {
    return {
      title,
      text: deadline
        ? [`Le deal reprend${NBSP}: ${otherParty(reader).subject} a jusqu'au `, deadline, ' pour envoyer sa vidéo.']
        : ['Le deal reprend.'],
    }
  }
  return {
    title,
    text: deadline
      ? ['Le deal reprend avec le temps qui vous restait. Envoyez votre vidéo avant le ', deadline, '.']
      : ['Le deal reprend avec le temps qui vous restait.'],
  }
}
