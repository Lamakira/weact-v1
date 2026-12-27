<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowLeft,
  Calendar,
  MapPin,
  Wallet,
  Users,
  Clock,
  UserCheck,
  Target,
  AlertCircle,
  Loader2,
  ShieldCheck,
} from 'lucide-vue-next'
import { useAuthStore } from '@/stores/auth'
import { useMissionDetail } from '@/features/mission/composables'
import { isPrestationMission, isUgcMission } from '@/features/mission/types'
import { UgcMissionPrestation, UgcMissionStats, UgcDeliverablesPreview } from '@/features/mission/components'
import { formatMissionDurationForDisplay } from '@/features/mission/constants/missionDuration'
import { ApplyToMissionModal } from '@/features/candidature/components'
import ConfirmModal from '@/components/ui/ConfirmModal.vue'
import ImageContractSignDialog from '@/features/imageContract/components/ImageContractSignDialog.vue'
import MissionImageTermsCard from '@/features/imageContract/components/MissionImageTermsCard.vue'
import { SIGNATURE_NAME_INVALID } from '@/features/imageContract/utils/signatureErrors'
import { faceMustSignMission } from '@/features/imageContract/utils/faceMustSign'
import type { ContractSummary, ImageSignature, SignatureSubmitOutcome } from '@/features/imageContract/types'
import { contrepartieLines, netLine } from '@/features/imageContract/utils/contrepartie'
import RatingDisplay from '@/components/RatingDisplay.vue'
import MissionApplyBlock from './MissionApplyBlock.vue'
import FaceMissionHub from './FaceMissionHub.vue'
import {
  candidatureDisputeAnchor,
  currentDispute,
  isClosedByDispute,
  isNotReceivedReported,
  otherParty,
  receiptConfirmationText,
  ugcCandidatureTunnelStep,
  UGC_UNBOXING_DAYS,
  UGC_PRESTATION_ON_SITE_DAYS,
  ProductPhotoGallery,
  ProductPhotosUpload,
  UgcValueQuestion,
  UgcReceptionNextSteps,
  UgcVisitConfirmDialog,
  type PriceValueAnswer,
  PriceProofList,
  UgcDisputeFormDialog,
  UgcDamageReportDialog,
  activeUpload,
  uploadMessages,
  verifiedProducerText,
  type UgcReportPayload,
  formulaBesideUgc,
} from '@/components/ugc'
import type { UgcDamagePayload, UgcPrestationDisputePayload } from '@/components/ugc/ugcDispute'
import { useCancelCandidature, useConfirmCandidature, useReconfirmCandidature } from '@/features/candidature/composables'
import { formatShortDate } from '@/features/candidature/utils/faceMissionHub'
import type { HubActionKey } from '@/features/candidature/utils/faceMissionHub'
import { authApi } from '@/features/auth/services/authApi'
import type { Face } from '@/features/auth/types'
import { useToast } from '@/composables/useToast'
import { agendaApi } from '@/features/agenda/services/agendaApi'
import { useDateChangeActions } from '@/features/dateChange/composables/useDateChangeActions'
import type { MissionDateDecision } from '@/features/dateChange/types'
import { useSubscriptionStatus } from '@/features/face/composables/useSubscriptionStatus'
import { useUgcShipment } from '@/composables/useUgcShipment'
import { useUgcDeliverable } from '@/composables/useUgcDeliverable'
import { useUgcDispute, type UgcDisputeResult } from '@/composables/useUgcDispute'

/**
 * LOGIC & STATE MANAGEMENT
 */
const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const toast = useToast()

const { mission, candidature, isLoading, error, notFound, ugcPaywall, ugcPaywallMessage, ugcSuspended, fetchMission, setCandidature } =
  useMissionDetail()

const isUgc = computed(() => mission.value !== null && isUgcMission(mission.value))
// Prestation (#334) : rien n'est envoyé, la fiche dit où et quand la Face vient.
const isPrestation = computed(() => mission.value !== null && isPrestationMission(mission.value))

// FR5 : Face non éligible → paywall /pricing (D-2.3.c ; replace = pas de boucle back)
watch(
  ugcPaywall,
  (blocked) => {
    if (blocked) {
      // `||` (pas `??`) : un message backend vide ne doit pas produire un toast vide
      if (ugcSuspended.value) {
        // Face abonnée mais suspendue : la page de suspension, pas les abonnements.
        toast.error(ugcPaywallMessage.value || 'Votre accès aux missions UGC est suspendu.')
        router.replace({ name: 'face-ugc-suspension' })
        return
      }
      toast.info(
        ugcPaywallMessage.value || "L'accès aux missions UGC est réservé aux Faces abonnées Pro ou Élite.",
      )
      router.replace({ name: 'pricing', query: { redirect: route.fullPath } })
    }
  },
  { immediate: true },
)

// Agenda : avertissement non bloquant quand le jour de tournage est marqué indisponible par la Face.
const shootDayBlocked = ref(false)
watch(
  () => mission.value?.date_tournage,
  async (date) => {
    shootDayBlocked.value = false
    const day = date?.slice(0, 10)
    if (!day) return
    try {
      const response = await agendaApi.getAgenda(day, day)
      if (mission.value?.date_tournage?.slice(0, 10) === day) {
        shootDayBlocked.value = response.data.unavailable_days.includes(day)
      }
    } catch {
      // L'avertissement est facultatif : en cas d'échec, la page reste inchangée.
    }
  },
  { immediate: true },
)

// Modal state
const isApplyModalOpen = ref(false)

// Cancel candidature
const {
  isCancelling,
  error: cancelError,
  successMessage: cancelSuccessMessage,
  cancelCandidature,
  reset: resetCancel,
} = useCancelCandidature()
const showCancelModal = ref(false)

// Reconfirmation UGC (8-3, D-8.3.d) — la candidature `accepted` repasse `confirmed`
// via l'endpoint dédié /face/candidatures/{id}/reconfirm (séparé du confirm cash).
const {
  isReconfirming,
  error: reconfirmError,
  errorCode: reconfirmErrorCode,
  reconfirmCandidature,
} = useReconfirmCandidature()

// Confirmation de participation (mission standard, candidature `accepted`) — lot C5 :
// faite directement depuis cette page, même endpoint que CandidatureCard.
const { isConfirming, error: confirmError, errorCode: confirmErrorCode, confirmCandidature } = useConfirmCandidature()
const showConfirmModal = ref(false)

// Contrat d'image (incrément 2) : mission à conditions + candidature retenue sans contrat ⇒ la Face signe
// pour confirmer ; la confirmation part alors de la fenêtre de signature au lieu de ConfirmModal.
const mustSign = computed(() => faceMustSignMission(mission.value, candidature.value))
const showSignDialog = ref(false)
const signAction = ref<'confirm' | 'reconfirm'>('confirm')

// Candidature engagée : la Face a accepté le deal (bandeau sans CTA ni annulation).
const ugcEngaged = computed(() =>
  isUgc.value && ['confirmed', 'in_progress', 'completed'].includes(candidature.value?.status ?? ''),
)

// Carte de suivi Face (3.4) — remplace le bandeau engagé dès qu'un shipment existe (D-3.4.f).
const candidatureShipment = computed(() => candidature.value?.shipment ?? null)
// Un deal clos par litige la garde : la candidature est annulée, le suivi du colis reste consultable.
const showFaceTrackingCard = computed(
  () =>
    candidatureShipment.value !== null
    && (ugcEngaged.value || (isUgc.value && isClosedByDispute(candidatureShipment.value))),
)
const ugcTrackingStep = computed(() =>
  ugcCandidatureTunnelStep(candidature.value?.status ?? '', candidatureShipment.value),
)

