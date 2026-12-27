/**
 * Shared UGC commission helpers (front mirror of `backend/config/ugc.php`
 * + `App\Services\Ugc\UgcCommissionService::compute`).
 *
 * These constants/helpers are display-only: the persisted commission is ALWAYS
 * recomputed server-side. The front never sends `commission_ugc`.
 */

import { z } from 'zod'
import type { UgcDisputeContext } from './ugcDispute'

export const UGC_COMMISSION_RATE = 0.05
export const UGC_COMMISSION_FLOOR = 2500
export const UGC_PRODUCT_ONLY_VIDEO_COUNT = 2

/** Frais de service Producteur sur le cash d'un booking hybride (miroir de
 *  `BookingPricing::PRODUCER_COMMISSION_RATE` = 0.10, flat). Display-only :
 *  le total réellement encaissé (`montant_total_producteur`) vient du serveur. */
export const UGC_PRODUCER_SERVICE_RATE = 0.1

/** Miroir de backend/config/ugc.php `deliverable_days.unboxing` — copy statique
 *  uniquement (« 7 jours ») : la deadline affichée vient TOUJOURS du serveur
 *  (`unboxing_deadline_at`), jamais d'un calcul front (NFR3, D-3.4.i). */
export const UGC_UNBOXING_DAYS = 7

/** Miroir de backend/config/ugc.php `deliverable_days.avis` — copy statique
 *  (« 14 jours ») : la deadline Avis affichée vient TOUJOURS du serveur
 *  (`avis_deadline_at`), jamais d'un calcul front (NFR3, D-4.6.a). */
export const UGC_AVIS_DAYS = 14

/** Miroirs de backend/config/ugc.php `deliverable_days.prestation_on_site` et `prestation_avis` (#320) :
 *  copy statique (« 3 jours », « 7 jours ») ; les échéances affichées viennent du serveur. */
export const UGC_PRESTATION_ON_SITE_DAYS = 3
export const UGC_PRESTATION_AVIS_DAYS = 7
/** Miroir de backend/config/ugc.php `damage_report_hours` (#314) : copy statique « 72 h ». */
export const UGC_DAMAGE_REPORT_HOURS = 72
/** Miroir de backend/config/ugc.php `false_visit_report_hours` (72 h, #321) : copy statique « 3 jours ». */
export const UGC_FALSE_VISIT_DAYS = 3

export type UgcCompensationType = 'product' | 'hybrid'

/** Commission WeAct (live preview ; le serveur reste autoritatif). */
export function computeUgcCommission(productValue: number): number {
  return Math.max(UGC_COMMISSION_FLOOR, Math.round((productValue || 0) * UGC_COMMISSION_RATE))
}

/** Total Producteur d'un booking hybride (cash + frais service 10 % flat). Display-only :
 *  miroir de `BookingPricing::totalProducerPays` ; le serveur reste autoritatif. */
export function computeUgcHybridProducerTotal(cash: number): number {
  return (cash || 0) + Math.round((cash || 0) * UGC_PRODUCER_SERVICE_RATE)
}

/** Kinds de la primitive StatusPill (UX-DR3) — états du tunnel booking UGC. */
export type StatusPillKind =
  | 'pending'
  | 'paid'
  | 'accepted'
  | 'shipped'
  | 'received'
  | 'delivered'
  | 'completed'
  | 'overdue'
  | 'suspended'
  | 'closed'
  | 'dispute'

// ---------- Shipment (tunnel UGC étape 3+, story 3.2) ----------

/**
 * Expédition d'un deal UGC — miroir de ShipmentResource (3.1).
 * `tunnel_status` est volontairement un `string` OUVERT (pas d'union fermée) :
 * l'enum backend UgcTunnelStatus a des cases réservés (épics 4-5) qui doivent
 * arriver sans redéploiement front (règle fan-out 3.1).
 */
