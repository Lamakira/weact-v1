/**
 * Candidature feature types
 */

import type { Deliverable, Shipment, UgcDisputeContext } from '@/components/ugc'
import type { UgcNature } from '@/features/booking/types'
import type { ImageContract } from '@/features/imageContract/types'
import type { FaceVideoView } from '@/features/face/types'

// Candidature status enum
export const CandidatureStatus = {
  PENDING: 'pending',
  ACCEPTED: 'accepted',
  CONFIRMED: 'confirmed',
  IN_PROGRESS: 'in_progress',
  COMPLETED: 'completed',
  REJECTED: 'rejected',
  CANCELLED: 'cancelled',
  EXPIRED: 'expired',
} as const

export type CandidatureStatusType = (typeof CandidatureStatus)[keyof typeof CandidatureStatus]

// Lot D7 : filtre « À traiter » de « Mes candidatures » (pas un statut : valeur de `status` de l'URL / de l'API)
export const CANDIDATURE_TO_PROCESS_FILTER = 'to_process'

// Lot F4 : filtre « En cours » (groupe backend : acceptée, confirmée, en cours de mission)
export const CANDIDATURE_ACTIVE_FILTER = 'active'

// Valeur du filtre de la liste : un statut, un groupe (« À traiter », « En cours ») ou rien (Tous)
export type CandidatureFilterStatus =
  | CandidatureStatusType
  | typeof CANDIDATURE_TO_PROCESS_FILTER
  | typeof CANDIDATURE_ACTIVE_FILTER
  | ''

// Candidature status labels (French)
export const CandidatureStatusLabel: Record<CandidatureStatusType, string> = {
  [CandidatureStatus.PENDING]: 'En attente',
  [CandidatureStatus.ACCEPTED]: 'Acceptée',
  [CandidatureStatus.CONFIRMED]: 'Confirmée',
  [CandidatureStatus.IN_PROGRESS]: 'En cours',
  [CandidatureStatus.COMPLETED]: 'Terminée',
  [CandidatureStatus.REJECTED]: 'Refusée',
  [CandidatureStatus.CANCELLED]: 'Annulée',
  [CandidatureStatus.EXPIRED]: 'Expirée',
}

// Candidature data from API
export interface Candidature {
  id: string
  mission_id: string
  face_id: string
  status: CandidatureStatusType
  status_label: string
  message_motivation: string | null
  /**
   * Échéance de confirmation (ISO 8601, lot B3) d'une candidature cash `accepted` non encore
   * confirmée ; null sinon. Optionnel : évite de casser les fixtures existantes.
   */
  confirmation_deadline?: string | null
  created_at: string
  updated_at: string
}

// Candidature API response (single)
export interface CandidatureResponse {
  data: Candidature
  message?: string
}

/**
 * Accept-candidature result (8-5). Surfaces the FedaPay `checkout_url` returned
 * by the backend when accepting a HYBRID mission candidature (payment at
 * acceptance) ; absent for product-only (free direct accept). Mirrors
 * bookingApi.payBooking's `BookingResponse & { checkout_url }` shape.
 */
export type AcceptCandidatureResult = CandidatureResponse & { checkout_url?: string }

/**
 * Release-candidature result (9-2). Payload « lean » de dénouement (calque
 * CandidaturePaymentStatusResponse), PAS un CandidatureResource : le backend
 * renvoie le nouveau statut + un message après libération du slot (9-1, D-9.1.h).
 */
export interface ReleaseCandidatureResponse {
  data: {
    candidature_status: CandidatureStatusType
    message: string
  }
}

/**
 * Self-heal payment-status poll response for a hybrid candidature (8-5).
 * The overlay polls until candidature_status === 'accepted' (success) or
 * payment_status === 'failed' (retryable). Lean payload (mirror of the other
 * *payment-status endpoints), not a full CandidatureResource.
 */
export interface CandidaturePaymentStatusResponse {
  data: {
    candidature_status: CandidatureStatusType
    payment_status: 'pending' | 'paid' | 'failed' | 'refunded'
    is_trackable: boolean
  }
}

