import { nextTick } from 'vue'

const ERROR_SELECTOR = '[aria-invalid="true"], [id$="-error"], [role="alert"], [data-testid$="-error"]'
const CONTROL_SELECTOR =
  'button, input:not([type="file"]):not([type="hidden"]), select, textarea, [tabindex]:not([tabindex="-1"])'

interface FieldTarget {
  control: HTMLElement
  /** Ce qui montre à la fois le contrôle et le message. */
  zone: HTMLElement
}

/** Désactivé, ou retiré du clavier (le `<select>` natif caché des listes Reka). */
function isUnreachable(control: HTMLElement): boolean {
  return (
    control.matches(':disabled, [tabindex="-1"], [aria-hidden="true"]') ||
    control.closest('fieldset[disabled]') !== null
  )
}

function controlsIn(element: HTMLElement): HTMLElement[] {
  const found = Array.from(element.querySelectorAll<HTMLElement>(CONTROL_SELECTOR))
  if (element.matches(CONTROL_SELECTOR)) found.unshift(element)
  return found.filter((control) => !isUnreachable(control))
}

/** Dernier contrôle avant le message, sinon le premier après. */
function closestControl(controls: HTMLElement[], message: HTMLElement): HTMLElement | undefined {
  const before = controls.filter(
    (control) => message.compareDocumentPosition(control) & Node.DOCUMENT_POSITION_PRECEDING,
  )
  return before[before.length - 1] ?? controls[0]
}

/** Le fieldset sans légende posé sous la racine enveloppe tout le formulaire, pas un champ. */
function isFormWrapper(element: HTMLElement, root: HTMLElement): boolean {
  return element.tagName === 'FIELDSET' && element.parentElement === root && !element.querySelector(':scope > legend')
}

function commonAncestor(a: HTMLElement, b: HTMLElement): HTMLElement {
  let node: HTMLElement = a
  while (!node.contains(b) && node.parentElement) node = node.parentElement
  return node
}

function controlTarget(control: HTMLElement, root: HTMLElement): FieldTarget {
  const id = control.getAttribute('aria-describedby') ?? `${control.id}-error`
  const message = root.querySelector<HTMLElement>(`[id="${id}"]`)
  return { control, zone: message ? commonAncestor(control, message) : control }
}

/** `null` : une alerte sans contrôle à elle, donc une bannière. */
function fieldTarget(match: HTMLElement, root: HTMLElement): FieldTarget | null {
  if (match.matches(CONTROL_SELECTOR)) {
    return isUnreachable(match) ? null : controlTarget(match, root)
  }
  // Une alerte en tabindex -1 gère elle-même son focus.
  if (match.matches('[role="alert"][tabindex="-1"]')) return null

  const isInvalidGroup = match.matches('[aria-invalid="true"]')
  let element: HTMLElement | null = match
  while (element && element !== root && !isFormWrapper(element, root)) {
    const controls = controlsIn(element)
    const control = isInvalidGroup && element === match ? controls[0] : closestControl(controls, match)
    if (control) {
      return isInvalidGroup && element === match ? controlTarget(control, root) : { control, zone: element }
    }
    element = element.parentElement
  }
  return null
}

function reveal(control: HTMLElement, zone: HTMLElement): void {
  control.focus({ preventScroll: true })
  const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
  zone.scrollIntoView?.({ block: 'center', behavior: reducedMotion ? 'auto' : 'smooth' })
}

/**
 * Amène à la première erreur d'un formulaire après un envoi refusé : le champ fautif, sinon la
 * bannière d'erreur générale.
 */
export async function focusFirstError(root: HTMLElement | null): Promise<void> {
  await nextTick()
  if (!root) return

  const matches = Array.from(root.querySelectorAll<HTMLElement>(ERROR_SELECTOR))
  for (const match of matches) {
    const target = fieldTarget(match, root)
    if (target) return reveal(target.control, target.zone)
  }

  const banner = matches.find((match) => match.matches('[role="alert"]'))
  if (!banner) return
  banner.setAttribute('tabindex', '-1')
  reveal(banner, banner)
}
