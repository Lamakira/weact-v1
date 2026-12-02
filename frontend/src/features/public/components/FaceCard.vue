<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { User } from 'lucide-vue-next'
import { publicFaceName, type PublicFace } from '../services/publicFacesApi'
import WBadge from '@/components/ui/WBadge.vue'

interface Props {
  face: PublicFace
  /** Première rangée visible (candidat LCP) : chargement immédiat et prioritaire */
  priority?: boolean
}

const props = withDefaults(defineProps<Props>(), { priority: false })
const route = useRoute()

// Compute availability indicator classes
const availabilityClasses = computed(() => {
  return props.face.is_available
    ? 'bg-green-500'
    : 'bg-gray-400'
})

// Lot B13 : nom complet pour un Producer connecté (fourni par l'API), prénom seul sinon.
const displayedName = computed(() => publicFaceName(props.face))

// Le Bénin est le cas par défaut : seul un autre pays s'affiche sur la vignette.
const foreignCountry = computed(() => {
  const pays = props.face.pays?.trim()
  return pays && pays !== 'Bénin' ? pays : null
})

const availabilityLabel = computed(() => {
  return props.face.is_available ? 'Disponible' : 'Indisponible'
})

// Use grid (400px WebP) for cards — the server already falls back grid → medium
// → original for legacy rows; the client chain covers stale cached payloads
const photoUrl = computed(() => {
  return (
    props.face.profile_photo_grid_url ||
    props.face.profile_photo_medium_url ||
    props.face.profile_photo_url ||
    props.face.profile_photo_thumbnail_url
  )
})

// Variantes grid (400 px) + medium (800 px) exposées par l'API : le navigateur choisit
// selon la largeur de colonne (2/3/4 colonnes) et la densité de l'écran.
const photoSrcset = computed(() => {
  const { profile_photo_grid_url: grid, profile_photo_medium_url: medium } = props.face
  return grid && medium ? `${grid} 400w, ${medium} 800w` : undefined
})
const PHOTO_SIZES = '(min-width: 1024px) 25vw, (min-width: 640px) 33vw, 50vw'

const hasPhoto = computed(() => {
  return !!photoUrl.value
})

const profileUrl = computed(() => {
  const returnTo = encodeURIComponent(route.fullPath)
  // Frontier-aware: from the producer dashboard (/producer/faces) link to the
  // frontier-local profile (/producer/faces/:username) so the browse-and-return
  // stays under ProducerLayout and the list stays cached; elsewhere use the public
  // profile. startsWith('/producer/') (trailing slash) avoids matching /producers/.
  const base = route.fullPath.startsWith('/producer/') ? '/producer/faces' : '/faces'
  return `${base}/${props.face.username}?returnTo=${returnTo}`
})
</script>

<template>
  <RouterLink
    :to="profileUrl"
    :data-testid="`face-card-${face.id}`"
    class="group/card relative block aspect-[4/5] overflow-hidden rounded-2xl border border-gray-100 shadow-sm hover:shadow-lg hover:border-[#198496]/30 transition-all duration-300 hover:scale-[1.02] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#198496] focus-visible:ring-offset-2"
    :aria-label="`Voir le profil de ${face.prenom}`"
  >
    <!-- Actual Photo -->
    <img
      v-if="hasPhoto"
      :src="photoUrl!"
      :srcset="photoSrcset"
      :sizes="photoSrcset ? PHOTO_SIZES : undefined"
      width="400"
      height="500"
      :alt="`Photo de ${face.prenom}`"
      class="absolute inset-0 h-full w-full object-cover transition-transform duration-500 group-hover/card:scale-110"
      :loading="priority ? 'eager' : 'lazy'"
      :fetchpriority="priority ? 'high' : undefined"
      decoding="async"
    />

    <!-- Placeholder when no photo -->
    <div
      v-else
      class="absolute inset-0 flex h-full w-full items-center justify-center bg-gradient-to-br from-gray-100 to-gray-200"
      :aria-label="`Pas de photo pour ${face.prenom}`"
    >
      <div class="flex flex-col items-center gap-2">
        <div class="rounded-full bg-white/80 p-4 shadow-sm">
          <User class="h-12 w-12 text-gray-400" />
        </div>
        <span class="text-xs font-medium text-gray-400">Pas de photo</span>
      </div>
    </div>

    <!-- Gradient Overlay -->
    <div
      class="absolute inset-x-0 bottom-0 h-2/3 bg-gradient-to-t from-black/60 to-transparent"
    />

    <!-- Availability Indicator -->
    <div
      class="absolute top-3 right-3 flex items-center gap-1.5 rounded-full bg-white/95 backdrop-blur-sm px-2 py-1 shadow-sm"
      :title="availabilityLabel"
    >
      <span
        :class="['h-2 w-2 rounded-full', availabilityClasses]"
        :aria-label="availabilityLabel"
      />
      <span class="text-[10px] font-medium text-gray-700">
        {{ availabilityLabel }}
      </span>
    </div>

    <!-- Info overlay (bottom) -->
    <div class="absolute inset-x-0 bottom-0 p-2.5 sm:p-3 flex flex-col gap-1">
      <!-- Élite badge inline, après le prénom. min-w-0 + truncate sur le nom pour
           qu'il se tronque sans pousser le badge hors de la carte ; le badge reste
           collé à la fin du nom (flex-shrink-0). Halo blanc conservé (le badge vert
           passe désormais sur le dégradé sombre du bas plutôt que sur la photo). -->
      <div class="flex items-center gap-1.5">
        <p class="min-w-0 truncate text-sm sm:text-base font-bold text-white" data-testid="face-card-name">
          {{ displayedName }}
        </p>
        <WBadge
          v-if="face.has_elite_badge"
          tier="elite"
          :size="18"
          class="drop-shadow-[0_0_3px_rgba(255,255,255,0.95)]"
        />
      </div>
      <!-- Pays affiché hors Bénin : il ne se tronque jamais, c'est la ville qui se coupe. -->
      <p
        v-if="face.ville || foreignCountry"
        class="flex min-w-0 text-xs sm:text-sm text-white/70 whitespace-nowrap"
        data-testid="face-card-location"
      >
        <span v-if="face.ville" class="min-w-0 truncate" data-testid="face-card-city">{{ face.ville }}</span>
        <span v-if="face.ville && foreignCountry" class="shrink-0">&nbsp;·&nbsp;</span>
        <span v-if="foreignCountry" class="shrink-0" data-testid="face-card-country">{{ foreignCountry }}</span>
      </p>
      <div class="flex flex-wrap gap-1 mt-0.5">
        <span
          v-for="cat in face.categories.slice(0, 2)"
          :key="cat.value"
          class="rounded-full bg-white/95 backdrop-blur-sm px-2 sm:px-3 py-0.5 sm:py-1 text-[8px] sm:text-[10px] font-bold uppercase tracking-widest text-[#198496] shadow-sm truncate max-w-[120px]"
        >
          {{ cat.label }}
        </span>
        <span
          v-if="face.categories.length > 2"
          class="rounded-full bg-white/80 backdrop-blur-sm px-2 py-0.5 sm:py-1 text-[8px] sm:text-[10px] font-bold text-[#198496]/70"
        >
          +{{ face.categories.length - 2 }}
        </span>
      </div>
    </div>
  </RouterLink>
</template>
