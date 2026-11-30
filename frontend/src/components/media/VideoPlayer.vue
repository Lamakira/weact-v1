<script setup lang="ts">
import { computed, ref, useSlots, watch } from 'vue'

/**
 * Lecteur vidéo commun : lit la version légère (`src`) et, quand l'original existe
 * (`hdSrc`), propose « Voir en HD ». L'original n'est jamais chargé avant le clic.
 * Les attributs non déclarés (classes, écouteurs de glisser-déposer…) vont sur le cadre.
 */
defineOptions({ inheritAttrs: false })

const props = withDefaults(
  defineProps<{
    src: string | null
    hdSrc?: string | null
    poster?: string | null
    /** Libellé accessible de la vidéo */
    label: string
    autoplay?: boolean
    /** dark : fenêtre de lecture sur fond sombre ; light : cartes de l'espace Face */
    variant?: 'dark' | 'light'
    videoTestid?: string
  }>(),
  {
    hdSrc: null,
    poster: null,
    autoplay: false,
    variant: 'dark',
    videoTestid: 'video-player',
  },
)

const slots = useSlots()

const videoRef = ref<HTMLVideoElement | null>(null)
const isHd = ref(false)
// Après une bascule, l'attribut autoplay est retiré : il relancerait une lecture mise en pause.
const hasSwitched = ref(false)
let pendingResume: { time: number; play: boolean } | null = null
// Ratio de la vidéo (variante dark) retenu à loadedmetadata : le cadre garde sa hauteur
// pendant le chargement de l'autre source, sans saut de mise en page à la bascule.
const videoRatio = ref<{ w: number; h: number } | null>(null)

// Fenêtre de lecture : la vidéo tient dans 70 % de la hauteur d'écran (portrait compris),
// pour que la rangée « Voir en HD » reste visible sans défilement.
const darkFrameStyle = computed(() => {
  if (props.variant !== 'dark' || !videoRatio.value) return undefined
  const { w, h } = videoRatio.value
  return { aspectRatio: `${w} / ${h}`, '--video-ratio': `${w / h}` }
})

const hasHd = computed(() => !!props.hdSrc && !!props.src)
const currentSrc = computed(() => (isHd.value && props.hdSrc ? props.hdSrc : props.src))
const showRow = computed(() => hasHd.value || (props.variant === 'light' && !!slots.actions))

// Autre vidéo fournie par le parent : retour en qualité standard.
watch(
  () => props.src,
  () => {
    isHd.value = false
    hasSwitched.value = false
    pendingResume = null
    videoRatio.value = null
  },
)

function toggleHd(): void {
  const el = videoRef.value
  if (el) {
    pendingResume = { time: el.currentTime, play: !el.paused && !el.ended }
  }
  hasSwitched.value = true
  isHd.value = !isHd.value
}

function onLoadedMetadata(): void {
  const el = videoRef.value
  if (!el) return
  if (props.variant === 'dark' && el.videoWidth > 0 && el.videoHeight > 0) {
    videoRatio.value = { w: el.videoWidth, h: el.videoHeight }
  }
  if (!pendingResume) return
  const { time, play } = pendingResume
  pendingResume = null
  el.currentTime = time
  if (play) {
    void el.play()?.catch(() => {})
  } else {
    el.pause()
  }
}
</script>

<template>
  <div class="w-full">
    <div
      v-bind="$attrs"
      :class="
        variant === 'light'
          ? 'relative aspect-video overflow-hidden rounded-lg border-2'
          : ['relative mx-auto max-w-full', videoRatio ? 'w-[min(100%,calc(70dvh*var(--video-ratio)))]' : '']
      "
      :style="darkFrameStyle"
    >
      <video
        v-if="currentSrc"
        ref="videoRef"
        :src="currentSrc"
        :poster="poster ?? undefined"
        :aria-label="label"
        :data-testid="videoTestid"
        controls
        :autoplay="autoplay && !hasSwitched"
        :class="
          variant === 'light'
            ? 'h-full w-full object-cover'
            : ['w-full rounded-xl bg-black object-contain', videoRatio ? 'h-full' : 'max-h-[70dvh]']
        "
        @loadedmetadata="onLoadedMetadata"
      >
        Votre navigateur ne supporte pas la lecture vidéo.
      </video>
      <slot v-else name="empty" />
      <slot name="overlay" />
    </div>

    <div
      v-if="currentSrc && showRow"
      class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-2"
      :class="variant === 'dark' ? 'justify-between' : ''"
    >
      <template v-if="variant === 'dark'">
        <p class="min-w-0 text-sm text-white/70" data-testid="video-quality-status">
          {{ isHd ? 'Original chargé' : 'Lecture légère, adaptée aux données mobiles' }}
        </p>
      </template>

      <button
        v-if="hasHd"
        type="button"
        data-testid="video-hd-toggle"
        class="inline-flex min-h-8 touch-manipulation items-center gap-2 rounded-md px-3 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 pointer-coarse:min-h-11"
        :class="
          variant === 'dark'
            ? 'bg-white/10 text-white hover:bg-white/20 active:bg-white/30 focus-visible:outline-white'
            : 'bg-gray-100 text-gray-800 hover:bg-gray-200 active:bg-gray-300 focus-visible:outline-teal-600'
        "
        @click="toggleHd"
      >
        <span
          aria-hidden="true"
          class="rounded border border-current px-1 text-[10px] font-bold leading-4"
        >HD</span>
        {{ isHd ? 'Revenir en qualité standard' : 'Voir en HD' }}
      </button>

      <div v-if="variant === 'light' && $slots.actions" class="ml-auto">
        <slot name="actions" />
      </div>
    </div>
  </div>
</template>
