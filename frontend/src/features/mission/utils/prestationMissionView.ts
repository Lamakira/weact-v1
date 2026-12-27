import {
  PRESTATION_PERIOD_OVER_TITLE,
  formatPrestationDay,
  formatPrestationPeriodWithYear,
  isPrestationPeriodOver,
} from '@/components/ugc/prestationPeriod'
import { addDaysIso, businessTodayIso, formatBusinessDay } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import type { Mission, MissionSummary } from '../types'

/** Résumé et mot d'introduction d'une mission prestation, côté Producteur (#341, maquette P2). */

function placesText(filled: number, wanted: number, closed: number): string {
  const text = `${filled} sur ${wanted} ${filled > 1 ? 'pourvues' : 'pourvue'}`
  return closed > 0 ? `${text}, ${closed} ${closed > 1 ? 'fermées' : 'fermée'}` : text
}

export function prestationSummaryRows(mission: Mission, summary: MissionSummary): { label: string; value: string }[] {
  const rows: { label: string; value: string }[] = []
  if (mission.validity_starts_on && mission.validity_ends_on) {
    rows.push({ label: 'Période de validité', value: formatPrestationPeriodWithYear(mission.validity_starts_on, mission.validity_ends_on) })
  }
  if (mission.date_limite_candidature) {
    rows.push({ label: 'Clôture des candidatures', value: formatBusinessDay(mission.date_limite_candidature) })
  }
  if (summary.prestation_places) {
    const { filled, closed } = summary.prestation_places
    rows.push({ label: 'Places', value: placesText(filled, mission.nombre_faces_voulu ?? filled, closed) })
  }
  // Demandée ou rendue, la commission n'est plus « payée » : la carte Paiement dit où elle en est.
  if (mission.commission_paid_at && mission.commission_ugc && !mission.commission_refund) {
    rows.push({ label: 'Commission de publication', value: `${formatMoney(mission.commission_ugc)} payés` })
  }
  return rows
}

export interface PrestationIntro {
  title: string | null
  text: string
}

/** Avant, pendant, après la période (jours du Bénin). Null sans place à suivre. */
export function prestationIntro(mission: Mission, summary: MissionSummary, now: Date): PrestationIntro | null {
  const { validity_starts_on: startsOn, validity_ends_on: endsOn } = mission
  if (!startsOn || !endsOn || !['published', 'closed'].includes(mission.status)) return null
  // Personne à attendre ni place à libérer : rien à dire de la période.
  if (summary.candidatures.accepted + summary.candidatures.confirmed === 0) return null
  if (isPrestationPeriodOver(endsOn, now)) {
    return {
      title: PRESTATION_PERIOD_OVER_TITLE,
      text: 'Les Faces ne peuvent plus confirmer de passage. Une place sans passage est fermée 48\u00A0heures après la fin de la période.',
    }
  }
  if (businessTodayIso(now) >= startsOn) {
    return {
      title: 'La période de validité a commencé',
      text: `Les Faces passent jusqu'au ${formatPrestationDay(endsOn)}. Vous êtes prévenu à chaque passage confirmé.`,
    }
  }
  return {
    title: null,
    text: `Vous pouvez libérer une place jusqu'au ${formatPrestationDay(addDaysIso(startsOn, -1))}, veille du début de la période.`,
  }
}
