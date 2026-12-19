import { businessTodayIso } from '@/lib/dates'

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

/** Période finie : le jour du Bénin est après le dernier jour, encore valable. Miroir de Booking::prestationPeriodIsOver. */
export function isPrestationPeriodOver(endsOn: string | null | undefined, now: Date = new Date()): boolean {
  return !!endsOn && businessTodayIso(now) > endsOn
}

const DAY_MONTH = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', timeZone: 'UTC' })

/** « Du 22 décembre au 20 janvier » : dates calendaires, sans fuseau. */
export function formatPrestationPeriod(start: string, end: string): string {
  const from = utcDay(start)
  const to = utcDay(end)
  if (from === null || to === null) return ''
  return `Du ${DAY_MONTH.format(new Date(from))} au ${DAY_MONTH.format(new Date(to))}`
}
