<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  ArrowLeft,
  Calendar,
  Clock,
  Film,
  Lock,
  MapPin,
  MessageSquare,
  Wallet,
  Loader2,
  AlertCircle,
  AlertTriangle,
  CheckCircle,
  XCircle,
  Star,
  Package,
  PackageCheck,
  Images,
  Play,
  Gift,
  CalendarDays,
  UploadCloud,
  MapPinCheck,
} from 'lucide-vue-next'
import { useAuthStore } from '@/stores/auth'
import PushMomentCard from '@/features/notification/components/PushMomentCard.vue'
import { useBookingDetail, useBookingActions } from '@/features/booking/composables'
import { useBookingRealtime } from '@/features/booking/composables/useBookingRealtime'
import {
  PaymentOverlay,
  BookingPricingBreakdown,
  BookingChat,
  CancellationDialog,
  BookingRatingForm,
  BookingSwap,
  BookingStepsBar,
  BookingNextBlock,
  BookingOtherPartyCard,
  BookingPrimaryAction,
  BookingActionBar,
} from '@/features/booking/components'
import {
  BookingStatus,
  CHAT_VIEW_STATUSES,
  UGC_CHAT_VIEW_STATUSES,
  getCancellationReasonLabel,
  isCancellableBy,
  isClosedWithoutVideos,
  type Booking,
  type BookingCancellationPayload,
  type BookingStatusType,
  type BookingRating,
  type BookingPrimaryActionModel,
} from '@/features/booking/types'
import {
  UgcPaymentOverlay,
  CommissionBreakdown,
  UgcFaceRewardSummary,
  UgcEngagementModal,
  UgcBookingTimeline,
  isClosedByDispute,
  UgcShipmentForm,
  UgcShipmentTrackingCard,
  UgcFaceTrackingCard,
  UgcFaceUploadPanel,
  UgcReceptionContestCard,
  UgcDisputeCard,
  UgcDisputeFormDialog,
  UgcDamageReportDialog,
  DISPUTE_ANCHOR,
  contestBlockedText,
  type UgcContestPayload,
  type UgcReportPayload,
  UgcLateReceipt,
  otherParty,
  receiptConfirmationText,
  ProductPhotoGallery,
  ProductPhotosUpload,
  UgcValueQuestion,
  UgcReceptionNextSteps,
  type PriceValueAnswer,
  PriceProofList,
  UgcPrestationSummary,
  UgcPriceReviewNotice,
  UgcPriceReviewResubmitDialog,
  PRICE_REVIEW_INTENT_QUERY,
  isHeldForPriceReview,
  currentDispute,
  isNotProvidedReported,
  priceReviewIntentFrom,
  resubmitPriceReview,
  splitResubmitError,
  type PriceReviewResubmitPayload,
  UgcVisitConfirmDialog,
  UgcVisitConfirmedCard,
  UGC_PRESTATION_ON_SITE_DAYS,
  ugcTunnelStep,
  activeUpload,
  uploadMessages,
  UGC_UNBOXING_DAYS,
  type ConfirmShipmentPayload,
} from '@/components/ugc'
import ConfirmModal from '@/components/ui/ConfirmModal.vue'
import DateChangeDialog from '@/features/dateChange/components/DateChangeDialog.vue'
import BookingDateChangeBlock from '@/features/dateChange/components/BookingDateChangeBlock.vue'
import { useDateChangeActions } from '@/features/dateChange/composables/useDateChangeActions'
import type { BookingDateDecision } from '@/features/dateChange/types'
import ImageContractSignDialog from '@/features/imageContract/components/ImageContractSignDialog.vue'
import ImageContractCard from '@/features/imageContract/components/ImageContractCard.vue'
import type { ContractSummary, ImageSignature, SignatureSubmitOutcome } from '@/features/imageContract/types'
import { contrepartieLines, netLine } from '@/features/imageContract/utils/contrepartie'
import { useToast } from '@/composables/useToast'
import { useSharedNow } from '@/composables/useSharedNow'
import { usePaymentReturn } from '@/composables/usePaymentReturn'
import PaymentReturnBanner from '@/components/payment/PaymentReturnBanner.vue'
import { useUgcShipment, type UgcConfirmation } from '@/composables/useUgcShipment'
import { useUgcDeliverable } from '@/composables/useUgcDeliverable'
import { useDealDispute } from '@/composables/useDealDispute'
import { useUgcDispute, type UgcDisputeResult } from '@/composables/useUgcDispute'
import type {
  UgcDamagePayload,
  UgcPrestationDisputeKind,
  UgcPrestationDisputePayload,
} from '@/components/ugc/ugcDispute'
import { formatBookingDeadline } from '@/features/booking/utils/formatBookingDeadline'
import {
  bookingAmountLabels,
  buildBookingView,
  hasUgcPay,
  ugcDue,
  nextCountdownLabel,
  isOtherDeleted,
  isPrestationOver,
  otherKnownName,
  isBookingClosed,
  formatShortDate,
  visitPeriod,
  visitPhase,
  type AnnouncedAction,
  type BookingRole,
} from '@/features/booking/utils/bookingPresentation'
import { CONTACT_DETAILS_MESSAGE, containsContactDetails } from '@/lib/contactDetails'

const route = useRoute()
const router = useRouter()
const toast = useToast()

const authStore = useAuthStore()
const isFace = computed(() => authStore.user?.userable_type === 'Face')
const currentUserId = computed(() => authStore.user?.id ?? 0)

const { booking, isLoading, error, notFound, fetchBooking, refresh } = useBookingDetail()
const {
  isAccepting,
  isRefusing,
  isConfirming,
  isCancelling,
  isReportingNoShow,
  isContesting,
  error: actionError,
  errorCode: actionErrorCode,
  errorStatus: actionErrorStatus,
  accept,
  refuse,
  confirm,
  cancel,
  reportNoShow,
  contest,
  clearError,
} = useBookingActions()

// Payment overlay state
const showPaymentOverlay = ref(false)

// UGC commission payment tunnel (Producer view of a pending UGC booking).
const showUgcPaymentOverlay = ref(false)
const canPayUgcCommission = computed<boolean>(
  () =>
    !isFace.value
    && booking.value?.type_contenu === 'UGC'
    && booking.value?.status === BookingStatus.PENDING
    && !isHeldForPriceReview(booking.value),
)
/** Montant demandé par le paiement, annoncé à l'identique par le bouton. */
const ugcPayableAmount = computed<number>(
  () => booking.value?.montant_total_producteur ?? booking.value?.commission_ugc ?? 0,
)
const ugcHasPay = computed<boolean>(() => booking.value !== null && hasUgcPay(booking.value))

// Demande sans preuve de prix retenue par l'admin (#316) : pas de commission tant qu'elle n'est
// pas validée ; le Producteur joint une preuve, corrige et renvoie, ou annule.
const priceReview = computed<'pending' | 'refused' | null>(() => {
  const current = booking.value
  if (isFace.value || current?.status !== BookingStatus.PENDING) return null
  return isHeldForPriceReview(current) ? current.price_review_status : null
})
const priceReviewDialogMode = ref<'add-proof' | 'resubmit' | null>(null)
const isResubmittingPriceReview = ref(false)
const priceReviewFailure = ref<string | null>(null)
const priceReviewDescriptionError = ref<string | null>(null)

function openPriceReviewDialog(mode: 'add-proof' | 'resubmit'): void {
  priceReviewFailure.value = null
  priceReviewDescriptionError.value = null
  priceReviewDialogMode.value = mode
}

async function handlePriceReviewResubmit(payload: PriceReviewResubmitPayload): Promise<void> {
  if (!booking.value || isResubmittingPriceReview.value) return
  isResubmittingPriceReview.value = true
  priceReviewFailure.value = null
  priceReviewDescriptionError.value = null
  try {
    const updated = await resubmitPriceReview<Booking>('booking', booking.value.id, payload)
    booking.value = updated
    priceReviewDialogMode.value = null
    toast.success(
      isHeldForPriceReview(updated)
        ? 'Demande renvoyée. Un administrateur la vérifie avant de l’envoyer.'
        : `Demande renvoyée. Vous pouvez régler ${ugcDue(updated).the}.`,
    )
  } catch (error) {
    const refusal = splitResubmitError(error, 'La demande n’a pas pu être renvoyée. Réessayez.')
    priceReviewFailure.value = refusal.failure
    priceReviewDescriptionError.value = refusal.description
  } finally {
    isResubmittingPriceReview.value = false
  }
}

// UGC engagement modal (2.4) — règles + chronos avant l'accept d'un booking UGC.
const showEngagementModal = ref(false)
// Récapitulatif avant d'accepter un booking cash (lot D9) : s'ouvre avant toute requête.
const showAcceptDialog = ref(false)
const acceptConfirmButton = ref<HTMLButtonElement | null>(null)

// Autorisation d'image : un booking à contrat que la Face n'a pas encore signé s'accepte
// depuis la fenêtre de signature (après le récapitulatif ou l'engagement UGC).
const imageContract = computed(() => booking.value?.image_contract ?? null)
const needsFaceSignature = computed<boolean>(
  () => isFace.value && imageContract.value?.status === 'awaiting_face',
)
const showSignDialog = ref(false)

// Expédition UGC (3.2) — panneau écran 4A + tracking Producteur.
const {
  isSubmitting: isSubmittingShipment,
  error: shipmentError,
  errorCode: shipmentErrorCode,
  confirmShipment,
  confirmReceipt,
  confirmVisit,
} = useUgcShipment()

// Upload du livrable Unboxing (4.2) — sibling de useUgcShipment, noms distincts
// pour ne pas collisionner avec l'état receipt (isSubmittingShipment).
const {
  isUploading: isUploadingDeliverable,
  uploadProgress,
  error: deliverableError,
  errorCode: deliverableErrorCode,
  uploadDeliverable,
} = useUgcDeliverable()

const isUgc = computed(() => booking.value?.type_contenu === 'UGC')
// Booking prestation (#319) : rien à expédier, la Face passe pendant la période de validité.
const isPrestation = computed(() => isUgc.value && booking.value?.ugc_nature === 'prestation')
// Commission UGC déjà réglée côté Producteur : le récap n'affiche plus « À payer maintenant ».
const ugcCommissionPaid = computed(() =>
  ['commission_paid', 'accepted', 'completed'].includes(booking.value?.status ?? ''),
)

const ugcTimelineCurrent = computed(() =>
  booking.value ? ugcTunnelStep(booking.value.status, booking.value.shipment ?? null) : 0,
)

// Carte de suivi Face (3.4) — remplace la timeline H dès qu'un shipment existe (D-3.4.e).
const showReceiptModal = ref(false)
// Photos de réception (spec réception) : 1-2 obligatoires avant de confirmer.
const receiptPhotos = ref<File[]>([])
/** Refus du serveur, lu dans la fenêtre : elle reste ouverte avec les photos et la réponse. */
const receiptFailure = ref<string | null>(null)
// Question de valeur (#317) : obligatoire sur un deal du nouveau régime.
const receiptValueAnswer = ref<PriceValueAnswer | null>(null)
const asksValue = computed(() => booking.value?.price_proof_required === true)
const canConfirmReceipt = computed(
  () => receiptPhotos.value.length > 0 && (!asksValue.value || receiptValueAnswer.value !== null),
)
// Prestation (#320) : la même carte, sans colis ; elle porte « Confirmer mon passage ».
const showFaceTrackingCard = computed(
  () => isFace.value && isUgc.value && !!booking.value?.shipment,
)
// Deal clos par litige : les étapes ne mènent plus nulle part, la carte de suivi suffit.
const isDealClosedByDispute = computed(() => isClosedByDispute(booking.value?.shipment))
const receiptModalMessage = computed(() => receiptConfirmationText(ugcDispute.value))

function openReceiptModal(): void {
  receiptPhotos.value = []
  receiptValueAnswer.value = null
  receiptFailure.value = null
  showReceiptModal.value = true
}

function closeReceiptModal(): void {
  showReceiptModal.value = false
  receiptPhotos.value = []
}

// Confirmation de passage d'une prestation (#320, maquette F2).
const showVisitDialog = ref(false)
const visitFailure = ref<string | null>(null)
/** Son signalement « prestation non assurée » est ouvert : le passage ne se confirme plus (#321). */
const isVisitBlocked = computed(() => isNotProvidedReported(currentDispute(booking.value?.ugc_dispute)))
// Seulement sur un deal en cours : un booking annulé ou clos garde son envoi en attente de passage.
const isAwaitingVisit = computed(
  () => isFace.value
    && isPrestation.value
    && booking.value?.status === BookingStatus.ACCEPTED
    && booking.value.shipment?.tunnel_status === 'awaiting_visit'
    && !isClosedWithoutVideos(booking.value),
)

/** Le passage se confirme seulement pendant la période de validité, aux jours du Bénin. */
const canConfirmVisit = computed(
  () => isAwaitingVisit.value
    && !isVisitBlocked.value
    && !!booking.value
    && visitPhase(booking.value, nowTimestamp.value) === 'open',
)

// Chat (3.1 AC8) : l'UGC ouvre à Accepted ; le cash garde sa constante (D-3.2.d).
const canShowChat = computed(() => {
  if (!booking.value) return false
  return isUgc.value
    ? UGC_CHAT_VIEW_STATUSES.includes(booking.value.status)
    : CHAT_VIEW_STATUSES.includes(booking.value.status)
})

// Panneau écran 4A : Producteur, deal accepté, pas encore expédié.
const canConfirmShipment = computed(
  () =>
    !isFace.value
    && isUgc.value
    && !isPrestation.value
    && booking.value?.status === BookingStatus.ACCEPTED
    && !booking.value?.shipment,
)