// Lien d'une notification vers le litige : la carte n'existe qu'une fois la mission chargée, donc
// après le défilement du routeur.
watch(
  [() => candidature.value?.id ?? null, () => route.hash],
  async ([id, hash]) => {
    if (id === null || hash !== `#${candidatureDisputeAnchor(id)}`) return
    await nextTick()
    document.getElementById(candidatureDisputeAnchor(id))?.scrollIntoView?.({ block: 'start' })
  },
  { immediate: true },
)

const showReceiptModal = ref(false)
// Photos de réception (spec réception) : 1-2 obligatoires avant de confirmer.
const receiptPhotos = ref<File[]>([])
/** Refus du serveur, lu dans la fenêtre : elle reste ouverte avec les photos et la réponse. */
const receiptFailure = ref<string | null>(null)
// Question de valeur (#317) : obligatoire si la mission est du nouveau régime.
const receiptValueAnswer = ref<PriceValueAnswer | null>(null)
const asksValue = computed(() => mission.value?.price_proof_required === true)
const canConfirmReceipt = computed(
  () => receiptPhotos.value.length > 0 && (!asksValue.value || receiptValueAnswer.value !== null),
)
const candidatureDispute = computed(() => currentDispute(candidature.value?.ugc_dispute))
const receiptModalMessage = computed(() => receiptConfirmationText(candidatureDispute.value))

function openReceiptModal(): void {
  receiptPhotos.value = []
  receiptValueAnswer.value = null
  receiptFailure.value = null
  showReceiptModal.value = true
}

function closeReceiptModal(): void {
  showReceiptModal.value = false
  receiptPhotos.value = []
  receiptValueAnswer.value = null
}

const {
  isSubmitting: isSubmittingReceipt,
  error: receiptError,
  errorCode: receiptErrorCode,
  confirmReceipt,
  confirmVisit,
} = useUgcShipment()

// Upload du livrable Unboxing (4.2) — miroir d'AC5, noms distincts du receipt.
const {
  isUploading: isUploadingDeliverable,
  uploadProgress,
  error: deliverableError,
  errorCode: deliverableErrorCode,
  uploadDeliverable,
} = useUgcDeliverable()

// Email verification resend state
const isResendingVerification = ref(false)
const isRefreshingGenderContext = ref(false)

const currentFaceId = computed(() => authStore.user?.userable?.id ?? '')

function hasFaceSexeField(userable: unknown): userable is Pick<Face, 'sexe'> {
  return typeof userable === 'object' && userable !== null && 'sexe' in userable
}

// Get mission ID from route params
const missionId = computed(() => {
  const id = route.params.id
  return typeof id === 'string' && id.trim().length > 0 ? id : null
})

// Contestation d'absence envoyée : on relit la mission pour récupérer l'état serveur.
async function handleAbsenceContested(): Promise<void> {
  if (missionId.value) await fetchMission(missionId.value)
}

/** Relecture en place : la page reste montée, avec sa position et son focus. */
async function refetchMission(): Promise<void> {
  if (missionId.value) await fetchMission(missionId.value, { silent: true })
}
const hubRef = ref<InstanceType<typeof FaceMissionHub> | null>(null)

/** La place prestation est fermée, ou ne se renonce plus (#337) : le bouton disparaît, le focus va au titre. */
async function handleRenounced(): Promise<void> {
  await refetchMission()
  await nextTick()
  hubRef.value?.focusTitle()
}

// Notation envoyée (lot C8) : le hub affiche déjà l'évaluation ; relecture silencieuse pour resynchroniser.
async function handleRated(): Promise<void> {
  toast.success('Merci, votre évaluation a été envoyée.')
  if (missionId.value) await fetchMission(missionId.value, { silent: true })
}

// Computed: Can the user apply? (must have verified email)
const canApply = computed(() => authStore.isEmailVerified)

// Candidatures réservées aux Faces abonnées (missions standard) : pas de flash du paywall
// tant que le statut d'abonnement n'est pas chargé (`data` null = inconnu).
const { data: subscriptionData, tier: subscriptionTier, fetchStatus: fetchSubscriptionStatus } =
  useSubscriptionStatus()
const isSubscriptionGated = computed(
  () =>
    subscriptionData.value !== null &&
    subscriptionTier.value === 'free' &&
    !isUgc.value,
)

function goToPricing(): void {
  router.push({ name: 'pricing', query: { redirect: route.fullPath } })
}

function handleSubscriptionRequired(message: string): void {
  closeApplyModal()
  toast.info(message)
  goToPricing()
}

const currentFaceSexe = computed<Face['sexe'] | undefined>(() => {
  if (!authStore.isFace) return undefined

  const userable = authStore.user?.userable
  if (userable === undefined || !hasFaceSexeField(userable)) return undefined

  return userable.sexe
})

const isGenderContextUnknown = computed((): boolean => {
  if (!mission.value) return false
  if (mission.value.genre_voulu === 'tous') return false
  return authStore.isFace && authStore.user?.userable !== undefined && currentFaceSexe.value === undefined
})

// Computed: Gender mismatch check
const isGenderMismatch = computed((): boolean => {
  if (!mission.value) return false
  const genreVoulu = mission.value.genre_voulu
  if (genreVoulu === 'tous') return false
  const faceSexe = currentFaceSexe.value
  if (faceSexe === undefined) return false
  if (faceSexe === null) return true
  return faceSexe !== genreVoulu
})

const genderContextMessage = computed((): string => {
  if (isRefreshingGenderContext.value) {
    return 'Vérification de votre profil en cours...'
  }

  return 'Impossible de vérifier votre genre pour le moment. Rechargez la page pour continuer.'
})

const genderMismatchMessage = computed((): string => {
  if (!mission.value) return ''
  const faceSexe = currentFaceSexe.value
  if (faceSexe === undefined) return ''
  if (faceSexe === null) {
    return 'Complétez votre profil (genre) pour postuler à cette mission.'
  }
  return `Cette mission recherche un profil ${mission.value.genre_voulu_label}. Votre genre ne correspond pas.`
})

// Computed helpers
/** Nom du Producteur ; null si l'API ne le donne pas. */
const producerKnownName = computed<string | null>(() => {
  const producer = mission.value?.producer
  if (producer?.type === 'agency' && producer.agency_name) {
    return producer.agency_name
  }
  return `${producer?.first_name || ''} ${producer?.last_name || ''}`.trim() || null
})
const producerName = computed(
  () => producerKnownName.value ?? (mission.value?.producer ? 'Producteur' : 'Producteur inconnu'),
)

const producerInitials = computed(() => {
  return producerName.value.charAt(0).toUpperCase()
})

const producerAvatarUrl = computed(() => {
  return mission.value?.producer?.profile_photo_url || mission.value?.producer?.thumbnail_url || null
})

const producerTypeLabel = computed(() => {
  if (!mission.value?.producer) return ''
  return mission.value.producer.type === 'agency' ? 'Agence' : 'Particulier'
})

// Producer rating data
const producerRating = computed(() => mission.value?.producer?.average_rating ?? null)
const producerRatingsCount = computed(() => mission.value?.producer?.ratings_count ?? 0)

/**
 * FORMAT HELPERS
 */
function formatDate(dateString: string): string {
  if (!dateString) return ''
  return new Intl.DateTimeFormat('fr-FR', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  }).format(new Date(dateString))
}

/**
 * ACTIONS
 */
function goBack(): void {
  if (window.history.length > 1) {
    router.back()
  } else {
    router.push({ name: 'face-missions' })
  }
}

