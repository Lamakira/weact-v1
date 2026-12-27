<script setup lang="ts">
/**
 * Page de suspension / réactivation UGC (écran 10A, story 5.2). Explique à une Face
 * suspendue POURQUOI son compte est suspendu et COMMENT le réactiver. Source serveur
 * autoritative via useUgcSuspension (suspension-aware, PAS les capabilities cachées —
 * D-2.2.b). Navigation seule (Q3) : « Terminer la mission » route vers le deal existant,
 * « Contacter le support » ouvre un mailto. L'activation réelle de l'upload tardif et le
 * cycle d'appel = story 5.3.
 */
import { onMounted, computed } from 'vue'
import { useRouter } from 'vue-router'
import { Ban, XCircle, Loader2, AlertCircle } from 'lucide-vue-next'
import UgcPlaceAbsenceCard from '@/components/ugc/UgcPlaceAbsenceCard.vue'
import { useUgcSuspension } from '@/composables/useUgcSuspension'

const router = useRouter()
const { isSuspended, suspension, isLoading, error, fetchStatus, isActing, actionError, resume, appeal } =
  useUgcSuspension()

onMounted(fetchStatus)

const deal = computed(() => suspension.value?.deal ?? null)
// Deal clos par litige : plus de reprise en retard possible (le serveur la refuserait).
const isClosedByDispute = computed(() => deal.value?.closed_by_dispute === true)
// Prestation sans passage (#322) : le booking ou la place est clos avec la suspension, rien à terminer.
const isVisitMissed = computed(() => suspension.value?.reason === 'visit_not_confirmed')
// Place de mission prestation (#338, maquette F5) : sa carte remplace le bandeau, la raison et les étapes.
const missedPlace = computed(() => {
  const d = deal.value
  return isVisitMissed.value && d?.owner_kind === 'candidature' && d.validity_ends_on
    ? { producerName: d.producer_name ?? '', validityEndsOn: d.validity_ends_on, atHome: d.prestation_location === 'at_face_home' }
    : null
})
const isDealClosed = computed(() => isClosedByDispute.value || isVisitMissed.value)
const canFinishLate = computed(() => !!deal.value?.owner_uuid && !isDealClosed.value)
const isPayReturned = computed(() => deal.value?.face_pay_returned === true)
const appealStatus = computed(() => suspension.value?.appeal_status ?? 'none')

function formatDateTime(iso: string | null): string {
  if (!iso) return ''
  return new Intl.DateTimeFormat('fr-FR', { dateStyle: 'long', timeStyle: 'short' }).format(
    new Date(iso),
  )
}

const reactivationSteps = computed<string[]>(() => {
  const deadline = formatDateTime(suspension.value?.reactivation_deadline ?? null)
  return [
    ...(isDealClosed.value
      ? []
      : [`Terminez la mission en retard (envoyez votre vidéo), possible jusqu'au ${deadline}`]),
    'Faites appel auprès de WeAct si vous avez une raison valable',
    `Sans action de votre part, la suspension est levée automatiquement le ${deadline}.`,
  ]
})

/**
 * [5.4] « Terminer la mission » = resume (5.3) PUIS navigation (D-5.4.a). On
 * navigue uniquement sur succès : sur 422 le tunnel reste Suspended (dropzone
 * 8A inactive) → on reste sur le 10A et actionError s'affiche inline.
 */
async function resumeAndGoToDeal(): Promise<void> {
  const d = deal.value
  if (!d || !d.owner_uuid) return
  const ok = await resume()
  if (!ok) return // actionError affiché inline, pas de navigation
  router.push(
    d.owner_kind === 'booking'
      ? { name: 'face-booking-detail', params: { id: d.owner_uuid } }
      : { name: 'face-mission-detail', params: { id: d.owner_uuid } },
  )
}

/** [5.4] « Faire appel » : appeal (5.3) puis refetch ⇒ appealStatus passe 'pending'. */
async function submitAppeal(): Promise<void> {
  await appeal()
}

const supportMailto = `mailto:${import.meta.env.VITE_SUPPORT_EMAIL ?? 'contact@weact.bj'}`
</script>

