import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

const getStatus = vi.hoisted(() => vi.fn())
vi.mock('@/features/admin/services/adminAlertsApi', () => ({
  adminAlertsApi: { getStatus: () => getStatus() },
}))

import { useAdminAlerts, resetAdminAlertsState, formatAlertDate } from '../useAdminAlerts'

function status(state: 'ok' | 'outage', devices = 1) {
  return {
    mail: {
      state,
      started_at: state === 'outage' ? '2026-12-11T21:12:00' : null,
      last_failure_at: null,
      failure_count: state === 'outage' ? 3 : 0,
      last_error: null,
    },
    push: { public_key: 'key', devices_count: devices },
  }
}

function setVisibility(value: 'visible' | 'hidden'): void {
  Object.defineProperty(document, 'visibilityState', { value, configurable: true })
  document.dispatchEvent(new Event('visibilitychange'))
}

describe('useAdminAlerts', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
    resetAdminAlertsState()
    Object.defineProperty(document, 'visibilityState', { value: 'visible', configurable: true })
    getStatus.mockResolvedValue(status('ok'))
  })

  afterEach(() => {
    useAdminAlerts().stop()
    vi.useRealTimers()
  })

  it('refresh() charge l\'état et expose mail, appareils et clé', async () => {
    const alerts = useAdminAlerts()
    expect(alerts.isLoaded.value).toBe(false)

    await alerts.refresh()

    expect(alerts.isLoaded.value).toBe(true)
    expect(alerts.mail.value?.state).toBe('ok')
    expect(alerts.devicesCount.value).toBe(1)
    expect(alerts.publicKey.value).toBe('key')
  })

  it('interroge toutes les 60 s tant que la page est visible', async () => {
    const alerts = useAdminAlerts()
    alerts.start()
    await vi.advanceTimersByTimeAsync(0)
    expect(getStatus).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(60_000)
    expect(getStatus).toHaveBeenCalledTimes(2)
  })

  it('met le sondage en pause quand la page est cachée et rafraîchit au retour', async () => {
    const alerts = useAdminAlerts()
    alerts.start()
    await vi.advanceTimersByTimeAsync(0)

    setVisibility('hidden')
    await vi.advanceTimersByTimeAsync(180_000)
    expect(getStatus).toHaveBeenCalledTimes(1)

    setVisibility('visible')
    await vi.advanceTimersByTimeAsync(0)
    expect(getStatus).toHaveBeenCalledTimes(2)

    await vi.advanceTimersByTimeAsync(60_000)
    expect(getStatus).toHaveBeenCalledTimes(3)
  })

  it('stop() arrête le sondage et l\'écoute de visibilité', async () => {
    const alerts = useAdminAlerts()
    alerts.start()
    await vi.advanceTimersByTimeAsync(0)
    alerts.stop()

    await vi.advanceTimersByTimeAsync(180_000)
    setVisibility('visible')
    await vi.advanceTimersByTimeAsync(0)
    expect(getStatus).toHaveBeenCalledTimes(1)
  })

  it('un échec garde le dernier état connu', async () => {
    const alerts = useAdminAlerts()
    getStatus.mockResolvedValueOnce(status('outage'))
    await alerts.refresh()

    getStatus.mockRejectedValueOnce(new Error('network'))
    await alerts.refresh()

    expect(alerts.mail.value?.state).toBe('outage')
    expect(alerts.isLoaded.value).toBe(true)
    expect(alerts.loadError.value).toBe(false)
  })

  it('un échec avant tout chargement ne produit aucun état de panne, mais une erreur', async () => {
    const alerts = useAdminAlerts()
    getStatus.mockRejectedValueOnce(new Error('network'))
    await alerts.refresh()

    expect(alerts.mail.value).toBeNull()
    expect(alerts.isLoaded.value).toBe(false)
    expect(alerts.loadError.value).toBe(true)
  })

  it('formate une date en « 11 déc. à 21:12 »', () => {
    expect(formatAlertDate(new Date(2026, 11, 11, 21, 12).toISOString())).toBe('11 déc. à 21:12')
  })
})