function openApplyModal(): void {
  isApplyModalOpen.value = true
}

function closeApplyModal(): void {
  isApplyModalOpen.value = false
}

function handleApplySuccess(newCandidature: { id: string; status: string; status_label: string }): void {
  setCandidature({
    id: newCandidature.id,
    mission_id: missionId.value!,
    face_id: currentFaceId.value,
    status: newCandidature.status,
    status_label: newCandidature.status_label,
    message_motivation: null,
    created_at: new Date().toISOString(),
    updated_at: new Date().toISOString(),
  })
}

async function handleResendVerification(): Promise<void> {
  isResendingVerification.value = true
  try {
    const result = await authApi.resendVerificationEmail()
    if (result.sent) {
      toast.success('Un email de vérification a été envoyé.')
    } else if (result.verified) {
      toast.success('Votre email est déjà vérifié.')
      await authStore.refreshUser()
    }
  } catch (err) {
    if ((err as { response?: { status?: number } })?.response?.status === 429) {
      toast.warning('Veuillez patienter avant de renvoyer un email.')
    } else {
      toast.error("Impossible d'envoyer l'email. Veuillez réessayer.")
    }
  } finally {
    isResendingVerification.value = false
  }
}

/**
 * CANCEL CANDIDATURE
 */
function openCancelModal(): void {
  showCancelModal.value = true
}

function closeCancelModal(): void {
  showCancelModal.value = false
}

async function handleCancelConfirm(): Promise<void> {
  if (!candidature.value) return

  showCancelModal.value = false
  const success = await cancelCandidature(candidature.value.id)

  if (success) {
    toast.success(cancelSuccessMessage.value || 'Candidature annulée avec succès.')
    // Update the local candidature status so the UI reflects the change
    setCandidature({
      ...candidature.value,
      status: 'cancelled',
      status_label: 'Annulée',
      display_status: 'cancelled',
      display_status_label: 'Annulée',
    })
  } else {
    toast.error(cancelError.value || 'Erreur lors de l\'annulation')
  }

  resetCancel()
}

/**
 * UGC RECEIPT CONFIRMATION (3.4)
 */
async function handleConfirmReceipt(): Promise<void> {
  const shipment = candidatureShipment.value
  // Garde UI (bouton désactivé sans photo) + défense en profondeur (backend 1-2 photos).
  if (!shipment || !candidature.value || !canConfirmReceipt.value) return

  const photos = receiptPhotos.value
  // Ancien deal : appel inchangé, sans réponse.
  const valueAnswer = asksValue.value ? receiptValueAnswer.value : null
  const closesReport = isNotReceivedReported(candidatureDispute.value)
  receiptFailure.value = null

  const confirmed = valueAnswer
    ? await confirmReceipt(shipment.id, photos, valueAnswer)
    : await confirmReceipt(shipment.id, photos)
  if (confirmed) {
    closeReceiptModal()
    // Assignation locale via le setter existant (D-3.4.d) — le statut candidature ne bouge pas.
    // Snapshot relu après l'await : la ref peut avoir été remplacée/vidée pendant la requête.
    const current = candidature.value
    if (current) {
      setCandidature({
        ...current,
        shipment: confirmed.shipment,
        ...(confirmed.dispute ? { ugc_dispute: confirmed.dispute } : {}),
      })
    }
    if (closesReport) {
      // Cette confirmation ferme le litige : la mission entière change d'état, elle est relue.
      toast.success('Réception confirmée. Le litige est fermé.')
      await refetchMission()
    } else {
      toast.success(`Réception confirmée. Vous avez ${UGC_UNBOXING_DAYS} jours pour envoyer la vidéo Unboxing.`)
    }
    // « Produit reçu » a disparu : le focus va au suivi, où la vidéo est à envoyer.
    await nextTick()
    hubRef.value?.focusTracking()
    return
  }

  if (receiptErrorCode.value === 'ALREADY_RECEIVED') {
    // Multi-onglets : récupérer l'état réel (parité D-3.2.e).
    toast.info(receiptError.value || 'La réception de ce produit a déjà été confirmée.')
  } else {
    const message = receiptError.value || 'La réception n\'a pas pu être confirmée. Réessayez.'
    // Seul un refus du deal lui-même (clos par l'administrateur entre-temps) rend la page périmée.
    if (receiptErrorCode.value !== 'INVALID_STATUS' && showReceiptModal.value) {
      receiptFailure.value = message
      return
    }
    toast.error(message)
    if (receiptErrorCode.value !== 'INVALID_STATUS') return
  }
  closeReceiptModal()
  await refetchMission()
  await nextTick()
  hubRef.value?.focusDispute()
}

/** Confirmation de passage d'une prestation (#336, maquette R1) : même parcours que sur un booking. */
const showVisitDialog = ref(false)
const visitFailure = ref<string | null>(null)

function closeVisitDialog(): void {
  showVisitDialog.value = false
  visitFailure.value = null
}

async function handleConfirmVisit(payload: { photos: File[]; valueAnswer: PriceValueAnswer | null }): Promise<void> {
  const shipment = candidatureShipment.value
  if (!shipment) return
  visitFailure.value = null

  const confirmed = await confirmVisit(shipment.id, payload.photos, payload.valueAnswer)
  if (confirmed) {
    closeVisitDialog()
    // Relue après l'attente : la candidature peut avoir été remplacée pendant la requête.
    if (candidature.value) {
      setCandidature({
        ...candidature.value,
        shipment: confirmed.shipment,
        ...(confirmed.dispute ? { ugc_dispute: confirmed.dispute } : {}),
      })
    }
    toast.success(`Passage confirmé. Vous avez ${UGC_PRESTATION_ON_SITE_DAYS}\u00A0jours pour envoyer la vidéo sur place.`)
  } else if (receiptErrorCode.value === 'ALREADY_VISITED' || receiptErrorCode.value === 'INVALID_STATUS') {
    // Déjà confirmé (autre onglet) ou place changée entre-temps : la page est périmée.
    closeVisitDialog()
    toast.info(receiptError.value || 'Votre passage est déjà confirmé.')
    await refetchMission()
  } else {
    // Hors de la période ou envoi refusé : la fenêtre reste ouverte, les photos choisies aussi.
    visitFailure.value = receiptError.value || 'Le passage n\'a pas pu être confirmé. Réessayez.'
    return
  }
  // « Confirmer mon passage » a disparu : le focus va au suivi, où la vidéo est à envoyer.
  await nextTick()
  hubRef.value?.focusTracking()
}

/**
 * Signalement d'un produit non reçu (#274) : le droit vient de `ugc_dispute.report`.
 */
const {
  isReporting,
  reportErrors,
  reportFailure,
  report: reportNotReceived,
  isReportingDamage,
  damageErrors,
  damageFailure,
  reportDamage,
  isReportingPrestation,
  prestationErrors,
  prestationFailure,
  reportPrestation,
  isWithdrawing: isWithdrawingDispute,
  withdrawFailure: disputeWithdrawFailure,
  withdraw: withdrawDispute,
} = useUgcDispute()
const showReportDialog = ref(false)
const showDamageDialog = ref(false)
const showNotProvidedDialog = ref(false)
/** Vidéo attendue et son échéance, pour dire à la Face le temps que son signalement mettra en pause. */
const damageVideo = computed(() => {
  const upload = activeUpload(candidatureShipment.value, candidature.value?.deliverables ?? [])
  return upload ? { kind: upload.kind === 'avis' ? 'Avis' : 'Unboxing', deadlineAt: upload.deadlineAt } : null
})

