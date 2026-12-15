import { formatBusinessDateTime } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import type { UgcDispute, UgcDisputeContest, UgcDisputeParty } from './ugcDispute'
import { isClosedByDispute, type Shipment } from './ugc'

/**
 * Toute la copie du litige UGC côté Face et Producteur. Les composants ne font que l'afficher.
 * Aucun montant ni aucune date n'est calculé ici : ils viennent de l'API.
 */

/** Morceau de phrase ; `strong` est affiché en gras. */
export type TextPart = string | { strong: string }

/** Où en est le deal : il peut finir, se suspendre ou se clore après la décision. */
export type DisputeDealState = 'active' | 'suspended' | 'ended' | 'closed'

export interface DisputeReader {
  role: UgcDisputeParty
  /** L'autre partie : prénom de la Face, ou nom du Producteur. */
  otherName: string
  dealState: DisputeDealState
  /** Nom du deal dans les phrases : « Le booking est clos. » */
  dealNoun: 'booking' | 'deal'
  /** Vidéo attendue de la Face ; null quand rien n'est à envoyer. */
  uploadDeadlineAt: string | null
  /** Rémunération que la Face attendait ; 0 ou null en produit seul. */
  expectedAmount: number | null
}

export const CLOSED_BY_DISPUTE_LABEL = 'Clos par litige'

const NBSP = ' '

/** `isDealActive` : le statut du booking ou de la candidature permet encore d'avancer. */
export function disputeDealState(shipment: Shipment | null | undefined, isDealActive: boolean): DisputeDealState {
  if (isClosedByDispute(shipment)) return 'closed'
  if (!isDealActive || shipment?.tunnel_status === 'completed') return 'ended'
  return shipment?.tunnel_status === 'suspended' ? 'suspended' : 'active'
}

/** « d'Aïcha », « de Nala » : élision devant une voyelle (ni h ni y, trop souvent prononcés). */
export function ofName(name: string): string {
  return `${/^[aàâäeéèêëiîïoôöuùûüœæ]/i.test(name) ? "d'" : 'de '}${name}`
}

/** « 16 décembre 2026 », au Bénin. Accepte une date seule (AAAA-MM-JJ) ou un instant. */
export function formatDisputeDay(iso: string): string {
  return formatBusinessDateTime(iso, 'long').split(' à ')[0] ?? ''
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
    default:
      return null
  }
}

export interface DisputeStatement {
  title: string
  text: TextPart[]
}

/** Titre et phrase principale de la carte du litige. */
export function disputeStatement(dispute: UgcDispute, reader: DisputeReader): DisputeStatement {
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
            title: `${reader.otherName} conteste votre réception`,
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
            title: `${reader.otherName} a retiré sa contestation`,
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
    : `Un administrateur a donné raison à ${reader.otherName}`

  if (dispute.outcome === 'favor_producer') {
    // Une décision pour le Producteur clôt toujours un deal en cours.
    if (reader.dealState !== 'closed') return { title, text: [`Le deal était déjà terminé${NBSP}: rien ne change.`] }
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
  const closed = `Le ${reader.dealNoun} est clos. `
  return reader.expectedAmount
    ? [`${closed}Les ${formatMoney(reader.expectedAmount)} prévus ne vous seront pas versés.`]
    : [`${closed}Vous n'avez plus de vidéo à envoyer.`]
}

/** Ce que devient la place d'une mission après la décision ; null hors mission ou sans clôture. */
export function disputePlaceText(dispute: UgcDispute, reader: DisputeReader): string | null {
  const { place } = dispute
  if (!place || reader.dealState !== 'closed') return null
  return place.reopened
    ? `La place ${ofName(reader.otherName)} est rouverte${NBSP}: d'autres Faces peuvent postuler${place.apply_until ? ` jusqu'au ${formatDisputeDay(place.apply_until)}` : ''}.`
    : `La place ${ofName(reader.otherName)} est libérée. La mission ne reçoit plus de candidatures.`
}

function producerBalance(dispute: UgcDispute, reader: DisputeReader): TextPart[] {
  const { amounts } = dispute
  const sentences: TextPart[][] = []

  if (amounts) {
    const on = dispute.resolved_at ? ` le ${formatDisputeDay(dispute.resolved_at)}` : ''
    // Seul un deal payant garde un montant : sans lui, l'argent rendu est la commission.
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
      sentences.push(['WeAct garde ', { strong: formatMoney(amounts.kept) }, ` sur les ${formatMoney(amounts.paid)} payés.`])
    }
  }

  const placeText = disputePlaceText(dispute, reader)
  if (placeText) sentences.push([placeText])

  if (amounts && amounts.paid === null) {
    sentences.push(["La commission de la mission couvre toutes les places, elle n'est donc pas rendue."])
  }

  if (sentences.length === 0) sentences.push([`Le ${reader.dealNoun} est clos.`])
  return sentences.flatMap((sentence, index) => (index === 0 ? sentence : [' ', ...sentence]))
}
