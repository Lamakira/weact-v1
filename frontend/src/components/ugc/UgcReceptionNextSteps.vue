<script setup lang="ts">
import { Clock, TriangleAlert } from 'lucide-vue-next'
import { formatBusinessDay } from '@/lib/dates'
import { UGC_DAMAGE_REPORT_HOURS, UGC_UNBOXING_DAYS } from './ugc'

/**
 * Réception d'un produit (#317, maquette F3) : ce qui se passe après la confirmation. Les délais
 * partent de la réception, et un produit abîmé ou différent se signale pendant 72 h. Jamais sur
 * une prestation (pas de produit).
 *
 * L'échéance de l'Unboxing n'existe pas encore côté serveur avant la réception : elle est annoncée
 * ici comme maintenant + UGC_UNBOXING_DAYS, ce que fera le serveur à la confirmation (aucune pause
 * de délai ne peut précéder la réception). Après la réception, l'échéance affichée vient toujours
 * du serveur.
 */
const DAY_MS = 24 * 60 * 60 * 1000
const unboxingDay = formatBusinessDay(new Date(Date.now() + UGC_UNBOXING_DAYS * DAY_MS).toISOString())
</script>

<template>
  <div class="flex min-w-0 flex-col gap-2" data-testid="ugc-reception-next-steps">
    <p class="text-sm font-semibold text-gray-900 text-pretty">Après votre confirmation</p>
    <ul class="flex flex-col gap-2 text-sm leading-5 text-gray-700">
      <li class="flex items-start gap-2.5">
        <Clock class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span class="min-w-0">Vos délais commencent&nbsp;: vidéo Unboxing avant le {{ unboxingDay }}.</span>
      </li>
      <li class="flex items-start gap-2.5">
        <TriangleAlert class="mt-0.5 h-4 w-4 shrink-0 text-gray-600" aria-hidden="true" />
        <span class="min-w-0">Produit abîmé ou différent&nbsp;? Vous pourrez le signaler pendant {{ UGC_DAMAGE_REPORT_HOURS }}&nbsp;h.</span>
      </li>
    </ul>
  </div>
</template>