async function handleReportNotReceived(payload: UgcReportPayload): Promise<void> {
  if (!candidature.value) return
  await applyDisputeResult(await reportNotReceived('candidature', candidature.value.id, payload))
}

/** Produit abîmé ou différent (#314) : les délais du colis s'arrêtent, la mission est relue. */
async function handleReportDamage(payload: UgcDamagePayload): Promise<void> {
  if (!candidature.value) return
  await applyDisputeResult(await reportDamage('candidature', candidature.value.id, payload), true)
}

/** Prestation non assurée (#340) : relue, car la date de renoncement disparaît pendant le litige. */
async function handleReportNotProvided(payload: UgcPrestationDisputePayload): Promise<void> {
  if (!candidature.value) return
  await applyDisputeResult(await reportPrestation('not_provided', candidature.value.id, payload, 'candidature'), true)
}

/** La Face retire son signalement : ses délais reprennent, ou son passage peut de nouveau se confirmer. */
async function handleWithdrawDispute(): Promise<void> {
  const dispute = candidatureDispute.value
  if (!dispute) return
  await applyDisputeResult(await withdrawDispute(dispute.id, 'face'), true)
}

async function applyDisputeResult(result: UgcDisputeResult, reloadShipment = false): Promise<void> {
  if (result.kind === 'retry') return // l'erreur est dans la fenêtre, la saisie est gardée
  showReportDialog.value = false
  showDamageDialog.value = false
  showNotProvidedDialog.value = false
  // Relue après l'attente : la candidature peut avoir été remplacée pendant la requête.
  if (candidature.value && result.context) setCandidature({ ...candidature.value, ugc_dispute: result.context })
  if (result.kind === 'saved') {
    toast.success(result.message)
    if (reloadShipment) await refetchMission()
  } else {
    toast.error(result.message)
    await refetchMission()
  }
  // Le bouton d'origine a disparu : le focus suit l'information qui le remplace.
  await nextTick()
  hubRef.value?.focusDispute()
}

/**
 * UGC DELIVERABLE UPLOAD (4.2) — miroir d'AC5 (booking), refetch via fetchMission.
 */
async function handleUploadDeliverable(file: File): Promise<void> {
  const shipment = candidatureShipment.value
  if (!shipment) return

  // Lu avant l'envoi : c'est la vidéo attendue à ce moment qui est nommée.
  const expectedKind = activeUpload(shipment, candidature.value?.deliverables ?? [])?.kind ?? 'unboxing'
  const messages = uploadMessages(expectedKind, isPrestation.value)
  const deliverable = await uploadDeliverable(shipment.id, file)
  if (deliverable) {
    toast.success(uploadMessages(deliverable.kind === 'avis' ? 'avis' : 'unboxing', isPrestation.value).uploaded)
    if (missionId.value) await fetchMission(missionId.value) // D-4.2.d
    return
  }
  if (deliverableErrorCode.value === 'ALREADY_UPLOADED') {
    toast.info(deliverableError.value || messages.alreadyUploaded)
    if (missionId.value) await fetchMission(missionId.value)
    return
  }
  if (deliverableErrorCode.value === 'INVALID_STATUS') {
    toast.error(deliverableError.value || "La vidéo ne peut pas être déposée dans l'état actuel de ce deal.")
    if (missionId.value) await fetchMission(missionId.value)
    return
  }
  toast.error(deliverableError.value || messages.failed)
}

/** Message d'une place UGC confirmée ; celui d'une prestation vient du serveur. */
function reconfirmedMessage(serverMessage: string | undefined): string {
  return isPrestation.value
    ? serverMessage || 'Place confirmée. Fixez votre créneau dans la conversation.'
    : 'Participation reconfirmée — le producteur va expédier votre produit'
}

/**
 * UGC RECONFIRMATION (8-3, D-8.3.d/f) — accepted → confirmed.
 */
async function handleReconfirm(): Promise<void> {
  if (!candidature.value || !missionId.value) return

  const result = await reconfirmCandidature(candidature.value.id)
  if (result) {
    toast.success(reconfirmedMessage(result.message))
    await fetchMission(missionId.value) // D-8.3.f : refetch (pas setCandidature)
    return
  }

  toast.error(reconfirmError.value || (isPrestation.value ? 'Impossible de confirmer votre place.' : 'Impossible de reconfirmer votre participation.'))
}

/**
 * CONFIRMATION DE PARTICIPATION (lot C5) — accepted → confirmed (mission standard).
 */
const confirmModalMessage = computed(() => {
  const date = formatShortDate(mission.value?.date_tournage)
  return `Vous vous engagez à être au tournage${date ? ` le ${date}` : ''}. En cas d’empêchement, prévenez le producteur au plus vite.`
})

async function handleConfirmParticipation(): Promise<void> {
  showConfirmModal.value = false
  if (!candidature.value || !missionId.value) return

  const result = await confirmCandidature(candidature.value.id)
  if (result) {
    toast.success('Participation confirmée. Le chat est ouvert.')
  } else {
    toast.error(confirmError.value || 'Impossible de confirmer votre participation.')
  }
  // Relecture silencieuse (sans spinner) : la barre d'étapes s'anime vers l'état réel du serveur,
  // y compris après un échec (état changé entre-temps, multi-onglets).
  await fetchMission(missionId.value, { silent: true })
}

// Résumé du contrat affiché à la Face dans la fenêtre de signature.
const signSummary = computed<ContractSummary>(() => {
  const m = mission.value
  const terms = m?.image_terms
  let contrepartie: string[]
  let net: string | null = null
  if (m && isUgc.value) {
    const hybrid = m.type_compensation === 'hybrid'
    contrepartie = contrepartieLines({
      kind: hybrid ? 'ugc_hybrid' : 'ugc_product',
      nom_produit: m.nom_produit,
      valeur_produit: m.valeur_produit ?? 0,
      cachet: hybrid ? m.montant_remuneration : null,
      prestation: isPrestation.value,
    })
    // Produit seul : pas de net en argent.
    if (hybrid) net = netLine(candidature.value?.montant_face_recoit)
  } else {
    contrepartie = contrepartieLines({ kind: 'cash', cachet: m?.budget })
    net = netLine(candidature.value?.montant_face_recoit)
  }
  return {
    projet: m?.titre ?? '',
    finalite: terms?.finalite ?? '',
    supports: terms?.supports.map((support) => support.label) ?? [],
    territoire: terms?.territoire.label ?? '',
    dureeAnnees: terms?.duree_annees ?? 1,
    contrepartie,
    net,
  }
})

const faceSignerName = computed<string>(() => {
  const userable = authStore.user?.userable as { prenom?: string; nom?: string } | null | undefined
  return `${userable?.prenom ?? ''} ${userable?.nom ?? ''}`.trim()
})

async function submitSignature(signature: ImageSignature): Promise<SignatureSubmitOutcome> {
  if (!candidature.value || !missionId.value) return { ok: false }

  const isReconfirm = signAction.value === 'reconfirm'
  const result = isReconfirm
    ? await reconfirmCandidature(candidature.value.id, signature)
    : await confirmCandidature(candidature.value.id, signature)

  if (result) {
    showSignDialog.value = false
    toast.success(
      isReconfirm
        ? reconfirmedMessage(result.message)
        : 'Participation confirmée. Le chat est ouvert.',
    )
    await fetchMission(missionId.value, { silent: true })
    return { ok: true }
  }

  const code = (isReconfirm ? reconfirmErrorCode.value : confirmErrorCode.value) ?? null
  const message = isReconfirm ? reconfirmError.value : confirmError.value
  // Hors erreur de signature, l'état serveur a pu changer (multi-onglets) : relecture silencieuse.
  if (!(code ?? '').startsWith('SIGNATURE_CODE') && code !== 'BIRTH_DATE_REQUIRED' && code !== SIGNATURE_NAME_INVALID) {
    await fetchMission(missionId.value, { silent: true })
  }
  return { ok: false, code, message }
}

