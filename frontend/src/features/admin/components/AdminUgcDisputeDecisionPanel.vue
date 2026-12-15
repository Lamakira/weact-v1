<script setup lang="ts">
import { RouterLink } from 'vue-router'
import { TriangleAlert } from 'lucide-vue-next'
import { formatBusinessDateTime } from '@/lib/dates'
import type { AdminUgcDispute, AdminUgcDisputeOption } from '../services/adminUgcDisputesApi'
import AdminUgcDisputeConsequences from './AdminUgcDisputeConsequences.vue'

/**
 * Colonne « Votre décision ». Elle affiche les `options` envoyées par le serveur, dans leur
 * ordre : un nouveau choix n'ajoute aucune règle ici. Litige clos : la décision prise.
 */
defineProps<{ dispute: AdminUgcDispute }>()
defineEmits<{ choose: [option: AdminUgcDisputeOption] }>()
</script>

<template>
  <section
    id="decision-du-litige"
    tabindex="-1"
    class="scroll-mt-4 rounded-xl border border-line bg-white p-4 focus:outline-none"
    aria-labelledby="ugc-dispute-decision-title"
    data-testid="ugc-dispute-decision"
  >
    <template v-if="dispute.status === 'open'">
      <h3 id="ugc-dispute-decision-title" class="text-sm font-semibold text-ink">Votre décision</h3>
      <div class="mt-3 space-y-3">
        <div v-for="option in dispute.options" :key="option.outcome" class="rounded-lg border border-line p-3.5">
          <h4 class="text-dash font-semibold text-ink">{{ option.title }}</h4>
          <p v-if="option.blocked_reason" class="mt-2.5 flex items-start gap-2.5 text-dash text-ink-2">
            <TriangleAlert class="mt-0.5 h-4 w-4 flex-none text-amber-700" aria-hidden="true" />
            {{ option.blocked_reason }}
          </p>
          <AdminUgcDisputeConsequences v-else :lines="option.summary" class="mt-2.5" />
          <button
            v-if="!option.blocked_reason"
            type="button"
            class="mt-3 min-h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-dash font-semibold text-ink transition-colors hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2 pointer-coarse:min-h-11"
            @click="$emit('choose', option)"
            :data-testid="`ugc-decision-choose-${option.outcome}`"
          >
            {{ option.action_label }}
          </button>
        </div>
        <p v-if="dispute.options.length === 0" class="text-dash text-ink-2">Aucune décision n'est possible pour ce litige.</p>
      </div>
      <p class="mt-3 text-xs leading-5 text-ink-2">
        La Face n'est jamais suspendue par cette décision. Pour la suspendre, passez par
        <RouterLink
          :to="{ name: 'admin-ugc-suspensions' }"
          class="rounded-sm text-weact-700 underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600"
          data-testid="ugc-decision-suspensions-link"
        >Suspensions UGC</RouterLink>.
      </p>
    </template>

    <template v-else>
      <h3 id="ugc-dispute-decision-title" class="text-sm font-semibold text-ink">
        {{ dispute.status === 'resolved' ? 'Décision prise' : dispute.status_label }}
      </h3>
      <template v-if="dispute.status === 'resolved'">
        <p class="mt-2 text-dash font-semibold text-ink">{{ dispute.outcome_label }}</p>
        <p v-if="dispute.admin_note" class="mt-1 whitespace-pre-line break-words text-dash text-ink-2">{{ dispute.admin_note }}</p>
        <p v-if="dispute.resolved_at" class="mt-3 text-xs text-ink-2">
          Par {{ dispute.resolved_by_name ?? 'un administrateur' }}, le {{ formatBusinessDateTime(dispute.resolved_at) }}
        </p>
      </template>
      <p v-else-if="dispute.withdrawn_at" class="mt-2 text-dash text-ink-2">
        Retiré par {{ dispute.opened_by_name }} le {{ formatBusinessDateTime(dispute.withdrawn_at) }}
      </p>
    </template>
  </section>
</template>
