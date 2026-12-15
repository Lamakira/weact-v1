import { describe, expect, it } from 'vitest'

/**
 * Garde : la barre d'alertes et la bascule push n'existent qu'en un exemplaire.
 * Toute nouvelle barre passe par components/AlertBar.vue (props `alerts`,
 * `ariaLabel`), toute bascule push par PushToggle.vue (prop `push`, textes).
 * Une version écrite à la main ailleurs fait échouer ce test.
 */
const sources = import.meta.glob('/src/**/*.vue', { query: '?raw', import: 'default', eager: true }) as Record<
  string,
  string
>

const ALERT_BAR = '/src/components/AlertBar.vue'
const PUSH_TOGGLE = '/src/features/notification/components/PushToggle.vue'

const entries = Object.entries(sources).filter(([path]) => !/__tests__/.test(path))

function handWritesAlertBar(source: string): boolean {
  return /data-testid="account-alert-bar"|class="[^"]*\baccount-alert-bar\b/.test(source)
}

function handWritesPushSwitch(source: string): boolean {
  if (!source.includes('role="switch"')) return false
  const deviceLabel = /aria-label="[^"]*appareil[^"]*"/i.test(source)
  const drivesPush = /\b(useWebPush|useAdminPush|subscribeThisDevice|unsubscribeThisDevice)\b/.test(source)
  return deviceLabel || drivesPush
}

describe('composants partagés : barre d\'alertes et bascule push', () => {
  it('voit bien les deux composants de référence', () => {
    expect(sources[ALERT_BAR]).toContain('data-testid="account-alert-bar"')
    expect(sources[PUSH_TOGGLE]).toContain('role="switch"')
  })

  it('détecte une copie écrite à la main (contrôle du garde)', () => {
    expect(handWritesAlertBar('<section role="region" data-testid="account-alert-bar">')).toBe(true)
    expect(handWritesAlertBar('<section class="account-alert-bar relative grid">')).toBe(true)
    expect(handWritesAlertBar('<div data-testid="account-alert-bar-stub" />')).toBe(false)

    expect(handWritesPushSwitch('<button role="switch" aria-label="Alertes sur cet appareil">')).toBe(true)
    expect(handWritesPushSwitch("const p = useAdminPush()\n<button role=\"switch\" :aria-label=\"x\">")).toBe(true)
    expect(handWritesPushSwitch('<button role="switch" aria-label="Basculer la disponibilité">')).toBe(false)
  })

  it('aucun autre composant ne réécrit la barre d\'alertes', () => {
    const offenders = entries
      .filter(([path]) => path !== ALERT_BAR)
      .filter(([, source]) => handWritesAlertBar(source))
      .map(([path]) => path)

    expect(offenders).toEqual([])
  })

  it('aucun autre composant ne réécrit une bascule push', () => {
    const offenders = entries
      .filter(([path]) => path !== PUSH_TOGGLE)
      .filter(([, source]) => handWritesPushSwitch(source))
      .map(([path]) => path)

    expect(offenders).toEqual([])
  })
})