// Changement de date du tournage (mission payée) : confirmer la nouvelle date ou quitter la mission.
const { isSubmitting: isRespondingDateChange, error: dateChangeError, respondMission } = useDateChangeActions()

const hubBusy = computed(
  () => isConfirming.value || isReconfirming.value || isCancelling.value || isRespondingDateChange.value,
)

async function handleDateChangeRespond(decision: MissionDateDecision): Promise<void> {
  if (!candidature.value || !missionId.value) return

  const result = await respondMission(candidature.value.id, decision)
  if (result) {
    toast.success(
      result.message
        || (decision === 'confirm' ? 'Nouvelle date confirmée.' : 'Vous avez quitté la mission. Aucune pénalité appliquée.'),
    )
  } else {
    toast.error(dateChangeError.value || 'Impossible d’enregistrer votre réponse.')
  }
  // Relecture silencieuse : l'état réel (confirmée, retirée, date déjà prise) vient du serveur.
  await fetchMission(missionId.value, { silent: true })
}

function handleHubAction(key: HubActionKey): void {
  switch (key) {
    case 'confirm':
      if (mustSign.value) {
        signAction.value = 'confirm'
        showSignDialog.value = true
      } else {
        showConfirmModal.value = true
      }
      break
    case 'reconfirm':
      if (mustSign.value) {
        signAction.value = 'reconfirm'
        showSignDialog.value = true
      } else {
        void handleReconfirm()
      }
      break
    case 'cancel':
      openCancelModal()
      break
    case 'chat':
      if (candidature.value?.conversation_id) {
        router.push({ name: 'face-conversation', params: { conversationId: candidature.value.conversation_id } })
      }
      break
    case 'browse':
      router.push({ name: 'face-missions' })
      break
  }
}

/**
 * APPLY BLOCK PROPS
 *
 * Regroupe l'état consommé par MissionApplyBlock (avant candidature) pour le `v-bind` aux deux
 * emplacements (sidebar sticky desktop + barre fixe mobile) sans répéter les props à la main. Purement présentationnel — aucune logique
 * nouvelle, juste un miroir des computeds/refs existants. `mission.value!` :
 * le composant n'est rendu que dans la branche `v-else-if="mission"`.
 */
const applyBlockProps = computed(() => ({
  mission: mission.value!,
  canApply: canApply.value,
  isSubscriptionGated: isSubscriptionGated.value,
  isResendingVerification: isResendingVerification.value,
  isGenderContextUnknown: isGenderContextUnknown.value,
  isRefreshingGenderContext: isRefreshingGenderContext.value,
  genderContextMessage: genderContextMessage.value,
  isGenderMismatch: isGenderMismatch.value,
  genderMismatchMessage: genderMismatchMessage.value,
}))

/**
 * LIFECYCLE
 */
onMounted(() => {
  void fetchSubscriptionStatus()

  if (isGenderContextUnknown.value) {
    isRefreshingGenderContext.value = true

    authStore.refreshUser()
      .finally(() => {
        isRefreshingGenderContext.value = false
      })
  }

  if (missionId.value) {
    fetchMission(missionId.value)
  }
})
</script>

