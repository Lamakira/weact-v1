import { businessTodayIso, formatBusinessLastMoment, formatBusinessShortDateTime, withFirstOfMonth } from '@/lib/dates'

/**
 * Période de validité d'un booking prestation (#319). Miroir de CreateBookingRequest :
 * de 7 à 60 jours, bornes comprises (du 22/12 au 28/12 = 7 jours). Le serveur reste autoritatif.
 */

export const PRESTATION_MIN_DAYS = 7
export const PRESTATION_MAX_DAYS = 60

const ISO_DAY = /^(\d{4})-(\d{2})-(\d{2})$/
const DAY_MS = 24 * 60 * 60 * 1000

function utcDay(iso: string): number | null {
  const match = ISO_DAY.exec(iso)
  if (!match) return null
  return Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
}

function isoFromUtc(ms: number): string {
  return new Date(ms).toISOString().slice(0, 10)
}

/** `AAAA-MM-JJ` → `JJ/MM/AAAA`, comme les messages du serveur. */
export function formatIsoDayFr(iso: string): string {
  const [year, month, day] = iso.split('-')
  return `${day}/${month}/${year}`
}

/** Nombre de jours de la période, bornes comprises ; null tant qu'une date manque ou que la fin précède le début. */
export function prestationPeriodDays(start: string | null | undefined, end: string | null | undefined): number | null {
  const from = start ? utcDay(start) : null
  const to = end ? utcDay(end) : null
  if (from === null || to === null || to < from) return null
  return Math.round((to - from) / DAY_MS) + 1
}

/** Erreur de durée, au mot près celle du serveur ; null si la période est bonne ou incomplète. */
export function prestationPeriodError(start: string | null | undefined, end: string | null | undefined): string | null {
  const days = prestationPeriodDays(start, end)
  if (days === null || !start) return null
  const from = utcDay(start)!
  if (days < PRESTATION_MIN_DAYS) {
    const earliest = isoFromUtc(from + (PRESTATION_MIN_DAYS - 1) * DAY_MS)
    return `Choisissez une période d’au moins ${PRESTATION_MIN_DAYS}\u00A0jours\u00A0: le ${formatIsoDayFr(earliest)} au plus tôt.`
  }
  if (days > PRESTATION_MAX_DAYS) {
    const latest = isoFromUtc(from + (PRESTATION_MAX_DAYS - 1) * DAY_MS)
    return `Choisissez une période de ${PRESTATION_MAX_DAYS}\u00A0jours au plus\u00A0: le ${formatIsoDayFr(latest)} au plus tard.`
  }
  return null
}

/** Miroir de backend/config/ugc.php `mission_prestation.application_margin_days`, tenu par UgcFrontConstantsTest. */
export const PRESTATION_APPLICATION_MARGIN_DAYS = 7

/** Miroir de backend/config/ugc.php `suspension_days`, tenu par UgcFrontConstantsTest. */
export const UGC_SUSPENSION_DAYS = 7
/** Dans une phrase, sans coupure entre le nombre et l'unité. */
export const UGC_SUSPENDED_FOR = `suspendu ${UGC_SUSPENSION_DAYS}\u00A0jours`

/** Dernière clôture des candidatures possible, `AAAA-MM-JJ` ; null tant que la fin manque. */
export function latestPrestationDeadline(endsOn: string | null | undefined): string | null {
  const to = endsOn ? utcDay(endsOn) : null
  return to === null ? null : isoFromUtc(to - PRESTATION_APPLICATION_MARGIN_DAYS * DAY_MS)
}

/**
 * Clôture d'une mission prestation contre la fin de sa période, au mot près celle du serveur. Quand
 * aucune clôture n'est possible (elle tomberait aujourd'hui ou avant), c'est la fin qui se corrige.
 */
export function prestationDeadlineError(
  deadline: string | null | undefined,
  endsOn: string | null | undefined,
  now: Date = new Date(),
): { field: 'date_limite_candidature' | 'validity_ends_on'; message: string } | null {
  const latest = latestPrestationDeadline(endsOn)
  if (latest === null) return null
  const today = businessTodayIso(now)
  if (latest <= today) {
    const earliestEnd = isoFromUtc(utcDay(today)! + (1 + PRESTATION_APPLICATION_MARGIN_DAYS) * DAY_MS)
    return {
      field: 'validity_ends_on',
      message: `Choisissez une fin au plus tôt le ${formatIsoDayFr(earliestEnd)}\u00A0: les candidatures se clôturent au moins ${PRESTATION_APPLICATION_MARGIN_DAYS}\u00A0jours avant.`,
    }
  }
  if (!deadline || deadline <= latest) return null
  return {
    field: 'date_limite_candidature',
    message: `Choisissez une date au plus tard le ${formatIsoDayFr(latest)}, ${PRESTATION_APPLICATION_MARGIN_DAYS}\u00A0jours avant la fin de la période.`,
  }
}

/** Période finie : le jour du Bénin est après le dernier jour, encore valable. Miroir de Booking::prestationPeriodIsOver. */
export function isPrestationPeriodOver(endsOn: string | null | undefined, now: Date = new Date()): boolean {
  return !!endsOn && businessTodayIso(now) > endsOn
}

/** Un jour calendaire, avec « 1er » pour le premier du mois. */
function dayText(format: Intl.DateTimeFormat, day: number): string {
  return withFirstOfMonth(format.format(new Date(day)))
}

