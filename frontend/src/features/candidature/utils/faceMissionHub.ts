/**
 * Page mission Face « point central » (lot C5) : dérive, d'une candidature et de sa mission,
 * l'étape courante, le statut honnête, l'action principale unique et le bloc « Et ensuite ? ».
 * Fonction pure (aucun accès réseau/DOM) : testée en isolation.
 */
import {
  CLOSED_BY_DISPUTE_LABEL,
  PAY_RETURNED_DONE_TEXT,
  PAY_RETURNED_UPLOAD_TEXT,
  activeUpload,
  isClosedByDispute,
  videoLabel,
  type ActiveUpload,
} from '@/components/ugc/ugc'
import {
  currentDispute,
  isDamageReported,
  isNotProvidedReported,
  isNotReceivedReported,
  isReceptionContested,
} from '@/components/ugc/ugcDispute'
import { recordedUploadDeadline } from '@/components/ugc/ugcDisputeText'
import { formatBusinessDay, formatBusinessShortDateTime } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import { isPrestationMission, type Mission, type MissionCandidature } from '@/features/mission/types'
import { isFaceDateChange } from '@/features/dateChange/types'
import { formatConfirmationDeadline } from './formatConfirmationDeadline'
import { CLOSED_PLACE_LABEL, placeVisitPhase, prestationConfirmText, prestationWaiting } from './prestationPlace'
import { PRESTATION_PERIOD_OVER_TITLE, isPrestationPeriodOver } from '@/components/ugc/prestationPeriod'

export const FACE_STANDARD_STEPS = ['Candidature', 'Sélection', 'Confirmation', 'Tournage', 'Payée'] as const
export const FACE_UGC_STEPS = ['Candidature', 'Acceptée', 'Reconfirmée', 'Livrables', 'Terminée'] as const
/** Prestation (#336) : la Face vient sur place avant d'envoyer ses vidéos. */
export const FACE_PRESTATION_STEPS = ['Candidature', 'Acceptée', 'Reconfirmée', 'Passage', 'Livrables', 'Terminée'] as const

export type HubTone = 'info' | 'warn' | 'ok' | 'mute'

export type HubActionKey = 'confirm' | 'reconfirm' | 'chat' | 'cancel' | 'browse' | 'rate' | 'upload' | 'receipt' | 'visit'

export interface HubAction {
  key: HubActionKey
  label: string
  /** Précision sous le libellé (échéance, interlocuteur). */
  sub: string
  /** `primary` = bouton plein ; `ghost` = action secondaire discrète. */
  kind: 'primary' | 'ghost'
}

export interface HubNext {
  headline: string
  text: string
  /** Qui doit agir (« À vous d'agir », « Le producteur doit agir »…). */
  who: string
  /** ISO 8601 de l'échéance qui s'applique, sinon null (pas de compte à rebours). */
  deadline: string | null
}

export interface FaceHubState {
  steps: readonly string[]
  /** Index de l'étape courante ; `steps.length` = tout est accompli. */
  currentStep: number
  /** Parcours interrompu (non retenue, expirée, annulée, clôturée) : l'étape courante n'est pas « en cours ». */
  stopped: boolean
  pill: { tone: HubTone; label: string }
  action: HubAction
  /**
   * Barre du téléphone, quand le titre annonce une action qui a déjà son bouton dans la carte de
   * suivi. Absente : la barre reprend `action`.
   */
  barAction?: HubAction
  next: HubNext
  /** Le chat est ouvert pour cette candidature (statut + conversation existante). */
  chatOpen: boolean
}

/** Libellé de l'action quand la confirmation passe par la signature du contrat d'image. */
const SIGN_AND_CONFIRM_LABEL = 'Lire, signer et confirmer'

const CHAT_STATUSES = ['accepted', 'confirmed', 'in_progress', 'completed']

/** « jeu. 23 oct. » depuis un `YYYY-MM-DD` (interprété en date locale, sans décalage de fuseau). */
export function formatShortDate(value: string | null | undefined): string {
  if (!value) return ''
  const [y, m, d] = value.slice(0, 10).split('-').map(Number)
  if (!y || !m || !d) return ''
  return new Intl.DateTimeFormat('fr-FR', { weekday: 'short', day: 'numeric', month: 'short' }).format(
    new Date(y, m - 1, d),
  )
}

