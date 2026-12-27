/**
 * Dashboard feature types
 */

/**
 * Dashboard statistics for Face
 * Candidature counts grouped by status
 */
export interface DashboardStats {
  pending: number
  accepted: number
  in_progress: number
  completed: number
}

/**
 * Monthly candidature statistics grouped by status
 * Used for candidatures_by_month chart data
 */
export interface MonthlyStats {
  month: string // Format: "YYYY-MM"
  pending: number
  accepted: number
  confirmed: number
  in_progress: number
  completed: number
  rejected: number
}

/**
 * Monthly count for completed missions
 * Used for missions_completed_by_month chart data
 */
export interface MonthlyCount {
  month: string // Format: "YYYY-MM"
  count: number
}

/**
 * Chart statistics data returned from the API
 * Contains last 6 months of aggregated data
 */
export interface ChartStats {
  candidatures_by_month: MonthlyStats[]
  missions_completed_by_month: MonthlyCount[]
}

/**
 * API response for chart stats
 */
export interface ChartStatsResponse {
  data: ChartStats
  message: string
}

/**
 * API response for dashboard stats
 */
export interface DashboardStatsResponse {
  data: DashboardStats
  message: string
}

/**
 * Booking statistics for Face dashboard
 * Booking counts grouped into 4 UI-friendly buckets
 */
export interface BookingStats {
  pending: number     // Awaiting Face response
  accepted: number    // Accepted + paid (awaiting mission start)
  in_progress: number // Active (confirmed / in progress)
  completed: number   // Finished
}

/**
 * API response for Face booking stats
 */
export interface BookingStatsResponse {
  data: BookingStats
  message: string
}

/**
 * Monthly booking statistics grouped by status bucket
 */
export interface BookingMonthlyStats {
  month: string
  pending: number
  accepted: number
  in_progress: number
  completed: number
}

/**
 * Booking chart statistics for the last 6 months
 */
export interface BookingChartStats {
  bookings_by_month: BookingMonthlyStats[]
  bookings_completed_by_month: MonthlyCount[]
}

/**
 * API response for booking chart stats
 */
export interface BookingChartStatsResponse {
  data: BookingChartStats
  message: string
}

/**
 * Item of the Face « À faire » queue (GET /face/dashboard/todo).
 * `url` is a front route already built from uuids; `urgent_meta` is the part of the
 * meta line shown in amber (deadline under 48 h, contest window...).
 */
export type FaceTodoType =
  | 'booking_proposal'
  | 'ugc_proposal'
  | 'no_show_contest'
  | 'mission_absence_contest'
  | 'confirm_prestation'
  | 'ugc_deliverable'
  | 'pending_candidatures'
  | 'late_cancellation_contest'
  | 'confirm_participation'
  | 'ugc_reconfirm'
  | 'ugc_visit'
  | 'ugc_receipt'
  | 'rate'
  | 'missing_tarifs'
  | 'missing_whatsapp'
  | 'profile_completion'

export interface FaceTodoItem {
  type: FaceTodoType
  title: string
  meta: string | null
  urgent_meta: string | null
  action_label: string
  url: string
}

/**
 * Item of the Producer « À faire » queue (GET /producer/dashboard/todo) — même forme
 * que l'item Face.
 */
export type ProducerTodoType =
  | 'candidatures_to_process'
  | 'selection_payment'
  | 'ugc_mission_commission'
  | 'booking_payment'
  | 'ugc_booking_commission'
  | 'ugc_mission_correction'
  | 'ugc_booking_correction'
  | 'attendance_validation'
  | 'ugc_deliverable_review'
  | 'ugc_shipment'
  | 'booking_completion'
  | 'rate'
  | 'missing_whatsapp'

export interface ProducerTodoItem {
  type: ProducerTodoType
  title: string
  meta: string | null
  urgent_meta: string | null
  action_label: string
  url: string
}

/**
 * API response for the Producer todo queue
 */
export interface ProducerTodoResponse {
  data: ProducerTodoItem[]
  message: string
}

/**
 * API response for the Face todo queue
 */
export interface FaceTodoResponse {
  data: FaceTodoItem[]
  message: string
}

/**
 * Available missions count data
 */
export interface MissionsCount {
  count: number
}

/**
 * API response for available missions count
 */
export interface MissionsCountResponse {
  data: MissionsCount
  message: string
}

/**
 * KPI card color type
 */
export type KpiColor = 'amber-500' | 'green-500' | 'blue-500' | 'primary' | 'purple-500' | 'gray-500'

/**
 * KPI card icon type
 */
export type KpiIcon = 'clock' | 'check' | 'play' | 'checkCircle' | 'users' | 'userCheck' | 'star' | 'shield' | 'edit' | 'file'

/**
 * Producer Dashboard statistics
 * Mission counts grouped by status + total candidatures received (FR56) + unique collaborators (FR57) + rating (FR58) + advanced stats (FR59)
 */
export interface ProducerDashboardStats {
  published: number
  in_progress: number
  closed: number
  completed: number
  total_candidatures: number
  unique_collaborators: number
  average_rating: number | null
  ratings_count: number
  // FR59 - Advanced stats
  acceptance_rate: number // 0-100 percentage
  average_response_time_hours: number | null // null if no decisions made
  completed_missions_count: number // AC #5 explicit field (alias for completed)
  // Ratings count per score (same sources as average_rating), sums to ratings_count
  rating_distribution: Record<'5' | '4' | '3' | '2' | '1', number>
}

/**
 * Active mission row for the Producer dashboard « Missions actives » module
 */
export interface ProducerActiveMission {
  id: string
  titre: string
  type_mission: string | null
  status: string
  status_label: string
  // Lot C3 : statut véridique pour l'affichage
  display_status?: string
  display_status_label?: string
  candidatures_count: number
  new_candidatures_count: number
  confirmed_count: number
  faces_wanted: number | null
}

/**
 * API response for Producer active missions (meta.total = all active missions)
 */
export interface ProducerActiveMissionsResponse {
  data: ProducerActiveMission[]
  meta: { total: number }
  message: string
}

/**
 * API response for Producer dashboard stats
 */
export interface ProducerDashboardStatsResponse {
  data: ProducerDashboardStats
  message: string
}

/**
 * KPI card configuration for Producer dashboard
 */
interface ProducerKpiConfig {
  key: keyof ProducerDashboardStats
  title: string
  color: KpiColor
  bgColor: string
  icon: KpiIcon
}

/**
 * KPI configurations for Producer dashboard (missions stats)
 * Matches the French labels from FR55
 */
export const PRODUCER_KPI_CONFIGS: ProducerKpiConfig[] = [
  {
    key: 'published',
    title: 'Publiées',
    color: 'primary',
    bgColor: 'primary/10',
    icon: 'check',
  },
  {
    key: 'in_progress',
    title: 'En cours',
    color: 'blue-500',
    bgColor: 'blue-50',
    icon: 'play',
  },
  {
    key: 'closed',
    title: 'Recrutement clos',
    color: 'amber-500',
    bgColor: 'amber-50',
    icon: 'clock',
  },
  {
    key: 'completed',
    title: 'Terminées',
    color: 'green-500',
    bgColor: 'green-50',
    icon: 'checkCircle',
  },
]