const DAY_MONTH = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', timeZone: 'UTC' })

/** « Du 22 décembre au 20 janvier » : dates calendaires, sans fuseau. */
export function formatPrestationPeriod(start: string, end: string): string {
  const from = utcDay(start)
  const to = utcDay(end)
  if (from === null || to === null) return ''
  return `Du ${dayText(DAY_MONTH, from)} au ${dayText(DAY_MONTH, to)}`
}

const DAY_MONTH_YEAR = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })

/** « Du 11 janvier au 9 février 2027 » ; les deux années quand la période les traverse. */
export function formatPrestationPeriodWithYear(start: string, end: string): string {
  const from = utcDay(start)
  const to = utcDay(end)
  if (from === null || to === null) return ''
  const first = start.slice(0, 4) === end.slice(0, 4) ? DAY_MONTH : DAY_MONTH_YEAR
  return `Du ${dayText(first, from)} au ${dayText(DAY_MONTH_YEAR, to)}`
}

const DAY_SHORT_MONTH = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', timeZone: 'UTC' })

/** « Du 11 janv. au 9 févr. » : pour une colonne ou une ligne étroite. */
export function formatPrestationPeriodShort(start: string, end: string): string {
  const from = utcDay(start)
  const to = utcDay(end)
  if (from === null || to === null) return ''
  return `Du ${dayText(DAY_SHORT_MONTH, from)} au ${dayText(DAY_SHORT_MONTH, to)}`
}

/** « 22 décembre » : date calendaire, sans fuseau. */
export function formatPrestationDay(iso: string): string {
  const day = utcDay(iso)
  return day === null ? '' : dayText(DAY_MONTH, day)
}

/** Période d'une prestation acceptée et clôture faute de passage (`no_show_closes_at`). */
export interface PrestationVisitPeriod {
  startsOn: string | null | undefined
  endsOn: string | null | undefined
  closesAt: string | null | undefined
}

/**
 * Où en est le passage : pas encore ouvert, à confirmer, période finie (la Face peut encore signaler),
 * ou clôture atteinte (elle ne le peut plus).
 */
export type PrestationVisitPhase = 'before' | 'open' | 'over' | 'closing'

/** Jours du Bénin, bornes comprises. Une date inconnue ne ferme rien : le serveur tranche. */
export function prestationVisitPhase(period: PrestationVisitPeriod, now: Date): PrestationVisitPhase {
  if (isPrestationPeriodOver(period.endsOn, now)) {
    return period.closesAt && now.getTime() >= new Date(period.closesAt).getTime() ? 'closing' : 'over'
  }
  return period.startsOn && businessTodayIso(now) < period.startsOn ? 'before' : 'open'
}

/** Avant le premier jour, les mêmes mots sur la page et la carte de suivi. */
export function visitOpensText(startsOn: string): string {
  return `Vous pourrez confirmer votre passage à partir du ${formatPrestationDay(startsOn)}.`
}

export const PRESTATION_PERIOD_OVER_TITLE = 'La période de validité est terminée'

/** Ce qui se ferme faute de passage : un booking (#322) ou une place de mission (#338). */
type NoShowDeal = 'booking' | 'place'
const NO_SHOW_DEAL: Record<NoShowDeal, { subject: string; closed: string }> = {
  booking: { subject: 'e booking', closed: 'clos' },
  place: { subject: 'a place', closed: 'close' },
}

/** Son signalement « prestation non assurée » est ouvert et la période est finie. */
export const VISIT_REPORTED_FACE_TEXT = "Votre signalement est ouvert\u00A0: attendez la décision de l'administrateur."

/** Période finie, vue par la Face : signaler tant que c'est possible, sinon la clôture et la suspension. */
export function visitOverFaceText(kind: NoShowDeal, producer: string, closesAt: string | null | undefined, canReport: boolean): string {
  const { subject, closed } = NO_SHOW_DEAL[kind]
  const until = closesAt ? ` jusqu'au ${formatBusinessLastMoment(closesAt)}` : ''
  if (canReport) {
    return `Si ${producer} n'a pas assuré la prestation, vous pouvez le signaler${until}. Sinon, l${subject} sera ${closed} et votre accès à l'UGC ${UGC_SUSPENDED_FOR}.`
  }
  return `L${subject} sera ${closed}${closesAt ? ` le ${formatBusinessShortDateTime(closesAt)}` : ''} et votre accès à l'UGC ${UGC_SUSPENDED_FOR}.`
}

/** Clôture atteinte, pas encore enregistrée : plus rien à signaler. */
export function visitClosingFaceText(kind: NoShowDeal): string {
  const { subject, closed } = NO_SHOW_DEAL[kind]
  return `L${subject} va être ${closed} et votre accès à l'UGC ${UGC_SUSPENDED_FOR}.`
}

/** Période finie sans passage : ce qui attend la Face ; null tant que le passage peut encore se confirmer. */
export function visitAfterPeriodText(
  phase: PrestationVisitPhase,
  deal: { kind: NoShowDeal; producer: string; closesAt: string | null | undefined; canReport: boolean; isReported: boolean },
): string | null {
  if (phase !== 'over' && phase !== 'closing') return null
  if (deal.isReported) return VISIT_REPORTED_FACE_TEXT
  return phase === 'closing' ? visitClosingFaceText(deal.kind) : visitOverFaceText(deal.kind, deal.producer, deal.closesAt, deal.canReport)
}
