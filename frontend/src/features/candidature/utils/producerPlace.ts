import type { StatusPillKind } from '@/components/ugc'
import { tunnelStatusToPillKind } from '@/components/ugc'
import { formatPrestationDay, isPrestationPeriodOver } from '@/components/ugc/prestationPeriod'
import { businessTodayIso, formatBusinessShortDateTime } from '@/lib/dates'
import type { ProducerCandidature } from '../types'

/** Une place de mission prestation vue par le Producteur (#341, maquette P2) : son état et ses dates. */
export interface ProducerPlaceView {
  label: string
  kind: StatusPillKind
  lines: string[]
}

/** Jour du Bénin d'un instant : « 5 janvier ». */
function dayOf(instant: string): string {
  return formatPrestationDay(businessTodayIso(new Date(instant)))
}

function closedPlace(candidature: ProducerCandidature): ProducerPlaceView {
  const closed = candidature.place?.closed
  return {
    label: closed?.is_open ? 'Place libérée' : 'Place fermée',
    kind: 'closed',
    lines: [closed?.text, closed?.reopening].filter((line): line is string => !!line),
  }
}

function waitingPlace(candidature: ProducerCandidature, now: Date): ProducerPlaceView {
  const { confirmed_at: confirmedAt, renounce_until: renounceUntil, visit_until: visitUntil } = candidature.place!
  const lines = confirmedAt ? [`Place confirmée le ${dayOf(confirmedAt)}`] : []
  if (visitUntil && isPrestationPeriodOver(visitUntil, now)) {
    lines.push(`Période terminée le ${formatPrestationDay(visitUntil)}, aucun passage confirmé`)
  } else if (visitUntil && (candidature.release_period_started || !renounceUntil)) {
    lines.push(`Peut passer jusqu'au ${formatPrestationDay(visitUntil)}`)
  } else if (renounceUntil) {
    lines.push(`Peut renoncer sans sanction jusqu'au ${formatPrestationDay(renounceUntil)}`)
  }
  return { label: 'En attente de passage', kind: 'accepted', lines }
}

function visitedPlace(candidature: ProducerCandidature): ProducerPlaceView {
  const shipment = candidature.shipment!
  const lines = [`Passée le ${formatBusinessShortDateTime(shipment.recu_le!)}`]
  if (shipment.tunnel_status === 'received' && shipment.unboxing_deadline_at) {
    lines.push(`Vidéo sur place attendue avant le ${formatBusinessShortDateTime(shipment.unboxing_deadline_at)}`)
  } else if (shipment.tunnel_status === 'avis_pending' && shipment.avis_deadline_at) {
    lines.push(`Avis attendu avant le ${formatBusinessShortDateTime(shipment.avis_deadline_at)}`)
  }
  return {
    label: shipment.tunnel_status_label,
    // Le passage est fait : vert, comme la maquette, alors qu'un colis reçu reste violet.
    kind: shipment.tunnel_status === 'received' ? 'delivered' : tunnelStatusToPillKind(shipment.tunnel_status),
    lines,
  }
}

/** Null pour un produit, et pour une candidature refusée ou retirée : la carte garde alors son statut. */
export function producerPlaceView(
  candidature: ProducerCandidature,
  now: Date,
  options: { deadlineShownElsewhere?: boolean } = {},
): ProducerPlaceView | null {
  const place = candidature.place
  if (!place) return null
  if (place.closed) return closedPlace(candidature)

  switch (candidature.status) {
    case 'pending':
      return { label: 'En attente', kind: 'pending', lines: [`Candidature reçue le ${dayOf(candidature.created_at)}`] }
    case 'accepted': {
      const lines = place.accepted_at ? [`Acceptée le ${dayOf(place.accepted_at)}`] : []
      if (candidature.reconfirm_deadline && !options.deadlineShownElsewhere) {
        lines.push(`Doit confirmer sa place avant le ${formatBusinessShortDateTime(candidature.reconfirm_deadline)}`)
      }
      return { label: 'À reconfirmer', kind: 'dispute', lines }
    }
    case 'confirmed':
    case 'in_progress':
    case 'completed':
      return candidature.shipment?.recu_le ? visitedPlace(candidature) : waitingPlace(candidature, now)
    default:
      return null
  }
}
