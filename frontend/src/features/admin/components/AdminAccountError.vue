<script setup lang="ts">
/**
 * Refus ou échec d'une action sur la fiche d'un compte (activer, désactiver, modifier, supprimer).
 * Reste à l'écran, contrairement à un toast : le serveur y dit quoi régler d'abord.
 */
import { AlertCircle } from 'lucide-vue-next'

defineProps<{ message: string | null }>()
</script>

<template>
  <div
    v-if="message"
    class="rounded-lg bg-red-50 border border-red-200 p-4 flex items-start gap-3"
    role="alert"
    data-testid="delete-error"
  >
    <AlertCircle class="h-5 w-5 text-red-500 mt-0.5 shrink-0" aria-hidden="true" />
    <p class="text-sm text-red-700">{{ message }}</p>
  </div>
</template>
