/**
 * Mission feature types
 */

import type { Deliverable, PriceProof, PriceReviewStatus, ProductPhoto, Shipment, UgcDisputeContext } from '@/components/ugc'
import type { PrestationLocation, UgcNature } from '@/features/booking/types'
import type { MissionRating } from '@/features/candidature/types'
import type { ImageContract, ImageSignature, ImageTerms, MissionImageTerms } from '@/features/imageContract/types'
import type { MissionDateChange } from '@/features/dateChange/types'

// Mission status enum
export const MissionStatus = {
  DRAFT: 'draft',
  PUBLISHED: 'published',
  PENDING_PAYMENT: 'pending_payment',
  CLOSED: 'closed',
  PENDING_ATTENDANCE_VALIDATION: 'pending_attendance_validation',
  COMPLETED: 'completed',
} as const

export type MissionStatusType = (typeof MissionStatus)[keyof typeof MissionStatus]

// Lot D7 : filtre « À traiter » de la liste Producteur (pas un statut : valeur de `status` de l'URL / de l'API)
export const MISSION_TO_PROCESS_FILTER = 'to_process'

// Lot F4 : filtre « En cours » (groupe backend : publiée, paiement en attente, clôturée, présences à valider)
export const MISSION_ACTIVE_FILTER = 'active'

// Valeur du filtre de la liste : un statut, un groupe (« À traiter », « En cours ») ou rien (Tous)
export type MissionFilterStatus =
  | MissionStatusType
  | typeof MISSION_TO_PROCESS_FILTER
  | typeof MISSION_ACTIVE_FILTER
  | ''

// Mission status labels (French)
export const MissionStatusLabel: Record<MissionStatusType, string> = {
  [MissionStatus.DRAFT]: 'Brouillon',
  [MissionStatus.PUBLISHED]: 'Publiée',
  [MissionStatus.PENDING_PAYMENT]: 'En attente de paiement',
  [MissionStatus.CLOSED]: 'Clôturée',
  [MissionStatus.PENDING_ATTENDANCE_VALIDATION]: 'En attente de validation des présences',
  [MissionStatus.COMPLETED]: 'Terminée',
}

// Lot C3 : statut affiché (dérivé côté serveur de status + type + paiement ; ne remplace pas `status`)
export const MissionDisplayStatus = {
  DRAFT: 'draft',
  PUBLISHED: 'published',
  PAYMENT_IN_PROGRESS: 'payment_in_progress',
  COMMISSION_DUE: 'commission_due',
  PAID_PREPARING: 'paid_preparing',
  CLOSED: 'closed',
  IN_PROGRESS: 'in_progress',
  ATTENDANCE_PENDING: 'attendance_pending',
  COMPLETED: 'completed',
} as const

export type MissionDisplayStatusType = (typeof MissionDisplayStatus)[keyof typeof MissionDisplayStatus]

// Mission type enum
export const MissionType = {
  PUBLICITE: 'publicite',
  FILM: 'film',
  COURT_METRAGE: 'court_metrage',
  CLIP_MUSICAL: 'clip_musical',
  SHOOTING_PHOTO: 'shooting_photo',
  AUTRE: 'autre',
} as const

export type MissionTypeType = (typeof MissionType)[keyof typeof MissionType]

// Mission type labels (French)
export const MissionTypeLabel: Record<MissionTypeType, string> = {
  [MissionType.PUBLICITE]: 'Publicité',
  [MissionType.FILM]: 'Film',
  [MissionType.COURT_METRAGE]: 'Court-métrage',
  [MissionType.CLIP_MUSICAL]: 'Clip musical',
  [MissionType.SHOOTING_PHOTO]: 'Shooting photo',
  [MissionType.AUTRE]: 'Autre',
}

// Mission gender enum
export const MissionGender = {
  HOMME: 'homme',
  FEMME: 'femme',
  TOUS: 'tous',
} as const

export type MissionGenderType = (typeof MissionGender)[keyof typeof MissionGender]

// Mission gender labels (French)
const MissionGenderLabel: Record<MissionGenderType, string> = {
  [MissionGender.HOMME]: 'Homme',
  [MissionGender.FEMME]: 'Femme',
  [MissionGender.TOUS]: 'Homme et Femme',
}