// Apply to mission request data
export interface ApplyToMissionData {
  message_motivation?: string
}

// Apply to mission result
export interface ApplyToMissionResult {
  success: boolean
  data?: Candidature
  error?: {
    code: string
    message: string
  }
}

// Mission summary for candidature list (nested in FaceCandidature)
export interface MissionSummary {
  id: string
  titre: string
  date_tournage: string | null // null pour l'UGC (champs tournage masqués, ugc-8-1)
  lieu: string | null // idem
  budget: number
  /**
   * Discriminant UGC (D-8.3.a) : absent/null = standard, 'product'|'hybrid' = UGC.
   * Optionnel volontairement : le backend l'envoie toujours (null pour le cash),
   * mais l'optionalité évite de casser les fixtures `FaceCandidature` des specs
   * existants — le runtime `!= null` traite absent ET null comme cash.
   */
  type_compensation?: string | null
  /** Produit ou prestation (#334), null hors UGC : change « Vous recevez ». */
  ugc_nature?: UgcNature | null
  /** Lot F4 : champs UGC de la carte de candidature (optionnels, comme type_compensation). */
  nom_produit?: string | null
  nombre_videos?: number | null
  montant_remuneration?: number | null
}

// Producer summary for candidature list (nested in FaceCandidature)
export interface ProducerSummary {
  id: string
  display_name: string
  type: 'agency' | 'particulier'
  profile_photo_url: string | null
  // 150px avatar variant — server falls back to the original while the
  // variant job is pending
  profile_photo_thumbnail_url: string | null
}

/**
 * Statut effectif d'affichage Face : le statut stocké, ou `mission_closed` quand la
 * candidature est `pending` mais que sa mission n'est plus publiée, ou
 * `selection_payment_pending` quand la mission attend le paiement de la sélection
 * (statut stocké inchangé côté backend : une réouverture reste possible).
 */
export type CandidatureDisplayStatus =
  | CandidatureStatusType
  | 'mission_closed'
  | 'selection_payment_pending'

/**
 * Absence déclarée par le Producteur sur une mission, contestable par la Face
 * pendant 72 h (backend : `deadline` = notified_at + 72 h). Clé absente/null hors
 * absence contestable ou déjà contestée.
 */
export interface AttendanceDispute {
  state: 'contestable' | 'contested'
  deadline: string | null
  can_contest: boolean
}

/** Notation du producteur donnée par la Face à la fin de la mission (lot C8). */
export interface MissionRating {
  score: number
  comment: string | null
  created_at: string | null
}

// Face candidature for list view (includes mission and producer summary)
export interface FaceCandidature {
  id: string
  status: CandidatureStatusType
  status_label: string
  /** Statut effectif d'affichage (optionnel : évite de casser les fixtures existantes). */
  display_status?: CandidatureDisplayStatus
  display_status_label?: string
  /** Absence mission contestable (72 h) — null/absent sinon. */
  attendance_dispute?: AttendanceDispute | null
  message_motivation: string | null
  created_at: string
  mission: MissionSummary
  producer: ProducerSummary
  conversation_id: string | null
  /** Contrat d'image à signer pour confirmer : la Face est menée à la page de la mission (clé absente drapeau éteint). */
  must_sign_image_contract?: boolean
  /**
   * Date-limite de reconfirmation (ISO 8601) d'une candidature UGC acceptée
   * (accepted_at + ugc.reconfirm_window_hours, 9-1/9-2). null hors UGC accepté
   * (cash, ou déjà reconfirmée/annulée). Optionnel : calque type_compensation,
   * évite de casser les fixtures FaceCandidature existantes.
   */
  reconfirm_deadline?: string | null
  /** Échéance de confirmation (ISO 8601, lot B3) d'une candidature cash `accepted` ; null sinon. */
  confirmation_deadline?: string | null
  /** La Face peut noter le producteur (candidature terminée, pas encore notée) — lot C8. */
  can_rate?: boolean
  /** Sa propre notation du producteur, sinon null — lot C8. */
  my_rating?: MissionRating | null
  /** Expédition UGC (whenLoaded — clé OMISE hors deal UGC expédié, 3.3 AC8). */
  shipment?: Shipment
  /** Deal UGC expédié dont l'argent a été rendu au Producteur (retard) : la Face finit sans être payée. */
  face_pay_returned?: boolean
  /** Place prestation close (#341) : pourquoi, dans les mots de la Face ; clé absente sinon. */
  place_closed?: { title: string; text: string }
}

