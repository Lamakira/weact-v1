import { computed, type ComputedRef } from 'vue'
import { activeUpload, isClosedByDispute, type ActiveUpload } from '@/components/ugc/ugc'
import {
  currentDispute,
  isNotReceivedReported,
  isReceptionContested,
  type UgcDispute,
  type UgcDisputedDeal,
  type UgcDisputeParty,
} from '@/components/ugc/ugcDispute'
import type { Shipment } from '@/components/ugc/ugc'
import {
  type PausedVideo,
  disputeDealState,
  disputeReception,
  recordedUploadDeadline,
  type DisputeReader,
} from '@/components/ugc/ugcDisputeText'

/** Le deal et celui qui le regarde. Un deal pas encore chargé est un objet vide. */
export interface DealDisputeSource {
  role: UgcDisputeParty
  deal: UgcDisputedDeal
  /** Le statut du booking ou de la candidature permet encore d'avancer. */
  isActive: boolean
  dealNoun: DisputeReader['dealNoun']
  otherName: string | null
  isOtherDeleted?: boolean
  /** Rémunération que la Face attendait ; 0 ou null en produit seul. */
  expectedAmount: number | null
  /** Prestation en attente de passage, période finie. */
  isPeriodOver?: boolean
}

interface UseDealDisputeReturn {
  dispute: ComputedRef<UgcDispute | null>
  /** Vidéo que la Face doit envoyer ; null pour le Producteur. */
  pendingUpload: ComputedRef<ActiveUpload | null>
  /** Réception enregistrée par décision, Unboxing pas encore envoyé : la Face apprend ici son délai. */
  isRecordedUploadDue: ComputedRef<boolean>
  /** Litige ouvert, qui a clos le deal, ou dont la décision attend une vidéo : en tête de page. Sinon, une information. */
  isDisputeLeading: ComputedRef<boolean>
  /** Signalement ouvert, vu par la Face : « Produit reçu » passe dans la carte du litige, qu'il ferme. */
  isReportOpen: ComputedRef<boolean>
  /** Contestation ouverte : l'envoi de la vidéo se fait dans la carte du litige. */
  isUploadInDisputeCard: ComputedRef<boolean>
  disputeReader: ComputedRef<DisputeReader>
}

/**
 * Ce qu'une page de deal UGC lit de son litige, pour un booking comme pour une candidature. Tout
 * vient du bloc `ugc_dispute` et de l'envoi : aucun droit n'est déduit ici.
 */
export function useDealDispute(source: () => DealDisputeSource): UseDealDisputeReturn {
  const current = computed(source)
  const isFace = computed(() => current.value.role === 'face')
  const shipment = computed(() => current.value.deal.shipment)

  const dispute = computed(() => currentDispute(current.value.deal.ugc_dispute))
  const pendingUpload = computed(() =>
    isFace.value ? activeUpload(shipment.value, current.value.deal.deliverables) : null,
  )
  const isRecordedUploadDue = computed(() => isFace.value && recordedUploadDeadline(current.value.deal) !== null)
  const isDisputeLeading = computed(
    () =>
      dispute.value !== null
      && (dispute.value.status === 'open' || isClosedByDispute(shipment.value) || isRecordedUploadDue.value),
  )

  return {
    dispute,
    pendingUpload,
    isRecordedUploadDue,
    isDisputeLeading,
    isReportOpen: computed(() => isFace.value && isNotReceivedReported(dispute.value)),
    isUploadInDisputeCard: computed(() => isReceptionContested(dispute.value) && pendingUpload.value !== null),
    disputeReader: computed(() => ({
      role: current.value.role,
      otherName: current.value.otherName,
      isOtherDeleted: current.value.isOtherDeleted,
      dealState: disputeDealState(shipment.value, current.value.isActive),
      dealNoun: current.value.dealNoun,
      uploadDeadlineAt: pendingUpload.value?.deadlineAt ?? null,
      expectedAmount: current.value.expectedAmount,
      reception: disputeReception(shipment.value),
      isSuspended: current.value.deal.ugc_dispute?.is_suspended,
      isPeriodOver: current.value.isPeriodOver,
      pausedVideo: isFace.value ? pausedVideo(shipment.value) : null,
    })),
  }
}

/** Délais arrêtés (#314) : la vidéo attendue et le temps figé au signalement, tels que l'API les donne. */
function pausedVideo(shipment: Shipment | null | undefined): PausedVideo | null {
  if (!shipment?.deadlines_paused || shipment.paused_remaining_seconds == null) return null
  const label = shipment.tunnel_status === 'avis_pending' ? 'Vidéo Avis' : 'Vidéo Unboxing'
  return { label, remainingSeconds: shipment.paused_remaining_seconds }
}