// Refuse dialog state
const showRefuseDialog = ref(false)
const refuseReason = ref('')
// Erreurs de validation serveur (422) affichées sous le champ des dialogues de refus / annulation.
const refuseFieldError = ref<string | null>(null)
const cancelFieldError = ref<string | null>(null)
// Refus possible uniquement avant paiement (messagerie fermée) : pas de coordonnées dans la raison (lot B12).
const refuseContactError = computed<string | null>(() =>
  containsContactDetails(refuseReason.value) ? CONTACT_DETAILS_MESSAGE : null,
)
const showReasonField = ref(false)

// Cancellation dialog state
const showCancellationDialog = ref(false)
// No-show dialog state
const showNoShowDialog = ref(false)
// Contest dialog state (Face — fenêtre de contestation 72 h)
const showContestDialog = ref(false)
const contestMessage = ref('')
const CONTEST_MIN_LENGTH = 10
const CONTEST_MAX_LENGTH = 1000
const nowTimestamp = useSharedNow()

// Booking route param uses the public UUID (legacy numeric IDs remain supported by the API).
const bookingId = computed(() => {
  const id = route.params.id
  return typeof id === 'string' && id.length > 0 ? id : null
})

const bookingRealtimeChannelKey = computed(() => booking.value?.realtime_channel_key ?? null)

// Producer data from booking
const producerName = computed(() => {
  const producer = booking.value?.producer
  if (!producer?.userable) return 'Producteur'
  const userable = producer.userable as { display_name?: string }
  return userable.display_name || 'Producteur'
})

const faceName = computed(() => {
  const face = booking.value?.face
  if (!face?.userable) return 'Face'
  const userable = face.userable as { prenom?: string; nom?: string; username?: string }
  const fullName = `${userable.prenom ?? ''} ${userable.nom ?? ''}`.trim()
  return fullName || userable.username || 'Face'
})

const ratedName = computed(() => (isFace.value ? producerName.value : faceName.value))

// Consigne « adresse de livraison » en tête du chat : UGC accepté, produit pas encore expédié.
const showAddressHint = computed(
  () => isUgc.value && booking.value?.status === 'accepted' && !booking.value?.shipment,
)

// Lot C6 : la page parle au rôle de celui qui regarde (titre, pastille, « Et ensuite ? », étapes).
const role = computed<BookingRole>(() => (isFace.value ? 'face' : 'producer'))
const view = computed(() => (booking.value ? buildBookingView(booking.value, role.value, nowTimestamp.value) : null))
// Libellés du bloc d'argent (cash) : « À payer » / « Vous recevrez » seulement tant que l'argent est à venir.
const amountLabels = computed(() =>
  booking.value
    ? bookingAmountLabels(booking.value, role.value)
    : { title: '', total: '', tone: 'due' as const },
)
const nextCountdown = computed<string | null>(() =>
  view.value ? nextCountdownLabel(view.value.next, nowTimestamp.value) : null,
)

// Litige UGC (#272) : tout vient du bloc `ugc_dispute` ; la page ne déduit aucun droit.
const {
  dispute: ugcDispute,
  isRecordedUploadDue,
  isDisputeLeading,
  isReportOpen,
  isUploadInDisputeCard,
  disputeReader,
} = useDealDispute(() => ({
  role: role.value,
  deal: booking.value ?? {},
  isActive: booking.value?.status === BookingStatus.ACCEPTED,
  dealNoun: 'booking',
  otherName: booking.value ? otherKnownName(booking.value, role.value) : null,
  isOtherDeleted: booking.value ? isOtherDeleted(booking.value, role.value) : false,
  expectedAmount: booking.value?.montant_face_recoit ?? null,
  isPeriodOver: !!booking.value && ['over', 'closing'].includes(visitPhase(booking.value, nowTimestamp.value) ?? ''),
}))
const receptionContest = computed(() => booking.value?.ugc_dispute?.contest ?? null)
const canContestReception = computed(() => receptionContest.value?.allowed === true)
/** Colis en route, rien n'est signalé : la Face confirme la réception ou signale qu'il n'est pas arrivé. */
const isAwaitingReceipt = computed(
  () =>
    isFace.value
    && isUgc.value
    && booking.value?.status === BookingStatus.ACCEPTED
    && booking.value.shipment?.tunnel_status === 'shipped'
    && !isDisputeLeading.value,
)
const hasLeadZone = computed(() => isDisputeLeading.value || canContestReception.value || isAwaitingReceipt.value)
/** Colonne latérale vide : elle laisserait un blanc à côté ou au-dessus des détails. */
const hasSideColumn = computed(
  () => !hasLeadZone.value || !isUgc.value || !!booking.value?.image_contract,
)
// Délai d'annulation de la Face (fourni par le backend) : sans échéance connue, on laisse le backend trancher.
const faceCancelDeadline = computed<Date | null>(() => {
  const raw = booking.value?.face_cancellation_deadline
  return raw ? new Date(raw) : null
})

const isFaceCancelWindowOpen = computed(
  () => faceCancelDeadline.value === null || nowTimestamp.value < faceCancelDeadline.value.getTime(),
)

const formattedFaceCancelDeadline = computed(() =>
  faceCancelDeadline.value
    ? new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }).format(
        faceCancelDeadline.value,
      )
    : '',
)

// La Face voit le délai (avant) ou l'explication (après) tant que le statut reste annulable.
const showFaceCancelInfo = computed(
  () => !!booking.value && isFace.value && faceCancelDeadline.value !== null
    && isCancellableBy('face', booking.value),
)

const canCancelBooking = computed(
  () =>
    !!booking.value
    && isCancellableBy(role.value, booking.value)
    && (!isFace.value || isFaceCancelWindowOpen.value),
)

// Pas d'heure de tournage : les règles « jour J » se calculent en jours UTC (fuseau de l'application).
const DAY_MS = 24 * 60 * 60 * 1000

function startOfUtcDay(isoDate: string): number {
  const date = new Date(isoDate)
  return Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate())
}

// No-show report visibility (Producer only, paid or confirmed by Face, from the day AFTER the shoot day)
const canReportNoShow = computed(() => {
  if (!booking.value) return false
  if (isFace.value) return false
  if (booking.value.type_contenu === 'UGC') return false
  if (booking.value.status !== BookingStatus.PAID && booking.value.status !== BookingStatus.CONFIRMED_BY_FACE) return false
  if (!booking.value.date_debut) return false
  return nowTimestamp.value >= startOfUtcDay(booking.value.date_debut) + DAY_MS
})

// Producer cancelling a paid booking from the shoot day: funds held 72 h instead of an immediate refund.
const isLateProducerCancel = computed(() => {
  if (!booking.value || isFace.value) return false
  if (booking.value.status !== BookingStatus.PAID || !booking.value.date_debut) return false
  return nowTimestamp.value >= startOfUtcDay(booking.value.date_debut)
})

// Règlement en attente : absence signalée / annulation tardive, fenêtre de 72 h non tranchée.
const isPendingSettlement = computed(
  () =>
    !!booking.value
    && (booking.value.status === BookingStatus.NO_SHOW || booking.value.status === BookingStatus.CANCELLED_BY_PRODUCER)
    && !!booking.value.settlement_due_at
    && !booking.value.dispute_resolved_at,
)

const isDisputed = computed(() => isPendingSettlement.value && !!booking.value?.disputed_at)

const settlementDueLabel = computed(() => {
  const due = booking.value?.settlement_due_at
  if (!due) return ''
  return new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short' }).format(new Date(due))
})

// Délai écoulé, non contesté : le règlement automatique part au prochain passage du job horaire.
const isWindowOver = computed(
  () =>
    isPendingSettlement.value
    && !booking.value?.disputed_at
    && new Date(booking.value?.settlement_due_at ?? 0).getTime() <= nowTimestamp.value,
)

const canContest = computed(
  () =>
    isFace.value
    && isPendingSettlement.value
    && !booking.value?.disputed_at
    && new Date(booking.value?.settlement_due_at ?? 0).getTime() > nowTimestamp.value,
)

const disputeOutcomeLabel = computed<string | null>(() => {
  const current = booking.value
  if (!current?.dispute_resolved_at || !current.dispute_outcome) return null

  const contested = !!current.disputed_at
  // Deuxième personne pour le lecteur ; sans contestation, aucun administrateur n'est intervenu.
  if (current.dispute_outcome === 'favor_face') {
    return isFace.value
      ? 'L\'administrateur a tranché en votre faveur : le paiement vous est versé.'
      : 'L\'administrateur a tranché en faveur de la Face : le paiement lui est versé.'
  }
  if (isFace.value) {
    return contested
      ? 'L\'administrateur a tranché en faveur du Producteur.'
      : 'Délai de contestation écoulé : le Producteur a été remboursé.'
  }
  return contested
    ? 'L\'administrateur a tranché en votre faveur : vous avez été remboursé.'
    : 'Aucune contestation : vous avez été remboursé.'
})

const canSubmitContest = computed(() => {
  const length = contestMessage.value.trim().length
  return length >= CONTEST_MIN_LENGTH && length <= CONTEST_MAX_LENGTH && !isContesting.value
})

// Confirm button visibility and label (role-aware)
const confirmLabel = computed<string | null>(() => {
  const status = booking.value?.status as BookingStatusType | undefined
  if (status === BookingStatus.PAID) return 'Confirmer la réalisation'
  // Face sees "Confirmer aussi" when Producer already confirmed
  if (isFace.value && status === BookingStatus.CONFIRMED_BY_PRODUCER) return 'Confirmer aussi'
  // Producer sees "Confirmer aussi" when Face already confirmed
  if (!isFace.value && status === BookingStatus.CONFIRMED_BY_FACE) return 'Confirmer aussi'
  return null
})

// Lot B10 : échéances fournies par le backend tant que la demande attend une réponse
// (Face) ou le règlement de la commission UGC (Producer). Masquées une fois dépassées.
const responseDeadlineText = computed<string | null>(() => {
  const raw = booking.value?.face_response_deadline
  if (!raw || booking.value?.status !== BookingStatus.PENDING) return null
  if (new Date(raw).getTime() <= nowTimestamp.value) return null
  const label = formatBookingDeadline(raw)
  return isFace.value
    ? `Répondez avant le ${label}, sinon la demande expire.`
    : `La Face a jusqu'au ${label} pour répondre à votre demande.`
})

const ugcCommissionDeadlineText = computed<string | null>(() => {
  const raw = booking.value?.ugc_commission_payment_deadline
  if (!raw || booking.value?.status !== BookingStatus.PENDING) return null
  if (new Date(raw).getTime() <= nowTimestamp.value) return null
  const label = formatBookingDeadline(raw)
  const due = ugcDue(booking.value).the
  return isFace.value
    ? `Le Producteur doit régler ${due} avant le ${label}, sinon la demande expire.`
    : `Réglez ${due} avant le ${label}, sinon la demande expire.`
})

const isBeforeShootingDate = computed<boolean>(() => {
  if (!booking.value?.date_debut) return false
  return new Date(booking.value.date_debut).getTime() > nowTimestamp.value
})

// Lot B11 : échéance fournie par le backend (source unique) ; repli
// sur le calcul local pour une réponse qui ne la porterait pas.
const paymentDeadline = computed<Date | null>(() => {
  if (booking.value?.payment_deadline) return new Date(booking.value.payment_deadline)
  if (!booking.value?.accepted_at) return null
  return new Date(new Date(booking.value.accepted_at).getTime() + 24 * 60 * 60 * 1000)
})

const shouldShowPaymentDeadline = computed<boolean>(() => {
  // UGC (2.4) : aucun paiement cash n'est attendu après acceptation.
  // Lot B11 : la Face voit aussi l'échéance (le chat s'ouvre au paiement).
  return booking.value?.status === BookingStatus.ACCEPTED
    && booking.value?.type_contenu !== 'UGC'
    && !!booking.value.accepted_at
})

const isPaymentOverdue = computed<boolean>(() => {
  if (!paymentDeadline.value) return false
  return paymentDeadline.value.getTime() <= nowTimestamp.value
})

const formattedPaymentDeadline = computed<string>(() => {
  if (!paymentDeadline.value) return ''
  return formatBookingDeadline(paymentDeadline.value.toISOString())
})

// Lot B11 : le bouton « Payer maintenant » disparaît à l'échéance exacte, sans attendre
// le prochain tic de la minute (le backend refuse tout paiement à partir de cet instant).
let paymentDeadlineTimer: ReturnType<typeof setTimeout> | null = null

function clearPaymentDeadlineTimer(): void {
  if (paymentDeadlineTimer !== null) {
    clearTimeout(paymentDeadlineTimer)
    paymentDeadlineTimer = null
  }
}

watch(
  paymentDeadline,
  (deadline) => {
    clearPaymentDeadlineTimer()
    if (!deadline) return
    const delay = deadline.getTime() - Date.now()
    // setTimeout plafonne à ~24,8 jours ; l'échéance de paiement est à 24 h au plus.
    if (delay <= 0 || delay > 2 * 24 * 60 * 60 * 1000) return
    paymentDeadlineTimer = setTimeout(() => {
      nowTimestamp.value = Date.now()
    }, delay)
  },
  { immediate: true },
)

// Lot C6 : UNE action principale par état (en haut à droite, ou dans la barre collée en bas
// sur téléphone). Les actions secondaires (refuser, signaler une absence, contester…)
// restent disponibles dans la page, en retrait. Premier cas qui s'applique, dans l'ordre.
/** Le serveur refuse une prestation dont la période est finie : la demande ne peut plus qu'être refusée. */
const canAccept = computed(() => booking.value?.can_accept === true && !isPrestationOver(booking.value, nowTimestamp.value))

