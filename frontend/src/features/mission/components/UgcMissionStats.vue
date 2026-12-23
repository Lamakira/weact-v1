<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { computed } from 'vue'

const props = defineProps<{
  valeurProduit: number | null
  montantRemuneration: number | null
  nombreVideos: number | null
  /** Mission prestation : la Face reçoit une prestation, pas un produit. */
  prestation?: boolean
}>()

// Hybride ⇔ montant_remuneration non null (même heuristique que UgcMissionCard 2.2)
const hasCash = computed(() => props.montantRemuneration != null)

</script>

<template>
  <!-- Cases égales tant que les montants tiennent. Sinon la ligne se replie : un montant ne se coupe
       jamais (espaces insécables). Texte agrandi sur petit écran : 9.4cqi, la plus grande taille où
       « 10 000 000 F CFA » tient seul sur la ligne. -->
  <div class="@container">
    <div class="flex flex-wrap gap-2" data-testid="ugc-mission-stats">
      <div class="min-w-fit flex-1 rounded-md border border-primary/15 bg-primary/5 p-2 text-center" data-testid="ugc-stat-product">
        <p class="text-[9px] font-bold uppercase tracking-widest text-gray-500">{{ prestation ? 'Prestation offerte' : 'Produit' }}</p>
        <p class="mt-1 text-[length:min(0.75rem,9.4cqi)] leading-[1.333] font-bold text-gray-900">
          {{ formatMoney(valeurProduit) }}
        </p>
      </div>
      <div
        v-if="hasCash"
        class="min-w-fit flex-1 rounded-md border border-primary/15 bg-primary/5 p-2 text-center"
        data-testid="ugc-stat-cash"
      >
        <p class="text-[9px] font-bold uppercase tracking-widest text-gray-500">Cash</p>
        <p class="mt-1 text-[length:min(0.75rem,9.4cqi)] leading-[1.333] font-bold text-gray-900">
          {{ formatMoney(montantRemuneration) }}
        </p>
      </div>
      <div class="min-w-fit flex-1 rounded-md border border-primary bg-primary p-2 text-center">
        <p class="text-[9px] font-bold uppercase tracking-widest text-white/70">Vidéos</p>
        <p class="mt-1 text-[length:min(0.75rem,9.4cqi)] leading-[1.333] font-bold text-white">{{ nombreVideos ?? '—' }}</p>
      </div>
    </div>
  </div>
</template>
