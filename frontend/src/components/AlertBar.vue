<script setup lang="ts">
/**
 * Barre d'alertes partagée (rendu seul) : une ligne fine sous l'en-tête du tableau
 * de bord qui affiche les alertes données une à la fois, dans l'ordre reçu (déjà
 * trié par l'appelant). Utilisée par AccountAlertBar (compte Face/Producer) et
 * AdminAlertBar (back-office) : ne pas réécrire cette barre ailleurs.
 *
 * - Défilement automatique toutes les 6 s, SAUF si une alerte bloquante est
 *   présente, au survol ou au focus clavier dans la barre, et sous
 *   `prefers-reduced-motion`.
 * - Annonce lecteur d'écran (aria-live) uniquement après un changement manuel.
 */
import { computed, ref, watch, watchEffect } from 'vue'
import { AlertTriangle, Info } from 'lucide-vue-next'
import { useMediaQuery } from '@/composables/useMediaQuery'
import type { AccountAlert } from './accountAlerts'

const props = defineProps<{
  /** Alertes actives, déjà triées par urgence */
  alerts: AccountAlert[]
  ariaLabel: string
}>()

const AUTO_ADVANCE_MS = 6000

const alerts = computed(() => props.alerts)

// L'alerte courante est suivie par identifiant (si une autre disparaît, on ne saute pas).
// Tant que personne n'a choisi ni fait défiler, `null` = la plus urgente : une alerte qui
// arrive après coup (suspension, paiement chargés en asynchrone) prend sa place d'emblée.
const currentId = ref<string | null>(null)
const currentIndex = computed(() => {
  const found = alerts.value.findIndex((a) => a.id === currentId.value)
  return found === -1 ? 0 : found
})
const current = computed(() => alerts.value[currentIndex.value] ?? null)
const currentIcon = computed(() => {
  if (!current.value) return null
  if (current.value.icon) return current.value.icon
  return current.value.tone === 'info' ? Info : AlertTriangle
})
// Une alerte bloquante qui apparaît reprend la main sur le défilement.
watch(
  () => alerts.value.some((a) => a.blocking),
  (blocking) => { if (blocking) currentId.value = null },
)

// Annonce vocale seulement après un choix manuel (jamais lors du défilement automatique).
const announce = ref(false)
function select(index: number, manual: boolean): void {
  const target = alerts.value[index]
  if (!target) return
  announce.value = manual
  currentId.value = target.id
}

const prefersReducedMotion = useMediaQuery('(prefers-reduced-motion: reduce)')
const paused = ref(false)
const hasBlocking = computed(() => alerts.value.some((a) => a.blocking))
const autoAdvance = computed(
  () => alerts.value.length > 1 && !hasBlocking.value && !prefersReducedMotion.value,
)
const running = computed(() => autoAdvance.value && !paused.value)

watchEffect((onCleanup) => {
  if (!running.value) return
  // Relit l'alerte courante pour relancer le minuteur à chaque changement.
  void currentId.value
  const timer = setTimeout(() => {
    select((currentIndex.value + 1) % alerts.value.length, false)
  }, AUTO_ADVANCE_MS)
  onCleanup(() => clearTimeout(timer))
})

function onFocusOut(event: FocusEvent): void {
  const next = event.relatedTarget as Node | null
  if (!next || !(event.currentTarget as HTMLElement).contains(next)) paused.value = false
}

const toneClasses = {
  danger: 'bg-red-50 text-red-900',
  warn: 'bg-amber-50 text-amber-900',
  info: 'bg-weact-50 text-weact-900',
} as const
const iconClasses = {
  danger: 'bg-red-600',
  warn: 'bg-amber-600',
  info: 'bg-weact-600',
} as const
</script>