/** « Reste 1 j 16 h » / « Reste 3 h 40 » / « Reste 12 min » ; « Échéance dépassée » une fois passée. */
export function formatRemaining(deadlineIso: string, now: Date): string {
  const target = new Date(deadlineIso).getTime()
  if (isNaN(target)) return ''
  const diffMin = Math.floor((target - now.getTime()) / 60000)
  if (diffMin <= 0) return 'Échéance dépassée'
  const days = Math.floor(diffMin / 1440)
  const hours = Math.floor((diffMin % 1440) / 60)
  const minutes = diffMin % 60
  if (days > 0) return `Reste ${days} j ${hours} h`
  if (hours > 0) return `Reste ${hours} h ${String(minutes).padStart(2, '0')}`
  return `Reste ${minutes} min`
}

/** « Et ensuite ? » d'un deal UGC sans litige, hors colis en route et passage attendu. */
function deliveryNext(candidature: MissionCandidature, due: ActiveUpload | null, prestation: boolean): HubNext {
  if (due) {
    return {
      headline: `Envoyez votre vidéo ${videoLabel(due.kind, prestation)}`,
      text: candidature.face_pay_returned === true
        ? `Choisissez-la dans la carte de suivi. ${PAY_RETURNED_UPLOAD_TEXT}`
        : 'Choisissez-la dans la carte de suivi. Passé la date limite, votre compte est suspendu.',
      who: 'À vous d’agir',
      deadline: due.deadlineAt,
    }
  }
  switch (candidature.shipment?.tunnel_status) {
    case undefined:
      return {
        headline: 'Le producteur prépare l’envoi',
        text: 'Mission acceptée : le producteur va expédier votre produit. Les chronos démarreront à la réception.',
        who: 'Le producteur doit agir',
        deadline: null,
      }
    case 'unboxing_in_review':
    case 'avis_in_review': {
      const video = candidature.shipment?.tunnel_status === 'avis_in_review' ? 'avis' : 'unboxing'
      return {
        headline: `Le producteur regarde votre vidéo ${videoLabel(video, prestation)}`,
        text: 'Vous serez prévenue de sa réponse par notification et par e-mail.',
        who: 'Le producteur doit agir',
        deadline: null,
      }
    }
    case 'suspended':
      return {
        headline: 'Deal suspendu',
        // L'envoi reste « suspendu » après la levée : seul is_suspended dit l'état du compte.
        text: candidature.ugc_dispute?.is_suspended
          ? 'Votre compte UGC est suspendu.'
          : 'Aucune vidéo n’est attendue pour le moment.',
        who: '',
        deadline: null,
      }
    default:
      return {
        headline: prestation ? 'Vidéos en cours' : 'Livraison et vidéos en cours',
        text: 'Déposez vos vidéos dans les délais indiqués.',
        who: '',
        deadline: null,
      }
  }
}

