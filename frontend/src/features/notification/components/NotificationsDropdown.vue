<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { storeToRefs } from 'pinia'
import { CheckCircle, XCircle, Bell, Loader2, Clock } from 'lucide-vue-next'
import type { Notification } from '../types'
import { NotificationType } from '../types'
import { useNotificationStore } from '@/stores/notification'
import { useToast } from '@/composables/useToast'
// Chargé à la demande : le code web push n'alourdit pas le chunk d'entrée (l'en-tête embarque la cloche).
const PushToggle = defineAsyncComponent(() => import('./PushToggle.vue'))

const emit = defineEmits<{
  close: []
}>()

const router = useRouter()
const toast = useToast()
const notificationStore = useNotificationStore()
const { items, isLoading } = storeToRefs(notificationStore)

const hasUnread = computed(() => items.value.some((n) => !n.read_at))

function formatRelativeTime(dateString: string): string {
  const now = new Date()
  const past = new Date(dateString)
  const diffInSeconds = Math.floor((now.getTime() - past.getTime()) / 1000)

  if (diffInSeconds < 60) return "À l'instant"
  const diffInMinutes = Math.floor(diffInSeconds / 60)
  if (diffInMinutes < 60) return `Il y a ${diffInMinutes}min`
  const diffInHours = Math.floor(diffInMinutes / 60)
  if (diffInHours < 24) return `Il y a ${diffInHours}h`
  const diffInDays = Math.floor(diffInHours / 24)
  if (diffInDays < 7) return `Il y a ${diffInDays}j`
  return new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short' }).format(past)
}

async function handleNotificationClick(notification: Notification): Promise<void> {
  if (!notification.read_at) {
    const success = await notificationStore.markAsRead(notification.id)
    if (!success) {
      toast.error('Impossible de marquer comme lu')
    }
  }

  emit('close')
  if (notification.data.url) {
    await router.push(notification.data.url)
  } else {
    await router.push({ name: 'face-candidatures' })
  }
}

async function handleMarkAllAsRead(): Promise<void> {
  const success = await notificationStore.markAllAsRead()
  if (!success) {
    toast.error('Impossible de marquer tout comme lu')
  }
}

function getNotificationIcon(type: string): 'check' | 'x' | 'bell' {
  const positiveTypes: string[] = [
    NotificationType.CANDIDATURE_ACCEPTED,
    NotificationType.BOOKING_ACCEPTED,
    NotificationType.BOOKING_PAID,
    NotificationType.BOOKING_WALLET_CREDITED,
    NotificationType.BOOKING_COMPLETED,
    NotificationType.UGC_PRICE_REVIEW_APPROVED,
  ]
  const negativeTypes: string[] = [
    NotificationType.BOOKING_REFUSED,
    NotificationType.BOOKING_CANCELLED,
    NotificationType.UGC_PRICE_REVIEW_REFUSED,
  ]
  if (positiveTypes.includes(type)) return 'check'
  if (negativeTypes.includes(type)) return 'x'
  return 'bell'
}

// UGC 4.5 — escalade visuelle de l'inbox (9A) : horloge colorée par palier,
// mêmes hex que ChronoBadge/ChronoRing (cohérence chrono ↔ inbox). teal = base,
// jamais notifié → la couleur démarre à l'ambre (niveau 1).
function isDeadlineEscalation(type: string): boolean {
  return type === NotificationType.UGC_DEADLINE_APPROACHING
}

function escalationColor(level?: number): string {
  if (level !== undefined && level >= 3) return '#DC2626'
  if (level === 2) return '#EA580C'
  return '#F59E0B'
}

onMounted(async () => {
  const loaded = await notificationStore.fetchNotifications()
  if (!loaded) {
    toast.error('Impossible de charger les notifications')
  }
})
</script>

