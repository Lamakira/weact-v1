import {
  PRESTATION_PERIOD_OVER_TITLE,
  UGC_SUSPENDED_FOR,
  formatPrestationDay,
  isPrestationPeriodOver,
  prestationVisitPhase,
  type PrestationVisitPhase,
} from '@/components/ugc/prestationPeriod'
import type { Mission, MissionCandidature } from '@/features/mission/types'

/** Textes d'une place de mission prestation vue par la Face (#335), partagés par la page et ses cartes. */

/** Même mot que le Producteur (maquette P2). */
export const CLOSED_PLACE_LABEL = 'Place fermée'

type PrestationMission = Pick<Mission, 'validity_ends_on' | 'prestation_location'>

/** Nom du Producteur dans une phrase ; null pour un nom de repli de la page, à remplacer par son rôle. */
export function producerInSentence(producerName: string): string | null {
  return ['', 'Producteur', 'Producteur inconnu'].includes(producerName) ? null : producerName
}

/** Face retenue : la phrase sous « Votre candidature est acceptée ». */
export function prestationConfirmText(mission: PrestationMission, candidature: Pick<MissionCandidature, 'renounce'>): string {
  return candidature.renounce?.without_penalty === false && mission.validity_ends_on
    ? `Il vous reste peu de temps\u00A0: la période se termine le ${formatPrestationDay(mission.validity_ends_on)}.`
    : 'Sans réponse avant l’échéance, la place est proposée à une autre Face.'
}

/** Date de renoncement passée : ce que risque la Face si elle ne vient pas. */
export function lateRenounceText(until: string, endsOn: string | null | undefined, absence: string): string {
  const before = endsOn ? ` avant le ${formatPrestationDay(endsOn)}` : ''
  return `La date pour renoncer sans sanction était le ${formatPrestationDay(until)}. ${absence}${before}, votre accès aux missions UGC est ${UGC_SUSPENDED_FOR}.`
}

/**
 * Ce qu'est une absence, avant la date où elle survient. À domicile, c'est le Producteur qui se déplace : la Face ne
 * lit jamais « si vous ne venez pas » (miroir de PrestationRenounceText côté serveur).
 */
export function absenceText(mission: Pick<Mission, 'prestation_location'>, isConfirming: boolean): string {
  if (mission.prestation_location === 'at_face_home') {
    return isConfirming ? 'Si vous confirmez votre place et qu’aucun passage n’est confirmé' : 'Si aucun passage n’est confirmé'
  }
  return isConfirming ? 'Si vous confirmez et ne venez pas' : 'Si vous ne venez pas'
}

/** Où en est la période pour confirmer son passage (jours du Bénin, bornes comprises). */
export function placeVisitPhase(mission: Pick<Mission, 'validity_starts_on' | 'validity_ends_on'>, now: Date): PrestationVisitPhase {
  return prestationVisitPhase({ startsOn: mission.validity_starts_on, endsOn: mission.validity_ends_on, closesAt: null }, now)
}

export interface PrestationWaiting {
  headline: string
  text: string
  /** « Avant le 9 février » ; null une fois la période finie. */
  until: string | null
  isOver: boolean
}

/** Place confirmée : ce que la Face doit faire, jusqu'à la fin de la période (jours du Bénin). */
export function prestationWaiting(mission: PrestationMission, producerName: string, now: Date): PrestationWaiting {
  if (isPrestationPeriodOver(mission.validity_ends_on, now)) {
    return {
      headline: PRESTATION_PERIOD_OVER_TITLE,
      text: 'Vous ne pouvez plus confirmer votre passage.',
      until: null,
      isOver: true,
    }
  }
  const producer = producerInSentence(producerName) ?? 'le Producteur'
  const atHome = mission.prestation_location === 'at_face_home'
  return {
    headline: atHome ? 'Fixez votre créneau' : 'Confirmez votre passage sur place',
    text: atHome
      ? `Choisissez une date avec ${producer} dans la conversation, pendant la période.`
      : `Fixez votre créneau avec ${producer} dans la conversation, puis venez pendant la période.`,
    until: mission.validity_ends_on ? `Avant le ${formatPrestationDay(mission.validity_ends_on)}` : null,
    isOver: false,
  }
}
