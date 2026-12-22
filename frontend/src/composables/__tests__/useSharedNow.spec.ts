import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope } from 'vue'
import { formatRemaining } from '@/features/booking/utils/bookingPresentation'
import { useChrono } from '../useChrono'
import { useSharedNow } from '../useSharedNow'

function inScope<T>(setup: () => T) {
  const scope = effectScope()
  return { value: scope.run(setup)!, stop: () => scope.stop() }
}

describe('useSharedNow', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-06-15T12:00:00Z'))
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('rend la même horloge à tous les abonnés, remise à l’heure à chaque abonnement', () => {
    const first = inScope(useSharedNow)
    vi.advanceTimersByTime(40_000)
    const second = inScope(useSharedNow)

    expect(second.value).toBe(first.value)
    expect(first.value.value).toBe(Date.now())
    first.stop()
    second.stop()
  })

  it('ne tient qu’un intervalle, d’une minute, et le retire avec le dernier abonné', () => {
    const first = inScope(useSharedNow)
    const second = inScope(useSharedNow)
    expect(vi.getTimerCount()).toBe(1)

    first.stop()
    vi.advanceTimersByTime(60_000)
    expect(second.value.value).toBe(Date.now())

    second.stop()
    expect(vi.getTimerCount()).toBe(0)

    const third = inScope(useSharedNow)
    expect(vi.getTimerCount()).toBe(1)
    third.stop()
  })

  it('le cercle et le compte à rebours de la page annoncent le même nombre de jours', () => {
    const page = inScope(useSharedNow)
    vi.advanceTimersByTime(40_000)
    const deadline = new Date(Date.now() + 3 * 86_400_000).toISOString()
    vi.advanceTimersByTime(1_000)
    const circle = inScope(() => useChrono(() => new Date().toISOString(), () => deadline))

    const circleDays = circle.value.remainingLabel.value.replace('j', '')
    expect(formatRemaining(deadline, page.value.value)).toMatch(new RegExp(`^Reste ${circleDays} j `))
    page.stop()
    circle.stop()
  })
})
