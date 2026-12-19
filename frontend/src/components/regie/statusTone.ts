/**
 * Association statut métier -> ton du point d'état « Régie ».
 * Les libellés viennent des maps existantes (BookingStatusLabel, etc.) :
 * aucun wording n'est inventé ici.
 */
import {
  BookingStatus,
  BookingStatusLabel,
  type BookingStatusType,
} from '@/features/booking/types/booking'
import {
  MissionDisplayStatus,
  MissionStatus,
  MissionStatusLabel,
  type MissionDisplayStatusType,
  type MissionStatusType,
} from '@/features/mission/types/mission'
import {
  CandidatureStatus,
  CandidatureStatusLabel,
  type CandidatureStatusType,
} from '@/features/candidature/types'
import { isHeldForPriceReview, PRICE_REVIEW_LABEL, type PriceReviewStatus } from '@/components/ugc/priceReview'

export type StatusTone = 'pending' | 'progress' | 'success' | 'done' | 'danger' | 'neutral'

export interface StatusDot {
  tone: StatusTone
  label: string
}

export const bookingTones: Record<BookingStatusType, StatusTone> = {
  [BookingStatus.PENDING]: 'pending',
  [BookingStatus.ACCEPTED]: 'success',
  [BookingStatus.REFUSED]: 'danger',
  [BookingStatus.PAID]: 'success',
  [BookingStatus.COMMISSION_PAID]: 'success',
  [BookingStatus.IN_PROGRESS]: 'progress',
  [BookingStatus.CONFIRMED_BY_FACE]: 'progress',
  [BookingStatus.CONFIRMED_BY_PRODUCER]: 'progress',
  [BookingStatus.COMPLETED]: 'done',
  [BookingStatus.EXPIRED]: 'neutral',
  [BookingStatus.CANCELLED_BY_PRODUCER]: 'danger',
  [BookingStatus.CANCELLED_BY_FACE]: 'danger',
  [BookingStatus.NO_SHOW]: 'danger',
}

export const missionTones: Record<MissionStatusType, StatusTone> = {
  [MissionStatus.DRAFT]: 'neutral',
  [MissionStatus.PUBLISHED]: 'success',
  [MissionStatus.PENDING_PAYMENT]: 'pending',
  [MissionStatus.CLOSED]: 'pending',
  [MissionStatus.PENDING_ATTENDANCE_VALIDATION]: 'progress',
  [MissionStatus.COMPLETED]: 'done',
}

export const missionDisplayTones: Record<MissionDisplayStatusType, StatusTone> = {
  [MissionDisplayStatus.DRAFT]: 'neutral',
  [MissionDisplayStatus.PUBLISHED]: 'success',
  [MissionDisplayStatus.PAYMENT_IN_PROGRESS]: 'pending',
  [MissionDisplayStatus.COMMISSION_DUE]: 'pending',
  [MissionDisplayStatus.PAID_PREPARING]: 'progress',
  [MissionDisplayStatus.CLOSED]: 'pending',
  [MissionDisplayStatus.IN_PROGRESS]: 'progress',
  [MissionDisplayStatus.ATTENDANCE_PENDING]: 'progress',
  [MissionDisplayStatus.COMPLETED]: 'done',
}

export const candidatureTones: Record<CandidatureStatusType, StatusTone> = {
  [CandidatureStatus.PENDING]: 'pending',
  [CandidatureStatus.ACCEPTED]: 'success',
  [CandidatureStatus.CONFIRMED]: 'success',
  [CandidatureStatus.IN_PROGRESS]: 'progress',
  [CandidatureStatus.COMPLETED]: 'done',
  [CandidatureStatus.REJECTED]: 'danger',
  [CandidatureStatus.CANCELLED]: 'neutral',
  [CandidatureStatus.EXPIRED]: 'neutral',
}

/** Ton d'un booking : une demande refusée par l'admin (#316) reste `pending`, mais se lit « Refusée » en rouge. */
export function bookingRowTone(booking: { status: BookingStatusType; price_review_status?: PriceReviewStatus | null }): StatusTone {
  if (booking.status === BookingStatus.PENDING && booking.price_review_status === 'refused') return 'danger'
  return bookingTones[booking.status] ?? 'neutral'
}

export function bookingStatusDot(status: BookingStatusType): StatusDot {
  return { tone: bookingTones[status] ?? 'neutral', label: BookingStatusLabel[status] ?? status }
}

export function missionStatusDot(status: MissionStatusType): StatusDot {
  return { tone: missionTones[status] ?? 'neutral', label: MissionStatusLabel[status] ?? status }
}

/**
 * Point d'état d'une mission côté Producteur : le libellé vient du serveur
 * (`display_status_label`), repli sur le statut stocké pour les payloads anciens.
 */
export function missionDisplayStatusDot(mission: {
  status: MissionStatusType
  display_status?: MissionDisplayStatusType
  display_status_label?: string
  price_review_status?: PriceReviewStatus | null
}): StatusDot {
  // Mission UGC sans preuve de prix retenue par l'admin (#316) : son état prime sur le statut.
  if (isHeldForPriceReview(mission)) {
    const review = mission.price_review_status
    return { tone: review === 'refused' ? 'danger' : 'pending', label: PRICE_REVIEW_LABEL[review] }
  }
  if (mission.display_status && mission.display_status_label) {
    return {
      tone: missionDisplayTones[mission.display_status] ?? 'neutral',
      label: mission.display_status_label,
    }
  }
  return missionStatusDot(mission.status)
}

export function candidatureStatusDot(status: CandidatureStatusType): StatusDot {
  return {
    tone: candidatureTones[status] ?? 'neutral',
    label: CandidatureStatusLabel[status] ?? status,
  }
}