export interface Shipment {
  id: string
  /** Null pour un booking prestation (#319) : rien n'est expédié. Toujours rempli pour un produit. */
  transporteur: string | null
  numero_suivi: string | null
  note_envoi: string | null
  tunnel_status: string
  tunnel_status_label: string
  /** Null pour un booking prestation (#319), en attente de passage. */
  shipped_at: string | null
  recu_le: string | null
  /** Échéance Unboxing dérivée serveur (recu_le + config) — null avant réception (3.3 AC7). */
  unboxing_deadline_at: string | null
  /** Échéance Avis dérivée serveur (validated_at Unboxing + config) — null hors avis_pending (4.6). */
  avis_deadline_at: string | null
  /** Délais arrêtés par un signalement « produit abîmé » ouvert (#314) : aucune échéance ne court. */
  deadlines_paused?: boolean
  /** Temps qui attend la Face, figé au signalement, en secondes ; null hors pause. */
  paused_remaining_seconds?: number | null
  /** Null pour un booking prestation (#319) : aucun destinataire de colis. */
  destinataire: {
    nom: string
    ville: string | null
    pays: string | null
  } | null
  /** Photos de réception (preuve « produit reçu » uploadée par la Face — spec réception).
   *  URLs signées (disque privé). Absente/vide pour les shipments pré-deploy — les UI
   *  tolèrent l'absence (aucune section vide). */
  reception_photos?: ProductPhoto[]
  created_at: string
}

export interface ConfirmShipmentPayload {
  transporteur: string
  numero_suivi: string
  note_envoi?: string
}

export interface ShipmentResponse {
  data: Shipment
  message?: string
  /** Réception et passage confirmés par la Face : ses droits de litige d'après la confirmation. */
  ugc_dispute?: UgcDisputeContext
}

// ---------- Deliverable (livrable vidéo UGC, stories 4.1/4.2) ----------

/** Progression d'upload multipart. Redéclaré ici (≡ features/face VideoUploadProgress)
 *  pour garder components/ugc sans dépendance vers features/face (D-4.2.j). */
export interface UgcUploadProgress {
  loaded: number
  total: number
  percentage: number
}

/**
 * Photo produit d'une dotation UGC — miroir de ProductPhotoResource (spec
 * photos produit). URLs disk-aware côté serveur : mission = asset public
 * direct ; booking = URL signée TTL court. `grid_url`/`large_url` retombent
 * sur l'original tant que les variantes ne sont pas générées — le shape
 * satisfait HqLightboxPhoto (useHqLightbox).
 */
export interface ProductPhoto {
  id: string
  position: number
  photo_url: string | null
  grid_url: string | null
  large_url: string | null
}

/**
 * Preuve de prix d'un UGC (#315) — miroir de PriceProofResource. `url` est l'adresse à
 * ouvrir : URL signée à durée courte pour un fichier, le lien lui-même pour un lien.
 */
export interface PriceProof {
  id: string
  kind: 'file' | 'link'
  /** Nom du fichier envoyé, ou le lien lui-même. */
  name: string | null
  mime_type: string | null
  url: string | null
  created_at: string | null
}

/** Au plus 5 preuves de prix par booking ou mission, fichiers et liens réunis. */
export const PRICE_PROOF_MAX = 5

/**
 * Réponse de la Face à « La valeur annoncée correspond-elle ? » (#317), envoyée avec la confirmation
 * de réception. Obligatoire sur un deal du nouveau régime (`price_proof_required`).
 */
export type PriceValueAnswer = 'yes' | 'no' | 'unknown'

export const PRICE_VALUE_ANSWERS: ReadonlyArray<{ value: PriceValueAnswer; label: string }> = [
  { value: 'yes', label: 'Oui' },
  { value: 'no', label: 'Non' },
  { value: 'unknown', label: 'Je ne sais pas' },
]

/**
 * Métadonnées d'un livrable vidéo — miroir de DeliverableResource (4.1).
 * JAMAIS de video_path ni d'URL signée (lecture Producteur = 4.4).
 * `kind`/`validation_status` `string` OUVERTS (parité tunnel_status) :
 * l'affichage passe TOUJOURS par les *_label serveur.
 */
export interface Deliverable {
  id: string
  kind: string
  kind_label: string
  validation_status: string
  validation_status_label: string
  /** Note de revue Producteur (motif rejet/retouche) — exposée par DeliverableResource (4.3). */
  review_note: string | null
  /** Timestamp de validation (Unboxing validé) — start du chrono Avis côté Face (4.6). */
  validated_at: string | null
  chrono_started_at: string
  deadline_at: string
  duree_seconds: number | null
  created_at: string | null
}

export interface DeliverableResponse {
  data: Deliverable
  message?: string
}

/** Validation bloquée par un litige UGC : textes écrits par l'API, affichés tels quels. */
export interface DeliverableValidationBlock {
  reason: string
  title: string
  message: string
}