const primaryAction = computed<BookingPrimaryActionModel | null>(() => {
  const current = booking.value
  if (!current) return null

  // Demande retenue par l'admin (#316) : la corriger, ou y joindre une preuve.
  if (priceReview.value === 'refused') {
    return { key: 'price-review-resubmit', label: 'Corriger et renvoyer', testid: 'price-review-primary' }
  }
  if (priceReview.value === 'pending') {
    return { key: 'price-review-add-proof', label: 'Ajouter une preuve de prix', kind: 'ghost', testid: 'price-review-primary' }
  }
  if (current.can_pay && !isPaymentOverdue.value) {
    return { key: 'pay', label: `Payer ${formatMoney(current.montant_total_producteur)}`, icon: Wallet }
  }
  if (canPayUgcCommission.value) {
    return {
      key: 'pay-commission',
      label: `${ugcDue(current).payCta} · ${formatMoney(ugcPayableAmount.value)}`,
      icon: Wallet,
      testid: 'ugc-pay-commission-cta',
    }
  }
  if (canAccept.value) {
    return { key: 'accept', label: 'Accepter', icon: CheckCircle, loading: isAccepting.value }
  }
  if (confirmLabel.value && !isBeforeShootingDate.value) {
    return { key: 'confirm', label: confirmLabel.value, icon: CheckCircle, loading: isConfirming.value }
  }
  if (canConfirmShipment.value) {
    return { key: 'ship', label: "Confirmer l'expédition", icon: Package }
  }
  if (current.status === BookingStatus.COMPLETED && current.can_rate) {
    return { key: 'rate', label: `Noter ${ratedName.value}`, icon: Star }
  }
  if (isUploadInDisputeCard.value || isRecordedUploadDue.value) {
    return {
      key: 'upload',
      label: 'Choisir une vidéo',
      icon: UploadCloud,
      loading: isUploadingDeliverable.value,
    }
  }
  if (canConfirmVisit.value) {
    return { key: 'visit', label: 'Confirmer mon passage', icon: MapPinCheck, loading: isSubmittingShipment.value }
  }
  if (canShowChat.value && current.status !== BookingStatus.COMPLETED) {
    // Colis en route : « Produit reçu » est le seul bouton plein de la page de la Face.
    const isReceiptExpected = isFace.value && current.shipment?.tunnel_status === 'shipped'
    return { key: 'chat', label: 'Ouvrir le chat', icon: MessageSquare, kind: isReceiptExpected ? 'ghost' : 'primary' }
  }
  if (canCancelBooking.value) {
    return {
      key: 'cancel',
      label: !isFace.value && current.status === BookingStatus.PENDING ? 'Annuler la demande' : 'Annuler le booking',
      kind: 'ghost',
      testid: 'face-cancel-btn',
    }
  }
  return null
})

/**
 * Barre du téléphone : quand son titre annonce une action qui a déjà son bouton plus bas dans la
 * page, elle y mène. Le bouton du haut (ordinateur) reste l'action principale, pour ne pas la doubler.
 */
const ANNOUNCED_ACTIONS: Record<AnnouncedAction, BookingPrimaryActionModel> = {
  receipt: { key: 'receipt', label: 'Produit reçu', icon: PackageCheck },
  upload: { key: 'upload', label: 'Choisir une vidéo', icon: UploadCloud },
  review: { key: 'review', label: 'Voir la vidéo', icon: Play, to: { name: 'producer-ugc-validation' } },
  photos: { key: 'photos', label: 'Voir les photos', icon: Images },
}
const barAction = computed<BookingPrimaryActionModel | null>(() => {
  const announced = view.value?.next.announces
  if (!announced) return primaryAction.value
  return { ...ANNOUNCED_ACTIONS[announced], loading: isSubmittingShipment.value || isUploadingDeliverable.value }
})

// Messagerie fermée avant paiement (UGC : avant l'acceptation) — voulu, anti-contournement.
const messagingLockedText = computed<string | null>(() => {
  const status = booking.value?.status
  if (!status || canShowChat.value) return null
  if (status !== BookingStatus.PENDING && status !== BookingStatus.ACCEPTED && status !== BookingStatus.COMMISSION_PAID) {
    return null
  }
  if (isUgc.value) {
    return isFace.value
      ? "La messagerie s'ouvre quand vous acceptez la demande."
      : "La messagerie s'ouvre quand la Face accepte la demande."
  }
  return "La messagerie s'ouvre après le paiement. Avant, les échanges passent par le brief et la demande."
})

const actionBarSub = computed<string>(() => nextCountdown.value ?? view.value?.next.who ?? '')

// Ancres des actions qui ne font que mener à une zone de la page.
const chatSection = ref<HTMLElement | null>(null)
const ratingSection = ref<HTMLElement | null>(null)
const shipmentPanel = ref<HTMLElement | null>(null)
const disputeCard = ref<InstanceType<typeof UgcDisputeCard> | null>(null)
const disputeUploadPanel = ref<InstanceType<typeof UgcFaceUploadPanel> | null>(null)
const trackingCard = ref<InstanceType<typeof UgcFaceTrackingCard> | null>(null)
const contestCard = ref<InstanceType<typeof UgcReceptionContestCard> | null>(null)

/** Le choix du fichier vit dans la carte du litige pendant une contestation, sinon dans le suivi du colis. */
function openUploadPicker(): void {
  ;(disputeUploadPanel.value ?? trackingCard.value)?.openPicker()
}

function scrollToSection(target: HTMLElement | null): void {
  if (!target || typeof target.scrollIntoView !== 'function') return
  const reduce = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches
  target.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' })
}

function runAction(action: BookingPrimaryActionModel | null): void {
  switch (action?.key) {
    case 'pay':
      showPaymentOverlay.value = true
      break
    case 'pay-commission':
      showUgcPaymentOverlay.value = true
      break
    case 'price-review-resubmit':
      openPriceReviewDialog('resubmit')
      break
    case 'price-review-add-proof':
      openPriceReviewDialog('add-proof')
      break
    case 'accept':
      handleAccept()
      break
    case 'confirm':
      void handleConfirm()
      break
    case 'ship':
      scrollToSection(shipmentPanel.value)
      break
    case 'rate':
      scrollToSection(ratingSection.value)
      break
    case 'receipt':
      openReceiptModal()
      break
    case 'visit':
      showVisitDialog.value = true
      break
    case 'upload':
      openUploadPicker()
      break
    case 'photos':
      scrollToSection(contestCard.value?.$el ?? null)
      break
    case 'chat':
      // Sur grand écran le chat est déjà visible à droite : on place le curseur dans la saisie.
      scrollToSection(chatSection.value)
      chatSection.value?.querySelector('textarea')?.focus({ preventScroll: true })
      break
    case 'cancel':
      showCancellationDialog.value = true
      break
  }
}

/**
 * FORMAT HELPERS
 */
function formatDate(dateString: string | null): string {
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
    router.push({ name: isFace.value ? 'face-bookings' : 'producer-bookings' })
  }
}

async function doAccept(): Promise<void> {
  if (!booking.value) return
  clearError()

  const result = await accept(booking.value.id)
  if (result) {
    booking.value = result
    toast.success('Booking accepté avec succès !')
    return
  }

  // Paywall FR5 (2.4) : Face non éligible → invitation à s'abonner.
  if (actionErrorCode.value === 'UGC_SUBSCRIPTION_REQUIRED') {
    toast.info(actionError.value || "L'accès aux missions UGC est réservé aux Faces abonnées Pro ou Élite.")
    router.push({ name: 'pricing', query: { redirect: route.fullPath } })
    return
  }

  // Face abonnée mais suspendue de l'UGC : renvoi vers la page de suspension.
  if (actionErrorCode.value === 'UGC_SUSPENDED') {
    toast.error(actionError.value || 'Votre accès aux missions UGC est suspendu.')
    router.push({ name: 'face-ugc-suspension' })
    return
  }

  toast.error(actionError.value || 'Erreur lors de l\'acceptation')
}

function handleAccept(): void {
  if (!booking.value) return

  // UGC (2.4) : l'engagement sur les délais est explicite AVANT tout appel API.
  if (booking.value.type_contenu === 'UGC') {
    showEngagementModal.value = true
    return
  }

  // Cash : récapitulatif (dates, lieu, durée, net, règles d'annulation) avant la requête.
  showAcceptDialog.value = true
}

function closeAcceptDialog(): void {
  // Pas de fermeture en plein vol : la requête part quand même.
  if (isAccepting.value) return
  showAcceptDialog.value = false
}

async function handleAcceptDialogConfirm(): Promise<void> {
  if (isAccepting.value) return
  if (needsFaceSignature.value) {
    showAcceptDialog.value = false
    showSignDialog.value = true
    return
  }
  await doAccept()
  showAcceptDialog.value = false
}

function handleAcceptDialogKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') closeAcceptDialog()
}

// Focus initial sur l'action ; Échap ferme tant que la fenêtre est ouverte.
watch(showAcceptDialog, async (open) => {
  if (open) {
    window.addEventListener('keydown', handleAcceptDialogKeydown)
    await nextTick()
    acceptConfirmButton.value?.focus()
  } else {
    window.removeEventListener('keydown', handleAcceptDialogKeydown)
  }
})

onUnmounted(() => {
  window.removeEventListener('keydown', handleAcceptDialogKeydown)
})

// Dates du récapitulatif : un seul jour si début et fin tombent le même jour.
const acceptRecapDates = computed<string>(() => {
  const b = booking.value
  if (!b?.date_debut) return ''
  const start = formatDate(b.date_debut)
  const end = b.date_fin ? formatDate(b.date_fin) : ''
  return end && end !== start ? `Du ${start} au ${end}` : start
})

async function handleEngagementConfirm(): Promise<void> {
  if (needsFaceSignature.value) {
    showEngagementModal.value = false
    showSignDialog.value = true
    return
  }
  // Modal maintenue ouverte pendant l'appel (parité mission) : `:is-submitting`
  // verrouille le CTA et empêche un double-clic d'engagement.
  await doAccept()
  showEngagementModal.value = false
}

// Résumé du contrat affiché à la Face dans la fenêtre de signature.
const signSummary = computed<ContractSummary>(() => {
  const b = booking.value
  const contract = imageContract.value
  const isUgcBooking = b?.type_contenu === 'UGC'
  let contrepartie: string[]
  let net: string | null = null
  if (isUgcBooking) {
    const hybrid = b?.type_compensation === 'hybrid'
    contrepartie = contrepartieLines({
      kind: hybrid ? 'ugc_hybrid' : 'ugc_product',
      nom_produit: b?.nom_produit,
      valeur_produit: b?.valeur_produit ?? 0,
      cachet: hybrid ? b?.montant_remuneration : null,
      prestation: b?.image_contract?.prestation === true,
    })
    // Produit seul : pas de net en argent.
    if (hybrid) net = netLine(b?.montant_face_recoit)
  } else {
    contrepartie = contrepartieLines({ kind: 'cash', cachet: b?.tarif_base })
    net = netLine(b?.montant_face_recoit)
  }
  return {
    projet: b?.type_contenu ?? '',
    finalite: contract?.finalite ?? '',
    supports: contract?.supports.map((support) => support.label) ?? [],
    territoire: contract?.territoire.label ?? '',
    dureeAnnees: contract?.duree_annees ?? 1,
    contrepartie,
    net,
  }
})

const faceSignerName = computed<string>(() => {
  const userable = authStore.user?.userable as { prenom?: string; nom?: string } | null | undefined
  return `${userable?.prenom ?? ''} ${userable?.nom ?? ''}`.trim()
})

async function submitAcceptSignature(signature: ImageSignature): Promise<SignatureSubmitOutcome> {
  if (!booking.value) return { ok: false }
  clearError()

  const result = await accept(booking.value.id, signature)
  if (result) {
    booking.value = result
    showSignDialog.value = false
    toast.success('Booking accepté avec succès !')
    return { ok: true }
  }

  // Paywall FR5 (2.4) : Face non éligible → invitation à s'abonner.
  if (actionErrorCode.value === 'UGC_SUBSCRIPTION_REQUIRED') {
    showSignDialog.value = false
    toast.info(actionError.value || "L'accès aux missions UGC est réservé aux Faces abonnées Pro ou Élite.")
    router.push({ name: 'pricing', query: { redirect: route.fullPath } })
    return { ok: false, code: actionErrorCode.value, message: actionError.value }
  }

  // Face abonnée mais suspendue de l'UGC : renvoi vers la page de suspension.
  if (actionErrorCode.value === 'UGC_SUSPENDED') {
    showSignDialog.value = false
    toast.error(actionError.value || 'Votre accès aux missions UGC est suspendu.')
    router.push({ name: 'face-ugc-suspension' })
    return { ok: false, code: actionErrorCode.value, message: actionError.value }
  }

  return { ok: false, code: actionErrorCode.value, message: actionError.value }
}

function openRefuseDialog(): void {
  refuseReason.value = ''
  refuseFieldError.value = null
  showReasonField.value = false
  showRefuseDialog.value = true
}

function closeRefuseDialog(): void {
  showRefuseDialog.value = false
  refuseReason.value = ''
  refuseFieldError.value = null
  showReasonField.value = false
}

async function handleRefuse(): Promise<void> {
  if (!booking.value || refuseContactError.value) return

  clearError()
  refuseFieldError.value = null
  const result = await refuse(booking.value.id, refuseReason.value || undefined)
  if (result) {
    booking.value = result
    closeRefuseDialog()
    toast.success('Booking refusé')
  } else if (actionErrorStatus.value === 422 && actionError.value) {
    refuseFieldError.value = actionError.value
  } else {
    toast.error(actionError.value || 'Erreur lors du refus')
  }
}

async function handleConfirm(): Promise<void> {
  if (!booking.value) return
  clearError()

  const result = await confirm(booking.value.id)
  if (result) {
    booking.value = result
    toast.success('Confirmation enregistrée !')
  } else {
    toast.error(actionError.value || 'Erreur lors de la confirmation')
  }
}

