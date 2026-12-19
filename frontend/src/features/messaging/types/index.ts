/**
 * Messaging feature types
 */
import type { CandidatureStatusType } from '@/features/candidature/types'

// Position instantanée envoyée par l'expéditeur (jamais de suivi en direct)
export interface SharedLocation {
  lat: number
  lng: number
  accuracy_m: number | null
}

// Position telle que renvoyée par l'API : lien Google Maps calculé côté serveur
export interface MessageLocation extends SharedLocation {
  maps_url: string
}

// Message data from API
export interface Message {
  id: number
  content: string
  // null (ou absente) pour un message texte
  location?: MessageLocation | null
  sender_id: number
  sender_type: string
  sender_name: string
  is_own_message: boolean
  read_at: string | null
  created_at: string
}

// Other participant in conversation (Face or Producer)
export interface OtherParticipant {
  id: string
  name: string
  photo_url: string | null
  // 150px avatar variant — server falls back to the original while the
  // variant job is pending, so it is only null when photo_url is null too
  profile_photo_thumbnail_url: string | null
  type: 'face' | 'producer'
}

// Étapes Demandé -> Accepté -> Payé -> Réalisé (dérivées du statut de candidature côté serveur)
export type ContextStepKey = 'requested' | 'accepted' | 'paid' | 'done'

export interface ContextStep {
  key: ContextStepKey
  label: string
  state: 'done' | 'current' | 'todo'
}

// Version compacte du contexte (liste des conversations)
export interface ConversationContextSummary {
  type: 'mission' | 'ugc'
  type_label: string
  title: string
  candidature_status: CandidatureStatusType
  // Annulée par la décision d'un litige UGC : se lit « Clos par litige »
  closed_by_dispute?: boolean
  // null quand la candidature est close (refusée / annulée)
  step: { key: ContextStepKey; label: string } | null
  date_tournage: string | null
}

// Montants visibles par la Face : ce qu'elle reçoit (net), jamais les frais Producteur
export interface FaceContextAmounts {
  face_receives: number | null
  product_value: number | null
}

// Montants visibles par le Producteur : cachet + frais de service + total
export interface ProducerContextAmounts {
  cachet: number | null
  service_fee: number | null
  total: number | null
  product_value: number | null
}

// Contexte complet (détail de conversation)
export interface ConversationContext extends ConversationContextSummary {
  candidature_status_label: string
  closed: boolean
  steps: ContextStep[]
  lieu: string | null
  mission_id: string
  candidature_id: string
  amounts: FaceContextAmounts | ProducerContextAmounts
  // UGC accepté et produit pas encore expédié : consigne « adresse de livraison » en tête du fil
  awaiting_delivery_address?: boolean
}

// Conversation data from API
export interface Conversation {
  id: string
  candidature_id: string
  mission_title: string
  other_participant: OtherParticipant
  context: ConversationContext | null
  messages: Message[]
  unread_count: number
}

// API response for single conversation
export interface ConversationResponse {
  data: Conversation
  meta?: { unread_conversations_count?: number }
}

// API response for single message
export interface MessageResponse {
  data: Message
  message?: string
}

// Data for sending a message : un texte OU une position
export type SendMessageData = { content: string } | { location: SharedLocation }

// API error response structure
export interface ApiErrorResponse {
  error?: {
    code: string
    message: string
  }
  errors?: Record<string, string[]>
  message?: string
}

// Latest message preview in conversation list
export interface LatestMessagePreview {
  content: string
  sender_name: string
  is_mine: boolean
  created_at: string
}

export type ConversationKind = 'mission' | 'booking'

// Conversation list item (lightweight, for list view)
export interface ConversationListItem {
  /** 'mission' = conversation de candidature ; 'booking' = chat d'un booking (id = UUID du booking) */
  kind: ConversationKind
  id: string
  /** Null pour un fil de booking */
  candidature_id: string | null
  /** Titre du fil ; pour un booking : « Booking · {type de contenu} · {date} » */
  mission_title: string
  other_participant: OtherParticipant
  /** Null pour un fil de booking */
  context: ConversationContextSummary | null
  latest_message: LatestMessagePreview | null
  unread_count: number
  updated_at: string
  /** Conversations non lues du destinataire, après cette mise à jour (badge « Messages ») */
  unread_conversations_count?: number
}

// Pagination metadata
export interface PaginationMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
  /** Conversations avec au moins un message non lu (valeur serveur, toutes pages) */
  unread_conversations_count?: number
}

// API response for conversations list
export interface ConversationsListResponse {
  data: ConversationListItem[]
  meta: PaginationMeta
}

// ==========================================================================
// Temps réel (Reverb) — payloads diffusés par le backend
// ==========================================================================

// `.message.sent` sur private-conversation.{uuid} (is_own_message absent : calculé côté client)
export interface MessageBroadcast {
  id: number
  conversation_id: string
  content: string
  location?: MessageLocation | null
  sender_id: number
  sender_type: string
  sender_name: string
  read_at: string | null
  created_at: string
}

// `.messages.read` sur private-conversation.{uuid}
export interface MessagesReadBroadcast {
  conversation_id: string
  reader_role: 'face' | 'producer'
  reader_id: number
  read_at: string
  last_read_message_id: number
}

// `.conversation.updated` sur private-App.Models.User.{id} (unread_count propre au destinataire)
export interface ConversationUpdatedBroadcast {
  /** Absent des événements antérieurs au chat de booking : 'mission' par défaut */
  kind?: ConversationKind
  conversation_id: string
  latest_message: {
    id: number
    content: string
    sender_id: number
    sender_name: string
    created_at: string
  }
  unread_count: number
  updated_at: string
}

// Réponse de POST /conversations/{id}/read
export interface MarkReadResponse {
  data: { marked: number; unread_conversations_count?: number }
}

// Données de GET /bookings/{id}/face-response et /producer/conversations/{id}/face-response
export interface FaceResponseNotice {
  face_first_name: string
  /** Délai (minutes) avant l'e-mail « message non lu » : 60, ou 15 si le tournage est proche. */
  unread_email_after_minutes: number
  urgent: boolean
  /** Médiane des délais de réponse sur 90 jours ; null sans assez d'historique. */
  typical_response_minutes: number | null
  overdue: boolean
  /** Compte de la Face supprimé : plus personne ne lit, aucune ligne. */
  face_is_deleted?: true
}