/**
 * Livrable enrichi pour l'inbox de validation Producteur (5A, 4.4) — miroir de
 * DeliverableReviewResource. Porte le contexte owner + les URLs média signées
 * (la Face n'a JAMAIS d'URL). kind/validation_status/owner_type `string` ouverts.
 */
export interface DeliverableReviewItem {
  id: string
  kind: string
  kind_label: string
  validation_status: string
  validation_status_label: string
  review_note: string | null
  submitted_at: string | null
  chrono_started_at: string
  deadline_at: string
  review_due_at: string | null
  duree_seconds: number | null
  owner_type: string | null
  owner_id: string | null
  /** Mission de la candidature (uuid) ; null pour un booking. */
  mission_id: string | null
  /** Pourquoi la vidéo ne peut pas être validée ; null si elle peut l'être. */
  validation_block: DeliverableValidationBlock | null
  /** Signalement « produit abîmé » ouvert (#314) : ni validation, ni refus, ni retouche avant la décision. */
  review_paused?: boolean
  face_name: string | null
  product_name: string | null
  /** Booking prestation (#319) ou produit expédié. */
  nature?: 'product' | 'prestation'
  video_url: string
  thumbnail_url: string | null
  /** Argent du deal déjà rendu au Producteur : valider cette vidéo ne verse rien à la Face. */
  face_pay_returned?: boolean
}

export interface DeliverableReviewListResponse {
  data: DeliverableReviewItem[]
}

/**
 * Livrable VALIDÉ exposé dans la bibliothèque d'assets Producteur (4.7) — miroir
 * de DeliverableAssetResource. Orienté ARCHIVE (≠ DeliverableReviewItem, file
 * d'action) : pas de champs review-only (review_note/submitted_at/review_due_at/
 * deadline_at/chrono_started_at), mais porte `validated_at` + `download_url`
 * (lien signé Content-Disposition: attachment). kind/validation_status/owner_type
 * `string` ouverts (parité tunnel). La Face n'a JAMAIS d'URL.
 */
export interface DeliverableAssetItem {
  id: string
  kind: string
  kind_label: string
  validation_status: string
  validation_status_label: string
  validated_at: string | null
  duree_seconds: number | null
  owner_type: string | null
  owner_id: string | null
  face_name: string | null
  product_name: string | null
  video_url: string
  thumbnail_url: string | null
  download_url: string
}

/**
 * Vidéo retirée au Producteur par un litige qui a clos le deal (#313) : hors de la liste, sans
 * aucun lien. `notice` est l'avis reçu par le Producteur, identique pour les vidéos d'un même deal.
 */
export interface WithdrawnDeliverableItem {
  id: string
  kind_label: string
  face_name: string | null
  product_name: string | null
  withdrawn_at: string | null
  notice: string | null
}

export interface DeliverableAssetListResponse {
  data: DeliverableAssetItem[]
  /** Absent des réponses d'avant le retrait. */
  withdrawn?: WithdrawnDeliverableItem[]
}

/** Formule à côté d'une pastille « UGC » : « UGC prestation seule » s'y lit « Prestation seule ». */
export function formulaBesideUgc(label: string): string {
  const formula = label.replace(/^UGC /, '')
  return formula.charAt(0).toUpperCase() + formula.slice(1)
}

/** Sous le nom du Producteur ; la dotation ne se dit que d'un produit. */
export function verifiedProducerText(isPrestation: boolean): string {
  return isPrestation ? 'Producteur vérifié' : 'Producteur vérifié — dotation réglée via WeAct'
}

/** Motif de suspension UGC (miroir UgcSuspensionReason backend, story 5.1/5.2 ; prestation sans passage : #322). */
export type UgcSuspensionReasonCode = 'unboxing_deadline_missed' | 'avis_deadline_missed' | 'visit_not_confirmed'

/** Deal en cause d'une suspension — null si shipment supprimé. */
export interface UgcSuspensionDeal {
  owner_kind: 'booking' | 'candidature'
  owner_uuid: string | null
  product_name: string
  missed_deadline_at: string | null
  /** Deal clos par litige : la reprise en retard n'est plus possible. */
  closed_by_dispute: boolean
  /** Argent du deal rendu au Producteur : la Face peut finir en retard, sans être payée. */
  face_pay_returned?: boolean
  /** Place de mission seulement ; vide sans nom affichable. */
  producer_name?: string
  /** Mission prestation : dernier jour de la période, `AAAA-MM-JJ`. */
  validity_ends_on?: string | null
  /** Prestation : où elle a lieu. */
  prestation_location?: 'on_site' | 'at_face_home' | null
}