<template>
  <div>
    <!-- Back Button -->
    <div class="mb-6">
      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-lg border border-border bg-card px-3 py-2 text-xs min-[376px]:text-sm font-medium transition-colors hover:bg-muted"
        @click="goBack"
      >
        <ArrowLeft class="h-4 w-4" />
        Retour aux missions
      </button>
    </div>

    <!-- Jour de tournage marqué indisponible dans l'agenda : avertissement, sans effet sur la candidature -->
    <div
      v-if="shootDayBlocked && !isLoading"
      class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-800"
      data-testid="mission-day-blocked-notice"
    >
      Vous avez marqué ce jour comme indisponible dans votre agenda.
      <button
        type="button"
        class="ml-1 font-semibold underline underline-offset-2"
        data-testid="mission-day-blocked-link"
        @click="router.push({ name: 'face-agenda' })"
      >
        Ouvrir mon agenda
      </button>
    </div>

    <!-- Loading State -->
    <div
      v-if="isLoading"
      class="flex flex-col items-center justify-center py-24"
    >
      <Loader2 class="h-12 w-12 animate-spin text-primary" />
      <p class="mt-4 text-xs min-[376px]:text-sm text-muted-foreground">Chargement de la mission...</p>
    </div>

    <!-- Not Found State -->
    <div
      v-else-if="notFound"
      class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-muted py-24 text-center"
    >
      <div class="mb-4 rounded-full bg-muted p-4">
        <AlertCircle class="h-10 w-10 text-muted-foreground" />
      </div>
      <h3 class="text-lg min-[376px]:text-xl font-bold text-foreground">Mission introuvable</h3>
      <p class="mt-2 max-w-xs text-xs min-[376px]:text-sm text-muted-foreground">
        Cette mission n'existe pas ou n'est plus disponible.
      </p>
      <button
        type="button"
        class="mt-6 inline-flex items-center gap-2 rounded-lg border border-border bg-card px-6 py-2 text-xs min-[376px]:text-sm font-medium transition-colors hover:bg-muted"
        @click="goBack"
      >
        <ArrowLeft class="h-4 w-4" />
        Retour aux missions
      </button>
    </div>

    <!-- Error State -->
    <div
      v-else-if="error"
      class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-destructive/20 bg-destructive/5 py-24 text-center"
    >
      <div class="mb-4 rounded-full bg-destructive/10 p-4 text-destructive">
        <AlertCircle class="h-10 w-10" />
      </div>
      <h3 class="text-lg min-[376px]:text-xl font-bold text-foreground">Oups ! Une erreur est survenue</h3>
      <p class="mt-2 max-w-xs text-xs min-[376px]:text-sm text-muted-foreground">
        Impossible de charger les détails de la mission.
      </p>
      <p class="mt-2 text-xs min-[376px]:text-sm text-destructive">{{ error }}</p>
      <button
        type="button"
        class="mt-6 inline-flex items-center gap-2 rounded-lg border border-border bg-card px-6 py-2 text-xs min-[376px]:text-sm font-medium transition-colors hover:bg-muted"
        @click="goBack"
      >
        <ArrowLeft class="h-4 w-4" />
        Retour aux missions
      </button>
    </div>

    <!-- Candidature posée : la page mission devient le point central de la Face (lot C5) -->
    <FaceMissionHub
      v-else-if="mission && candidature"
      ref="hubRef"
      :mission="mission"
      :candidature="candidature"
      :is-ugc="isUgc"
      :producer-name="producerName"
      :busy="hubBusy"
      :must-sign="mustSign"
      :show-face-tracking-card="showFaceTrackingCard"
      :candidature-shipment="candidatureShipment"
      :ugc-tracking-step="ugcTrackingStep"
      :is-submitting-receipt="isSubmittingReceipt"
      :is-uploading-deliverable="isUploadingDeliverable"
      :upload-progress="uploadProgress"
      @action="handleHubAction"
      @confirm-receipt="openReceiptModal"
      @confirm-visit="showVisitDialog = true"
      :is-withdrawing-dispute="isWithdrawingDispute"
      :dispute-withdraw-failure="disputeWithdrawFailure"
      @report-not-received="showReportDialog = true"
      @report-damaged="showDamageDialog = true"
      @report-not-provided="showNotProvidedDialog = true"
      @withdraw-dispute="handleWithdrawDispute"
      @upload="handleUploadDeliverable"
      @contested="handleAbsenceContested"
      @renounced="handleRenounced"
      @rated="handleRated"
      @date-change-respond="handleDateChangeRespond"
    />

    <!-- Mission Detail Content (avant candidature) -->
    <div v-else-if="mission">
      <!-- En-tête pleine largeur (au-dessus de la grille) -->
      <div class="mb-6">
        <div class="mb-3 flex flex-wrap items-center gap-2">
          <span
            class="inline-flex items-center rounded-full bg-primary/10 px-3 py-1 text-xs min-[376px]:text-sm font-medium text-primary"
          >
            {{ mission.type_mission === 'autre' && mission.type_mission_autre ? `Autre : ${mission.type_mission_autre}` : mission.type_mission_label }}
          </span>
          <span
            v-if="isUgc && mission.type_compensation_label"
            class="inline-flex items-center rounded-full bg-muted px-3 py-1 text-xs min-[376px]:text-sm font-medium text-muted-foreground"
            data-testid="ugc-compensation-tag"
          >
            {{ formulaBesideUgc(mission.type_compensation_label) }}
          </span>
          <span
            v-if="isUgc && !isPrestation"
            class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-700"
          >
            <ShieldCheck class="h-3.5 w-3.5" aria-hidden="true" />
            Dotation réglée via WeAct
          </span>
        </div>
        <h1 class="text-xl min-[376px]:text-2xl sm:text-3xl font-bold text-foreground">
          {{ mission.titre }}
        </h1>
        <p v-if="isPrestation" class="mt-1.5 text-xs min-[376px]:text-sm text-gray-500">
          {{ producerName }} · {{ verifiedProducerText(true) }}
        </p>
        <p v-else class="mt-1.5 text-xs min-[376px]:text-sm text-gray-400">
          Publiée le {{ formatDate(mission.created_at) }} · {{ producerName }}
        </p>
      </div>

      <!-- Grille 2 colonnes : contenu (gauche) + carte d'action sticky (droite).
           `items-start` est indispensable au fonctionnement du sticky. `pb-28`
           réserve l'espace de la barre d'action fixe mobile (retirée dès qu'on a
           déjà postulé — l'état passe alors inline dans la colonne de gauche). -->
      <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start pb-28 lg:pb-0">
        <!-- COLONNE GAUCHE : contenu défilable -->
        <div class="lg:col-span-7 xl:col-span-8 space-y-5">
          <!-- Mobile : stats + producteur compact remontés en tête (signal de confiance ;
               sur desktop ils vivent dans la carte d'action / la sidebar) -->
          <div class="space-y-4 lg:hidden">
            <UgcMissionStats
              v-if="isUgc"
              :valeur-produit="mission.valeur_produit"
              :montant-remuneration="mission.montant_remuneration"
              :nombre-videos="mission.nombre_videos"
              :prestation="isPrestation"
            />
            <router-link
              v-if="mission.producer?.slug"
              :to="`/producers/${mission.producer.slug}`"
              class="flex items-center gap-3 rounded-xl border border-gray-100 bg-white p-3 shadow-sm transition-colors hover:bg-muted/30"
              :aria-label="`Voir le profil de ${producerName}`"
            >
              <div class="h-10 w-10 flex-shrink-0 overflow-hidden rounded-full bg-muted">
                <img v-if="producerAvatarUrl" :src="producerAvatarUrl" :alt="producerName" class="h-full w-full object-cover" />
                <div v-else class="flex h-full w-full items-center justify-center bg-primary/10 text-sm font-bold uppercase text-primary">{{ producerInitials }}</div>
              </div>
              <div class="min-w-0 flex-1">
                <p class="text-sm font-semibold text-gray-900 truncate">{{ producerName }}</p>
                <RatingDisplay :average-rating="producerRating" :review-count="producerRatingsCount" />
              </div>
              <span v-if="isUgc" class="flex flex-shrink-0 items-center gap-1 text-[10px] font-medium text-primary">
                <ShieldCheck class="h-3 w-3" aria-hidden="true" />
                Vérifié
              </span>
            </router-link>
            <div v-else class="flex items-center gap-3 rounded-xl border border-gray-100 bg-white p-3 shadow-sm">
              <div class="h-10 w-10 flex-shrink-0 overflow-hidden rounded-full bg-muted">
                <img v-if="producerAvatarUrl" :src="producerAvatarUrl" :alt="producerName" class="h-full w-full object-cover" />
                <div v-else class="flex h-full w-full items-center justify-center bg-primary/10 text-sm font-bold uppercase text-primary">{{ producerInitials }}</div>
              </div>
              <div class="min-w-0 flex-1">
                <p class="text-sm font-semibold text-gray-900 truncate">{{ producerName }}</p>
                <RatingDisplay :average-rating="producerRating" :review-count="producerRatingsCount" />
              </div>
              <span v-if="isUgc" class="flex flex-shrink-0 items-center gap-1 text-[10px] font-medium text-primary">
                <ShieldCheck class="h-3 w-3" aria-hidden="true" />
                Vérifié
              </span>
            </div>
          </div>

          <!-- Brief / Description -->
          <section class="rounded-2xl border border-gray-100 bg-white p-4 min-[376px]:p-6 shadow-sm">
            <h2 class="mb-2.5 text-sm font-semibold text-gray-900">{{ isUgc ? 'Brief' : 'Description' }}</h2>
            <p class="whitespace-pre-line text-sm leading-relaxed text-gray-600">{{ mission.description }}</p>
          </section>

          <UgcMissionPrestation
            v-if="isPrestation"
            class="rounded-2xl border border-gray-100 bg-white p-4 min-[376px]:p-6 shadow-sm"
            :mission="mission"
          />

          <!-- Utilisation de l'image : conditions vues avant de candidater (mission à conditions) -->
          <MissionImageTermsCard v-if="mission.image_terms" :terms="mission.image_terms" />

          <!-- Photos produit (spec photos produit) — URLs publiques directes ;
               aucune section sans photo (missions pré-deploy) -->
          <section
            v-if="isUgc && mission.product_photos?.length"
            class="rounded-2xl border border-gray-100 bg-white p-4 min-[376px]:p-6 shadow-sm"
          >
            <h2 class="mb-2.5 text-sm font-semibold text-gray-900">Photos du produit</h2>
            <ProductPhotoGallery :photos="mission.product_photos" />
          </section>

          <!-- Preuve de prix (#315) : vue une fois la conversation ouverte ; rien pour une mission créée avant -->
          <section
            v-if="isUgc && mission.price_proofs?.length"
            class="rounded-2xl border border-gray-100 bg-white p-4 min-[376px]:p-6 shadow-sm"
            aria-labelledby="mission-price-proof-title"
          >
            <h2 id="mission-price-proof-title" class="mb-2.5 text-sm font-semibold text-gray-900">Preuve de prix</h2>
            <PriceProofList :proofs="mission.price_proofs" :owner-name="producerKnownName" title="" />
          </section>

          <!-- Livrables UGC -->
          <UgcDeliverablesPreview v-if="isUgc" :nombre-videos="mission.nombre_videos" :prestation="isPrestation" />

          <!-- Détails de la mission (champs de tournage masqués pour l'UGC : valeurs null) -->
          <section class="rounded-2xl border border-gray-100 bg-white p-4 min-[376px]:p-6 shadow-sm">
            <h2 class="mb-4 text-sm font-semibold text-gray-900">Détails de la mission</h2>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
              <!-- Date de tournage (masquée pour l'UGC) -->
              <div v-if="!isUgc" class="flex items-start gap-3 rounded-xl bg-gray-50 p-3.5">
                <span class="flex-shrink-0 rounded-lg bg-primary/10 p-2 text-primary">
                  <Calendar class="h-[18px] w-[18px]" />
                </span>
                <div>
                  <p class="text-[10px] uppercase tracking-wider text-gray-500">Date de tournage</p>
                  <p class="text-sm font-medium text-gray-900">{{ formatDate(mission.date_tournage) }}</p>
                </div>
              </div>

              <!-- Lieu (masqué pour l'UGC) -->
              <div v-if="!isUgc" class="flex items-start gap-3 rounded-xl bg-gray-50 p-3.5">
                <span class="flex-shrink-0 rounded-lg bg-primary/10 p-2 text-primary">
                  <MapPin class="h-[18px] w-[18px]" />
                </span>
                <div>
                  <p class="text-[10px] uppercase tracking-wider text-gray-500">Lieu</p>
                  <p class="text-sm font-medium text-gray-900">{{ mission.lieu }}</p>
                </div>
              </div>

              <!-- Rémunération (masquée pour l'UGC : dérivée serveur, la grille stats est canonique) -->
              <div v-if="!isUgc" class="flex items-start gap-3 rounded-xl bg-gray-50 p-3.5">
                <span class="flex-shrink-0 rounded-lg bg-primary/10 p-2 text-primary">
                  <Wallet class="h-[18px] w-[18px]" />
                </span>
                <div>
                  <p class="text-[10px] uppercase tracking-wider text-gray-500">Rémunération proposée</p>
                  <p class="text-sm font-medium text-gray-900">{{ formatMoney(mission.budget) }}</p>
                </div>
              </div>

              <!-- Nombre de Faces -->
              <div class="flex items-start gap-3 rounded-xl bg-gray-50 p-3.5">
                <span class="flex-shrink-0 rounded-lg bg-primary/10 p-2 text-primary">
                  <Users class="h-[18px] w-[18px]" />
                </span>
                <div>
                  <p class="text-[10px] uppercase tracking-wider text-gray-500">Faces recherchées</p>
                  <p class="text-sm font-medium text-gray-900">{{ mission.nombre_faces_voulu }} Face{{ mission.nombre_faces_voulu > 1 ? 's' : '' }}</p>
                </div>
              </div>

              <!-- Durée (masquée pour l'UGC) -->
              <div v-if="!isUgc" class="flex items-start gap-3 rounded-xl bg-gray-50 p-3.5">
                <span class="flex-shrink-0 rounded-lg bg-primary/10 p-2 text-primary">
                  <Clock class="h-[18px] w-[18px]" />
                </span>
                <div>
                  <p class="text-[10px] uppercase tracking-wider text-gray-500">Durée</p>
                  <p class="text-sm font-medium text-gray-900">{{ formatMissionDurationForDisplay(mission.duree) }}</p>
                </div>
              </div>

              <!-- Genre voulu -->
              <div class="flex items-start gap-3 rounded-xl bg-gray-50 p-3.5">
                <span class="flex-shrink-0 rounded-lg bg-primary/10 p-2 text-primary">
                  <UserCheck class="h-[18px] w-[18px]" />
                </span>
                <div>
                  <p class="text-[10px] uppercase tracking-wider text-gray-500">Genre recherché</p>
                  <p class="text-sm font-medium text-gray-900">{{ mission.genre_voulu_label }}</p>
                </div>
              </div>

              <!-- Date limite candidature -->
              <div class="flex items-start gap-3 rounded-xl bg-gray-50 p-3.5">
                <span class="flex-shrink-0 rounded-lg bg-primary/10 p-2 text-primary">
                  <Target class="h-[18px] w-[18px]" />
                </span>
                <div>
                  <p class="text-[10px] uppercase tracking-wider text-gray-500">Date limite</p>
                  <p class="text-sm font-medium text-gray-900">{{ formatDate(mission.date_limite_candidature) }}</p>
                </div>
              </div>
            </div>
          </section>

          <!-- Profil recherché -->
          <section class="rounded-2xl border border-gray-100 bg-white p-4 min-[376px]:p-6 shadow-sm">
            <h2 class="mb-2.5 text-sm font-semibold text-gray-900">Profil recherché</h2>
            <p class="whitespace-pre-line text-sm leading-relaxed text-gray-600">{{ mission.profil_recherche }}</p>
          </section>
        </div>

        <!-- COLONNE DROITE : carte d'action sticky (desktop uniquement) -->
        <aside class="hidden lg:col-span-5 lg:block xl:col-span-4">
          <div class="sticky top-6 space-y-4">
            <!-- Carte d'action : stats/budget + infos clés + zone Postuler -->
            <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
              <UgcMissionStats
                v-if="isUgc"
                class="mb-4"
                :valeur-produit="mission.valeur_produit"
                :montant-remuneration="mission.montant_remuneration"
                :nombre-videos="mission.nombre_videos"
                :prestation="isPrestation"
              />

              <dl class="mb-4 space-y-2 text-sm">
                <div v-if="!isUgc" class="flex items-center justify-between">
                  <dt class="text-gray-500">Rémunération</dt>
                  <dd class="font-medium text-gray-900">{{ formatMoney(mission.budget) }}</dd>
                </div>
                <div class="flex items-center justify-between">
                  <dt class="text-gray-500">Faces recherchées</dt>
                  <dd class="font-medium text-gray-900">{{ mission.nombre_faces_voulu }} Face{{ mission.nombre_faces_voulu > 1 ? 's' : '' }}</dd>
                </div>
                <div class="flex items-center justify-between">
                  <dt class="text-gray-500">Genre</dt>
                  <dd class="font-medium text-gray-900">{{ mission.genre_voulu_label }}</dd>
                </div>
                <div class="flex items-center justify-between">
                  <dt class="text-gray-500">Date limite</dt>
                  <dd class="font-medium text-gray-900">{{ formatDate(mission.date_limite_candidature) }}</dd>
                </div>
              </dl>

              <div class="mb-4 h-px w-full bg-gray-100"></div>

              <MissionApplyBlock
                v-bind="applyBlockProps"
                @apply="openApplyModal"
                @resend-verification="handleResendVerification"
                @view-pricing="goToPricing"
              />
            </div>

            <!-- Carte producteur -->
            <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
              <h2 class="mb-3 text-xs font-semibold uppercase tracking-wider text-gray-500">Producteur</h2>
              <router-link
                v-if="mission.producer?.slug"
                :to="`/producers/${mission.producer.slug}`"
                class="-m-1 flex items-center gap-3 rounded-lg p-1 transition-colors hover:bg-muted/50"
                :aria-label="`Voir le profil de ${producerName}`"
              >
                <div class="h-11 w-11 flex-shrink-0 overflow-hidden rounded-full border border-border bg-muted">
                  <img v-if="producerAvatarUrl" :src="producerAvatarUrl" :alt="producerName" class="h-full w-full object-cover" />
                  <div v-else class="flex h-full w-full items-center justify-center bg-primary/10 text-base font-bold uppercase text-primary">{{ producerInitials }}</div>
                </div>
                <div class="min-w-0">
                  <p class="truncate text-sm font-semibold text-gray-900">{{ producerName }}</p>
                  <p class="text-xs text-gray-400">{{ producerTypeLabel }}</p>
                  <RatingDisplay :average-rating="producerRating" :review-count="producerRatingsCount" />
                </div>
              </router-link>
              <div v-else class="flex items-center gap-3">
                <div class="h-11 w-11 flex-shrink-0 overflow-hidden rounded-full border border-border bg-muted">
                  <img v-if="producerAvatarUrl" :src="producerAvatarUrl" :alt="producerName" class="h-full w-full object-cover" />
                  <div v-else class="flex h-full w-full items-center justify-center bg-primary/10 text-base font-bold uppercase text-primary">{{ producerInitials }}</div>
                </div>
                <div class="min-w-0">
                  <p class="truncate text-sm font-semibold text-gray-900">{{ producerName }}</p>
                  <p class="text-xs text-gray-400">{{ producerTypeLabel }}</p>
                  <RatingDisplay :average-rating="producerRating" :review-count="producerRatingsCount" />
                </div>
              </div>
              <p v-if="isUgc" class="mt-3 flex items-center gap-1.5 text-xs font-medium text-primary" data-testid="ugc-verified-producer">
                <ShieldCheck class="h-3.5 w-3.5" aria-hidden="true" />
                {{ verifiedProducerText(isPrestation) }}
              </p>
            </div>
          </div>
        </aside>
      </div>

      <!-- Barre d'action fixe en bas (mobile) — CTA toujours visible avant candidature.
           z-30 < menu mobile (z-40/z-50) → bien recouvert à l'ouverture. -->
      <div
        class="fixed inset-x-0 bottom-0 z-30 border-t border-gray-100 bg-white/95 px-4 pt-3 pb-7 backdrop-blur lg:hidden"
      >
        <MissionApplyBlock
          v-bind="applyBlockProps"
          @apply="openApplyModal"
          @resend-verification="handleResendVerification"
          @view-pricing="goToPricing"
        />
      </div>
    </div>

    <!-- Apply Modal -->
    <ApplyToMissionModal
      v-if="mission"
      :is-open="isApplyModalOpen"
      :mission-id="mission.id"
      :mission-title="mission.titre"
      :producer-name="mission.producer && producerName !== 'Producteur' ? producerName : null"
      @close="closeApplyModal"
      @success="handleApplySuccess"
      @subscription-required="handleSubscriptionRequired"
    />

    <!-- Signature du contrat d'image (Face) : la confirmation part depuis cette fenêtre -->
    <ImageContractSignDialog
      v-if="mission?.image_terms"
      flow="mission"
      :is-open="showSignDialog"
      role="face"
      :summary="signSummary"
      :default-name="faceSignerName"
      :candidature-id="candidature?.id"
      :product-only="mission.type_compensation === 'product'"
      :prestation="isPrestation"
      :requires-guardian="mission.image_terms.requires_guardian === true"
      :account-email="authStore.user?.email ?? ''"
      :submit="submitSignature"
      @close="showSignDialog = false"
    />

    <!-- Confirmation de participation (lot C5) -->
    <ConfirmModal
      :is-open="showConfirmModal"
      title="Confirmer votre participation ?"
      :message="confirmModalMessage"
      confirm-text="Je confirme"
      cancel-text="Pas maintenant"
      variant="warning"
      compact-motion
      @confirm="handleConfirmParticipation"
      @cancel="showConfirmModal = false"
    />

    <!-- Cancel Confirmation Modal -->
    <ConfirmModal
      :is-open="showCancelModal"
      title="Annuler cette candidature ?"
      message="Cette action est définitive. Vous ne pourrez pas postuler à nouveau pour cette mission."
      confirm-text="Oui, annuler"
      cancel-text="Non, garder"
      variant="warning"
      @confirm="handleCancelConfirm"
      @cancel="closeCancelModal"
    />

    <!-- Signalement d'un produit non reçu : reste monté, une relecture ne perd pas le brouillon -->
    <UgcDisputeFormDialog
      v-if="mission && candidatureShipment"
      :is-open="showReportDialog"
      :subtitle="[mission.nom_produit, producerKnownName].filter(Boolean).join(' · ')"
      :not-received="{
        shipment: candidatureShipment,
        producerName: otherParty({ role: 'face', otherName: producerKnownName }).inline,
      }"
      :is-submitting="isReporting"
      :server-errors="reportErrors"
      :failure="reportFailure"
      @close="showReportDialog = false"
      @submit-report="handleReportNotReceived"
    />

    <!-- Confirmation de passage (prestation #336, maquette R1) -->
    <UgcVisitConfirmDialog
      v-if="mission && isPrestation && candidatureShipment"
      :is-open="showVisitDialog"
      :subtitle="[mission.nom_produit, producerKnownName].filter(Boolean).join(' · ')"
      :producer-name="producerKnownName"
      :declared-value="mission.valeur_produit ?? null"
      :asks-value="asksValue"
      :is-submitting="isSubmittingReceipt"
      :failure="visitFailure"
      @close="closeVisitDialog"
      @submit="handleConfirmVisit"
    />

    <!-- Prestation non assurée (#340, maquette R2) : reste montée pour la même raison -->
    <UgcDisputeFormDialog
      v-if="mission && isPrestation && candidatureShipment"
      :is-open="showNotProvidedDialog"
      :subtitle="[mission.nom_produit, producerKnownName].filter(Boolean).join(' · ')"
      :prestation="{
        kind: 'not_provided',
        otherName: otherParty({ role: 'face', otherName: producerKnownName }).inline,
        deadlineAt: candidature?.ugc_dispute?.not_provided?.deadline_at ?? null,
        isPlace: true,
        atHome: mission.prestation_location === 'at_face_home',
      }"
      :is-submitting="isReportingPrestation"
      :server-errors="prestationErrors"
      :failure="prestationFailure"
      @close="showNotProvidedDialog = false"
      @submit-prestation="handleReportNotProvided"
    />

    <!-- Signalement d'un produit abîmé ou différent (#314) : reste monté pour la même raison -->
    <UgcDamageReportDialog
      v-if="mission && candidatureShipment"
      :is-open="showDamageDialog"
      :subtitle="[mission.nom_produit, producerKnownName].filter(Boolean).join(' · ')"
      :producer-name="otherParty({ role: 'face', otherName: producerKnownName }).inline"
      :deadline-at="candidature?.ugc_dispute?.damage?.deadline_at ?? null"
      :video="damageVideo"
      :is-submitting="isReportingDamage"
      :server-errors="damageErrors"
      :failure="damageFailure"
      @close="showDamageDialog = false"
      @submit="handleReportDamage"
    />

    <!-- Confirmation « Produit reçu » (3.4, D-3.4.c) — state dédié, chrono 7j irréversible.
         Spec réception : 1-2 photos du produit reçu obligatoires avant de confirmer. -->
    <ConfirmModal
      :is-open="showReceiptModal"
      title="Confirmer la réception ?"
      :message="receiptModalMessage"
      :confirm-text="asksValue ? 'Confirmer la réception' : 'Oui, j\'ai reçu le produit'"
      :cancel-text="asksValue ? 'Annuler' : 'Pas encore'"
      variant="warning"
      :confirm-disabled="!canConfirmReceipt"
      :submitting="isSubmittingReceipt"
      :error="receiptFailure"
      @confirm="handleConfirmReceipt"
      @cancel="closeReceiptModal"
    >
      <ProductPhotosUpload
        v-model="receiptPhotos"
        :max-photos="2"
        title="Photos du produit reçu"
        hint="(obligatoire, 1 à 2)"
      />
      <UgcValueQuestion
        v-if="asksValue && mission"
        v-model="receiptValueAnswer"
        class="mt-5"
        :producer-name="producerKnownName"
        :declared-value="mission.valeur_produit ?? null"
      />
      <UgcReceptionNextSteps class="mt-5" />
    </ConfirmModal>
  </div>
</template>