async function handleCancel(payload: BookingCancellationPayload): Promise<void> {
  if (!booking.value) return
  clearError()
  cancelFieldError.value = null

  const result = await cancel(booking.value.id, payload.reason, payload.customReason)
  if (result) {
    booking.value = result
    showCancellationDialog.value = false
    toast.success(
      result.settlement_due_at
        ? 'Booking annulé. Les fonds restent en séquestre 72 h : la Face peut contester, sinon vous serez remboursé.'
        : 'Booking annulé',
    )
  } else if (actionErrorStatus.value === 422 && actionError.value) {
    cancelFieldError.value = actionError.value
  } else {
    toast.error(actionError.value || 'Erreur lors de l\'annulation')
  }
}

// Changement de date (booking cash accepté ou payé, les deux parties).
const {
  isSubmitting: isSubmittingDateChange,
  error: dateChangeError,
  respondBooking: respondDateChange,
  withdrawBooking: withdrawDateChange,
} = useDateChangeActions()
const showDateChangeDialog = ref(false)
const canProposeDate = computed(() => booking.value?.date_change?.can_propose === true)
const otherPartyName = computed(() => (isFace.value ? producerName.value : faceName.value))
const canProducerCancelFromDateChange = computed(() => !isFace.value && canCancelBooking.value)

function handleDateProposed(updated: Booking, message?: string): void {
  showDateChangeDialog.value = false
  booking.value = updated
  toast.success(message || 'Votre proposition est envoyée.')
}

async function handleDateChangeRespond(decision: BookingDateDecision): Promise<void> {
  if (!booking.value) return
  const result = await respondDateChange(booking.value.id, decision)
  if (result) {
    booking.value = result.data
    toast.success(result.message || (decision === 'accept' ? 'Nouvelle date acceptée.' : 'Vous gardez la date actuelle.'))
  } else {
    toast.error(dateChangeError.value || 'Impossible d’enregistrer votre réponse.')
    await refetchBooking()
  }
}

async function handleDateChangeWithdraw(): Promise<void> {
  if (!booking.value) return
  const result = await withdrawDateChange(booking.value.id)
  if (result) {
    booking.value = result.data
    toast.success(result.message || 'Votre proposition est retirée.')
  } else {
    toast.error(dateChangeError.value || 'Impossible de retirer la proposition.')
    await refetchBooking()
  }
}

async function handleReportNoShow(): Promise<void> {
  if (!booking.value) return
  clearError()

  const result = await reportNoShow(booking.value.id)
  if (result) {
    booking.value = result
    showNoShowDialog.value = false
    toast.success('Absence signalée. Les fonds restent en séquestre 72 h : sans contestation de la Face, vous serez remboursé.')
  } else {
    toast.error(actionError.value || 'Erreur lors du signalement')
  }
}

function openContestDialog(): void {
  contestMessage.value = ''
  showContestDialog.value = true
}

function closeContestDialog(): void {
  if (isContesting.value) return
  showContestDialog.value = false
  contestMessage.value = ''
}

async function handleContest(): Promise<void> {
  if (!booking.value || !canSubmitContest.value) return
  clearError()

  const result = await contest(booking.value.id, contestMessage.value.trim())
  if (result) {
    booking.value = result
    showContestDialog.value = false
    contestMessage.value = ''
    toast.success('Contestation envoyée. Un administrateur va trancher.')
    return
  }

  toast.error(actionError.value || 'Erreur lors de la contestation')

  // 403/422 : la fenêtre s'est refermée ou le booking a changé — on recharge l'état réel.
  if (actionErrorStatus.value === 403 || actionErrorStatus.value === 422) {
    showContestDialog.value = false
    contestMessage.value = ''
    if (bookingId.value) await fetchBooking(bookingId.value)
  }
}

function handleRatingSubmitted(rating: BookingRating): void {
  if (!booking.value) return

  booking.value.my_rating = rating
  booking.value.can_rate = false
  toast.success('Évaluation envoyée avec succès')
}


async function handleConfirmShipment(payload: ConfirmShipmentPayload): Promise<void> {
  if (!booking.value) return

  const shipment = await confirmShipment('booking', booking.value.id, payload)
  if (shipment) {
    // D-3.1.c : le statut booking ne change pas — l'assignation locale suffit.
    booking.value.shipment = shipment
    toast.success('Expédition confirmée')
    return
  }

  if (shipmentErrorCode.value === 'ALREADY_SHIPPED') {
    // Multi-onglets (D-3.1.b/D-3.2.e) : récupérer le shipment existant.
    toast.info(shipmentError.value || "L'expédition de ce deal a déjà été confirmée.")
    if (bookingId.value) await fetchBooking(bookingId.value)
    return
  }

  toast.error(shipmentError.value || "Erreur lors de la confirmation de l'expédition")
}

/** La ref peut avoir été vidée pendant l'attente (navigation, refetch concurrent). */
function applyConfirmation({ shipment, dispute }: UgcConfirmation): void {
  if (!booking.value) return
  booking.value.shipment = shipment
  if (dispute) booking.value.ugc_dispute = dispute
}

async function handleConfirmReceipt(): Promise<void> {
  // Le bouton « Confirmer » de la modale est désactivé tant qu'aucune photo n'est
  // jointe (garde UI) ; défense en profondeur ici (le backend impose 1-2 photos).
  if (!booking.value?.shipment || !canConfirmReceipt.value) return

  const photos = receiptPhotos.value
  // Ancien deal : appel inchangé, sans réponse.
  const valueAnswer = asksValue.value ? receiptValueAnswer.value : null
  const closesReport = isReportOpen.value
  receiptFailure.value = null

  const confirmed = valueAnswer
    ? await confirmReceipt(booking.value.shipment.id, photos, valueAnswer)
    : await confirmReceipt(booking.value.shipment.id, photos)
  if (confirmed) {
    closeReceiptModal()
    // D-3.3.i/D-3.4.d : la 200 porte l'envoi et les droits de litige à jour — pas de refetch.
    applyConfirmation(confirmed)
    if (closesReport) {
      // Cette confirmation ferme le litige : la fiche entière change d'état, elle est relue.
      toast.success('Réception confirmée. Le litige est fermé.')
      await refetchBooking()
    } else {
      toast.success(`Réception confirmée. Vous avez ${UGC_UNBOXING_DAYS} jours pour envoyer la vidéo Unboxing.`)
    }
    // « Produit reçu » a disparu : le focus va au suivi, où la vidéo est à envoyer.
    await nextTick()
    trackingCard.value?.focus()
    return
  }

  if (shipmentErrorCode.value === 'ALREADY_RECEIVED') {
    // Multi-onglets : récupérer l'état réel (parité D-3.2.e).
    toast.info(shipmentError.value || 'La réception de ce produit a déjà été confirmée.')
  } else {
    const message = shipmentError.value || 'La réception n\'a pas pu être confirmée. Réessayez.'
    // Seul un refus du deal lui-même (clos par l'administrateur entre-temps) rend la page périmée.
    if (shipmentErrorCode.value !== 'INVALID_STATUS' && showReceiptModal.value) {
      receiptFailure.value = message
      return
    }
    toast.error(message)
    if (shipmentErrorCode.value !== 'INVALID_STATUS') return
  }
  closeReceiptModal()
  await refetchBooking()
  await nextTick()
  disputeCard.value?.focus()
}

async function handleConfirmVisit(payload: { photos: File[]; valueAnswer: PriceValueAnswer | null }): Promise<void> {
  if (!booking.value?.shipment) return
  visitFailure.value = null

  const confirmed = payload.valueAnswer
    ? await confirmVisit(booking.value.shipment.id, payload.photos, payload.valueAnswer)
    : await confirmVisit(booking.value.shipment.id, payload.photos)

  if (confirmed) {
    showVisitDialog.value = false
    // La 200 porte l'envoi à jour, avec l'échéance de la vidéo sur place.
    applyConfirmation(confirmed)
    toast.success(`Passage confirmé. Vous avez ${UGC_PRESTATION_ON_SITE_DAYS}\u00A0jours pour envoyer la vidéo sur place.`)
    await nextTick()
    trackingCard.value?.focus()
    return
  }

  // Déjà confirmé (autre onglet) ou deal changé entre-temps : la page est périmée.
  if (shipmentErrorCode.value === 'ALREADY_VISITED' || shipmentErrorCode.value === 'INVALID_STATUS') {
    showVisitDialog.value = false
    toast.info(shipmentError.value || 'Votre passage est déjà confirmé.')
    await refetchBooking()
    return
  }
  // Hors de la période ou envoi refusé : la fenêtre reste ouverte, les photos choisies aussi.
  visitFailure.value = shipmentError.value || 'Le passage n\'a pas pu être confirmé. Réessayez.'
}

async function handleUploadDeliverable(file: File): Promise<void> {
  if (!booking.value?.shipment) return

  // Lu avant l'envoi : c'est la vidéo attendue à ce moment qui est nommée.
  const expectedKind = activeUpload(booking.value.shipment, booking.value.deliverables ?? [])?.kind ?? 'unboxing'
  const prestation = isPrestation.value
  const messages = uploadMessages(expectedKind, prestation)
  const deliverable = await uploadDeliverable(booking.value.shipment.id, file)
  if (deliverable) {
    toast.success(uploadMessages(deliverable.kind === 'avis' ? 'avis' : 'unboxing', prestation).uploaded)
    // D-4.2.d : le 201 porte la DeliverableResource, PAS le shipment → refetch.
    if (bookingId.value) await fetchBooking(bookingId.value)
    return
  }
  if (deliverableErrorCode.value === 'ALREADY_UPLOADED') {
    toast.info(deliverableError.value || messages.alreadyUploaded)
    if (bookingId.value) await fetchBooking(bookingId.value)
    return
  }
  if (deliverableErrorCode.value === 'INVALID_STATUS') {
    toast.error(deliverableError.value || "La vidéo ne peut pas être déposée dans l'état actuel de ce deal.")
    if (bookingId.value) await fetchBooking(bookingId.value)
    return
  }
  toast.error(deliverableError.value || messages.failed)
}

// Litige UGC : contestation de la réception et retrait par le Producteur (#272), signalement d'un
// produit non reçu par la Face (#274).
const {
  isContesting: isContestingReception,
  contestErrors: receptionContestErrors,
  contestFailure: receptionContestFailure,
  contest: contestReception,
  isWithdrawing: isWithdrawingDispute,
  withdrawFailure: disputeWithdrawFailure,
  withdraw: withdrawDispute,
  isReporting: isReportingNotReceived,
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
} = useUgcDispute()
const showReceptionContestDialog = ref(false)
// Litiges d'une prestation (#321) : fausse confirmation (Producteur), prestation non assurée (Face).
const showFalseVisitDialog = ref(false)
const showNotProvidedDialog = ref(false)
const showReportDialog = ref(false)
const showDamageDialog = ref(false)
/** Vidéo attendue et son échéance, pour dire à la Face le temps que son signalement mettra en pause. */
const damageVideo = computed(() => {
  const upload = activeUpload(booking.value?.shipment, booking.value?.deliverables ?? [])
  return upload ? { kind: upload.kind === 'avis' ? 'Avis' : 'Unboxing', deadlineAt: upload.deadlineAt } : null
})

/** Applique la réponse : bloc à jour, ou raison du refus puis rechargement du booking. */
/** `reloadShipment` : un signalement de produit abîmé arrête ou relance les délais du colis (#314). */
async function applyDisputeResult(result: UgcDisputeResult, reloadShipment = false): Promise<void> {
  if (result.kind === 'retry') return // l'erreur est dans la fenêtre, la saisie est gardée
  showReceptionContestDialog.value = false
  showReportDialog.value = false
  showDamageDialog.value = false
  showFalseVisitDialog.value = false
  showNotProvidedDialog.value = false
  if (booking.value && result.context) booking.value.ugc_dispute = result.context
  if (result.kind === 'saved') {
    toast.success(result.message)
    // Face au compte supprimé : le retrait a clos le booking.
    if (reloadShipment || ugcDispute.value?.face_gone_refund) await refetchBooking()
  } else {
    toast.error(result.message)
    await refetchBooking()
  }
  // Le bouton d'origine a disparu : le focus suit l'information qui le remplace.
  await nextTick()
  disputeCard.value?.focus()
}

async function handleContestReception(payload: UgcContestPayload): Promise<void> {
  if (!booking.value) return
  await applyDisputeResult(await contestReception('booking', booking.value.id, payload))
}

async function handleReportNotReceived(payload: UgcReportPayload): Promise<void> {
  if (!booking.value) return
  await applyDisputeResult(await reportNotReceived('booking', booking.value.id, payload))
}

async function handleReportDamage(payload: UgcDamagePayload): Promise<void> {
  if (!booking.value) return
  await applyDisputeResult(await reportDamage('booking', booking.value.id, payload), true)
}

async function handleReportPrestation(kind: UgcPrestationDisputeKind, payload: UgcPrestationDisputePayload): Promise<void> {
  if (!booking.value) return
  await applyDisputeResult(await reportPrestation(kind, booking.value.id, payload))
}

async function handleWithdrawDispute(): Promise<void> {
  if (!ugcDispute.value) return
  // Délais du colis relancés, ou booking clos par le retrait : la fiche entière change d'état.
  const reloads = ugcDispute.value.type === 'product_damaged' || ugcDispute.value.withdrawal_closes_booking === true
  await applyDisputeResult(await withdrawDispute(ugcDispute.value.id, role.value), reloads)
}

// Lien d'une notification vers le litige : la carte n'existe qu'une fois le booking chargé, donc
// après le défilement du routeur.
watch(
  [() => booking.value !== null, () => route.hash],
  async ([isLoaded, hash]) => {
    if (!isLoaded || hash !== `#${DISPUTE_ANCHOR}`) return
    await nextTick()
    scrollToSection(document.getElementById(DISPUTE_ANCHOR))
  },
  { immediate: true },
)