// Producer data embedded in Mission response
export interface MissionProducer {
  id: string
  slug: string | null
  type: 'agency' | 'particulier'
  agency_name: string | null
  first_name: string | null
  last_name: string | null
  display_name: string
  bio: string | null
  profile_photo_url: string | null
  thumbnail_url: string | null
  agency_logo_url: string | null
  agency_logo_thumbnail_url: string | null
  average_rating: number | null
  ratings_count: number
  created_at: string
  updated_at: string
}

export type MissionSummaryStep =
  | 'draft'
  | 'recruiting'
  | 'payment'
  | 'confirmations'
  | 'ready'
  | 'attendance'
  | 'commission'
  | 'price_review' // UGC produit seul retenue par la vérification de prix (#316), commission pas encore payable
  | 'tunnel'
  | 'closed' // UGC clôturée sans aucune Face engagée
  | 'completed'

// Lot C1 : résumé du cycle de vie (détail Producer uniquement, absent des listes).
export interface MissionSummary {
  step: MissionSummaryStep
  candidatures: Record<
    'pending' | 'accepted' | 'confirmed' | 'in_progress' | 'completed' | 'rejected' | 'cancelled' | 'expired',
    number
  >
  selection: {
    faces_wanted: number
    faces_selected: number
    faces_confirmed: number
    freed_places: number
  }
  payment: {
    status: string | null
    expires_at: string | null
    paid_at: string | null
    montant_total_producteur: number | null
  }
  attendance: {
    opens_at: string | null
    can_mark: boolean
    pending: number
    present: number
    absent: number
    disputed: number
  } | null
  ugc_deliverables: {
    to_review: number
    validated: number
    retouche_requested: number
  } | null
  /** Places UGC réglées dont le Producteur doit encore envoyer le produit (0 hors UGC). */
  ugc_shipments_to_send: number
  /**
   * Places d'une mission UGC payante (null sinon) : chacune se règle à l'acceptation d'une Face,
   * sans commission de publication ni `payment`. `total_regle` inclut les places libérées
   * (WeAct garde sa part), pas un paiement rendu en entier.
   */
  ugc_places?: {
    locked: number
    released: number
    refunded: number
    cout_par_face: number
    total_regle: number
  } | null
  /** Places d'une mission prestation (#341) ; clé absente pour toute autre mission. */
  prestation_places?: { filled: number; closed: number }
  completion_blocker: string | null
  /** Lot C8 : Faces terminées que le Producteur n'a pas encore notées (notation facultative). */
  faces_to_rate: number
  /** Lot C9 : toutes les Faces sélectionnées ont échoué (places remboursées) — la mission peut être republiée. */
  all_places_refunded: boolean
  can_edit: boolean
}

// Mission data from API
export type MissionEligibility =
  | 'ok'
  | 'gender_mismatch'
  | 'subscription_required'
  | 'ugc_subscription_required'
  | 'ugc_suspended'

