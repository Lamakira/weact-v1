<script setup lang="ts">
import { computed, onMounted, onUnmounted } from 'vue'
import { prestationCommissionNote } from '@/components/ugc/prestationCommission'
import { useDismissOnDeactivate } from '@/composables/useDismissOnDeactivate'
import { formatMoney } from '@/utils/money'
import type { MissionPublicationCommission } from '../types'

interface Props {
  isOpen: boolean
  missionTitle: string
  isLoading?: boolean
  /** Mission UGC sans rémunération : ce que devient la commission de publication (donné par le serveur). */
  commission?: MissionPublicationCommission | null
}

const props = withDefaults(defineProps<Props>(), {
  isLoading: false,
  commission: null,
})

const emit = defineEmits<{
  cancel: []
  confirm: []
}>()

// Close when the host page is deactivated by <keep-alive> — the teleported
// overlay would otherwise stay in <body> on top of the next page.
useDismissOnDeactivate(() => props.isOpen, () => emit('cancel'))

const handleCancel = () => {
  if (!props.isLoading) {
    emit('cancel')
  }
}

const handleConfirm = () => {
  if (!props.isLoading) {
    emit('confirm')
  }
}

const handleBackdropClick = (event: MouseEvent) => {
  if (event.target === event.currentTarget && !props.isLoading) {
    emit('cancel')
  }
}

const truncatedTitle = computed(() => {
  if (props.missionTitle.length > 50) {
    return props.missionTitle.substring(0, 50) + '...'
  }
  return props.missionTitle
})

const NBSP = '\u00A0'

const commissionText = computed(() => {
  if (!props.commission) return null
  // Prestation : une place confirmée ne suffit pas, il faut qu'une Face soit venue (#339).
  if (props.commission.prestation_commission_kept !== undefined) {
    return props.commission.prestation_commission_kept
      ? `WeAct garde votre commission de publication${NBSP}: elle ne sera pas rendue.`
      : prestationCommissionNote(props.commission.amount)
  }
  if (props.commission.face_confirmed) {
    return `Une Face a confirmé sa participation${NBSP}: votre commission de publication ne sera pas rendue.`
  }
  // Jour civil, sans conversion de fuseau.
  const [y = 1970, m = 1, d = 1] = props.commission.deadline.split('-').map(Number)
  const deadline = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }).format(
    new Date(y, m - 1, d),
  )
  return `Si aucune Face ne confirme d'ici la date limite, votre commission de ${formatMoney(props.commission.amount)} sera créditée sur votre portefeuille après le ${deadline}.`
})

// Keyboard accessibility - Escape key to close
const handleKeydown = (event: KeyboardEvent) => {
  if (event.key === 'Escape' && props.isOpen && !props.isLoading) {
    emit('cancel')
  }
}

onMounted(() => {
  document.addEventListener('keydown', handleKeydown)
})

onUnmounted(() => {
  document.removeEventListener('keydown', handleKeydown)
})
</script>

<template>
  <Teleport to="body">
    <Transition name="fade">
      <div
        v-if="isOpen"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm p-4"
        @click="handleBackdropClick"
      >
        <Transition name="scale">
          <div
            v-if="isOpen"
            class="bg-background rounded-lg shadow-xl max-w-md w-full p-6 border border-border"
            role="dialog"
            aria-modal="true"
            aria-labelledby="close-dialog-title"
          >
            <!-- Warning Icon -->
            <div class="flex justify-center mb-4">
              <div class="w-12 h-12 rounded-full bg-orange-500/10 flex items-center justify-center">
                <svg
                  class="w-6 h-6 text-orange-500"
                  fill="none"
                  stroke="currentColor"
                  viewBox="0 0 24 24"
                  xmlns="http://www.w3.org/2000/svg"
                >
                  <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    stroke-width="2"
                    d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"
                  />
                </svg>
              </div>
            </div>

            <!-- Title -->
            <h2 id="close-dialog-title" class="text-lg font-semibold text-center text-foreground mb-2">
              Clôturer les candidatures ?
            </h2>

            <!-- Mission Title -->
            <p class="text-sm text-muted-foreground text-center mb-4">
              « {{ truncatedTitle }} »
            </p>

            <!-- Warning Text -->
            <p class="text-sm text-muted-foreground text-center" :class="commissionText ? 'mb-3' : 'mb-6'">
              Cette action empêchera les nouvelles Faces de postuler à cette mission.
              Vous pourrez toujours consulter les candidatures existantes.
            </p>
            <p
              v-if="commissionText"
              class="text-sm font-medium text-foreground text-center mb-6"
              data-testid="close-dialog-commission"
            >
              {{ commissionText }}
            </p>

            <!-- Buttons -->
            <div class="flex gap-3">
              <button
                type="button"
                :disabled="isLoading"
                class="flex-1 px-4 py-2.5 rounded-lg border border-border bg-secondary text-secondary-foreground font-medium transition-colors hover:bg-secondary/80 disabled:opacity-50 disabled:cursor-not-allowed"
                @click="handleCancel"
              >
                Annuler
              </button>
              <button
                type="button"
                :disabled="isLoading"
                class="flex-1 px-4 py-2.5 rounded-lg bg-orange-500 text-white font-medium transition-colors hover:bg-orange-600 disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2"
                @click="handleConfirm"
              >
                <svg
                  v-if="isLoading"
                  class="w-4 h-4 animate-spin"
                  fill="none"
                  viewBox="0 0 24 24"
                >
                  <circle
                    class="opacity-25"
                    cx="12"
                    cy="12"
                    r="10"
                    stroke="currentColor"
                    stroke-width="4"
                  />
                  <path
                    class="opacity-75"
                    fill="currentColor"
                    d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                  />
                </svg>
                <span>{{ isLoading ? 'Clôture...' : 'Confirmer la clôture' }}</span>
              </button>
            </div>
          </div>
        </Transition>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}

.scale-enter-active,
.scale-leave-active {
  transition: all 0.2s ease;
}

.scale-enter-from,
.scale-leave-to {
  opacity: 0;
  transform: scale(0.95);
}
</style>
