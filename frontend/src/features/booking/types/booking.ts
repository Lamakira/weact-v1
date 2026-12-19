/**
 * Booking feature types
 */

import type { Component } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import type { Deliverable, PriceProof, PriceReviewStatus, ProductPhoto, Shipment, UgcDisputeContext } from '@/components/ugc'
import type { ImageContract, ImageSignature, ImageTerms } from '@/features/imageContract/types'
import type { MessageLocation } from '@/features/messaging/types'
import type { BookingDateChange } from '@/features/dateChange/types'

// Booking status enum
export const BookingStatus = {
  PENDING: 'pending',
  ACCEPTED: 'accepted',
  REFUSED: 'refused',
  PAID: 'paid',
  COMMISSION_PAID: 'commission_paid',
  IN_PROGRESS: 'in_progress',
  CONFIRMED_BY_FACE: 'confirmed_by_face',
  CONFIRMED_BY_PRODUCER: 'confirmed_by_producer',
  COMPLETED: 'completed',
  EXPIRED: 'expired',
  CANCELLED_BY_PRODUCER: 'cancelled_by_producer',
  CANCELLED_BY_FACE: 'cancelled_by_face',
  NO_SHOW: 'no_show',
} as const

export type BookingStatusType = (typeof BookingStatus)[keyof typeof BookingStatus]

// Booking status labels (French)
export const BookingStatusLabel: Record<BookingStatusType, string> = {
  [BookingStatus.PENDING]: 'En attente',
  [BookingStatus.ACCEPTED]: 'Acceptée',
  [BookingStatus.REFUSED]: 'Refusée',
  [BookingStatus.PAID]: 'Payée',
  [BookingStatus.COMMISSION_PAID]: 'Commission payée',
  [BookingStatus.IN_PROGRESS]: 'En cours',
  [BookingStatus.CONFIRMED_BY_FACE]: 'Confirmée par la Face',
  [BookingStatus.CONFIRMED_BY_PRODUCER]: 'Confirmée par le Producteur',
  [BookingStatus.COMPLETED]: 'Terminée',
  [BookingStatus.EXPIRED]: 'Expiré',
  [BookingStatus.CANCELLED_BY_PRODUCER]: 'Annulée par le Producteur',
  [BookingStatus.CANCELLED_BY_FACE]: 'Annulée par la Face',
  [BookingStatus.NO_SHOW]: 'Absence signalée',
}

// Commission rate (mirrors backend BookingPricing VO)
const COMMISSION_RATE = 0.10

export const PRODUCER_CANCELLATION_REASONS = [
  { value: 'schedule_conflict', label: "Conflit d'agenda" },
  { value: 'acceptance_expired', label: "Durée d'acceptation dépassée" },
  { value: 'other', label: 'Autre raison' },
] as const

export const FACE_CANCELLATION_REASONS = [
  { value: 'schedule_conflict', label: "Conflit d'agenda" },
  { value: 'other', label: 'Autre raison' },
] as const

const LEGACY_CANCELLATION_REASON_LABELS: Record<string, string> = {
  price_disagreement: 'Désaccord sur le prix',
}

export type CancellationReasonValue = (typeof PRODUCER_CANCELLATION_REASONS)[number]['value']

export interface BookingCancellationPayload {
  reason: CancellationReasonValue
  customReason?: string
}

const CANCELLABLE_BY_PRODUCER_STATUSES: BookingStatusType[] = [
  BookingStatus.PENDING,
  BookingStatus.ACCEPTED,
  BookingStatus.PAID,
]

const CANCELLABLE_BY_FACE_STATUSES: BookingStatusType[] = [
  BookingStatus.ACCEPTED,
  BookingStatus.PAID,
]

/**
 * Le statut permet-il à cette partie d'annuler ? Miroir de BookingPolicy::cancel et cancelByFace,
 * hors délai de la Face. En UGC, seul le Producteur annule, et seulement avant de régler la commission.
 */
export function isCancellableBy(role: 'producer' | 'face', booking: Pick<Booking, 'status' | 'type_contenu'>): boolean {
  if (booking.type_contenu === 'UGC') return role === 'producer' && booking.status === BookingStatus.PENDING
  return (role === 'face' ? CANCELLABLE_BY_FACE_STATUSES : CANCELLABLE_BY_PRODUCER_STATUSES).includes(booking.status)
}

export function getCancellationReasonLabel(reason: string | null | undefined): string {
  if (!reason) return ''
  const match = PRODUCER_CANCELLATION_REASONS.find((item) => item.value === reason)
    ?? FACE_CANCELLATION_REASONS.find((item) => item.value === reason)

  return match?.label ?? LEGACY_CANCELLATION_REASON_LABELS[reason] ?? reason
}