// Lot C6 : on écoute le canal du booking tant qu'il peut encore évoluer (pas seulement
// « accepté ») ; il se referme dès que le booking est terminal.
const TERMINAL_STATUSES: BookingStatusType[] = [
  BookingStatus.COMPLETED,
  BookingStatus.REFUSED,
  BookingStatus.EXPIRED,
  BookingStatus.CANCELLED_BY_FACE,
]

const isRealtimeActive = computed<boolean>(() => {
  const current = booking.value
  if (!current) return false
  if (TERMINAL_STATUSES.includes(current.status)) return false
  // Absence / annulation tardive : encore vivant tant que le règlement n'est pas tranché.
  if (
    (current.status === BookingStatus.NO_SHOW || current.status === BookingStatus.CANCELLED_BY_PRODUCER)
    && !isPendingSettlement.value
  ) {
    return false
  }
  return true
})

async function refetchBooking(): Promise<void> {
  if (bookingId.value !== null) {
    await fetchBooking(bookingId.value)
  }
}

useBookingRealtime(bookingRealtimeChannelKey, isRealtimeActive, refetchBooking)

// Return from the same-tab FedaPay checkout (?payment_return=booking|booking_commission).
const paymentReturn = usePaymentReturn({
  kinds: ['booking', 'booking_commission'],
  ids: () => ({ bookingId: bookingId.value }),
  onConfirmed: async () => {
    if (bookingId.value) await fetchBooking(bookingId.value)
  },
  onRetry: (kind) => {
    if (kind === 'booking_commission') showUgcPaymentOverlay.value = true
    else showPaymentOverlay.value = true
  },
})

onMounted(async () => {
  if (bookingId.value) {
    await fetchBooking(bookingId.value)
  }

  // A ?payment_return takes over: verify the payment, never also auto-open the tunnel.
  const isPaymentReturn = route.query.payment_return !== undefined
  if (isPaymentReturn) {
    await paymentReturn.start()
  } else if (route.query.pay === '1' && canPayUgcCommission.value) {
    // Auto-open the commission tunnel when arriving from UGC booking creation (?pay=1).
    showUgcPaymentOverlay.value = true
  }

  // Action choisie depuis la liste sur une demande retenue par l'admin (#316), consommée une fois.
  const priceReviewIntent = priceReviewIntentFrom(route.query[PRICE_REVIEW_INTENT_QUERY])
  if (priceReviewIntent !== null) {
    if (priceReview.value !== null) {
      if (priceReviewIntent === 'cancel') showCancellationDialog.value = true
      else openPriceReviewDialog(priceReviewIntent)
    }
    const query = { ...route.query }
    delete query[PRICE_REVIEW_INTENT_QUERY]
    void router.replace({ query })
  }

  // Consume ?pay (opened or not): a full-reload Back to this URL must not replay the tunnel.
  if (route.query.pay !== undefined) {
    const query = { ...route.query }
    delete query.pay
    void router.replace({ query })
  }
})

onUnmounted(() => {
  clearPaymentDeadlineTimer()
})
</script>

