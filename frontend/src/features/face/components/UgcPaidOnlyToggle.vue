<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { formatMoney } from '@/utils/money'
import { Loader2 } from 'lucide-vue-next'
import { useUgcPreference } from '@/features/face/composables/useUgcPreference'

const { preference, isSaving, error, fetchPreference, setPaidOnly } = useUgcPreference()

onMounted(fetchPreference)

// Échec du GET (pas de préférence reçue) : distinct d'un palier sans accès, qui n'affiche rien.
const loadFailed = computed(() => error.value !== null && preference.value === null)
const paidOnly = computed(() => preference.value?.ugc_paid_only ?? false)
const minAmount = computed(() => formatMoney(preference.value?.min_amount ?? 0))

function toggle(): void {
  void setPaidOnly(!paidOnly.value)
}
</script>

<template>
  <section
    v-if="preference?.available || loadFailed"
    class="mt-6"
    data-testid="ugc-paid-only-section"
  >
    <div
      v-if="loadFailed"
      class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-100 bg-white p-4 shadow-sm"
      role="alert"
      data-testid="ugc-paid-only-load-error"
    >
      <p class="text-sm text-gray-700">Impossible de charger votre préférence « UGC payants uniquement ».</p>
      <button
        type="button"
        class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm font-medium text-weact hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact"
        data-testid="ugc-paid-only-retry"
        @click="fetchPreference"
      >
        Réessayer
      </button>
    </div>

    <div
      v-else
      class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm"
    >
      <div class="flex items-start justify-between gap-4">
        <div class="flex flex-col gap-1.5">
          <h3 id="ugc-paid-only-title" class="text-sm font-semibold text-gray-900">UGC payants uniquement</h3>
          <span
            class="inline-flex w-fit items-center rounded-full px-2.5 py-0.5 text-xs font-medium transition-all duration-300"
            :class="paidOnly ? 'bg-weact/10 text-[#146c7a]' : 'bg-gray-100 text-gray-600'"
            data-testid="ugc-paid-only-badge"
          >
            {{ paidOnly ? 'Payants uniquement' : 'Produit seul accepté' }}
          </span>
        </div>

        <button
          type="button"
          role="switch"
          :aria-checked="paidOnly"
          aria-labelledby="ugc-paid-only-title"
          :disabled="isSaving"
          class="group relative mt-0.5 inline-flex h-6 w-11 shrink-0 cursor-pointer items-center rounded-full transition-colors duration-200 ease-in-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-70"
          :class="paidOnly ? 'bg-[var(--color-weact)]' : 'bg-gray-200'"
          data-testid="ugc-paid-only-switch"
          @click="toggle"
        >
          <span
            aria-hidden="true"
            class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow-md ring-0 transition duration-200 ease-in-out"
            :class="paidOnly ? 'translate-x-5' : 'translate-x-1'"
          />
          <div
            v-if="isSaving"
            class="absolute inset-0 flex items-center justify-center rounded-full bg-white/40"
            data-testid="ugc-paid-only-spinner"
          >
            <Loader2 class="h-3.5 w-3.5 animate-spin text-[var(--color-weact)]" />
          </div>
        </button>
      </div>

      <p class="mt-2.5 max-w-prose text-[13px] leading-[19px] text-gray-600">
        Activé, un producteur qui vous booke en UGC devra ajouter une rémunération d'au moins {{ minAmount }} : il ne pourra plus vous proposer le produit seul.
      </p>
      <p class="mt-2.5 max-w-prose text-[13px] leading-[19px] text-gray-600">
        Vos bookings en cours ne changent pas. Vous pouvez toujours postuler à toutes les missions UGC publiques.
      </p>
    </div>

    <p
      v-if="error && !loadFailed"
      class="mt-2 text-xs text-red-600"
      role="alert"
      data-testid="ugc-paid-only-error"
    >
      {{ error }}
    </p>
  </section>
</template>