/** Motif d'un booking UGC clos parce que la Face est partie sans livrer ses vidéos (miroir de Booking::FACE_GONE_CLOSURE_REASON). */
export const FACE_GONE_CLOSURE_REASON = 'Vidéos non livrées'

/** Libellé de statut d'un tel booking : personne n'a annulé. */
export const CLOSED_WITHOUT_VIDEOS_LABEL = 'Clos, vidéos non livrées'

/** Booking UGC clos sans les vidéos, commission rendue au Producteur : le statut dit « annulé par la Face », à tort. */
export function isClosedWithoutVideos(booking: Pick<Booking, 'status' | 'type_contenu' | 'cancellation_reason'>): boolean {
  return booking.type_contenu === 'UGC'
    && booking.status === BookingStatus.CANCELLED_BY_FACE
    && booking.cancellation_reason === FACE_GONE_CLOSURE_REASON
}

export interface BookingRating {
  id: number
  booking_id: number
  score: number
  comment: string | null
  created_at: string
  rater: { id: number; name: string; photo_url: string | null }
  rated: { id: number; name: string; photo_url: string | null }
}

// Face userable data nested in BookingUser
export interface BookingFaceUserable {
  id: string
  nom: string
  prenom: string
  username: string
  profile_photo_url: string | null
  thumbnail_url: string | null
  average_rating: number | null
  ratings_count: number
  // Lot C6 : carte « autre partie » (le Producteur voit la Face)
  ville?: string | null
  has_elite_badge?: boolean
}

// Producer userable data nested in BookingUser
export interface BookingProducerUserable {
  id: string
  display_name: string
  // 'agency' | 'particulier' (lot C6 : carte « autre partie » côté Face)
  type?: string | null
  profile_photo_url: string | null
  thumbnail_url: string | null
  average_rating: number | null
  ratings_count: number
}

// User embedded in Booking response
export interface BookingUser {
  id: number
  email: string
  userable_type: string
  userable_id: number
  /** Compte supprimé : son nom de remplacement n'entre dans aucune phrase. */
  is_deleted?: boolean
  userable?: BookingFaceUserable | BookingProducerUserable
}

export type DisputeOutcome = 'favor_face' | 'favor_producer'

/** Contrepartie d'un booking UGC (#319) : un produit expédié ou une prestation. Miroir de UgcNature. */
export type UgcNature = 'product' | 'prestation'

/** Où se passe une prestation (#319). Miroir de PrestationLocation. */
export type PrestationLocation = 'on_site' | 'at_face_home'

