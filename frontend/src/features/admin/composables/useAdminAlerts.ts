import { computed, ref } from 'vue'
import { adminAlertsApi, type AdminMailStatus } from '../services/adminAlertsApi'

/**
 * État des alertes d'administration (panne d'envoi d'e-mails, appareils abonnés),
 * partagé entre la barre du back-office et la carte « Alertes » de la page Sécurité.
 *
 * Sondage toutes les 60 s tant que l'onglet est visible (pause quand il est caché,
 * rafraîchissement immédiat au retour). Un échec de chargement garde le dernier état
 * connu et n'affiche jamais de bandeau à lui seul. Refusé aux éditeurs : ne jamais
 * démarrer pour un éditeur.
 */

const POLL_INTERVAL_MS = 60_000

const mail = ref<AdminMailStatus | null>(null)
const devicesCount = ref(0)
const publicKey = ref<string | null>(null)
const isLoaded = ref(false)
/** Échec sans aucun état connu (la carte propose alors « Réessayer ») */
const loadError = ref(false)

let inFlight: Promise<void> | null = null
let timer: ReturnType<typeof setInterval> | null = null
let started = false

function refresh(): Promise<void> {
  if (inFlight) return inFlight
  inFlight = adminAlertsApi
    .getStatus()
    .then((status) => {
      mail.value = status.mail
      devicesCount.value = status.push.devices_count
      publicKey.value = status.push.public_key
      isLoaded.value = true
      loadError.value = false
    })
    .catch(() => {
      // Dernier état connu conservé.
      if (!isLoaded.value) loadError.value = true
    })
    .finally(() => {
      inFlight = null
    })
  return inFlight
}

function isVisible(): boolean {
  return typeof document === 'undefined' || document.visibilityState !== 'hidden'
}

function startTimer(): void {
  stopTimer()
  timer = setInterval(() => { void refresh() }, POLL_INTERVAL_MS)
}

function stopTimer(): void {
  if (timer !== null) clearInterval(timer)
  timer = null
}

function onVisibilityChange(): void {
  if (!started) return
  if (isVisible()) {
    void refresh()
    startTimer()
  } else {
    stopTimer()
  }
}

function start(): void {
  if (started) return
  started = true
  document.addEventListener('visibilitychange', onVisibilityChange)
  if (isVisible()) {
    void refresh()
    startTimer()
  }
}

function stop(): void {
  if (!started) return
  started = false
  document.removeEventListener('visibilitychange', onVisibilityChange)
  stopTimer()
}

export function useAdminAlerts() {
  return {
    mail,
    devicesCount,
    publicKey,
    isLoaded,
    loadError,
    isOutage: computed(() => mail.value?.state === 'outage'),
    refresh,
    start,
    stop,
  }
}

/** Remise à zéro de l'état partagé (tests). */
export function resetAdminAlertsState(): void {
  stop()
  mail.value = null
  devicesCount.value = 0
  publicKey.value = null
  isLoaded.value = false
  loadError.value = false
  inFlight = null
}

/** « 11 déc. à 21:12 » (heure locale) ; le séparateur d'Intl varie selon les moteurs. */
export function formatAlertDate(iso: string): string {
  const parts = new Intl.DateTimeFormat('fr-FR', {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  }).formatToParts(new Date(iso))
  const part = (type: Intl.DateTimeFormatPartTypes): string =>
    parts.find((p) => p.type === type)?.value ?? ''
  return `${part('day')} ${part('month')} à ${part('hour')}:${part('minute')}`
}

/** « 1 tentative refusée » / « 3 tentatives refusées » : un e-mail réessayé compte à chaque essai. */
export function formatRefusedCount(count: number): string {
  return count === 1 ? '1 tentative refusée' : `${count} tentatives refusées`
}