export function deriveFaceHubState(
  mission: Mission,
  candidature: MissionCandidature,
  options: { isUgc: boolean; producerName: string; mustSign?: boolean; now?: Date },
): FaceHubState {
  const { isUgc, producerName, mustSign = false, now = new Date() } = options
  const isPrestation = isUgc && isPrestationMission(mission)
  const steps = isPrestation ? FACE_PRESTATION_STEPS : isUgc ? FACE_UGC_STEPS : FACE_STANDARD_STEPS
  // Place confirmée : le passage d'une prestation d'abord, puis les vidéos.
  const hasVisited = !!candidature.shipment?.recu_le
  const dealStep = isPrestation && hasVisited ? 4 : 3
  const status = candidature.status
  const display = candidature.display_status ?? status
  const chatOpen = CHAT_STATUSES.includes(status) && !!candidature.conversation_id
  const net = candidature.montant_face_recoit ?? null
  const shootDate = formatShortDate(mission.date_tournage)

  const canConfirmVisit = isPrestation
    && candidature.shipment?.tunnel_status === 'awaiting_visit'
    && placeVisitPhase(mission, now) === 'open'

  const chatAction: HubAction = {
    key: 'chat',
    label: 'Ouvrir le chat',
    sub: producerName ? `Producteur : ${producerName}` : '',
    // Colis en route ou passage à confirmer : ce bouton-là est le seul plein de la page.
    kind: candidature.shipment?.tunnel_status === 'shipped' || canConfirmVisit ? 'ghost' : 'primary',
  }
  const uploadAction: HubAction = { key: 'upload', label: 'Choisir une vidéo', sub: '', kind: 'primary' }
  const browseAction: HubAction = { key: 'browse', label: 'Voir d’autres missions', sub: '', kind: 'ghost' }
  const cancelAction: HubAction = { key: 'cancel', label: 'Retirer ma candidature', sub: '', kind: 'ghost' }
  const closed = (headline: string, text: string): HubNext => ({ headline, text, who: 'Candidature close', deadline: null })

  // --- États « honnêtes » hors parcours nominal -------------------------------------------------
  if (isClosedByDispute(candidature.shipment)) {
    return {
      steps, currentStep: dealStep, stopped: true, chatOpen,
      pill: { tone: 'mute', label: CLOSED_BY_DISPUTE_LABEL },
      action: browseAction,
      next: closed(
        'Candidature close par litige',
        'Un administrateur a tranché le litige. Vous n’avez plus rien à faire sur cette mission.',
      ),
    }
  }

  if (status === 'rejected') {
    return {
      steps, currentStep: 1, stopped: true, chatOpen,
      pill: { tone: 'mute', label: 'Non retenue' },
      action: browseAction,
      next: closed(
        'Vous n’avez pas été retenue',
        'Le producteur a retenu d’autres profils pour cette mission. Votre profil reste visible : d’autres missions vous attendent.',
      ),
    }
  }

  if (status === 'expired') {
    // Retrait après un changement de date (volontaire ou faute de réponse) : sans pénalité, pas « non confirmée à temps ».
    const dateChange = mission.date_change
    if (isFaceDateChange(dateChange) && (dateChange.status === 'withdrawn' || dateChange.status === 'expired')) {
      return {
        steps, currentStep: 2, stopped: true, chatOpen,
        pill: { tone: 'mute', label: 'Retirée' },
        action: browseAction,
        next: closed(
          'Vous avez quitté cette mission',
          'Le tournage a changé de date et vous ne pouvez pas y participer. Aucune pénalité n’a été appliquée. D’autres missions vous attendent.',
        ),
      }
    }
    const label = candidature.display_status_label || 'Expirée'
    // « Sans réponse du producteur » = jamais retenue ; « Expirée » = retenue mais non confirmée à temps.
    const neverSelected = label === 'Sans réponse du producteur'
    return {
      steps, currentStep: neverSelected ? 1 : 2, stopped: true, chatOpen,
      pill: { tone: 'mute', label },
      action: browseAction,
      next: neverSelected
        ? closed(
            'Le producteur n’a pas répondu',
            'La période de sélection est terminée sans réponse. Votre profil reste visible : d’autres missions vous attendent.',
          )
        : closed(
            'Vous n’avez pas confirmé à temps',
            'Votre place a été libérée et proposée à une autre Face. D’autres missions vous attendent.',
          ),
    }
  }

  // Place prestation fermée : la raison vient du serveur, la frise garde l'étape atteinte.
  if (status === 'cancelled' && candidature.place_closed) {
    return {
      steps, currentStep: candidature.shipment ? dealStep : 2, stopped: true, chatOpen,
      pill: { tone: 'mute', label: CLOSED_PLACE_LABEL },
      action: browseAction,
      next: { headline: candidature.place_closed.title, text: candidature.place_closed.text, who: CLOSED_PLACE_LABEL, deadline: null },
    }
  }

  // Deal resté suspendu, jamais repris dans les 7 jours : le serveur a libéré la place.
  if (status === 'cancelled' && candidature.shipment?.tunnel_status === 'suspended') {
    return {
      steps, currentStep: dealStep, stopped: true, chatOpen,
      pill: { tone: 'mute', label: 'Annulée' },
      action: browseAction,
      next: closed(
        'Votre place a été libérée',
        'Le délai pour envoyer vos vidéos est passé. D’autres missions vous attendent.',
      ),
    }
  }

  if (status === 'cancelled') {
    return {
      steps, currentStep: 1, stopped: true, chatOpen,
      pill: { tone: 'mute', label: 'Annulée' },
      action: browseAction,
      next: closed('Candidature annulée', 'Cette candidature n’est plus active. D’autres missions vous attendent.'),
    }
  }

  if (display === 'mission_closed') {
    return {
      steps, currentStep: 1, stopped: true, chatOpen,
      pill: { tone: 'mute', label: 'Mission clôturée' },
      action: browseAction,
      next: closed(
        'Cette mission est clôturée',
        'Le producteur a clôturé la mission sans vous retenir. Votre profil reste visible : d’autres missions vous attendent.',
      ),
    }
  }

  // --- Parcours nominal --------------------------------------------------------------------------
  if (status === 'pending') {
    const paying = display === 'selection_payment_pending'
    return {
      steps, currentStep: 1, stopped: false, chatOpen,
      pill: paying
        ? { tone: 'warn', label: 'Sélection en cours de paiement' }
        : { tone: 'info', label: 'Candidature envoyée' },
      action: cancelAction,
      next: paying
        ? {
            headline: 'Le producteur finalise sa sélection',
            text: 'Vous serez prévenue par e-mail et notification si votre candidature est retenue. Rien à faire pour l’instant.',
            who: 'Le producteur doit agir',
            deadline: null,
          }
        : {
            headline: 'Le producteur étudie les candidatures',
            text: 'Vous serez prévenue par e-mail et notification si votre candidature est retenue. Réponse du producteur sous 72 h après la clôture des candidatures.',
            who: 'Le producteur doit agir',
            deadline: null,
          },
    }
  }

  if (status === 'accepted') {
    if (isUgc) {
      const deadline = candidature.reconfirm_deadline ?? null
      // Prestation (#335) : période finie, le serveur refuse la confirmation.
      if (isPrestation && isPrestationPeriodOver(mission.validity_ends_on, now)) {
        return {
          steps, currentStep: 2, stopped: true, chatOpen,
          pill: { tone: 'mute', label: 'Période terminée' },
          action: browseAction,
          next: closed(PRESTATION_PERIOD_OVER_TITLE, 'Cette place ne peut plus être confirmée. D’autres missions vous attendent.'),
        }
      }
      return {
        steps, currentStep: 2, stopped: false, chatOpen,
        pill: { tone: 'warn', label: 'À reconfirmer' },
        action: {
          key: 'reconfirm',
          label: mustSign ? SIGN_AND_CONFIRM_LABEL : isPrestation ? 'Confirmer ma place' : 'Reconfirmer ma participation',
          sub: deadline ? `Avant le ${formatConfirmationDeadline(deadline)}` : '',
          kind: 'primary',
        },
        next: {
          headline: 'Votre candidature est acceptée',
          text: isPrestation
            ? prestationConfirmText(mission, candidature)
            : 'Reconfirmez votre participation : le producteur expédiera alors votre produit. Sans réponse avant l’échéance, la place est proposée à une autre Face.',
          who: 'À vous d’agir',
          deadline,
        },
      }
    }
    const deadline = candidature.confirmation_deadline ?? null
    return {
      steps, currentStep: 2, stopped: false, chatOpen,
      pill: { tone: 'warn', label: 'À confirmer' },
      action: {
        key: 'confirm',
        label: mustSign ? SIGN_AND_CONFIRM_LABEL : 'Confirmer ma participation',
        sub: deadline ? `Avant le ${formatConfirmationDeadline(deadline)}` : '',
        kind: 'primary',
      },
      next: {
        headline: 'Vous êtes retenue',
        text: `Le producteur a payé votre place${net !== null ? ` : ${formatMoney(net)} vous sont réservés` : ''}. Confirmez avant l’échéance, sinon la place est proposée à une autre Face.`,
        who: 'À vous d’agir',
        deadline,
      },
    }
  }

  if (status === 'confirmed' || status === 'in_progress') {
    const pill = { tone: 'ok' as const, label: status === 'confirmed' ? 'Confirmée' : 'En cours' }
    if (isUgc) {
      const dispute = currentDispute(candidature.ugc_dispute)
      const contested = isReceptionContested(dispute)
      const reported = isNotReceivedReported(dispute)
      // Produit abîmé signalé (#314) : délais arrêtés, la décision de l'administrateur est attendue.
      const damaged = isDamageReported(dispute)
      // Prestation non assurée (#340) : le passage ne se confirme plus jusqu'à la décision.
      const notProvided = isNotProvidedReported(dispute)
      const upload = contested ? activeUpload(candidature.shipment, candidature.deliverables) : null
      if (contested || reported || damaged || notProvided) {
        return {
          steps, currentStep: dealStep, stopped: false, chatOpen,
          pill: {
            tone: 'warn',
            label: notProvided
              ? 'Prestation non assurée signalée'
              : damaged ? 'Produit abîmé signalé' : reported ? 'Produit non reçu signalé' : 'Réception contestée',
          },
          action: upload
            ? uploadAction
            : chatOpen ? chatAction : browseAction,
          next: upload
            ? {
                headline: 'Envoyez votre vidéo',
                text: 'Choisissez-la dans la carte du litige. Vos délais ne changent pas.',
                who: `Avant le ${formatBusinessShortDateTime(upload.deadlineAt)}`,
                deadline: null,
              }
            : {
                headline: 'Décision en attente',
                text: damaged
                  ? 'Un administrateur examine le litige. Vos délais sont arrêtés jusqu’à sa décision.'
                  : 'Un administrateur examine le litige. Vous recevrez sa décision par notification et par e-mail.',
                who: 'C’est à l’administrateur d’agir',
                deadline: null,
              },
        }
      }
      const recordedDeadline = recordedUploadDeadline(candidature)
      if (recordedDeadline) {
        return {
          steps, currentStep: dealStep, stopped: false, chatOpen, pill,
          action: uploadAction,
          next: {
            headline: 'Envoyez votre vidéo Unboxing',
            text: 'Un administrateur a enregistré la réception du produit\u00A0: votre délai a commencé.',
            who: `Avant le ${formatBusinessShortDateTime(recordedDeadline)}`,
            deadline: null,
          },
        }
      }
      if (candidature.shipment?.tunnel_status === 'shipped') {
        const canReport = candidature.ugc_dispute?.report?.allowed === true
        return {
          steps, currentStep: dealStep, stopped: false, chatOpen, pill,
          action: chatOpen ? chatAction : browseAction,
          barAction: { key: 'receipt', label: 'Produit reçu', sub: '', kind: 'primary' },
          next: {
            headline: 'Confirmez la réception du produit',
            text: `${candidature.shipment.shipped_at ? `Le colis est parti le ${formatBusinessDay(candidature.shipment.shipped_at)}.` : ''}${canReport ? " S'il n'est pas arrivé, signalez-le." : ''}`,
            who: 'C’est à vous d’agir',
            deadline: null,
          },
        }
      }
      // Prestation (#335) : la place est confirmée, la Face doit encore venir.
      if (isPrestation && !hasVisited) {
        const waiting = prestationWaiting(mission, producerName, now)
        return {
          steps, currentStep: dealStep, stopped: false, chatOpen,
          pill: { tone: 'info', label: candidature.shipment?.tunnel_status_label ?? pill.label },
          action: chatOpen ? chatAction : browseAction,
          barAction: canConfirmVisit
            ? { key: 'visit', label: 'Confirmer mon passage', sub: '', kind: 'primary' }
            : undefined,
          next: { headline: waiting.headline, text: waiting.text, who: waiting.until ?? '', deadline: null },
        }
      }
      const due = activeUpload(candidature.shipment, candidature.deliverables)
      return {
        steps, currentStep: dealStep, stopped: false, chatOpen, pill,
        action: chatOpen ? chatAction : browseAction,
        barAction: due ? uploadAction : undefined,
        next: deliveryNext(candidature, due, isPrestation),
      }
    }
    return {
      steps, currentStep: 3, stopped: false, chatOpen, pill,
      action: chatOpen ? chatAction : browseAction,
      next: {
        headline: shootDate ? `Rendez-vous le ${shootDate}` : 'Rendez-vous au tournage',
        text: `${mission.lieu ? `Tournage à ${mission.lieu}. ` : ''}Vous êtes payée dès que le producteur valide votre présence.`,
        who: 'Prochaine étape : le tournage',
        deadline: null,
      },
    }
  }

  if (status === 'completed') {
    // Notation du producteur (lot C8) : facultative, proposée seulement tant qu'elle n'a pas été donnée.
    const canRate = candidature.can_rate === true
    const paid = isUgc && candidature.face_pay_returned === true
      ? PAY_RETURNED_DONE_TEXT
      : net !== null
        ? `${formatMoney(net)} ont été versés sur votre portefeuille.`
        : isPrestation
          ? 'Vos vidéos sont validées.'
          : 'Votre paiement a été versé sur votre portefeuille.'
    return {
      steps, currentStep: steps.length, stopped: false, chatOpen,
      pill: { tone: 'ok', label: isUgc ? 'Terminée' : 'Payée' },
      action: canRate
        ? { key: 'rate', label: 'Noter le producteur', sub: 'Facultatif', kind: 'primary' }
        : chatOpen ? { ...chatAction, kind: 'ghost' } : browseAction,
      next: {
        headline: 'Mission terminée',
        text: canRate
          ? `${paid} Noter le producteur est facultatif : votre avis aide les autres Faces à choisir leurs missions.`
          : paid,
        who: 'Terminé',
        deadline: null,
      },
    }
  }

  return {
    steps, currentStep: 0, stopped: true, chatOpen,
    pill: { tone: 'mute', label: candidature.display_status_label ?? candidature.status_label },
    action: browseAction,
    next: closed('Candidature', 'Retrouvez vos autres candidatures dans « Mes candidatures ».'),
  }
}