/** Bloc suspension active (data.suspension de GET /face/ugc/suspension). */
export interface UgcSuspensionStatus {
  reason: UgcSuspensionReasonCode
  reason_label: string
  suspended_at: string
  reactivation_deadline: string
  appeal_status: 'none' | 'pending' | 'accepted' | 'rejected'
  deal: UgcSuspensionDeal | null
}

/** Réponse GET /face/ugc/suspension. */
export interface UgcSuspensionStatusResponse {
  data: {
    is_suspended: boolean
    suspension: UgcSuspensionStatus | null
  }
}

/** Réponse 200 des actions POST resume / appeal (story 5.4). */
export interface UgcSuspensionActionResponse {
  message: string
}

/** Chips transporteur de l'écran 4A — sucre UI (D-3.1.e), le serveur reçoit du texte libre. */
export const UGC_CARRIER_CHIPS = ['Gozem', 'Yango', 'Livreur', 'Autre'] as const

/** Miroir client de ConfirmShipmentRequest (3.1) — le serveur reste autoritatif. */
export const ugcShipmentSchema = z.object({
  transporteur: z
    .string()
    .trim()
    .min(1, 'Le transporteur est obligatoire')
    .max(100, 'Le transporteur ne peut pas dépasser 100 caractères'),
  numero_suivi: z
    .string()
    .trim()
    .min(1, 'Le numéro de suivi est obligatoire')
    .max(100, 'Le numéro de suivi ne peut pas dépasser 100 caractères'),
  note_envoi: z
    .string()
    .trim()
    .max(500, 'La note ne peut pas dépasser 500 caractères')
    .optional(),
})

/**
 * Couleur de pastille par statut tunnel. Default OBLIGATOIRE : les cases
 * réservés (épics 4-5) doivent rendre un état neutre, jamais throw.
 * Le label affiché vient TOUJOURS de tunnel_status_label (serveur).
 */
export function tunnelStatusToPillKind(status: string): StatusPillKind {
  switch (status) {
    // Booking prestation (#319) : accepté, la Face n'est pas encore passée.
    case 'awaiting_visit':
      return 'accepted'
    case 'shipped':
      return 'shipped'
    case 'received':
    case 'unboxing_in_review':
    case 'avis_pending':
    case 'avis_in_review':
      return 'received'
    case 'completed':
      return 'completed'
    case 'overdue':
      return 'overdue'
    case 'suspended':
      return 'suspended'
    case 'closed_by_dispute':
      return 'closed'
    default:
      return 'pending'
  }
}

/**
 * Deal clos par un administrateur à l'issue d'un litige : état final, sans étape, délai ni action.
 * Le statut du booking ou de la candidature dit alors « annulé » : c'est cet état qui prime à l'écran.
 */
export function isClosedByDispute(shipment: Shipment | null | undefined): boolean {
  return shipment?.tunnel_status === 'closed_by_dispute'
}

/** Libellé d'un deal clos par un administrateur, identique pour les deux parties et pour l'admin. */
export const CLOSED_BY_DISPUTE_LABEL = 'Clos par litige'

/** Deal UGC payant dont l'argent a été rendu au Producteur (Face en retard) : la Face finit sans être payée. */
export const PAY_RETURNED_LABEL = 'Argent rendu au Producteur'
export const PAY_RETURNED_UPLOAD_TEXT = 'Cette vidéo ne sera pas payée\u00A0: l\'argent a été rendu au Producteur.'
export const PAY_RETURNED_DONE_TEXT =
  'Vous avez terminé en retard\u00A0: l\'argent a été rendu au Producteur, rien ne vous est versé.'

/**
 * « Clos par litige », à afficher à la place du statut : celui d'une candidature close dit
 * « Annulée », alors qu'aucune des deux parties ne l'a annulée. Null pour tout autre deal.
 */
export function closedByDisputeLabel(deal: { shipment?: Shipment | null }): string | null {
  return isClosedByDispute(deal.shipment) ? CLOSED_BY_DISPUTE_LABEL : null
}