export interface Mission {
  id: string
  titre: string
  description: string
  date_tournage: string
  profil_recherche: string
  budget: number
  date_limite_candidature: string
  nombre_faces_voulu: number
  type_mission: MissionTypeType
  type_mission_label: string
  type_mission_autre: string | null
  // UGC fields (null pour les missions non-UGC) — mirrors MissionResource (story 1.3)
  type_compensation: string | null
  type_compensation_label: string | null
  // Nature d'une mission UGC (#333), null hors UGC. Le nom et la valeur d'une prestation sont dans
  // nom_produit et valeur_produit, sa ville et son quartier dans lieu.
  ugc_nature?: UgcNature | null
  prestation_description?: string | null
  prestation_location?: PrestationLocation | null
  prestation_location_label?: string | null
  /** Bornes de la période de validité, comprises (YYYY-MM-DD). */
  validity_starts_on?: string | null
  validity_ends_on?: string | null
  /** Adresse exacte : le Producteur de la mission et l'admin seulement, clé absente ailleurs. */
  prestation_address?: string | null
  nom_produit: string | null
  valeur_produit: number | null
  nombre_videos: number | null
  montant_remuneration: number | null
  commission_ugc: number | null
  commission_paid_at: string | null
  genre_voulu: MissionGenderType
  genre_voulu_label: string
  lieu: string
  duree: string
  status: MissionStatusType
  status_label: string
  // Lot C3 : statut véridique pour l'affichage (repli sur status_label si absent)
  display_status?: MissionDisplayStatusType
  display_status_label?: string
  is_accepting_candidatures: boolean
  // Lot D8 : marques des cartes (listes Face uniquement, absentes ailleurs)
  my_candidature?: string | null
  my_candidature_label?: string | null
  eligibility?: MissionEligibility
  has_paid_payment: boolean
  // Propriétaire seulement : miroir serveur des règles de POST /complete.
  can_complete?: boolean
  // Commission de publication UGC : remboursée, remboursement demandé, ou null.
  commission_refund?: 'done' | 'requested' | null
  // Espace Producteur : miroir serveur de DELETE (un paiement seulement ouvert se vérifie au clic).
  can_delete?: boolean
  // Espace Producteur : miroir serveur de POST /reopen (faux si la commission a été rendue).
  can_reopen?: boolean
  // Commission de publication que la date limite peut encore rendre ; null s'il n'y a rien à rendre.
  publication_commission?: MissionPublicationCommission | null
  // Lot B4 : places libérées (détail Producer) — remplaçante possible jusqu'au début du tournage
  freed_places_count?: number
  can_replace_freed_place?: boolean
  // Ajout de places (détail Producer, mission UGC publiée ou clôturée non remboursée)
  can_add_places?: boolean
  freed_places_refund_at?: string | null
  // Changement de date : forme Producteur (détail) ou forme Face (sa ligne de réponse) ; null/absent sinon
  date_change?: MissionDateChange | null
  // Lot C1 : résumé du cycle de vie (détail Producer uniquement)
  summary?: MissionSummary
  candidatures_count?: number
  // Autorisation d'image (incrément 2) : conditions signées par le Producteur à la publication ;
  // null/absent = mission sans conditions (publiée avant l'activation), comportement inchangé.
  image_terms?: MissionImageTerms | null
  // Photos produit UGC (spec photos produit, `whenLoaded`) — clé OMISE sur les
  // listes, chargée sur les détails. URLs publiques directes (disque public).
  product_photos?: ProductPhoto[]
  // Preuve de prix (#315) : mission du nouveau régime, et preuves au détail seulement (clé omise sur les listes).
  price_proof_required?: boolean
  price_proofs?: PriceProof[]
  // Vérification par l'admin d'une demande sans preuve (#316) : null = aucune ; le motif n'est lu que par le Producteur.
  price_review_status?: PriceReviewStatus | null
  price_review_note?: string | null
  /** Instant où une demande en attente ou refusée est close ; null sinon. */
  price_review_expires_at?: string | null
  producer?: MissionProducer
  created_at: string
  updated_at: string
}

// Commission de publication d'une mission UGC sans rémunération, annoncée avant de clôturer
export interface MissionPublicationCommission {
  amount: number
  /** Dernier jour de candidature (YYYY-MM-DD). */
  deadline: string
  face_confirmed: boolean
  /** Prestation seulement : WeAct garde la commission (une Face est venue, ou prestation non assurée). */
  prestation_commission_kept?: boolean
}