// Booking data from API
export interface Booking {
  id: string
  realtime_channel_key: number
  face_id: number
  producer_id: number
  status: BookingStatusType
  status_label: string
  // null for UGC dotations (no shoot date / duration — the Face films at home)
  date_debut: string | null
  // Dernier instant où la Face peut annuler (24 h avant le jour du tournage) ; null sans date
  face_cancellation_deadline?: string | null
  // Lot B10 : échéance de réponse de la Face (demande cash en attente) ; null sinon
  face_response_deadline?: string | null
  // Lot B10 : échéance de règlement de la commission (demande UGC en attente) ; null sinon
  ugc_commission_payment_deadline?: string | null
  // Lot B11 : échéance de paiement (échéance fournie par le backend) d'un booking cash accepté ; null sinon
  payment_deadline?: string | null
  // Lot C6 : date de clôture automatique (payé relancé / confirmé par la Face seule) ; null sinon
  auto_completion_at?: string | null
  date_fin: string | null
  duree_heures: number | null
  type_contenu: string
  // UGC fields (null for non-UGC bookings) — mirrors BookingResource (story 1.1)
  type_compensation: string | null
  type_compensation_label: string | null
  /** Booking UGC : `product` pour tout booking d'avant la prestation ; null hors UGC (#319). */
  ugc_nature?: UgcNature | null
  // Prestation (#319) : nuls pour un produit. Son nom et sa valeur sont nom_produit et valeur_produit.
  prestation_description?: string | null
  prestation_location?: PrestationLocation | null
  prestation_location_label?: string | null
  prestation_address?: string | null
  /** Période de validité, dates calendaires `AAAA-MM-JJ`. */
  validity_starts_on?: string | null
  validity_ends_on?: string | null
  /** Prestation acceptée sans passage : instant où le booking est clos ; null sinon. */
  no_show_closes_at?: string | null
  nom_produit: string | null
  valeur_produit: number | null
  nombre_videos: number | null
  montant_remuneration: number | null
  commission_ugc: number | null
  lieu: string | null
  message: string | null
  tarif_base: number
  montant_total_producteur: number
  montant_face_recoit: number
  cancellation_reason: string | null
  custom_cancellation_reason: string | null
  fedapay_transaction_id: number | null
  payment_mode: string | null
  accepted_at: string | null
  // Un paiement (escrow) a eu lieu ; fourni par le détail (show) uniquement
  was_paid?: boolean
  // Fenêtre de contestation 72 h (absence Face / annulation Producteur tardive).
  // `settlement_due_at` null = booking sans règlement en attente (ou déjà réglé).
  settlement_due_at?: string | null
  disputed_at?: string | null
  dispute_resolved_at?: string | null
  dispute_outcome?: DisputeOutcome | null
  completion_reminder_sent_at?: string | null
  // Visible de la Face concernée et des admins uniquement (null pour le Producteur).
  dispute_message?: string | null
  face?: BookingUser
  producer?: BookingUser
  can_accept: boolean
  can_refuse: boolean
  can_pay: boolean
  can_rate: boolean
  /** Liste uniquement : l'utilisateur doit agir maintenant (même règle que le filtre « À traiter »). */
  requires_my_action?: boolean
  my_rating: BookingRating | null
  // Expédition UGC (story 3.2) — `whenLoaded` backend : la clé est OMISE quand la
  // relation n'est pas chargée ou n'existe pas (jamais `null` explicite).
  shipment?: Shipment
  /** Deal UGC expédié dont l'argent a été rendu au Producteur (retard) : la Face finit sans être payée. */
  face_pay_returned?: boolean
  // Litige UGC : droit de contester et litiges du deal. Absent sans expédition.
  ugc_dispute?: UgcDisputeContext
  // Livrables vidéo UGC (4.6, `whenLoaded`) — portés à la carte de suivi Face
  // pour la review_note du bandeau de refus + le start du chrono Avis (D-4.6.b).
  deliverables?: Deliverable[]
  // Photos produit UGC (spec photos produit, `whenLoaded`) — clé OMISE sur les
  // listes, chargée sur show/store. URLs signées (disque privé, deux parties).
  product_photos?: ProductPhoto[]
  // Preuve de prix (#315) : deal du nouveau régime, et preuves au détail seulement (clé omise sur les listes).
  price_proof_required?: boolean
  price_proofs?: PriceProof[]
  // Vérification par l'admin d'une demande sans preuve (#316) : null = aucune ; le motif n'est lu que par le Producteur.
  price_review_status?: PriceReviewStatus | null
  price_review_note?: string | null
  /** Instant où une demande en attente ou refusée est close ; null sinon. */
  price_review_expires_at?: string | null
  // Autorisation d'utilisation de l'image : fournie au détail seulement, null/absente sans contrat.
  image_contract?: ImageContract | null
  // Changement de date (détail et réponses des actions seulement) ; absent des listes
  date_change?: BookingDateChange | null
  created_at: string
  updated_at: string
}

// Action principale de la page booking (lot C6) : une seule par état, en haut à droite
// sur ordinateur et dans la barre collée en bas sur téléphone.
export interface BookingPrimaryActionModel {
  /** Identifie l'action : un changement de clé déclenche le fondu. */
  key: string
  label: string
  /** 'ghost' : action de repli (annuler), ou second rôle derrière le bouton plein de la page. */
  kind?: 'primary' | 'ghost'
  icon?: Component
  /** Action qui change de page : rendue en vrai lien. */
  to?: RouteLocationRaw
  disabled?: boolean
  loading?: boolean
  testid?: string
}

// Data for creating a new booking
export interface CreateBookingData {
  face_id: string
  // Shoot fields are omitted for UGC dotations (sent only for cash bookings)
  date_debut?: string
  date_fin?: string
  duree_heures?: number
  type_contenu: string
  lieu?: string
  message?: string
  // UGC fields (sent only when type_contenu === 'UGC')
  type_compensation?: 'product' | 'hybrid'
  // Prestation (#319) : envoyés seulement pour une prestation ; nom et valeur dans nom_produit / valeur_produit
  ugc_nature?: UgcNature
  prestation_description?: string
  prestation_location?: PrestationLocation
  prestation_address?: string
  validity_starts_on?: string
  validity_ends_on?: string
  nom_produit?: string
  valeur_produit?: number
  nombre_videos?: number
  montant_remuneration?: number
  // Photos produit (0-2, facultatives) — leur présence bascule l'envoi en FormData
  product_photos?: File[]
  // Preuve de prix (#315) : facultative ; des fichiers basculent l'envoi en FormData
  price_proof_files?: File[]
  price_proof_links?: string[]
  // Autorisation d'image (flag serveur actif) : conditions + signature du Producteur
  image_terms?: ImageTerms
  signature?: ImageSignature
}

