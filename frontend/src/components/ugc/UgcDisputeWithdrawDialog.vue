<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { CircleAlert, Loader2, X } from 'lucide-vue-next'
import { useModalFocusTrap } from '@/composables/useModalFocusTrap'
import { useDismissOnDeactivate } from '@/composables/useDismissOnDeactivate'
import { formatMoney } from '@/utils/money'
import { UGC_SUSPENDED_FOR } from './prestationPeriod'
import { ofName } from './ugcDisputeText'

/**
 * Confirmation du retrait, irréversible : contestation de la réception par le Producteur, ou
 * signalement d'un produit abîmé par la Face (#314), ou litige d'une prestation (#321) : fausse
 * confirmation de passage (Producteur), prestation non assurée (Face). Monté seulement quand il est
 * demandé.
 */
const props = withDefaults(
  defineProps<{
    kind?: 'contest' | 'damage' | 'false_visit' | 'not_provided'
    /** Prénom de la Face, pour la contestation. */
    faceName: string
    isSubmitting: boolean
    /** Échec de l'envoi : rien n'est retiré. */
    failure: string | null
    /** Face au compte supprimé : montant de l'API que le retrait rend en closant le booking. */
    closureRefund?: number | null
    /** Prestation non assurée, période finie : le retrait clôt le booking (ou la place) et suspend l'accès de la Face. */
    closesBooking?: boolean
    /** Place d'une mission prestation (#340), et non booking. */
    isPlace?: boolean
  }>(),
  { kind: 'contest', closureRefund: null, closesBooking: false, isPlace: false },
)

const emit = defineEmits<{ close: []; confirm: [] }>()

/** Tout ce qui n'est pas une contestation de réception est un signalement. */
const isReport = computed(() => props.kind !== 'contest')

/** La Face n'est plus là : rien ne sera plus validé, retirer clôt le booking. */
const closureText = computed(() =>
  props.closureRefund
    ? `La Face a supprimé son compte\u00A0: retirer ${isReport.value ? 'votre signalement' : 'votre contestation'} clôt le booking. ${formatMoney(props.closureRefund)} seront crédités sur votre portefeuille.`
    : null,
)

const dialogRef = ref<HTMLDivElement | null>(null)
const { prepareModalFocus, restoreFocus, trapModalFocus } = useModalFocusTrap()

// Le focus va à la fenêtre, pas au bouton rouge : Entrée ne retire rien sans un choix.
onMounted(() => prepareModalFocus(dialogRef))
onBeforeUnmount(restoreFocus)
useDismissOnDeactivate(() => true, () => emit('close'))

function requestClose(): void {
  if (!props.isSubmitting) emit('close')
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.stopPropagation()
    requestClose()
  } else if (event.key === 'Tab') {
    trapModalFocus(event, dialogRef.value)
  }
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 z-[200] flex items-end justify-center bg-black/50 sm:items-center sm:p-4">
      <div
        ref="dialogRef"
        role="dialog"
        aria-modal="true"
        aria-labelledby="ugc-withdraw-title"
        aria-describedby="ugc-withdraw-text"
        tabindex="-1"
        class="flex max-h-[92dvh] w-full max-w-[500px] flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl focus:outline-none sm:rounded-2xl"
        data-testid="ugc-withdraw-dialog"
        @keydown="onKeydown"
      >
        <div class="flex items-start justify-between gap-4 px-5 pt-5 sm:px-6">
          <h2 id="ugc-withdraw-title" class="min-w-0 text-lg font-bold leading-6 text-balance text-gray-900">
            {{ isReport ? 'Retirer votre signalement' : 'Retirer votre contestation' }}&nbsp;?
          </h2>
          <button
            type="button"
            class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-gray-600 transition-colors hover:bg-gray-100 hover:text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 pointer-coarse:h-11 pointer-coarse:w-11"
            aria-label="Fermer"
            :disabled="isSubmitting"
            @click="requestClose"
            data-testid="ugc-withdraw-close"
          >
            <X class="h-4 w-4" aria-hidden="true" />
          </button>
        </div>

        <div id="ugc-withdraw-text" class="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain px-5 py-5 text-sm leading-5 text-gray-700 sm:px-6">
          <template v-if="kind === 'damage'">
            <p class="text-pretty">Le litige se ferme et vos délais reprennent avec le temps qui vous restait.</p>
            <p class="font-bold text-balance text-gray-900">
              Ce retrait est définitif&nbsp;: vous ne pourrez plus signaler ce produit.
            </p>
          </template>
          <template v-else-if="kind === 'false_visit'">
            <p v-if="closureText" class="text-pretty">{{ closureText }}</p>
            <p v-else class="text-pretty">Le litige se ferme, le passage reste confirmé et vous pourrez valider la vidéo Avis {{ ofName(faceName) }}.</p>
            <p class="font-bold text-balance text-gray-900">
              Ce retrait est définitif&nbsp;: vous ne pourrez plus signaler ce passage.
            </p>
          </template>
          <template v-else-if="kind === 'not_provided'">
            <p v-if="closesBooking" class="text-pretty" data-testid="ugc-withdraw-closes-booking">
              La période de validité est terminée&nbsp;: si vous retirez votre signalement,
              {{ isPlace ? 'la place sera close' : 'le booking sera clos' }} et votre accès à l'UGC {{ UGC_SUSPENDED_FOR }}.
            </p>
            <p v-else class="text-pretty">Le litige se ferme et le deal continue.</p>
            <p class="font-bold text-balance text-gray-900">
              Ce retrait est définitif&nbsp;: vous ne pourrez plus signaler cette prestation.
            </p>
          </template>
          <template v-else>
            <p v-if="closureText" class="text-pretty">{{ closureText }}</p>
            <p v-else class="text-pretty">Le litige se ferme et vous pourrez valider la vidéo Avis {{ ofName(faceName) }}.</p>
            <p class="font-bold text-balance text-gray-900">
              Ce retrait est définitif&nbsp;: vous ne pourrez plus contester cette réception.
            </p>
          </template>
        </div>

        <div class="border-t border-gray-200 px-5 pt-4 pb-[calc(1rem+env(safe-area-inset-bottom,0px))] sm:px-6 sm:pb-4">
          <p v-if="failure" role="alert" class="mb-3 flex items-start gap-1.5 text-sm text-red-700">
            <CircleAlert class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
            {{ failure }}
          </p>
          <div class="flex flex-col-reverse gap-2.5 sm:flex-row sm:justify-end">
            <button
              type="button"
              class="min-h-10 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 disabled:text-gray-400 pointer-coarse:min-h-11"
              :disabled="isSubmitting"
              @click="requestClose"
              data-testid="ugc-withdraw-keep"
            >
              {{ isReport ? 'Garder mon signalement' : 'Garder ma contestation' }}
            </button>
            <button
              type="button"
              class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-red-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-red-700 active:bg-red-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-600 focus-visible:ring-offset-2 disabled:cursor-progress pointer-coarse:min-h-11"
              :disabled="isSubmitting"
              @click="emit('confirm')"
              data-testid="ugc-withdraw-confirm"
            >
              <Loader2 v-if="isSubmitting" class="h-4 w-4 animate-spin motion-reduce:animate-none" aria-hidden="true" />
              Retirer définitivement
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>