<template>
  <Transition
    enter-active-class="transition duration-200 ease-out"
    enter-from-class="translate-y-2 opacity-0 scale-95"
    enter-to-class="translate-y-0 opacity-100 scale-100"
    leave-active-class="transition duration-150 ease-in"
    leave-from-class="translate-y-0 opacity-100 scale-100"
    leave-to-class="translate-y-2 opacity-0 scale-95"
  >
    <div
      v-if="true"
      class="fixed sm:absolute inset-x-4 sm:inset-x-auto sm:right-0 top-16 sm:top-auto sm:mt-2 w-auto sm:w-96 bg-popover border border-border rounded-xl shadow-lg z-50 overflow-hidden flex flex-col"
      role="menu"
      aria-label="Notifications"
    >
      <!-- Header -->
      <div class="px-4 py-3 border-b border-border flex items-center justify-between bg-card/50">
        <h3 class="text-sm font-semibold text-foreground">Notifications</h3>
        <button
          v-if="hasUnread && !isLoading"
          type="button"
          class="text-xs font-medium text-primary hover:text-primary/80 transition-colors"
          @click="handleMarkAllAsRead"
        >
          Tout marquer comme lu
        </button>
      </div>

      <!-- Content Area -->
      <div class="max-h-[360px] overflow-y-auto custom-scrollbar bg-popover">
        <!-- Loading State -->
        <div
          v-if="isLoading"
          class="flex flex-col items-center justify-center py-12 px-4 space-y-3"
        >
          <Loader2 class="w-5 h-5 text-primary animate-spin" />
          <p class="text-xs text-muted-foreground">Chargement...</p>
        </div>

        <!-- Empty State -->
        <div
          v-else-if="items.length === 0"
          class="flex flex-col items-center justify-center py-12 px-6 text-center"
        >
          <div class="w-12 h-12 rounded-full bg-muted flex items-center justify-center mb-3">
            <Bell class="w-6 h-6 text-muted-foreground/60" />
          </div>
          <p class="text-sm font-medium text-foreground">Aucune notification</p>
          <p class="text-xs text-muted-foreground mt-1">Vous êtes à jour !</p>
        </div>

        <!-- Notifications List -->
        <ul v-else class="divide-y divide-border/50">
          <li
            v-for="notification in items"
            :key="notification.id"
            class="relative group p-4 hover:bg-muted/50 cursor-pointer transition-colors"
            :class="{ 'bg-primary/5': !notification.read_at }"
            @click="handleNotificationClick(notification)"
          >
            <!-- Unread Indicator -->
            <div
              v-if="!notification.read_at"
              class="absolute left-0 top-0 bottom-0 w-[3px] bg-primary"
            />

            <div class="flex gap-3">
              <!-- Icon -->
              <div class="flex-shrink-0 mt-0.5">
                <Clock
                  v-if="isDeadlineEscalation(notification.type)"
                  class="w-5 h-5"
                  :style="{ color: escalationColor(notification.data.level) }"
                  data-testid="deadline-icon"
                />
                <CheckCircle
                  v-else-if="getNotificationIcon(notification.type) === 'check'"
                  class="w-5 h-5 text-green-600"
                />
                <XCircle
                  v-else-if="getNotificationIcon(notification.type) === 'x'"
                  class="w-5 h-5 text-red-500"
                />
                <Bell v-else class="w-5 h-5 text-primary" />
              </div>

              <!-- Content -->
              <div class="flex-1 min-w-0">
                <div class="flex items-start justify-between gap-2 mb-1">
                  <!-- Candidature notifications have a mission_title as bold header -->
                  <p
                    v-if="notification.data.mission_title"
                    class="text-sm font-medium text-foreground line-clamp-1"
                  >
                    {{ notification.data.mission_title }}
                  </p>
                  <span class="text-[10px] text-muted-foreground whitespace-nowrap flex-shrink-0">
                    {{ formatRelativeTime(notification.created_at) }}
                  </span>
                </div>
                <!-- Message: primary text for booking types, secondary for candidature types -->
                <p
                  class="line-clamp-2"
                  :class="
                    notification.data.mission_title
                      ? 'text-xs text-muted-foreground'
                      : 'text-sm font-medium text-foreground'
                  "
                >
                  {{ notification.data.message }}
                </p>
              </div>
            </div>
          </li>
        </ul>
      </div>

      <!-- Web push : bascule par appareil (permission demandée au clic uniquement) -->
      <PushToggle />

      <!-- Footer -->
      <div
        class="px-4 py-2.5 bg-muted/30 border-t border-border text-center cursor-pointer hover:bg-muted/50 transition-colors"
        @click="emit('close')"
      >
        <span class="text-xs text-muted-foreground">Fermer</span>
      </div>
    </div>
  </Transition>
</template>

<style scoped>
.custom-scrollbar::-webkit-scrollbar {
  width: 4px;
}
.custom-scrollbar::-webkit-scrollbar-track {
  background: transparent;
}
.custom-scrollbar::-webkit-scrollbar-thumb {
  background: var(--border);
  border-radius: 10px;
}
.custom-scrollbar::-webkit-scrollbar-thumb:hover {
  background: var(--muted-foreground);
}
</style>