// Booking API response
export interface BookingResponse {
  data: Booking
  message?: string
}

export interface BookingRatingResponse {
  data: BookingRating
  message?: string
}

// Booking filter status for list view
// `to_process` (lot D7) : bookings où l'utilisateur doit agir maintenant — un scope backend, pas un statut.
export type BookingFilterStatus = '' | 'to_process' | 'pending' | 'active' | 'completed' | 'cancelled'

// Booking filter label mapping (French)
export const BookingFilterLabel: Record<BookingFilterStatus, string> = {
  '': 'Tous',
  to_process: 'À traiter',
  pending: 'En attente',
  active: 'En cours',
  completed: 'Terminés',
  cancelled: 'Annulés et refusés',
}

// Server-side sort keys accepted by GET /bookings (`montant` = the viewer's own amount)
export const BOOKING_SORT_KEYS = ['date_debut', 'created_at', 'montant', 'status'] as const
export type BookingSortKey = (typeof BOOKING_SORT_KEYS)[number]

// Optional list parameters (sort / page size) of GET /bookings
export interface BookingListOptions {
  sort?: BookingSortKey | null
  direction?: 'asc' | 'desc'
  perPage?: number
}

// Paginated booking list response
export interface BookingListResponse {
  data: Booking[]
  links: {
    first: string | null
    last: string | null
    prev: string | null
    next: string | null
  }
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

// Booking create result
export interface BookingCreateResult {
  success: boolean
  data?: Booking
  errors?: Record<string, string[]>
  message?: string
  errorCode?: string | null
}

// Pricing preview (calculated client-side for UX)
interface BookingPricingPreview {
  tarifBase: number
  producerCommission: number
  totalProducerPays: number
  faceCommission: number
  faceReceives: number
}

// Payment status for frontend tracking
export type PaymentStatus = 'idle' | 'waiting' | 'confirmed' | 'failed'

/**
 * Calculate booking pricing preview (mirrors backend BookingPricing VO)
 */
export function calculatePricingPreview(tarifBase: number): BookingPricingPreview {
  const producerCommission = Math.round(tarifBase * COMMISSION_RATE)
  const faceCommission = Math.round(tarifBase * COMMISSION_RATE)
  return {
    tarifBase,
    producerCommission,
    totalProducerPays: tarifBase + producerCommission,
    faceCommission,
    faceReceives: tarifBase - faceCommission,
  }
}

// ============================================
// CHAT TYPES
// ============================================

// Message from REST API (includes is_own_message computed by server)
export interface BookingMessage {
  id: number
  booking_id: number
  sender_id: number
  sender_name: string
  content: string
  location?: MessageLocation | null // position partagée, null pour un texte
  is_own_message: boolean
  read_at?: string | null // ISO 8601, null tant que l'autre partie n'a pas lu
  created_at: string // ISO 8601
}

// Message from WebSocket broadcast (no is_own_message — computed client-side)
export interface BookingMessageBroadcast {
  id: number
  booking_id: number
  sender_id: number
  sender_name: string
  content: string
  location?: MessageLocation | null
  created_at: string // ISO 8601
}

// Paginated message list from REST API
export interface BookingMessageListResponse {
  data: BookingMessage[]
  links: {
    first: string | null
    last: string | null
    prev: string | null
    next: string | null
  }
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

// Single message creation response
export interface BookingMessageResponse {
  data: BookingMessage
  message: string
}

// Chat-eligible statuses (can VIEW messages — includes completed for read-only)
export const CHAT_VIEW_STATUSES: BookingStatusType[] = [
  BookingStatus.PAID,
  BookingStatus.IN_PROGRESS,
  BookingStatus.CONFIRMED_BY_FACE,
  BookingStatus.CONFIRMED_BY_PRODUCER,
  BookingStatus.COMPLETED,
]

// Chat-eligible statuses for UGC bookings — miroir de BookingPolicy::viewMessages
// branche UGC (3.1 AC8) : visible dès Accepted, lecture seule à Completed.
// NE PAS élargir CHAT_VIEW_STATUSES (cash) : la policy backend refuse accepted cash.
export const UGC_CHAT_VIEW_STATUSES: BookingStatusType[] = [
  BookingStatus.ACCEPTED,
  BookingStatus.COMPLETED,
]