<template>
  <section
    v-if="current"
    role="region"
    :aria-label="ariaLabel"
    class="account-alert-bar relative grid min-h-11 grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-3 overflow-hidden border-b border-line px-4 py-2 text-[13px] md:px-6"
    :class="toneClasses[current.tone]"
    data-testid="account-alert-bar"
    :data-tone="current.tone"
    @mouseenter="paused = true"
    @mouseleave="paused = false"
    @focusin="paused = true"
    @focusout="onFocusOut"
  >
    <span
      class="flex h-[22px] w-[22px] items-center justify-center rounded-full text-white transition-colors"
      :class="iconClasses[current.tone]"
      aria-hidden="true"
    >
      <component :is="currentIcon" class="h-3.5 w-3.5" />
    </span>

    <!-- Région live stable : le contenu keyé change, la région reste -->
    <div class="min-w-0" :aria-live="announce ? 'polite' : 'off'" aria-atomic="true">
      <div
        :key="current.id"
        class="alert-swap flex min-w-0 flex-col gap-1 md:flex-row md:items-center md:gap-4"
        data-testid="account-alert-content"
      >
        <p class="min-w-0 leading-snug max-md:line-clamp-2">
          <strong class="font-bold">{{ current.title }}</strong>
          {{ current.message }}
        </p>
        <div class="flex shrink-0 items-center gap-3">
          <button
            type="button"
            class="rounded-sm font-bold underline underline-offset-[3px] transition-opacity hover:opacity-80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:no-underline disabled:opacity-60"
            :disabled="current.actionDisabled"
            data-testid="account-alert-action"
            @click="current.onAction()"
          >
            {{ current.actionLabel }}
          </button>
          <button
            v-if="current.secondaryLabel"
            type="button"
            class="rounded-sm font-medium opacity-80 underline-offset-[3px] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2"
            data-testid="account-alert-secondary"
            @click="current.onSecondary?.()"
          >
            {{ current.secondaryLabel }}
          </button>
        </div>
      </div>
    </div>

    <div
      v-if="alerts.length > 1"
      class="flex items-center"
      role="group"
      aria-label="Alertes"
      data-testid="account-alert-dots"
    >
      <button
        v-for="(item, index) in alerts"
        :key="item.id"
        type="button"
        class="alert-dot-hit group grid h-6 w-5 place-items-center focus-visible:outline-none"
        :aria-label="`Alerte ${index + 1} sur ${alerts.length}`"
        :aria-current="index === currentIndex ? 'true' : undefined"
        data-testid="account-alert-dot"
        @click="select(index, true)"
      >
        <span
          class="alert-dot block h-2 rounded-full bg-current group-focus-visible:ring-2 group-focus-visible:ring-weact-600 group-focus-visible:ring-offset-1"
          :class="index === currentIndex ? 'w-[18px] opacity-80' : 'w-2 opacity-25'"
        />
      </button>
      <span class="ml-1 text-[11px] tabular-nums opacity-70" data-testid="account-alert-count">
        {{ currentIndex + 1 }}/{{ alerts.length }}
      </span>
    </div>

    <!-- Trait de progression du défilement automatique (discret) -->
    <span
      v-if="running"
      :key="current.id"
      class="alert-progress absolute bottom-0 left-0 h-0.5 w-full bg-current"
      aria-hidden="true"
      data-testid="account-alert-progress"
    />
  </section>
</template>

<style scoped>
/* Mouvement : ease-out, < 300 ms, uniquement transform / opacity / filter. */
.alert-swap {
  animation: alert-in 240ms cubic-bezier(0.23, 1, 0.32, 1);
}
@keyframes alert-in {
  from { opacity: 0; transform: translateY(6px); filter: blur(2px); }
  to { opacity: 1; transform: none; filter: none; }
}

.alert-dot {
  transition: opacity 160ms cubic-bezier(0.23, 1, 0.32, 1);
}

.alert-progress {
  opacity: 0.25;
  transform-origin: left;
  transform: scaleX(0);
  animation: alert-progress 6000ms linear forwards;
}
@keyframes alert-progress {
  to { transform: scaleX(1); }
}

@media (prefers-reduced-motion: reduce) {
  .alert-swap { animation: none; }
  .alert-dot { transition: none; }
  .alert-progress { display: none; }
}
</style>
