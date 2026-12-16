<script setup lang="ts">
import type { Component } from 'vue'
import { Building, Check, CircleX, Clock, Lock, User, Users, Wallet } from 'lucide-vue-next'
import type { AdminUgcDisputeConsequence, AdminUgcDisputeIcon } from '../services/adminUgcDisputesApi'

/** Ce qu'une décision va faire, ligne par ligne. Textes et montants viennent du serveur. */
defineProps<{ lines: AdminUgcDisputeConsequence[] }>()

const ICONS: Record<AdminUgcDisputeIcon, Component> = {
  check: Check,
  closed: CircleX,
  wallet: Wallet,
  fee: Building,
  person: User,
  place: Users,
  clock: Clock,
  lock: Lock,
}
</script>

<template>
  <ul class="space-y-2 text-dash text-ink-2">
    <li v-for="(line, index) in lines" :key="index" class="flex items-start gap-2.5">
      <component :is="ICONS[line.icon] ?? Check" class="mt-0.5 h-4 w-4 flex-none" aria-hidden="true" />
      <span class="min-w-0 break-words">
        <strong v-if="line.lead" class="font-semibold text-ink">{{ line.lead }}</strong>{{ line.lead ? ' ' : '' }}{{ line.text }}
      </span>
    </li>
  </ul>
</template>
