import { ref, type Ref } from 'vue'
import { tryOnScopeDispose } from '@vueuse/core'

const TICK_MS = 60_000

const now = ref(Date.now())
let subscribers = 0
let timer: ReturnType<typeof setInterval> | null = null

/**
 * Horloge (millisecondes) commune à tous les abonnés : deux délais affichés sur le même écran
 * se calculent sur le même instant.
 */
export function useSharedNow(): Ref<number> {
  now.value = Date.now()
  subscribers += 1
  timer ??= setInterval(() => {
    now.value = Date.now()
  }, TICK_MS)

  tryOnScopeDispose(() => {
    subscribers -= 1
    if (subscribers > 0 || timer === null) return
    clearInterval(timer)
    timer = null
  })

  return now
}