// Data for creating a new mission
export interface CreateMissionData {
  titre: string
  description: string
  date_tournage?: string // optionnel : champ de tournage masqué pour l'UGC (D-8.1.d) ; requis pour les types standard
  profil_recherche: string
  budget?: number // optionnel : dérivé serveur pour l'UGC (D-1.4.d) ; requis pour les types standard
  date_limite_candidature: string
  nombre_faces_voulu?: number
  type_mission: MissionTypeType | 'ugc' // 'ugc' n'est PAS ajouté à l'enum/labels partagés (D-1.4.b)
  type_mission_autre?: string
  genre_voulu: MissionGenderType
  lieu?: string // optionnel : champ de tournage masqué pour l'UGC (D-8.1.d) ; requis pour les types standard
  duree?: string // optionnel : champ de tournage masqué pour l'UGC (D-8.1.d) ; requis pour les types standard
  // UGC dotation (envoyés uniquement quand type_mission === 'ugc')
  type_compensation?: 'product' | 'hybrid'
  nom_produit?: string
  valeur_produit?: number
  nombre_videos?: number
  montant_remuneration?: number
  // Prestation (#333) : absents pour un produit ; `lieu` porte la ville et le quartier publics
  ugc_nature?: UgcNature
  prestation_description?: string
  prestation_location?: PrestationLocation
  prestation_address?: string // sur place seulement
  validity_starts_on?: string
  validity_ends_on?: string
  // Photos produit (0-2, facultatives, création seulement) — leur présence
  // bascule l'envoi en FormData
  product_photos?: File[]
  // Preuve de prix (#315) : facultative ; des fichiers basculent l'envoi en FormData
  price_proof_files?: File[]
  price_proof_links?: string[]
  // Autorisation d'image (création seulement, drapeau actif) : conditions + signature du Producteur
  image_terms?: ImageTerms
  signature?: ImageSignature
}

// Candidature data (minimal version for mission detail response)
export interface MissionCandidature {
  id: string
  mission_id: string
  face_id: string
  status: string
  status_label: string
  /** Statut effectif d'affichage (`mission_closed` si pending + mission plus publiée, `selection_payment_pending` si mission en attente de paiement). */
  display_status?: string
  display_status_label?: string
  /** Absence mission contestable (72 h) — null/absent sinon. */
  attendance_dispute?: {
    state: 'contestable' | 'contested'
    deadline: string | null
    can_contest: boolean
  } | null
  /** Échéance de confirmation (cash `accepted`, ISO 8601) — null sinon (lot C5). */
  confirmation_deadline?: string | null
  /** Date-limite de reconfirmation UGC (`accepted`, ISO 8601) — null sinon (lot C5). */
  reconfirm_deadline?: string | null
  /** Net reçu par la Face une fois sa place payée (escrow) — null avant sélection payée (lot C5). */
  montant_face_recoit?: number | null
  /** UUID de la conversation (chat) — null tant que la candidature n'est pas acceptée (lot C5). */
  conversation_id?: string | null
  /** La Face peut noter le producteur (candidature terminée, pas encore notée) — lot C8. */
  can_rate?: boolean
  /** Sa propre notation du producteur, sinon null — lot C8. */
  my_rating?: MissionRating | null
  message_motivation: string | null
  created_at: string
  updated_at: string
  /** Expédition UGC (whenLoaded — clé OMISE hors deal UGC expédié, 3.3 AC8). */
  shipment?: Shipment
  /** Deal UGC expédié dont l'argent a été rendu au Producteur (retard) : la Face finit sans être payée. */
  face_pay_returned?: boolean
  /** Livrables vidéo UGC (whenLoaded, 4.6) — review_note du bandeau de refus + start chrono Avis (D-4.6.b). */
  deliverables?: Deliverable[]
  /** Litige UGC, vu par la Face (clé absente hors deal expédié). */
  ugc_dispute?: UgcDisputeContext
  /** Contrat d'image de la Face pour cette mission (null/absent avant sa signature). */
  image_contract?: ImageContract | null
  /** Adresse exacte d'une prestation sur place (#335) : clé absente tant que la place n'est pas confirmée, et une fois close. */
  prestation_address?: string | null
  /** Renoncement à une place prestation (#335) : dernier jour sans sanction (YYYY-MM-DD, inclus), et s'il est encore temps. */
  renounce?: { until: string; without_penalty: boolean }
  /** Place prestation close (#341) : pourquoi, dans les mots de la Face ; clé absente sinon. */
  place_closed?: { title: string; text: string }
}

// Mission API response
export interface MissionResponse {
  data: Mission
  candidature?: MissionCandidature | null
  message?: string
}

// Mission create result
export interface MissionCreateResult {
  success: boolean
  data?: Mission
  errors?: Record<string, string[]>
  message?: string
  errorCode?: string | null
}

// Data for updating a mission (same as create)
export type UpdateMissionData = CreateMissionData

