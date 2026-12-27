/**
 * Helpers pour les bornes min/max des champs <input type="date"> (format AAAA-MM-JJ, date locale).
 */

function pad(n: number): string {
  return String(n).padStart(2, '0')
}

/** Formate une Date en AAAA-MM-JJ selon le fuseau local. */
export function toLocalIsoDate(date: Date): string {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

/** Ajoute `days` jours à une date AAAA-MM-JJ (sans dérive de fuseau). */
export function addDaysIso(iso: string, days: number): string {
  const [y, m, d] = iso.split('-').map(Number)
  return toLocalIsoDate(new Date(y!, (m ?? 1) - 1, (d ?? 1) + days))
}

/** Demain (AAAA-MM-JJ) au Bénin : première date acceptée par le serveur pour clôturer les candidatures. */
export function tomorrowIso(now: Date = new Date()): string {
  return addDaysIso(businessTodayIso(now), 1)
}

/** Fuseau métier (Bénin), aligné sur `app.business_timezone` côté backend. */
const BUSINESS_TIMEZONE = 'Africa/Porto-Novo'

/** Jour (AAAA-MM-JJ) et heure (0-23) courants au Bénin, quel que soit le fuseau du navigateur. */
function businessNow(now: Date): { date: string; hour: number } {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: BUSINESS_TIMEZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(now)
  const get = (type: string): string => parts.find((p) => p.type === type)?.value ?? '0'

  return { date: `${get('year')}-${get('month')}-${get('day')}`, hour: Number(get('hour')) }
}

/** Jour courant (AAAA-MM-JJ) au Bénin, quel que soit le fuseau du navigateur. */
export function businessTodayIso(now: Date = new Date()): string {
  return businessNow(now).date
}

/**
 * Première date de début acceptée pour une demande de booking cash (règle backend
 * `after_or_equal:today`) : aujourd'hui au Bénin (demande de dernière minute possible).
 */
export function bookingMinStartDateIso(now: Date = new Date()): string {
  return businessTodayIso(now)
}

const HOUR_MS = 60 * 60 * 1000

/**
 * Échéance de réponse de la Face à une demande de booking : maintenant + 72 h, ou 08 h le jour du
 * tournage (heure du Bénin, UTC+1 fixe) si plus tôt, mais jamais moins de 2 h après la demande.
 * Miroir indicatif de la règle serveur (le backend reste la source de vérité).
 */
export function bookingResponseDeadline(dateDebutIso: string, now: Date = new Date()): Date {
  const [y, m, d] = dateDebutIso.split('-').map(Number)
  // 08:00 au Bénin (UTC+1) = 07:00 UTC.
  const shootingMorning = Date.UTC(y!, (m ?? 1) - 1, d ?? 1, 7, 0, 0)
  const base = Math.min(now.getTime() + 72 * HOUR_MS, shootingMorning)

  return new Date(Math.max(base, now.getTime() + 2 * HOUR_MS))
}

/** « aujourd'hui à 17:00 », « demain à 08:00 » ou « le 12/11 à 08:00 » (jour et heure du Bénin). */
export function formatBusinessDeadline(deadline: Date, now: Date = new Date()): string {
  const time = new Intl.DateTimeFormat('fr-FR', {
    hour: '2-digit',
    minute: '2-digit',
    timeZone: BUSINESS_TIMEZONE,
  }).format(deadline)
  const day = businessTodayIso(deadline)
  const today = businessTodayIso(now)

  if (day === today) return `aujourd'hui à ${time}`
  if (day === addDaysIso(today, 1)) return `demain à ${time}`

  const [, m, d] = day.split('-')
  return `le ${d}/${m} à ${time}`
}

/** Le premier du mois s'écrit « 1er » : Intl rend « 1 janvier ». Attend un texte qui commence par le jour. */
export function withFirstOfMonth(text: string): string {
  return text.replace(/^1(?=\s)/, '1er')
}

/** Morceaux d'une date à l'heure du Bénin, quel que soit le navigateur. */
function businessParts(iso: string, month: 'short' | 'long'): (type: Intl.DateTimeFormatPartTypes) => string {
  const parts = new Intl.DateTimeFormat('fr-FR', {
    timeZone: BUSINESS_TIMEZONE,
    day: 'numeric',
    month,
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).formatToParts(new Date(iso))

  return (type) => parts.find((p) => p.type === type)?.value ?? ''
}

/** « 15 déc. 2026 à 11:40 » (ou mois entier), à l'heure du Bénin quel que soit le navigateur. */
export function formatBusinessDateTime(iso: string, month: 'short' | 'long' = 'short'): string {
  const get = businessParts(iso, month)

  return withFirstOfMonth(`${get('day')} ${get('month')} ${get('year')} à ${get('hour')}:${get('minute')}`)
}

/** « 16 décembre 2026 », au Bénin. Accepte une date seule (AAAA-MM-JJ) ou un instant. */
export function formatBusinessDay(iso: string): string {
  const get = businessParts(iso, 'long')

  return withFirstOfMonth(`${get('day')} ${get('month')} ${get('year')}`)
}

/** « 21 décembre à 10:20 » : sans l'année, pour la barre étroite du téléphone. */
export function formatBusinessShortDateTime(iso: string): string {
  const get = businessParts(iso, 'long')

  return withFirstOfMonth(`${get('day')} ${get('month')} à ${get('hour')}:${get('minute')}`)
}

/**
 * Dernier moment utile avant une échéance, pour « jusqu'au … » au Bénin : « 28 décembre 2026 » si elle
 * tombe à minuit (fin de ce jour-là), sinon « 28 décembre 2026 à 10:30 ».
 */
export function formatBusinessLastMoment(iso: string): string {
  const deadline = new Date(iso)
  const lastInstant = new Date(deadline.getTime() - 1)

  return formatBusinessDateTime(iso).endsWith(' à 00:00')
    ? formatBusinessDay(lastInstant.toISOString())
    : formatBusinessDateTime(iso, 'long')
}