/** Vidéo que la Face doit envoyer maintenant, avec son délai (dates du serveur) ; null si rien n'est attendu. */
export interface ActiveUpload {
  kind: 'unboxing' | 'avis'
  startedAt: string
  deadlineAt: string
}

export const VIDEO_LABELS = { unboxing: 'Unboxing', avis: 'Avis' } as const

/**
 * Nom d'une vidéo dans une phrase (« votre vidéo … ») : sur une prestation (#320), l'Unboxing est la
 * vidéo sur place.
 */
export function videoLabel(kind: 'unboxing' | 'avis', prestation: boolean): string {
  return prestation && kind === 'unboxing' ? 'sur place' : VIDEO_LABELS[kind]
}

/** Messages du dépôt d'une vidéo, communs aux pages booking et mission de la Face. */
export function uploadMessages(kind: 'unboxing' | 'avis', prestation: boolean) {
  const label = videoLabel(kind, prestation)
  return {
    uploaded: `Vidéo ${label} déposée\u00A0: en attente de validation`,
    alreadyUploaded: `Votre vidéo ${label} a déjà été déposée.`,
    failed: `La vidéo ${label} n'a pas pu être envoyée. Réessayez.`,
  }
}

export function activeUpload(shipment: Shipment | null | undefined, deliverables: Deliverable[] = []): ActiveUpload | null {
  // Délais arrêtés (#314) : aucun chrono ne court, la carte du litige dit le temps qui attend la Face.
  if (shipment?.deadlines_paused) return null
  if (shipment?.tunnel_status === 'received' && shipment.recu_le && shipment.unboxing_deadline_at) {
    return { kind: 'unboxing', startedAt: shipment.recu_le, deadlineAt: shipment.unboxing_deadline_at }
  }
  if (shipment?.tunnel_status === 'avis_pending' && shipment.avis_deadline_at) {
    // Le délai de l'Avis part de la validation de l'Unboxing.
    const startedAt = deliverables.find((d) => d.kind === 'unboxing' && d.validation_status === 'validated')?.validated_at
    if (startedAt) return { kind: 'avis', startedAt, deadlineAt: shipment.avis_deadline_at }
  }
  return null
}

/**
 * Branche shipment commune aux deux helpers de step (une seule table de
 * mapping). Inconnu → 4 (post-expédition, jamais < 4) — cases réservés 4-5.
 */
function shipmentTunnelStep(shipment: Shipment): number {
  switch (shipment.tunnel_status) {
    case 'closed_by_dispute':
      return 0
    // Booking prestation (#319) : accepté, rien n'est expédié.
    case 'awaiting_visit':
      return 3
    case 'shipped':
      return 4
    case 'received':
    case 'unboxing_in_review':
      return 5
    case 'avis_pending':
    case 'avis_in_review':
      return 6
    case 'completed':
      return 7
    default:
      return 4
  }
}

/**
 * Étape courante (1-6) de la timeline UGC ; 7 = tunnel terminé, 0 = neutre
 * (deal mort : refusé/expiré/annulé — la carte « raison » couvre déjà).
 * L'amont se lit sur le statut booking, l'aval sur shipment.tunnel_status
 * (D-3.1.a/D-3.1.c). Defaults obligatoires (cases réservés).
 */
export function ugcTunnelStep(bookingStatus: string, shipment?: Shipment | null): number {
  if (shipment) {
    return shipmentTunnelStep(shipment)
  }

  switch (bookingStatus) {
    case 'pending':
      return 1
    case 'commission_paid':
      return 2
    case 'accepted':
      return 3
    case 'completed':
      return 7
    default:
      return 0
  }
}

/**
 * Étape timeline UGC d'une CANDIDATURE (mission UGC, story 3.4). L'amont se lit
 * sur le statut candidature (la commission mission est payée AU PUBLISH → une
 * candidature vivante est au moins à l'étape 2), l'aval sur le shipment.
 * 0 = neutre (rejetée/annulée/inconnue). Ne PAS détourner ugcTunnelStep pour
 * une candidature (statuts amont différents — note 3.2 reconduite).
 */
export function ugcCandidatureTunnelStep(candidatureStatus: string, shipment?: Shipment | null): number {
  if (shipment) {
    return shipmentTunnelStep(shipment)
  }

  switch (candidatureStatus) {
    case 'pending':
    case 'accepted':
      return 2
    case 'confirmed':
    case 'in_progress':
      return 3
    case 'completed':
      return 7
    default:
      return 0
  }
}