// Paginated candidatures response for Face list view
export interface FaceCandidatureListResponse {
  data: FaceCandidature[]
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

// Status badge color mapping
export const CandidatureStatusColor: Record<CandidatureStatusType, string> = {
  [CandidatureStatus.PENDING]: 'yellow',
  [CandidatureStatus.ACCEPTED]: 'blue',
  [CandidatureStatus.CONFIRMED]: 'green',
  [CandidatureStatus.IN_PROGRESS]: 'purple',
  [CandidatureStatus.COMPLETED]: 'emerald',
  [CandidatureStatus.REJECTED]: 'red',
  [CandidatureStatus.CANCELLED]: 'gray',
  [CandidatureStatus.EXPIRED]: 'gray',
}

// Face summary for Producer candidature list (nested in ProducerCandidature)
export interface FaceSummary {
  id: string
  display_name: string
  /** Compte supprimé : son nom de remplacement n'entre dans aucune phrase. */
  is_deleted?: boolean
  profile_photo_url: string | null
  // 150px avatar variant — server falls back to the original while the
  // variant job is pending
  profile_photo_thumbnail_url: string | null
  category: string | null
  /** Libellé de catégorie accordé au sexe de la Face (calculé par l'API) ; absent des anciens payloads. */
  category_label?: string | null
  city: string | null
  tarif_horaire: number | null
  tarif_journalier: number | null
  has_elite_badge: boolean
}

// Note donnée par le Producteur à une Face (lot C8)
export interface ProducerCandidatureRating {
  score: number
  comment: string | null
  created_at: string | null
}

// Producer candidature for list view (includes face summary)
export interface ProducerCandidature {
  id: string
  status: CandidatureStatusType
  status_label: string
  message_motivation: string | null
  /** Échéance de confirmation de la Face (ISO 8601, lot B3) tant que la candidature est `accepted` ; null sinon. */
  confirmation_deadline?: string | null
  /** Date-limite de reconfirmation UGC (ISO 8601) tant que la candidature est `accepted` ; null sinon. */
  reconfirm_deadline?: string | null
  /** Contrat d'image de la Face pour cette mission (null/absent : pas encore signé ou mission sans conditions). */
  image_contract?: ImageContract | null
  /** Lot B4 : cette candidature non retenue peut reprendre une place libérée (éligibilité calculée côté serveur). */
  can_replace_freed_place?: boolean
  /** Mission UGC : la Face peut recevoir une mission UGC (abonnement actif ET non suspendue) ; null/absent hors UGC. */
  face_ugc_available?: boolean | null
  /** Lot C8 : le Producteur peut noter cette Face (candidature terminée, pas encore notée). */
  can_rate?: boolean
  /** Lot C8 : la note donnée par le Producteur à cette Face, sinon null. */
  my_rating?: ProducerCandidatureRating | null
  created_at: string
  conversation_id: string | null
  face: FaceSummary
  // Expédition UGC (story 3.2) — `whenLoaded` backend : clé OMISE si absente.
  shipment?: Shipment
  deliverables?: Deliverable[]
  /** Ce que « Libérer la place » ferait ; null si le serveur refuserait (mission UGC). */
  release?: CandidatureRelease | null
  /** Place prestation que le début de la période empêche de libérer (#337) ; clé absente pour un produit. */
  release_period_started?: ReleasePeriodStarted | null
  /** Suivi d'une place prestation (#341) ; clé absente pour un produit. */
  place?: PrestationPlaceTracking
  /** Litige UGC : clé absente hors deal expédié. */
  ugc_dispute?: UgcDisputeContext
}

/** Annonce avant de libérer une place UGC. `amounts` : place payée seulement. */
export interface CandidatureRelease {
  reopens_mission: boolean
  amounts: { paid: number; refunded: number; kept: number } | null
  /**
   * Mission prestation seulement (#337), dates `AAAA-MM-JJ`. `open_until` : dernier jour où une autre Face
   * pourrait postuler, null si la place reste fermée ; `closed_since` : date limite passée, null si les
   * candidatures sont closes pour une autre raison.
   */
  prestation?: {
    name: string | null
    open_until: string | null
    closed_since: string | null
    period_starts_on: string | null
  }
}

/** Dates d'une place prestation, et pourquoi elle est close (texte du serveur, déjà neutre). */
export interface PrestationPlaceTracking {
  accepted_at: string | null
  confirmed_at: string | null
  /** Dernier jour pour renoncer sans sanction ; null une fois passé. */
  renounce_until: string | null
  /** Dernier jour de la période. */
  visit_until: string | null
  closed: {
    kind: string
    text: string | null
    reopening: string | null
    /** La place est de nouveau proposée aux candidatures. */
    is_open: boolean
  } | null
}

/** `closes_on` : jour où la place est fermée si la Face ne vient pas ; null si elle n'a pas confirmé sa place. */
export interface ReleasePeriodStarted {
  starts_on: string | null
  ends_on: string | null
  closes_on: string | null
}

// Paginated candidatures response for Producer list view
export interface ProducerCandidatureListResponse {
  data: ProducerCandidature[]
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

// Face photo for photo gallery
export interface FacePhoto {
  id: string
  photo_url: string
  // Server-side fallback chains (legacy rows / variant job still pending):
  // grid_url → medium → original, large_url → medium → original
  grid_url: string | null
  large_url: string | null
  thumbnail_url: string
  position: number
}

// Face experience for experience list
export interface FaceExperience {
  id: string
  titre: string
  description: string | null
  date_debut: string | null
  date_fin: string | null
  is_ongoing: boolean
  formatted_period: string | null
}

// Candidate full profile for Producer view (complete Face data)
export interface CandidateFullProfile {
  id: string
  nom: string
  prenom: string
  username: string | null
  sexe: string | null
  sexe_label: string | null
  age: number | null
  nationalite: string | null
  langues: string[] | null
  profile_photo_url: string | null
  thumbnail_url: string | null
  presentation_video_url: string | null
  presentation_video_hd_url?: string | null
  presentation_video_thumbnail_url: string | null
  videos?: FaceVideoView[]
  bio: string | null
  ville: string | null
  pays: string | null
  formatted_location: string | null
  taille: number | null
  poids: number | null
  // Absents du profil invité : tailles de vêtement réservées aux Producteurs connectés
  taille_tshirt?: string | null
  taille_veste?: string | null
  taille_pantalon?: number | null
  pointure?: number | null
  categories: Array<{ value: string; label: string }>
  niches: Array<{ value: string; label: string }>
  tarif_horaire: number | null
  tarif_journalier: number | null
  formatted_tarif_horaire: string | null
  formatted_tarif_journalier: string | null
  is_available: boolean
  availability_badge: string
  availability_badge_color: string
  profile_completion_percentage: number
  profile_completion_is_complete: boolean
  average_rating: number | null
  ratings_count: number
  experiences: FaceExperience[]
  has_elite_badge: boolean
  photos: FacePhoto[]
  // Préférence « UGC payants uniquement » (valeur effective) et son minimum en FCFA, fournis par l'API.
  ugc_paid_only?: boolean
  ugc_paid_only_min_amount?: number
}

// API response for candidate full profile
export interface CandidateFullProfileResponse {
  data: CandidateFullProfile
}
