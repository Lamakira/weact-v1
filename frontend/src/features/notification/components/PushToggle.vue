<script setup lang="ts">
/**
 * PushToggle — « Notifications sur cet appareil » : active/désactive le web push
 * pour CET navigateur. La permission n'est demandée qu'au clic. Masqué quand le
 * navigateur n'a pas de push ou que le serveur n'a pas de clés VAPID.
 *
 * Seule bascule push de l'app : le back-office l'utilise aussi (« Alertes sur cet
 * appareil », instance `useAdminPush`) en passant `push`, ses textes et `bare`.
 */
import { computed, onMounted } from 'vue'
import { useToast } from '@/composables/useToast'
import { useWebPush } from '../push/useWebPush'
import type { WebPushState } from '../push/webPushState'

const props = withDefaults(
  defineProps<{
    /** Instance push à piloter ; par défaut celle du compte utilisateur */
    push?: Pick<WebPushState, 'status' | 'isBusy' | 'refresh' | 'enable' | 'disable'>
    label?: string
    description?: string
    enabledToast?: string
    disabledToast?: string
    errorToast?: string
    /** Sans marge de panneau ni filet supérieur (intégré dans une carte) */
    bare?: boolean
  }>(),
  {
    push: undefined,
    label: 'Notifications sur cet appareil',
    description: 'Une alerte même quand WeAct est fermé.',
    enabledToast: 'Notifications activées sur cet appareil',
    disabledToast: 'Notifications désactivées sur cet appareil',
    errorToast: "Impossible d'activer les notifications. Réessayez dans un instant.",
    bare: false,
  },
)

const emit = defineEmits<{
  /** Après une bascule (activée ou coupée), quel qu'en soit le résultat */
  change: []
}>()

const toast = useToast()
const { status, isBusy, refresh, enable, disable } = props.push ?? useWebPush()

const isVisible = computed(
  () => status.value !== 'checking' && status.value !== 'unsupported' && status.value !== 'unavailable',
)
const isOn = computed(() => status.value === 'enabled')
const isToggleDisabled = computed(
  () => isBusy.value || status.value === 'denied' ||
    status.value === 'ios-install-required' ||
    status.value === 'email-unverified',
)

async function handleToggle(): Promise<void> {
  if (isToggleDisabled.value) return

  if (isOn.value) {
    await disable()
    toast.info(props.disabledToast)
    emit('change')
    return
  }

  const result = await enable()
  if (result === 'enabled') {
    toast.success(props.enabledToast)
  } else if (result === 'error') {
    toast.error(props.errorToast)
  }
  emit('change')
}

onMounted(() => {
  void refresh()
})
</script>

<template>
  <div v-if="isVisible" :class="bare ? '' : 'px-4 py-3 border-t border-border'" data-testid="push-toggle">
    <div class="flex items-center justify-between gap-3">
      <div class="min-w-0">
        <p class="text-sm font-medium text-foreground">{{ label }}</p>
        <p class="text-xs text-muted-foreground mt-0.5">
          {{ description }}
        </p>
      </div>
      <button
        type="button"
        role="switch"
        :aria-checked="isOn"
        :aria-label="label"
        :disabled="isToggleDisabled"
        class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 pointer-coarse:after:absolute pointer-coarse:after:-inset-2.5 pointer-coarse:after:content-['']"
        :class="isOn ? 'bg-primary' : 'bg-muted-foreground/30'"
        data-testid="push-toggle-switch"
        @click.stop="handleToggle"
      >
        <span
          class="inline-block size-5 rounded-full bg-white shadow transition-transform"
          :class="isOn ? 'translate-x-5' : 'translate-x-0.5'"
        />
      </button>
    </div>

    <p
      v-if="status === 'ios-install-required'"
      class="mt-2 text-xs text-muted-foreground"
      data-testid="push-toggle-ios-hint"
    >
      Sur iPhone, ajoutez d'abord WeAct à l'écran d'accueil (Partager → Sur l'écran d'accueil).
    </p>
    <p
      v-else-if="status === 'email-unverified'"
      class="mt-2 text-xs text-muted-foreground"
      data-testid="push-toggle-unverified-hint"
    >
      Vérifiez votre adresse e-mail pour activer les notifications.
    </p>
    <p
      v-else-if="status === 'denied'"
      class="mt-2 text-xs text-muted-foreground"
      data-testid="push-toggle-denied-hint"
    >
      Les notifications sont bloquées pour WeAct dans votre navigateur. Pour les réactiver, ouvrez
      les réglages du site (icône à gauche de l'adresse, ou Réglages du navigateur → Notifications),
      autorisez-les, puis revenez ici.
    </p>
  </div>
</template>