<template>
  <div class="max-w-2xl">
    <!-- Page Header -->
    <div class="mb-6">
      <h1 class="text-xl min-[376px]:text-2xl font-bold text-slate-800">Mon compte</h1>
    </div>

    <!-- Loading State -->
    <div
      v-if="isLoading"
      class="flex items-center justify-center gap-3 rounded-xl border border-slate-200 bg-white p-10 text-slate-500"
      data-testid="ugc-suspension-loading"
    >
      <Loader2 class="w-5 h-5 animate-spin" aria-hidden="true" />
      <span class="text-sm">Chargement…</span>
    </div>

    <!-- Error State -->
    <div
      v-else-if="error"
      class="rounded-xl border border-red-200 bg-red-50 p-6"
      role="alert"
      data-testid="ugc-suspension-error"
    >
      <div class="flex items-start gap-3">
        <AlertCircle class="w-5 h-5 text-red-600 flex-shrink-0 mt-0.5" aria-hidden="true" />
        <div class="flex-1 min-w-0">
          <p class="text-sm text-red-700">{{ error }}</p>
          <button
            type="button"
            class="mt-3 inline-flex items-center gap-2 px-4 py-2 text-sm font-medium rounded-lg bg-red-600 text-white hover:bg-red-700 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500 focus-visible:ring-offset-2"
            data-testid="ugc-suspension-retry"
            @click="fetchStatus"
          >
            Réessayer
          </button>
        </div>
      </div>
    </div>

    <!-- Suspended State (10A) -->
    <div v-else-if="isSuspended && suspension" data-testid="ugc-suspension-page" class="space-y-4">
      <UgcPlaceAbsenceCard
        v-if="missedPlace"
        :producer-name="missedPlace.producerName"
        :at-home="missedPlace.atHome"
        :validity-ends-on="missedPlace.validityEndsOn"
        :suspended-at="suspension.suspended_at"
        :reactivation-deadline="suspension.reactivation_deadline"
      />
      <template v-else>
        <!-- (a) Suspension banner -->
        <div class="rounded-xl bg-red-50 border border-red-200 p-4" role="alert">
          <div class="flex items-start gap-3">
            <div class="flex-shrink-0 w-10 h-10 rounded-full bg-red-100 flex items-center justify-center">
              <Ban class="w-5 h-5 text-red-600" aria-hidden="true" />
            </div>
            <div class="flex-1 min-w-0">
              <h2 class="text-sm font-semibold text-red-800">Compte suspendu</h2>
              <p class="mt-1 text-sm text-red-700">
                {{ isVisitMissed ? "Vous n'avez pas confirmé votre passage à temps." : 'Vous avez dépassé une deadline UGC.' }}
              </p>
            </div>
          </div>
        </div>

        <!-- (b) Why -->
        <section data-testid="ugc-suspension-why">
          <h2 class="text-xs font-bold uppercase tracking-widest text-slate-400 mb-2">
            Pourquoi cette suspension ?
          </h2>
          <div class="rounded-xl border border-slate-200 bg-white p-4 space-y-3">
            <div class="flex items-start gap-3">
              <XCircle class="w-4 h-4 text-red-600 flex-shrink-0 mt-0.5" aria-hidden="true" />
              <div class="min-w-0">
                <p class="text-sm font-semibold text-slate-900">{{ suspension.reason_label }}</p>
                <p v-if="deal && isVisitMissed" class="text-xs text-slate-500">
                  {{ deal.product_name }} · Aucun passage confirmé pendant la période de validité.
                </p>
                <p v-else-if="deal && deal.missed_deadline_at" class="text-xs text-slate-500">
                  {{ deal.product_name }} · Deadline dépassée le
                  {{ formatDateTime(deal.missed_deadline_at) }}
                </p>
                <p v-else-if="deal" class="text-xs text-slate-500">
                  {{ deal.product_name }} · Un livrable UGC n'a pas été livré dans les délais.
                </p>
                <p v-else class="text-xs text-slate-500">
                  Un livrable UGC n'a pas été livré dans les délais.
                </p>
              </div>
            </div>
            <div class="flex items-start gap-3">
              <XCircle class="w-4 h-4 text-red-600 flex-shrink-0 mt-0.5" aria-hidden="true" />
              <div class="min-w-0">
                <p class="text-sm font-semibold text-slate-900">Missions UGC bloquées</p>
                <p class="text-xs text-slate-500">Vos candidatures UGC en attente ont été retirées</p>
              </div>
            </div>
          </div>
        </section>

        <!-- (c) How to reactivate -->
        <section data-testid="ugc-suspension-how">
          <h2 class="text-xs font-bold uppercase tracking-widest text-slate-400 mb-2">
            Comment réactiver
          </h2>
          <div class="rounded-xl border border-[#198496]/25 bg-[#198496]/[0.03] p-4 space-y-3">
            <p v-if="isClosedByDispute" class="text-sm text-slate-700 leading-snug">
              Un administrateur a clos ce deal après un litige&nbsp;: vous ne pouvez plus envoyer votre vidéo.
            </p>
            <p v-else-if="isVisitMissed" class="text-sm text-slate-700 leading-snug">
              Ce booking est clos&nbsp;: vous n’avez plus rien à faire dessus.
            </p>
            <div v-for="(step, index) in reactivationSteps" :key="step" class="flex items-start gap-3">
              <span
                class="w-5 h-5 rounded-full bg-[#198496] text-white flex items-center justify-center text-[10px] font-bold flex-shrink-0"
                data-testid="ugc-suspension-step-number"
              >{{ index + 1 }}</span>
              <p class="text-sm text-slate-700 leading-snug">{{ step }}</p>
            </div>
          </div>
        </section>
      </template>

      <!-- Action error (resume / appeal) — feedback inline (D-5.4.d) -->
      <div
        v-if="actionError"
        class="rounded-xl border border-red-200 bg-red-50 p-3"
        role="alert"
        data-testid="ugc-suspension-action-error"
      >
        <p class="text-sm text-red-700">{{ actionError }}</p>
      </div>

      <p
        v-if="canFinishLate && isPayReturned"
        id="ugc-suspension-unpaid"
        class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800"
        data-testid="ugc-suspension-unpaid"
      >
        Ce deal ne sera plus payé&nbsp;: l'argent a été rendu au Producteur. Si vous le terminez, votre suspension est levée dès qu'il valide votre vidéo Avis.
      </p>

      <!-- CTAs -->
      <div class="grid grid-cols-1 gap-3 pt-1" :class="{ 'min-[376px]:grid-cols-2': canFinishLate }">
        <a
          :href="supportMailto"
          class="inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-medium rounded-lg border border-[#198496] text-[#198496] hover:bg-[#198496]/5 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[#198496] focus-visible:ring-offset-2"
          data-testid="ugc-suspension-support"
        >
          Contacter le support
        </a>
        <button
          v-if="canFinishLate"
          type="button"
          :disabled="isActing"
          :aria-describedby="canFinishLate && isPayReturned ? 'ugc-suspension-unpaid' : undefined"
          class="inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-medium rounded-lg bg-[#198496] text-white hover:bg-[#146c7a] transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[#198496] focus-visible:ring-offset-2 disabled:opacity-50"
          data-testid="ugc-suspension-terminer"
          @click="resumeAndGoToDeal"
        >
          Terminer la mission
        </button>
      </div>

      <!-- Appel auprès de WeAct — piloté par appeal_status (D-5.4.c) -->
      <div class="pt-1">
        <button
          v-if="appealStatus === 'none'"
          type="button"
          :disabled="isActing"
          data-testid="ugc-suspension-appeal"
          class="inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-medium rounded-lg border border-slate-300 text-slate-700 hover:bg-slate-50 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-400 focus-visible:ring-offset-2 disabled:opacity-50"
          @click="submitAppeal"
        >
          Faire appel auprès de WeAct
        </button>
        <p
          v-else-if="appealStatus === 'pending'"
          class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800"
          data-testid="ugc-suspension-appeal-pending"
        >
          Appel en cours de revue — l'équipe WeAct vous répond sous ~24 h.
        </p>
        <p
          v-else-if="appealStatus === 'rejected'"
          class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-600"
          data-testid="ugc-suspension-appeal-rejected"
        >
          <template v-if="isDealClosed">
            Appel rejeté. Votre compte reste suspendu jusqu'au
            {{ formatDateTime(suspension.reactivation_deadline) }}.
          </template>
          <template v-else>
            Appel rejeté. Vous pouvez encore terminer la mission en retard si la fenêtre n'est pas dépassée.
          </template>
        </p>
      </div>
    </div>

    <!-- Not-suspended State (deep-link / bookmark — AC7) -->
    <div
      v-else
      class="rounded-xl border border-slate-200 bg-white p-8 text-center"
      data-testid="ugc-suspension-not-suspended"
    >
      <p class="text-sm text-slate-600">Votre compte n'est pas suspendu.</p>
      <button
        type="button"
        class="mt-4 inline-flex items-center gap-2 px-4 py-2 text-sm font-medium rounded-lg bg-[#198496] text-white hover:bg-[#146c7a] transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[#198496] focus-visible:ring-offset-2"
        data-testid="ugc-suspension-dashboard"
        @click="router.push({ name: 'face-dashboard' })"
      >
        Retour au tableau de bord
      </button>
    </div>
  </div>
</template>
