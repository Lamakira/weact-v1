<script setup lang="ts">
import { FileText, Image as ImageIcon, Link2, ExternalLink } from 'lucide-vue-next'
import type { PriceProof } from './ugc'

/**
 * Preuves de prix d'un booking ou d'une mission UGC (#315), vues par la Face, le Producteur
 * et l'admin. Chaque preuve s'ouvre dans un nouvel onglet : fichier par URL signée, lien tel
 * quel. Ne rend rien sans preuve (deals créés avant la preuve de prix).
 */
withDefaults(
  defineProps<{
    proofs: PriceProof[]
    /** Nom du Producteur, pour « ajoutée par … ». */
    ownerName?: string | null
    /** Intitulé au-dessus de la liste ; vide pour le laisser au parent. */
    title?: string
  }>(),
  { ownerName: null, title: 'Preuve de prix' },
)

function kindLabel(proof: PriceProof): string {
  if (proof.kind === 'link') return 'Lien'
  return proof.mime_type === 'application/pdf' ? 'PDF' : 'Photo'
}

function iconFor(proof: PriceProof) {
  if (proof.kind === 'link') return Link2
  return proof.mime_type === 'application/pdf' ? FileText : ImageIcon
}
</script>

<template>
  <div v-if="proofs.length > 0" data-testid="price-proof-list">
    <p v-if="title" class="mb-2 text-xs text-gray-500">{{ title }}</p>
    <ul class="space-y-2">
      <li v-for="proof in proofs" :key="proof.id">
        <a
          :href="proof.url ?? undefined"
          target="_blank"
          rel="noopener noreferrer nofollow"
          class="group flex min-h-11 items-center gap-2.5 rounded-lg border border-gray-200 bg-white py-2 pl-3 pr-3 transition-colors hover:border-gray-300 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600 focus-visible:ring-offset-2"
          data-testid="price-proof-link"
        >
          <component :is="iconFor(proof)" :size="18" class="shrink-0 text-gray-600" aria-hidden="true" />
          <span class="flex min-w-0 flex-1 flex-col">
            <span class="truncate text-sm font-medium text-gray-900" :title="proof.name ?? undefined">{{ proof.name }}</span>
            <span class="text-xs text-gray-500">
              {{ kindLabel(proof) }}<template v-if="ownerName"> · {{ proof.kind === 'link' ? 'ajouté' : 'ajoutée' }} par {{ ownerName }}</template>
            </span>
          </span>
          <ExternalLink :size="14" class="shrink-0 text-gray-400 group-hover:text-gray-600" aria-hidden="true" />
          <span class="sr-only">(s’ouvre dans un nouvel onglet)</span>
        </a>
      </li>
    </ul>
  </div>
</template>