// Mission update result
export interface MissionUpdateResult {
  success: boolean
  data?: Mission
  errors?: Record<string, string[]>
  message?: string
}

// Mission list API response
export interface MissionsListResponse {
  data: Mission[]
  message?: string
}

// Server-side sort keys accepted by GET /producer/missions
export const MISSION_SORT_KEYS = [
  'created_at',
  'date_tournage',
  'date_limite_candidature',
  'status',
  'candidatures_count',
] as const
export type MissionSortKey = (typeof MISSION_SORT_KEYS)[number]

// Query parameters of the paginated producer missions list
export interface MissionListParams {
  page: number
  perPage: number
  status?: MissionFilterStatus
  sort?: MissionSortKey | null
  direction?: 'asc' | 'desc'
}

// Paginated producer missions list (opt-in: sent when page / per_page are given)
export interface PaginatedMissionsResponse {
  data: Mission[]
  message?: string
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

// Mission filters for Face browse
export interface MissionFilters {
  lieu?: string
  budget_min?: number
  budget_max?: number
  date_tournage?: string // Y-m-d format
  type_mission?: MissionTypeType
}

// Paginated missions response (for Face browse)
export interface PaginatedMissionsResponse {
  data: Mission[]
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
  message?: string
}

// ─── Découverte UGC (story 2.2) ───────────────────────────────────────────
// Miroir strict de UgcMissionTeaserResource (backend 2.1, D-2.1.c — 10 clés,
// + product_photos depuis la vitrine photo des cartes = 11).
export interface UgcMissionTeaser {
  id: string
  titre: string
  type_compensation: 'product' | 'hybrid' | null
  type_compensation_label: string | null
  nom_produit: string | null
  valeur_produit: number | null
  nombre_videos: number | null
  // Photos produit (`whenLoaded`) — la découverte UGC les charge pour les deux
  // branches : la carte verrouillée montre la photo (argument d'upsell).
  product_photos?: ProductPhoto[]
  lieu: string
  date_limite_candidature: string | null
  created_at: string | null
  // Mission prestation (#334) : clés absentes pour un produit
  ugc_nature?: UgcNature | null
  prestation_location?: PrestationLocation | null
  prestation_location_label?: string | null
  validity_starts_on?: string | null
  validity_ends_on?: string | null
}

export interface UgcPaywallMeta {
  code?: string
  message: string
  pricing_url?: string
  suspension_url?: string
}

// Un item de découverte : MissionResource complet (Face éligible) ou teaser (free).
export type UgcDiscoveryItem = Mission | UgcMissionTeaser

export interface PaginatedUgcMissionsResponse {
  data: UgcDiscoveryItem[]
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
    can_access_ugc: boolean
    paywall?: UgcPaywallMeta
  }
}

// Mission type option for select inputs
interface MissionTypeOption {
  value: MissionTypeType
  label: string
}

// Mission gender option for select inputs
interface MissionGenderOption {
  value: MissionGenderType
  label: string
}

// Helper to get mission type options
export function getMissionTypeOptions(): MissionTypeOption[] {
  return Object.entries(MissionTypeLabel).map(([value, label]) => ({
    value: value as MissionTypeType,
    label,
  }))
}

// Helper to get mission gender options
export function getMissionGenderOptions(): MissionGenderOption[] {
  return Object.entries(MissionGenderLabel).map(([value, label]) => ({
    value: value as MissionGenderType,
    label,
  }))
}

/**
 * Discriminant UGC côté Face (D-2.3.b) : `type_compensation` est requis à la
 * création d'une mission UGC et structurellement null sur les standard.
 * Ne JAMAIS discriminer par `type_mission === 'ugc'` (hors MissionTypeType,
 * D-1.4.b) ni par `commission_ugc` (masqué pour les requesters Face, 2.1).
 */
export function isUgcMission(mission: Mission): boolean {
  return mission.type_compensation != null
}

/** Mission UGC dont la contrepartie est une prestation (#334), sur la fiche comme sur une carte verrouillée. */
export function isPrestationMission(mission: { ugc_nature?: UgcNature | null }): boolean {
  return mission.ugc_nature === 'prestation'
}