<template>
  <!-- Avec le chat, la page s'élargit : infos à gauche, conversation à droite (sans défiler). -->
  <div
    class="@container/page mx-auto px-4 py-6 max-sm:pb-32"
    :class="canShowChat ? 'max-w-7xl' : 'max-w-5xl'"
  >
    <!-- Back button -->
    <button
      class="booking-press flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-700 mb-6 transition-colors"
      @click="goBack"
    >
      <ArrowLeft class="w-4 h-4" />
      Retour
    </button>

    <!-- Loading state (premier chargement seulement : un rechargement temps réel ne vide pas la page) -->
    <div v-if="isLoading && !booking" class="flex flex-col items-center justify-center py-20">
      <Loader2 class="w-8 h-8 text-weact animate-spin" />
      <p class="mt-3 text-sm text-gray-500">Chargement du booking...</p>
    </div>

    <!-- Not found state -->
    <div v-else-if="notFound" class="text-center py-20">
      <AlertCircle class="w-12 h-12 text-gray-300 mx-auto mb-4" />
      <h2 class="text-lg font-semibold text-gray-700 mb-1">Booking non trouvé</h2>
      <p class="text-sm text-gray-500">Ce booking n'existe pas ou a été supprimé.</p>
    </div>

    <!-- Error state -->
    <div v-else-if="error && !booking" class="rounded-lg border border-red-200 bg-red-50 p-6 text-center">
      <AlertCircle class="w-8 h-8 text-red-400 mx-auto mb-3" />
      <p class="text-sm text-red-700">{{ error }}</p>
      <button
        class="mt-3 text-sm font-medium text-red-600 hover:text-red-700 underline"
        @click="refresh"
      >
        Réessayer
      </button>
    </div>

    <!-- Booking detail content -->
    <div
      v-else-if="booking && view"
      class="grid grid-cols-1 items-start gap-6"
      :class="{ '@4xl/page:grid-cols-[minmax(0,1fr)_minmax(340px,400px)]': canShowChat }"
      data-testid="booking-layout"
    >
      <!-- Infos du booking -->
      <div class="@container/info flex min-w-0 flex-col">
        <PaymentReturnBanner
          :state="paymentReturn.state.value"
          :failure-reason="paymentReturn.failureReason.value"
          @retry="paymentReturn.retry"
          @dismiss="paymentReturn.dismiss"
        />

        <!-- Header : titre et pastille propres au statut ET au rôle, action principale à droite -->
        <header class="mb-4 grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start sm:gap-x-5">
          <div class="min-w-0">
            <p class="text-xs text-gray-500">Booking · {{ booking.type_contenu }}</p>
            <BookingSwap>
              <h1
                :key="view.title"
                class="text-lg font-bold leading-tight text-balance text-gray-900 sm:text-[22px]"
                data-testid="booking-title"
              >
                {{ view.title }}
              </h1>
            </BookingSwap>
            <div class="mt-1.5 flex flex-wrap items-center gap-x-3.5 gap-y-1.5 text-[13px] text-gray-500">
              <BookingSwap>
                <span
                  :key="view.pill.label"
                  class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold"
                  :class="{
                    'bg-weact-50 text-weact': view.pill.tone === 'info',
                    'bg-amber-50 text-amber-800': view.pill.tone === 'warn',
                    'bg-emerald-50 text-emerald-700': view.pill.tone === 'ok',
                    'bg-gray-50 text-gray-500 border border-gray-200': view.pill.tone === 'mute',
                    'bg-red-50 text-red-700': view.pill.tone === 'danger',
                  }"
                  data-testid="booking-pill"
                >
                  <span class="h-1.5 w-1.5 rounded-full bg-current" aria-hidden="true" />
                  {{ view.pill.label }}
                </span>
              </BookingSwap>
              <span v-if="booking.date_debut" class="inline-flex items-center gap-1.5">
                <Calendar class="w-3.5 h-3.5" aria-hidden="true" />
                {{ formatShortDate(booking.date_debut) }}
              </span>
              <span v-if="booking.lieu" class="inline-flex items-center gap-1.5">
                <MapPin class="w-3.5 h-3.5" aria-hidden="true" />
                {{ booking.lieu }}
              </span>
            </div>
          </div>
          <div
            v-if="primaryAction || canProposeDate"
            class="flex flex-wrap items-center gap-2 sm:justify-end"
            data-testid="booking-head-actions"
          >
            <!-- Changement de date : visible sur ordinateur et téléphone -->
            <button
              v-if="canProposeDate"
              type="button"
              class="booking-press inline-flex h-10 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50"
              data-testid="booking-propose-date-btn"
              @click="showDateChangeDialog = true"
            >
              <CalendarDays class="h-4 w-4" aria-hidden="true" />
              Proposer une autre date
            </button>
            <div
              v-if="primaryAction"
              class="hidden sm:flex sm:items-center sm:gap-2"
              :class="{ 'booking-primary-action--chat': primaryAction.key === 'chat', 'booking-primary-action--in-card': isRecordedUploadDue }"
              data-testid="booking-primary-action"
            >
              <BookingPrimaryAction :action="primaryAction" @click="runAction(primaryAction)" />
            </div>
          </div>
        </header>

        <!-- Demande sans preuve de prix retenue par l'admin (#316, maquette P2) -->
        <div
          v-if="priceReview"
          class="mb-4 rounded-[10px] border border-gray-200 bg-white p-5"
          data-testid="booking-price-review"
        >
          <UgcPriceReviewNotice
            :status="priceReview"
            :audience="`${otherKnownName(booking, 'producer') ?? 'La Face'} ne voit votre demande qu’après.`"
            :note="booking.price_review_note ?? null"
            :expires-at="booking.price_review_expires_at"
            :can-cancel="canCancelBooking"
            hide-pill
            @add-proof="openPriceReviewDialog('add-proof')"
            @resubmit="openPriceReviewDialog('resubmit')"
            @cancel="showCancellationDialog = true"
          />
        </div>

        <!-- Une seule barre de progression : en UGC actif, la frise détaillée du tunnel
             (ci-dessous) la remplace ; la barre générique ne sert qu'à montrer où un
             booking UGC arrêté (refusé, annulé, expiré) s'est interrompu. -->
        <BookingStepsBar
          v-if="!isDealClosedByDispute && (!isUgc || view.steps.halted)"
          class="mb-4"
          :labels="view.steps.labels"
          :current="view.steps.current"
          :halted="view.steps.halted"
        />

        <!-- UGC timeline (3.2) — pleine largeur, détaille le tunnel de livraison.
             Pour la Face avec shipment, la carte de suivi (timeline V intégrée) la remplace (D-3.4.e). -->
        <div
          v-if="isUgc && !isDealClosedByDispute && !view.steps.halted && !showFaceTrackingCard"
          class="mb-4 overflow-x-auto rounded-[10px] border border-gray-200 bg-white p-5"
          :class="{ 'max-sm:order-1': hasLeadZone }"
          data-testid="ugc-booking-timeline-card"
        >
          <h2 class="mb-4 text-sm font-semibold text-gray-700">Progression</h2>
          <UgcBookingTimeline :current="ugcTimelineCurrent" variant="horizontal" :prestation="isPrestation" />
        </div>

        <!-- Réception à vérifier ou litige en cours : avant la progression sur téléphone -->
        <div
          v-if="hasLeadZone"
          class="mb-4 space-y-3.5"
          :class="{ 'max-sm:hidden': isAwaitingReceipt }"
          data-testid="ugc-lead-zone"
        >
          <UgcDisputeCard
            v-if="isDisputeLeading && ugcDispute"
            ref="disputeCard"
            :dispute="ugcDispute"
            :reader="disputeReader"
            :anchor-id="DISPUTE_ANCHOR"
            :is-withdrawing="isWithdrawingDispute"
            :withdraw-failure="disputeWithdrawFailure"
            @withdraw="handleWithdrawDispute"
          >
            <template v-if="isReportOpen && booking.shipment?.tunnel_status === 'shipped'" #action>
              <UgcLateReceipt :is-submitting="isSubmittingShipment" @confirm-receipt="openReceiptModal" />
            </template>
            <template v-else-if="isRecordedUploadDue" #action>
              <div>
                <button
                  type="button"
                  class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-weact-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-weact-700 active:bg-weact-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-progress max-sm:w-full pointer-coarse:min-h-11"
                  :disabled="isUploadingDeliverable"
                  @click="openUploadPicker"
                  data-testid="ugc-choose-video"
                >
                  <Loader2 v-if="isUploadingDeliverable" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
                  <UploadCloud v-else class="h-4 w-4" aria-hidden="true" />
                  Choisir une vidéo
                </button>
              </div>
            </template>
            <template v-else-if="isUploadInDisputeCard && booking.shipment" #action>
              <UgcFaceUploadPanel
                ref="disputeUploadPanel"
                compact
                :unpaid="booking.face_pay_returned === true"
                :shipment="booking.shipment"
                :deliverables="booking.deliverables ?? []"
                :is-uploading="isUploadingDeliverable"
                :upload-progress="uploadProgress"
                @upload="handleUploadDeliverable"
              />
            </template>
          </UgcDisputeCard>
          <template v-else-if="receptionContest">
            <BookingNextBlock :next="view.next" :now="nowTimestamp" />
            <UgcReceptionContestCard
              ref="contestCard"
              class="scroll-mt-4"
              :contest="receptionContest"
              :photos="booking.shipment?.reception_photos ?? []"
              :received-at="booking.shipment?.recu_le ?? null"
              :face-name="otherParty(disputeReader).inline"
              @contest="showReceptionContestDialog = true"
            />
          </template>
          <BookingNextBlock v-else :next="view.next" :now="nowTimestamp" />
        </div>

        <!-- Carte de suivi Face (3.4, écran 8A) — même emplacement, pleine largeur -->
        <UgcFaceTrackingCard
          v-if="showFaceTrackingCard && booking.shipment"
          ref="trackingCard"
          class="mb-4"
          :class="{ 'max-sm:order-2': hasLeadZone }"
          :hide-upload="isUploadInDisputeCard"
          :unpaid="booking.face_pay_returned === true"
          :report="booking.ugc_dispute?.report"
          :damage="booking.ugc_dispute?.damage"
          :hide-receipt="isReportOpen"
          :shipment="booking.shipment"
          :current="ugcTimelineCurrent"
          :is-submitting="isSubmittingShipment"
          :is-uploading="isUploadingDeliverable"
          :upload-progress="uploadProgress"
          :deliverables="booking.deliverables ?? []"
          :closed-label="isClosedWithoutVideos(booking) ? 'Clos' : null"
          :prestation="isPrestation"
          :not-provided="booking.ugc_dispute?.not_provided"
          :visit-blocked="isVisitBlocked"
          :period="isPrestation ? visitPeriod(booking) : null"
          :now="nowTimestamp"
          :producer-name="otherParty(disputeReader).inline"
          @confirm-receipt="openReceiptModal"
          @confirm-visit="showVisitDialog = true"
          @report-not-received="showReportDialog = true"
          @report-damaged="showDamageDialog = true"
          @report-not-provided="showNotProvidedDialog = true"
          @upload="handleUploadDeliverable"
        />

        <!-- Changement de date : en tête, visible sans défiler sur téléphone -->
        <BookingDateChangeBlock
          v-if="booking.date_change?.latest"
          class="mb-4"
          :class="{ 'max-sm:order-2': hasLeadZone }"
          :latest="booking.date_change.latest"
          :is-face="isFace"
          :other-party-name="otherPartyName"
          :now="nowTimestamp"
          :busy="isSubmittingDateChange"
          :can-cancel="canProducerCancelFromDateChange"
          :is-paid="booking.status === BookingStatus.PAID"
          @respond="handleDateChangeRespond"
          @withdraw="handleDateChangeWithdraw"
          @cancel-booking="showCancellationDialog = true"
        />

        <div
          class="grid grid-cols-1 items-start gap-4"
          :class="{ 'max-sm:order-2': hasLeadZone, '@3xl/info:grid-cols-[minmax(0,1fr)_300px]': hasSideColumn }"
        >
          <!-- Colonne principale -->
          <div class="min-w-0 space-y-4">
            <!-- Litige retiré ou tranché, deal toujours en cours : une information, plus une action -->
            <UgcDisputeCard
              v-if="ugcDispute && !isDisputeLeading"
              ref="disputeCard"
              :dispute="ugcDispute"
              :reader="disputeReader"
              :anchor-id="DISPUTE_ANCHOR"
            />

            <!-- L'autre partie : le Producteur voit la Face, la Face voit le Producteur -->
            <BookingOtherPartyCard :booking="booking" :role="role" />

            <!-- Booking details -->
            <div class="bg-white rounded-[10px] border border-gray-200 p-5">
              <h2 class="text-sm font-semibold text-gray-700 mb-3">Détails</h2>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div v-if="booking.date_debut" class="flex items-center gap-2.5">
                  <Calendar class="w-4 h-4 text-gray-400 shrink-0" />
                  <div>
                    <p class="text-xs text-gray-500">Date de début</p>
                    <p class="text-sm font-medium text-gray-900">{{ formatDate(booking.date_debut) }}</p>
                  </div>
                </div>
                <div v-if="booking.date_fin" class="flex items-center gap-2.5">
                  <Calendar class="w-4 h-4 text-gray-400 shrink-0" />
                  <div>
                    <p class="text-xs text-gray-500">Date de fin</p>
                    <p class="text-sm font-medium text-gray-900">{{ formatDate(booking.date_fin) }}</p>
                  </div>
                </div>
                <div v-if="booking.duree_heures" class="flex items-center gap-2.5">
                  <Clock class="w-4 h-4 text-gray-400 shrink-0" />
                  <div>
                    <p class="text-xs text-gray-500">Durée</p>
                    <p class="text-sm font-medium text-gray-900">max {{ booking.duree_heures }}h</p>
                  </div>
                </div>
                <div class="flex items-center gap-2.5">
                  <Film class="w-4 h-4 text-gray-400 shrink-0" />
                  <div>
                    <p class="text-xs text-gray-500">Type de contenu</p>
                    <p class="text-sm font-medium text-gray-900">{{ booking.type_contenu }}</p>
                  </div>
                </div>
                <div v-if="booking.lieu" class="flex items-center gap-2.5">
                  <MapPin class="w-4 h-4 text-gray-400 shrink-0" />
                  <div>
                    <p class="text-xs text-gray-500">Lieu de tournage</p>
                    <p class="text-sm font-medium text-gray-900">{{ booking.lieu }}</p>
                  </div>
                </div>
              </div>

              <!-- Producer message -->
              <div v-if="booking.message" class="mt-4 pt-4 border-t border-gray-100">
                <div class="flex items-start gap-2.5">
                  <MessageSquare class="w-4 h-4 text-gray-400 shrink-0 mt-0.5" />
                  <div>
                    <p class="text-xs text-gray-500 mb-1">Message du producteur</p>
                    <p class="text-sm text-gray-700">{{ booking.message }}</p>
                  </div>
                </div>
              </div>
            </div>

            <!-- UGC dotation summary (replaces the cash finances card for UGC bookings) -->
            <div v-if="booking.type_contenu === 'UGC'" class="bg-white rounded-[10px] border border-gray-200 p-5">
              <h2 class="text-sm font-semibold text-gray-700 mb-3">Dotation UGC</h2>
              <!-- Prestation (#319, maquette F1) : nom, lieu, période, valeur, formule et preuves -->
              <UgcPrestationSummary
                v-if="isPrestation"
                class="mb-4"
                :name="booking.nom_produit"
                :counterpart-name="isFace ? (producerName === 'Producteur' ? null : producerName) : null"
                :description="booking.prestation_description ?? null"
                :location-label="booking.prestation_location_label ?? null"
                :address="booking.prestation_address ?? null"
                :starts-on="booking.validity_starts_on ?? null"
                :ends-on="booking.validity_ends_on ?? null"
                :value="booking.valeur_produit"
                :compensation-type="booking.type_compensation ?? null"
                :video-count="booking.nombre_videos ?? null"
                :show-accept-notice="isFace && canAccept"
              >
                <template #proofs>
                  <PriceProofList
                    v-if="booking.price_proofs?.length"
                    :proofs="booking.price_proofs"
                    :owner-name="producerName === 'Producteur' ? null : producerName"
                  />
                </template>
              </UgcPrestationSummary>
              <div v-else class="space-y-3 mb-4">
                <div v-if="booking.nom_produit" class="flex items-center gap-2.5">
                  <Package class="w-4 h-4 text-gray-400 shrink-0" />
                  <div>
                    <p class="text-xs text-gray-500">Produit</p>
                    <p class="text-sm font-medium text-gray-900">{{ booking.nom_produit }}</p>
                  </div>
                </div>
                <div v-if="booking.type_compensation_label" class="flex items-center gap-2.5">
                  <Gift class="w-4 h-4 text-gray-400 shrink-0" />
                  <div>
                    <p class="text-xs text-gray-500">Type de compensation</p>
                    <p class="text-sm font-medium text-gray-900">{{ booking.type_compensation_label }}</p>
                  </div>
                </div>
                <div v-if="booking.nombre_videos" class="flex items-center gap-2.5">
                  <Film class="w-4 h-4 text-gray-400 shrink-0" />
                  <div>
                    <p class="text-xs text-gray-500">Vidéos attendues</p>
                    <p class="text-sm font-medium text-gray-900">{{ booking.nombre_videos }}</p>
                  </div>
                </div>
              </div>
              <!-- Photos produit (spec photos produit) — URLs signées, visibles des
                   deux parties ; aucune section sans photo (bookings pré-deploy) -->
              <ProductPhotoGallery
                v-if="booking.product_photos?.length"
                class="mb-4"
                title="Photos du produit"
                :photos="booking.product_photos"
              />
              <!-- Preuve de prix (#315) : vue par la Face une fois la conversation ouverte, et par le Producteur ;
                   rien pour un booking créé avant la preuve de prix -->
              <PriceProofList
                v-if="!isPrestation && booking.price_proofs?.length"
                class="mb-4"
                :proofs="booking.price_proofs"
                :owner-name="producerName === 'Producteur' ? null : producerName"
              />
              <!-- La Face ne paie rien : jamais de commission ni de « À payer » pour elle -->
              <UgcFaceRewardSummary
                v-if="isFace"
                :nom-produit="booking.nom_produit"
                :valeur-produit="booking.valeur_produit ?? 0"
                :type-compensation="booking.type_compensation"
                :montant-face-recoit="booking.montant_face_recoit"
                :unpaid="booking.face_pay_returned === true"
                :prestation="isPrestation"
              />
              <CommissionBreakdown
                v-else
                :prestation="isPrestation"
                :product-value="booking.valeur_produit ?? 0"
                :pay-amount="booking.montant_remuneration ?? 0"
                :on-platform="true"
                :paid="ugcCommissionPaid"
                :closed="isBookingClosed(booking)"
                :after-review="priceReview !== null"
              />
            </div>

            <!-- Panneau expédition UGC (Producteur, écran 4A — 3.2) -->
            <div
              v-if="canConfirmShipment"
              ref="shipmentPanel"
              class="scroll-mt-4 rounded-[10px] border border-gray-200 bg-white p-5"
              data-testid="ugc-shipment-panel"
            >
              <p class="mb-1 text-[10px] font-bold uppercase tracking-widest text-weact">Étape 3 sur 6 · Expédition</p>
              <h2 class="text-sm font-semibold text-gray-700">Confirmer l'envoi du produit</h2>
              <p class="mb-4 mt-0.5 text-xs text-gray-500">{{ booking.nom_produit }} · Pour {{ faceName }}</p>
              <UgcShipmentForm :is-submitting="isSubmittingShipment" @submit="handleConfirmShipment" />
            </div>

            <!-- Tracking expédition UGC (Producteur post-confirmation — 3.2) -->
            <UgcShipmentTrackingCard
              v-if="!isFace && isUgc && !isPrestation && booking.shipment"
              :shipment="booking.shipment"
              :hide-photos="canContestReception"
              :note="contestBlockedText(receptionContest)"
              :closed-label="isClosedWithoutVideos(booking) ? 'Clos' : null"
            />

            <!-- Passage confirmé (Producteur, prestation #320, maquette P3) : photos et échéances -->
            <UgcVisitConfirmedCard
              v-if="!isFace && isPrestation && booking.shipment?.recu_le"
              :shipment="booking.shipment"
              :face-name="otherKnownName(booking, 'producer')"
              :prestation-name="booking.nom_produit ?? null"
              :closed-label="isClosedWithoutVideos(booking) ? 'Clos' : null"
              :false-visit="booking.ugc_dispute?.false_visit"
              :at-home="booking.prestation_location === 'at_face_home'"
              @report-false-visit="showFalseVisitDialog = true"
            />

            <!-- Cancellation reason (if refused/cancelled) ; un booking UGC clos sans les vidéos n'a pas été annulé -->
            <div
              v-if="booking.cancellation_reason && !isClosedWithoutVideos(booking)"
              class="bg-red-50 rounded-[10px] border border-red-200 p-5"
            >
              <h2 class="text-sm font-semibold text-red-700 mb-2">
                {{ booking.status === BookingStatus.REFUSED ? 'Raison du refus' : 'Raison de l\'annulation' }}
              </h2>
              <p class="text-sm text-red-600">{{ getCancellationReasonLabel(booking.cancellation_reason) }}</p>
              <p
                v-if="booking.custom_cancellation_reason"
                class="mt-2 text-sm text-red-700"
              >
                {{ booking.custom_cancellation_reason }}
              </p>
            </div>

            <!-- Règlement en attente (fenêtre de contestation 72 h) -->
            <div
              v-if="isPendingSettlement"
              class="rounded-[10px] border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800"
              data-testid="settlement-banner"
            >
              <p v-if="isDisputed" data-testid="settlement-disputed">
                Contestation en cours : un administrateur va trancher.
              </p>
              <p v-else-if="isWindowOver" data-testid="settlement-over">
                Délai terminé : règlement en cours.
              </p>
              <template v-else-if="isFace">
                <p data-testid="settlement-face">
                  Vous pouvez contester jusqu'au {{ settlementDueLabel }}.
                  Sans contestation de votre part, le Producteur sera remboursé le {{ settlementDueLabel }}.
                </p>
                <button
                  v-if="canContest"
                  class="booking-press mt-3 inline-flex items-center justify-center gap-2 rounded-lg border border-amber-400 bg-white px-4 py-2 text-sm font-semibold text-amber-800 hover:bg-amber-100 transition-colors"
                  data-testid="contest-btn"
                  @click="openContestDialog"
                >
                  <AlertTriangle class="w-4 h-4" />
                  Contester
                </button>
              </template>
              <p v-else data-testid="settlement-producer">
                Remboursement prévu le {{ settlementDueLabel }} si la Face ne conteste pas.
              </p>
            </div>
            <p
              v-else-if="disputeOutcomeLabel"
              class="rounded-[10px] border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700"
              data-testid="dispute-outcome"
            >
              {{ disputeOutcomeLabel }}
            </p>

            <div
              v-if="shouldShowPaymentDeadline"
              data-testid="payment-deadline"
              class="rounded-[10px] border px-4 py-3 text-sm"
              :class="isPaymentOverdue
                ? 'border-red-200 bg-red-50 text-red-800'
                : 'border-amber-200 bg-amber-50 text-amber-800'"
            >
              <template v-if="isFace">
                <span v-if="isPaymentOverdue">Délai de paiement dépassé — cette demande va bientôt expirer</span>
                <span v-else>Le Producteur doit payer avant le {{ formattedPaymentDeadline }}, sinon la demande expirera.</span>
              </template>
              <template v-else>
                <span v-if="isPaymentOverdue">Délai expiré — cette demande va bientôt expirer</span>
                <span v-else>Paiement requis avant le {{ formattedPaymentDeadline }}</span>
              </template>
            </div>

            <p
              v-if="responseDeadlineText"
              class="rounded-[10px] border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800"
              data-testid="face-response-deadline"
            >
              {{ responseDeadlineText }}
            </p>
            <p
              v-if="ugcCommissionDeadlineText"
              class="rounded-[10px] border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800"
              data-testid="ugc-commission-deadline"
            >
              {{ ugcCommissionDeadlineText }}
            </p>

            <!-- Confirmation tant que le tournage n'a pas eu lieu : désactivée, avec la raison.
                 (Une fois possible, « Confirmer » devient l'action principale de la page.) -->
            <div v-if="confirmLabel && isBeforeShootingDate" class="relative group">
              <button
                disabled
                class="w-full flex items-center justify-center gap-2 rounded-lg bg-weact px-4 py-3 text-sm font-semibold text-white disabled:opacity-50 disabled:cursor-not-allowed"
                title="La confirmation n'est possible qu'à partir du jour du tournage"
              >
                <CheckCircle class="w-4 h-4" />
                {{ confirmLabel }}
              </button>
              <p class="mt-2 text-sm text-amber-600">
                La confirmation n'est possible qu'à partir du jour du tournage.
              </p>
            </div>

            <!-- Actions secondaires : refuser, annuler, signaler une absence -->
            <div v-if="booking.can_refuse" class="flex gap-3">
              <button
                :disabled="isRefusing"
                class="booking-press flex-1 flex items-center justify-center gap-2 rounded-lg border border-red-300 bg-white px-4 py-2.5 text-sm font-semibold text-red-600 hover:bg-red-50 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                @click="openRefuseDialog"
              >
                <XCircle class="w-4 h-4" />
                Refuser
              </button>
            </div>

            <div v-if="canCancelBooking && primaryAction?.key !== 'cancel'" class="flex gap-3">
              <button
                class="booking-press flex-1 flex items-center justify-center gap-2 rounded-lg border border-red-300 bg-white px-4 py-2.5 text-sm font-semibold text-red-600 hover:bg-red-50 transition-colors"
                data-testid="face-cancel-btn"
                @click="showCancellationDialog = true"
              >
                <XCircle class="w-4 h-4" />
                Annuler le booking
              </button>
            </div>
            <p
              v-if="showFaceCancelInfo && isFaceCancelWindowOpen"
              class="rounded-[10px] border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700"
              data-testid="face-cancel-deadline"
            >
              Annulation possible jusqu'au {{ formattedFaceCancelDeadline }}
            </p>
            <p
              v-else-if="showFaceCancelInfo"
              class="rounded-[10px] border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800"
              data-testid="face-cancel-closed"
            >
              Annulation impossible à moins de 24 h du jour du tournage.
            </p>

            <!-- No-show report (Producer only) -->
            <div v-if="canReportNoShow" class="flex gap-3">
              <button
                class="booking-press flex-1 flex items-center justify-center gap-2 rounded-lg border border-red-300 bg-white px-4 py-2.5 text-sm font-semibold text-red-600 hover:bg-red-50 transition-colors"
                data-testid="report-no-show-btn"
                @click="showNoShowDialog = true"
              >
                <AlertTriangle class="w-4 h-4" />
                Signaler une absence
              </button>
            </div>

            <!-- Messagerie fermée avant le paiement (anti-contournement) -->
            <div
              v-if="messagingLockedText"
              class="flex items-start gap-2.5 rounded-[10px] border border-dashed border-gray-300 bg-gray-50 p-3 text-sm text-gray-500"
              data-testid="booking-chat-locked"
            >
              <Lock class="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
              <span>{{ messagingLockedText }}</span>
            </div>

            <!-- Rating section (completed only) -->
            <div
              v-if="booking.status === BookingStatus.COMPLETED"
              ref="ratingSection"
              class="mt-1 scroll-mt-4"
            >
              <BookingRatingForm
                v-if="booking.can_rate"
                :booking-id="booking.id"
                :rated-name="ratedName"
                @rated="handleRatingSubmitted"
              />

              <section
                v-else-if="booking.my_rating"
                class="bg-white rounded-[10px] border border-gray-200 p-5"
                data-testid="booking-my-rating-readonly"
              >
                <h2 class="text-sm font-semibold text-gray-700">Votre évaluation</h2>
                <p class="mt-1 text-sm text-gray-500">Vous avez noté {{ booking.my_rating.rated.name }}.</p>

                <div class="mt-3 flex items-center gap-1.5 text-amber-400">
                  <Star
                    v-for="star in 5"
                    :key="`readonly-star-${star}`"
                    class="h-5 w-5"
                    :fill="booking.my_rating.score >= star ? 'currentColor' : 'none'"
                  />
                  <span class="ml-2 text-sm text-gray-600">{{ booking.my_rating.score }}/5</span>
                </div>

                <p
                  v-if="booking.my_rating.comment"
                  class="mt-3 rounded-lg bg-gray-50 p-3 text-sm text-gray-700"
                >
                  {{ booking.my_rating.comment }}
                </p>
              </section>
            </div>
          </div>

          <!-- Colonne latérale : « Et ensuite ? » puis l'argent -->
          <!-- Chat à droite et infos sur une colonne : « Et ensuite ? » remonte en tête. -->
        <aside v-if="hasSideColumn" class="booking-side space-y-4 @3xl/info:sticky @3xl/info:top-3">
            <BookingNextBlock v-if="!hasLeadZone" :next="view.next" :now="nowTimestamp" />

            <!-- Financial section (cash bookings only) -->
            <div v-if="booking.type_contenu !== 'UGC'" class="bg-white rounded-[10px] border border-gray-200 p-4">
              <h2 class="text-sm font-semibold text-gray-700 mb-3" data-testid="booking-amount-title">{{ amountLabels.title }}</h2>
              <BookingPricingBreakdown
                :tarif-base="booking.tarif_base"
                :role="isFace ? 'face' : 'producer'"
                :total-label="amountLabels.total"
                :muted="amountLabels.tone === 'planned'"
                :montant-face-recoit="booking.montant_face_recoit"
                :montant-total-producteur="booking.montant_total_producteur"
              />
            </div>

            <!-- Contrat d'image (booking à contrat, les deux rôles) -->
            <ImageContractCard
              v-if="booking.image_contract"
              :contract="booking.image_contract"
              :booking-id="booking.id"
              :product-only="booking.type_contenu === 'UGC' && booking.type_compensation === 'product'"
              :prestation="booking.image_contract.prestation === true"
              :role="role"
            />
          </aside>
        </div>
      </div>

      <!-- Booking Chat Section (AC6: only for eligible statuses ; UGC dès Accepted — 3.2).
           Sur grand écran, colonne de droite collée en haut, à hauteur d'écran. -->
      <section
        v-if="canShowChat"
        ref="chatSection"
        class="scroll-mt-4 @4xl/page:sticky @4xl/page:top-6"
        data-testid="booking-chat-section"
      >
        <!-- Face : proposition d'activer les notifications pour ne pas rater les messages -->
        <PushMomentCard
          v-if="isFace"
          class="mb-3"
          :producer-name="producerName === 'Producteur' ? null : producerName"
          scope="booking"
          :scope-id="booking.id"
        />
        <div class="booking-chat-box bg-white rounded-[24px] shadow-sm overflow-hidden">
          <BookingChat
            :booking="booking"
            :current-user-id="currentUserId"
            :show-address-hint="showAddressHint"
            :role="role"
            :other-party-name="isFace ? producerName : faceName"
          />
        </div>
      </section>

      <!-- Barre d'action collée en bas (téléphone) -->
      <BookingActionBar
        v-if="barAction"
        :headline="view.next.shortHeadline ?? view.next.headline"
        :sub="actionBarSub"
        :action="barAction"
        @action="runAction(barAction)"
      />
    </div>

    <!-- Payment overlay -->
    <PaymentOverlay
      v-if="booking"
      v-model="showPaymentOverlay"
      :booking="booking"
    />

    <!-- Contestation de la réception (Producteur) : reste montée, un rechargement temps réel ne perd
         pas le brouillon -->
    <UgcDisputeFormDialog
      v-if="booking && !isFace && !isPrestation && booking.shipment"
      :is-open="showReceptionContestDialog"
      :subtitle="[booking.nom_produit, faceName].filter(Boolean).join(' · ')"
      :face-name="otherParty({ role: 'producer', otherName: otherKnownName(booking, role) }).inline"
      :is-submitting="isContestingReception"
      :server-errors="receptionContestErrors"
      :failure="receptionContestFailure"
      @close="showReceptionContestDialog = false"
      @submit="handleContestReception"
    />

    <!-- Signalement d'un produit non reçu (Face) : reste monté pour la même raison -->
    <UgcDisputeFormDialog
      v-if="booking && isFace && !isPrestation && booking.shipment"
      :is-open="showReportDialog"
      :subtitle="[booking.nom_produit, producerName].filter(Boolean).join(' · ')"
      :not-received="{ shipment: booking.shipment, producerName: otherParty({ role: 'face', otherName: otherKnownName(booking, role) }).inline }"
      :is-submitting="isReportingNotReceived"
      :server-errors="reportErrors"
      :failure="reportFailure"
      @close="showReportDialog = false"
      @submit-report="handleReportNotReceived"
    />

    <!-- Fausse confirmation de passage (Producteur, prestation #321, maquette P4) : reste montée, un
         rechargement temps réel ne perd pas le brouillon -->
    <UgcDisputeFormDialog
      v-if="booking && !isFace && isPrestation && booking.shipment"
      :is-open="showFalseVisitDialog"
      :subtitle="[booking.nom_produit, faceName].filter(Boolean).join(' · ')"
      :face-name="otherParty({ role: 'producer', otherName: otherKnownName(booking, role) }).inline"
      :prestation="{
        kind: 'false_visit',
        otherName: otherParty({ role: 'producer', otherName: otherKnownName(booking, role) }).inline,
        deadlineAt: booking.ugc_dispute?.false_visit?.deadline_at ?? null,
        atHome: booking.prestation_location === 'at_face_home',
      }"
      :is-submitting="isReportingPrestation"
      :server-errors="prestationErrors"
      :failure="prestationFailure"
      @close="showFalseVisitDialog = false"
      @submit-prestation="handleReportPrestation('false_visit', $event)"
    />

    <!-- Prestation non assurée (Face, prestation #321, maquette F6) -->
    <UgcDisputeFormDialog
      v-if="booking && isFace && isPrestation && booking.shipment"
      :is-open="showNotProvidedDialog"
      :subtitle="[booking.nom_produit, producerName === 'Producteur' ? null : producerName].filter(Boolean).join(' · ')"
      :prestation="{
        kind: 'not_provided',
        otherName: otherParty({ role: 'face', otherName: otherKnownName(booking, role) }).inline,
        deadlineAt: booking.ugc_dispute?.not_provided?.deadline_at ?? null,
        atHome: booking.prestation_location === 'at_face_home',
      }"
      :is-submitting="isReportingPrestation"
      :server-errors="prestationErrors"
      :failure="prestationFailure"
      @close="showNotProvidedDialog = false"
      @submit-prestation="handleReportPrestation('not_provided', $event)"
    />

    <!-- Confirmation de passage (Face, prestation #320, maquette F2) -->
    <UgcVisitConfirmDialog
      v-if="booking && isFace && isPrestation"
      :is-open="showVisitDialog"
      :subtitle="[booking.nom_produit, producerName === 'Producteur' ? null : producerName].filter(Boolean).join(' · ')"
      :producer-name="producerName === 'Producteur' ? null : producerName"
      :declared-value="booking.valeur_produit"
      :asks-value="asksValue"
      :is-submitting="isSubmittingShipment"
      :failure="visitFailure"
      @close="showVisitDialog = false; visitFailure = null"
      @submit="handleConfirmVisit"
    />

    <!-- Signalement d'un produit abîmé ou différent (Face, #314) : reste monté pour la même raison -->
    <UgcDamageReportDialog
      v-if="booking && isFace && booking.shipment"
      :is-open="showDamageDialog"
      :subtitle="[booking.nom_produit, producerName].filter(Boolean).join(' · ')"
      :producer-name="otherParty({ role: 'face', otherName: otherKnownName(booking, role) }).inline"
      :deadline-at="booking.ugc_dispute?.damage?.deadline_at ?? null"
      :video="damageVideo"
      :is-submitting="isReportingDamage"
      :server-errors="damageErrors"
      :failure="damageFailure"
      @close="showDamageDialog = false"
      @submit="handleReportDamage"
    />

    <!-- UGC engagement modal (Face accept — 2.4) -->
    <UgcEngagementModal
      v-if="booking"
      :is-open="showEngagementModal"
      :nombre-videos="booking.nombre_videos ?? null"
      :nom-produit="booking.nom_produit"
      :is-prestation="isPrestation"
      :producer-name="otherParty({ role: 'face', otherName: otherKnownName(booking, role) }).inline"
      :type-compensation="booking.type_compensation"
      :montant-face-recoit="booking.montant_face_recoit"
      :is-submitting="isAccepting"
      @confirm="handleEngagementConfirm"
      @cancel="showEngagementModal = false"
    />

    <!-- Signature du contrat d'image (Face) : l'acceptation part depuis cette fenêtre -->
    <ImageContractSignDialog
      v-if="booking && needsFaceSignature"
      :is-open="showSignDialog"
      role="face"
      :summary="signSummary"
      :default-name="faceSignerName"
      :booking-id="booking.id"
      :product-only="booking.type_contenu === 'UGC' && booking.type_compensation === 'product'"
      :prestation="imageContract?.prestation === true"
      :requires-guardian="imageContract?.requires_guardian === true"
      :account-email="authStore.user?.email ?? ''"
      :submit="submitAcceptSignature"
      @close="showSignDialog = false"
    />

    <!-- UGC commission payment tunnel -->
    <UgcPaymentOverlay
      v-if="booking && canPayUgcCommission"
      v-model="showUgcPaymentOverlay"
      kind="booking"
      :owner-id="booking.id"
      :amount="ugcPayableAmount"
      :has-pay="ugcHasPay"
    />

    <DateChangeDialog
      v-if="booking && booking.date_change"
      :is-open="showDateChangeDialog"
      kind="booking"
      :target-id="booking.id"
      :current-date="booking.date_debut"
      :used="booking.date_change.used"
      :max="booking.date_change.max"
      :max-date="booking.date_change.max_date"
      :other-party-name="otherPartyName"
      @booking-proposed="handleDateProposed"
      @cancel="showDateChangeDialog = false"
    />

    <UgcPriceReviewResubmitDialog
      v-if="booking && priceReview"
      :is-open="priceReviewDialogMode !== null"
      :mode="priceReviewDialogMode ?? 'resubmit'"
      :subtitle="booking.nom_produit ?? 'Demande UGC'"
      :value="booking.valeur_produit ?? 0"
      :description="isPrestation ? (booking.prestation_description ?? '') : null"
      :commission-follows-value="booking.type_compensation !== 'hybrid'"
      :existing-proofs="booking.price_proofs?.length ?? 0"
      :is-submitting="isResubmittingPriceReview"
      :failure="priceReviewFailure"
      :description-error="priceReviewDescriptionError"
      @close="priceReviewDialogMode = null"
      @submit="handlePriceReviewResubmit"
    />

    <CancellationDialog
      v-if="booking"
      :booking="booking"
      :is-open="showCancellationDialog"
      :is-cancelling="isCancelling"
      :is-face="isFace"
      :is-late-cancel="isLateProducerCancel"
      :server-error="cancelFieldError"
      @confirm="handleCancel"
      @cancel="showCancellationDialog = false; cancelFieldError = null"
    />

    <!-- Confirmation « Produit reçu » (3.4, D-3.4.c) — chrono 7j irréversible.
         Spec réception : 1-2 photos du produit reçu obligatoires avant de confirmer. -->
    <ConfirmModal
      :is-open="showReceiptModal"
      title="Confirmer la réception ?"
      :message="receiptModalMessage"
      :confirm-text="asksValue ? 'Confirmer la réception' : 'Oui, j\'ai reçu le produit'"
      :cancel-text="asksValue ? 'Annuler' : 'Pas encore'"
      variant="warning"
      :confirm-disabled="!canConfirmReceipt"
      :submitting="isSubmittingShipment"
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
        v-if="asksValue && booking"
        v-model="receiptValueAnswer"
        class="mt-5"
        :producer-name="producerName === 'Producteur' ? null : producerName"
        :declared-value="booking.valeur_produit"
      />
      <UgcReceptionNextSteps class="mt-5" />
    </ConfirmModal>

    <!-- Récapitulatif avant d'accepter un booking cash (lot D9) -->
    <Teleport to="body">
      <div
        v-if="showAcceptDialog && booking"
        class="booking-dialog fixed inset-0 z-50 flex items-center justify-center bg-black/40"
        data-testid="accept-recap-dialog"
        @click.self="closeAcceptDialog"
      >
        <div
          class="booking-dialog-card bg-white rounded-xl shadow-xl max-w-md w-full mx-4 p-6"
          role="dialog"
          aria-modal="true"
          aria-labelledby="accept-recap-title"
        >
          <h3 id="accept-recap-title" class="text-lg font-semibold text-gray-900 mb-1">Accepter ce booking</h3>
          <p class="text-sm text-gray-500 mb-4">Vérifiez les informations avant de vous engager.</p>

          <dl class="space-y-2 text-sm mb-4" data-testid="accept-recap-summary">
            <div v-if="acceptRecapDates" class="flex justify-between gap-4">
              <dt class="text-gray-500">Date</dt>
              <dd class="font-medium text-gray-900 text-right" data-testid="accept-recap-dates">{{ acceptRecapDates }}</dd>
            </div>
            <div v-if="booking.lieu" class="flex justify-between gap-4">
              <dt class="text-gray-500">Lieu</dt>
              <dd class="font-medium text-gray-900 text-right" data-testid="accept-recap-lieu">{{ booking.lieu }}</dd>
            </div>
            <div v-if="booking.duree_heures" class="flex justify-between gap-4">
              <dt class="text-gray-500">Durée</dt>
              <dd class="font-medium text-gray-900 text-right" data-testid="accept-recap-duree">max {{ booking.duree_heures }}h</dd>
            </div>
            <div class="flex justify-between gap-4 border-t border-gray-100 pt-2">
              <dt class="text-gray-500">Montant net que vous recevrez</dt>
              <dd class="font-semibold text-gray-900 text-right" data-testid="accept-recap-amount">{{ formatMoney(booking.montant_face_recoit) }}</dd>
            </div>
          </dl>

          <div class="rounded-lg bg-gray-50 p-3 mb-5" data-testid="accept-recap-rules">
            <p class="text-xs font-semibold text-gray-700 mb-2">Après votre acceptation</p>
            <ul class="list-disc pl-4 space-y-1 text-xs text-gray-600">
              <li>Le Producteur dispose de 24 h pour payer, au plus tard à 08 h le jour du tournage ; sans paiement dans ce délai, le booking expire.</li>
              <li>Vous pouvez annuler jusqu'à 24 h avant le jour du tournage ; passé ce délai, l'annulation n'est plus possible.</li>
              <li>Une annulation de votre part entraîne une pénalité d'un point sur votre note moyenne, et le remboursement du Producteur s'il a déjà payé.</li>
              <li>Vos autres demandes en attente sur les mêmes dates sont refusées automatiquement.</li>
            </ul>
          </div>

          <div class="flex gap-3 justify-end">
            <button
              type="button"
              class="rounded-lg px-4 py-2 text-sm font-medium text-gray-700 border border-gray-300 hover:bg-gray-50 transition-colors"
              :disabled="isAccepting"
              data-testid="accept-recap-back"
              @click="closeAcceptDialog"
            >
              Retour
            </button>
            <button
              ref="acceptConfirmButton"
              type="button"
              class="rounded-lg px-4 py-2 text-sm font-semibold text-white bg-weact-500 hover:bg-weact-600 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              :disabled="isAccepting"
              data-testid="accept-recap-confirm"
              @click="handleAcceptDialogConfirm"
            >
              <Loader2 v-if="isAccepting" class="w-4 h-4 animate-spin inline mr-1" />
              {{ needsFaceSignature ? 'Continuer' : 'Accepter le booking' }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- No-show confirmation dialog -->
    <Teleport to="body">
      <div
        v-if="showNoShowDialog"
        class="booking-dialog fixed inset-0 z-50 flex items-center justify-center bg-black/40"
        @click.self="showNoShowDialog = false"
      >
        <div class="booking-dialog-card bg-white rounded-xl shadow-xl max-w-md w-full mx-4 p-6">
          <h3 class="text-lg font-semibold text-gray-900 mb-2">Signaler une absence</h3>
          <p class="text-sm text-gray-500 mb-4">
            Les fonds restent en séquestre pendant 72 h. La Face peut contester ce signalement ; un administrateur tranche alors.
            Sans contestation, le montant total est crédité automatiquement dans votre portefeuille et une pénalité est appliquée à la Face.
          </p>
          <div class="flex gap-3 justify-end">
            <button
              class="rounded-lg px-4 py-2 text-sm font-medium text-gray-700 border border-gray-300 hover:bg-gray-50 transition-colors"
              :disabled="isReportingNoShow"
              @click="showNoShowDialog = false"
            >
              Annuler
            </button>
            <button
              class="rounded-lg px-4 py-2 text-sm font-semibold text-white bg-red-600 hover:bg-red-700 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              :disabled="isReportingNoShow"
              data-testid="confirm-no-show-btn"
              @click="handleReportNoShow"
            >
              <Loader2 v-if="isReportingNoShow" class="w-4 h-4 animate-spin inline mr-1" />
              Confirmer le signalement
            </button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Contest dialog (Face) -->
    <Teleport to="body">
      <div
        v-if="showContestDialog"
        class="booking-dialog fixed inset-0 z-50 flex items-center justify-center bg-black/40"
        data-testid="contest-dialog"
        @click.self="closeContestDialog"
      >
        <div class="booking-dialog-card bg-white rounded-xl shadow-xl max-w-md w-full mx-4 p-6">
          <h3 class="text-lg font-semibold text-gray-900 mb-2">Contester</h3>
          <p class="text-sm text-gray-500 mb-4">
            Expliquez pourquoi vous contestez. Les fonds restent bloqués et un administrateur tranchera.
          </p>
          <label for="contest-message" class="block text-sm font-medium text-gray-700 mb-1">
            Votre message
          </label>
          <textarea
            id="contest-message"
            v-model="contestMessage"
            rows="4"
            :maxlength="CONTEST_MAX_LENGTH"
            data-testid="contest-message"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-weact focus:ring-2 focus:ring-weact/20 outline-none"
            placeholder="Décrivez ce qui s'est passé..."
          />
          <p class="mt-1 mb-4 text-xs text-gray-400">
            {{ contestMessage.trim().length }}/{{ CONTEST_MAX_LENGTH }} (minimum {{ CONTEST_MIN_LENGTH }} caractères)
          </p>
          <div class="flex gap-3 justify-end">
            <button
              class="rounded-lg px-4 py-2 text-sm font-medium text-gray-700 border border-gray-300 hover:bg-gray-50 transition-colors"
              :disabled="isContesting"
              @click="closeContestDialog"
            >
              Annuler
            </button>
            <button
              class="rounded-lg px-4 py-2 text-sm font-semibold text-white bg-weact hover:bg-weact/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              :disabled="!canSubmitContest"
              data-testid="confirm-contest-btn"
              @click="handleContest"
            >
              <Loader2 v-if="isContesting" class="w-4 h-4 animate-spin inline mr-1" />
              Envoyer la contestation
            </button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Refuse dialog overlay -->
    <Teleport to="body">
      <div
        v-if="showRefuseDialog"
        class="booking-dialog fixed inset-0 z-50 flex items-center justify-center bg-black/40"
        @click.self="closeRefuseDialog"
      >
        <div class="booking-dialog-card bg-white rounded-xl shadow-xl max-w-md w-full mx-4 p-6">
          <h3 class="text-lg font-semibold text-gray-900 mb-2">Refuser le booking</h3>
          <p class="text-sm text-gray-500 mb-4">
            Êtes-vous sûr de vouloir refuser cette demande ?
          </p>

          <div v-if="showReasonField" class="mb-4">
            <label for="refuse-reason" class="block text-sm font-medium text-gray-700 mb-1">
              Raison du refus
            </label>
            <textarea
              id="refuse-reason"
              v-model="refuseReason"
              rows="3"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-weact focus:ring-2 focus:ring-weact/20 outline-none"
              placeholder="Expliquez la raison..."
              maxlength="1000"
              data-testid="refuse-reason-textarea"
              :aria-invalid="refuseContactError || refuseFieldError ? 'true' : undefined"
            />
            <p
              v-if="refuseContactError || refuseFieldError"
              data-testid="refuse-reason-error"
              class="mt-1 text-sm text-red-600"
              role="alert"
            >
              {{ refuseContactError ?? refuseFieldError }}
            </p>
          </div>

          <!-- Show optional reason field toggle -->
          <button
            v-if="!showReasonField"
            class="text-sm text-gray-500 hover:text-gray-700 underline mb-4 block"
            @click="showReasonField = true"
          >
            Ajouter une raison (optionnel)
          </button>

          <div class="flex gap-3 justify-end">
            <button
              class="rounded-lg px-4 py-2 text-sm font-medium text-gray-700 border border-gray-300 hover:bg-gray-50 transition-colors"
              :disabled="isRefusing"
              @click="closeRefuseDialog"
            >
              Annuler
            </button>
            <button
              class="rounded-lg px-4 py-2 text-sm font-semibold text-white bg-red-600 hover:bg-red-700 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              :disabled="isRefusing || !!refuseContactError"
              data-testid="confirm-refuse-button"
              @click="handleRefuse"
            >
              <Loader2 v-if="isRefusing" class="w-4 h-4 animate-spin inline mr-1" />
              Confirmer le refus
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
/* Hauteur du chat : écran de téléphone, 600 px au-delà, puis toute la hauteur
   disponible quand il occupe la colonne de droite : écran moins barre du haut (4rem),
   marges de la zone principale et de la page, lien « Retour » (9.25rem). */
.booking-chat-box {
  height: calc(100dvh - 6.5rem);
}
@media (min-width: 640px) {
  .booking-chat-box {
    height: 600px;
  }
}
@container page (min-width: 56rem) {
  .booking-chat-box {
    height: calc(100dvh - 13.25rem);
    min-height: 28rem;
  }
}
/* Chat dans la colonne de droite, vidéo dans la carte juste dessous : le bouton d'en-tête est redondant. */
@container page (min-width: 56rem) {
  .booking-primary-action--chat,
  .booking-primary-action--in-card {
    display: none;
  }
}
/* Chat à droite et infos sur une seule colonne : « Et ensuite ? » passe en tête. */
@container page (min-width: 56rem) {
  @container info (max-width: 47.99rem) {
    .booking-side {
      order: -1;
    }
  }
}
/* Lot C6 : mouvement. Seuls transform / opacity / filter s'animent. */
.booking-press {
  transition: transform 160ms cubic-bezier(0.23, 1, 0.32, 1);
}

.booking-press:not(:disabled):active {
  transform: scale(0.97);
}

/* Fenêtres : fondu du voile + carte centrée qui passe de .96 à 1 (pas d'origine liée au déclencheur). */
.booking-dialog {
  animation: booking-dialog-fade 200ms ease-out;
}

.booking-dialog-card {
  animation: booking-dialog-pop 200ms cubic-bezier(0.23, 1, 0.32, 1);
}

@keyframes booking-dialog-fade {
  from {
    opacity: 0;
  }
  to {
    opacity: 1;
  }
}

@keyframes booking-dialog-pop {
  from {
    opacity: 0;
    transform: scale(0.96);
  }
  to {
    opacity: 1;
    transform: none;
  }
}

@media (prefers-reduced-motion: reduce) {
  .booking-press {
    transition: none;
  }

  .booking-press:not(:disabled):active {
    transform: none;
  }

  .booking-dialog-card {
    animation-name: booking-dialog-fade;
  }
}
</style>
