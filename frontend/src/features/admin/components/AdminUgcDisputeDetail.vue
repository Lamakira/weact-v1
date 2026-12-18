<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import ProductPhotoGallery from '@/components/ugc/ProductPhotoGallery.vue'
import PriceProofList from '@/components/ugc/PriceProofList.vue'
import { formatBusinessDateTime, formatBusinessDay } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import type { AdminUgcDispute, AdminUgcDisputeOption, AdminUgcDisputeParty } from '../services/adminUgcDisputesApi'
import AdminUgcDisputeDecisionPanel from './AdminUgcDisputeDecisionPanel.vue'

/**
 * Détail d'un litige. Ordre de lecture, aussi celui du téléphone : preuves, décision,
 * informations du deal. Sur grand écran la décision passe dans la colonne de droite.
 */
const props = defineProps<{ dispute: AdminUgcDispute }>()
defineEmits<{ choose: [option: AdminUgcDisputeOption] }>()

interface Fact {
  label: string
  value: string
  to?: RouteLocationRaw
}

const dealLink = computed(() => {
  const deal = props.dispute.deal
  if (!deal?.id) return null
  return deal.kind === 'booking'
    ? { label: 'Voir la réservation', to: { name: 'admin-booking-detail', params: { id: deal.id } } }
    : { label: 'Voir la mission', to: { name: 'admin-mission-detail', params: { id: deal.id } } }
})

const author = computed(() => (props.dispute.opened_by === 'producer' ? 'du Producteur' : 'de la Face'))

function party(label: string, person: AdminUgcDisputeParty, name: string): Fact {
  return { label, value: person.display_name, to: person.id ? { name, params: { id: person.id } } : undefined }
}

const money = (amount: number | null | undefined, otherwise: string): string =>
  amount === null || amount === undefined ? otherwise : formatMoney(amount)
const date = (iso: string | null): string => (iso ? formatBusinessDateTime(iso) : 'Pas encore')

/** Booking prestation (#321) : une période de validité et un passage, pas de colis. */
const isPrestation = computed(() => props.dispute.deal?.nature === 'prestation')

const dealFacts = computed((): Fact[] => {
  const { deal, amounts, face, producer } = props.dispute
  return [
    party('Face', face, 'admin-face-detail'),
    party('Producteur', producer, 'admin-producer-detail'),
    ...(deal
      ? [
          { label: 'Type', value: `${deal.formula_label}, ${deal.kind_label.toLowerCase()}` },
          { label: isPrestation.value ? 'Valeur déclarée' : 'Valeur du produit', value: money(deal.product_value, 'Non précisée') },
          ...(deal.validity_starts_on && deal.validity_ends_on
            ? [{
                label: 'Période de validité',
                value: `Du ${formatBusinessDay(deal.validity_starts_on)} au ${formatBusinessDay(deal.validity_ends_on)}`,
              }]
            : []),
        ]
      : []),
    ...(amounts
      ? [
          { label: 'Payé par le Producteur', value: amounts.paid_note ?? money(amounts.paid, 'Inconnu') },
          { label: 'En séquestre pour la Face', value: amounts.held_note ?? money(amounts.held, 'Aucun séquestre') },
        ]
      : []),
  ]
})

const shipmentFacts = computed((): Fact[] => {
  const shipment = props.dispute.shipment
  if (!shipment) return []
  return [
    ...(isPrestation.value
      ? [{ label: 'Passage confirmé le', value: date(shipment.recu_le) }]
      : [
          { label: 'Transporteur', value: shipment.transporteur ?? 'Aucun' },
          { label: 'Numéro de suivi', value: shipment.numero_suivi ?? 'Aucun' },
          { label: 'Expédié le', value: date(shipment.shipped_at) },
          { label: 'Reçu le', value: date(shipment.recu_le) },
        ]),
    { label: 'Étape', value: shipment.step_label },
    {
      label: 'Délai de la Face',
      // Produit abîmé signalé (#314) : les délais de la Face sont arrêtés jusqu'à la décision.
      value: props.dispute.type === 'product_damaged' && props.dispute.status === 'open'
        ? 'Arrêté jusqu’à la décision'
        : shipment.face_deadline_at ? date(shipment.face_deadline_at) : 'Aucun en cours',
    },
    ...(shipment.note_envoi ? [{ label: 'Note d\'envoi', value: shipment.note_envoi }] : []),
  ]
})

// Un produit non reçu ou une prestation non assurée (#321) n'a pas de photos à comparer, sauf si la Face
// vient de confirmer la réception.
const showsReception = computed(
  () => !['product_not_received', 'prestation_not_provided'].includes(props.dispute.type) || props.dispute.reception_photos.length > 0,
)

const linkClass = 'rounded-sm text-weact-700 underline underline-offset-2 hover:text-weact-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-weact-600'
</script>

<template>
  <article data-testid="ugc-dispute-detail">
    <header>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
        <h2 id="litige-titre" tabindex="-1" class="text-lg font-semibold text-ink focus:outline-none">{{ dispute.type_label }}</h2>
        <span
          class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold"
          :class="dispute.status === 'open' ? 'bg-amber-50 text-amber-800' : 'bg-gray-100 text-gray-700'"
        >
          <span class="h-1.5 w-1.5 rounded-full bg-current" aria-hidden="true" />
          {{ dispute.status === 'open' ? 'À trancher' : dispute.status_label }}
        </span>
      </div>
      <p class="mt-1 break-words text-dash text-ink-2">
        Ouvert par {{ dispute.opened_by_name }} le {{ formatBusinessDateTime(dispute.opened_at, 'long') }}
        <template v-if="dealLink">
          · <RouterLink :to="dealLink.to" :class="linkClass" data-testid="ugc-dispute-deal-link">{{ dealLink.label }}</RouterLink>
        </template>
      </p>
    </header>

    <div class="mt-3 grid gap-3.5 xl:grid-cols-[minmax(0,1fr)_300px] xl:grid-rows-[auto_1fr] xl:gap-x-4 xl:gap-y-0">
      <section class="@container rounded-xl border border-line bg-white p-4 sm:p-5 xl:rounded-b-none xl:border-b-0">
        <div class="grid gap-5 @md:grid-cols-2">
          <div>
            <h3 class="mb-2 text-dash font-semibold text-ink">{{ isPrestation ? 'Prestation' : 'Produit envoyé' }}</h3>
            <p v-if="isPrestation && dispute.deal?.product_name" class="mb-2 break-words text-dash text-ink-2">{{ dispute.deal.product_name }}</p>
            <ProductPhotoGallery v-if="dispute.product_photos.length > 0" :photos="dispute.product_photos" :photo-label="isPrestation ? 'Prestation' : 'Produit envoyé'" large />
            <p v-else class="text-dash text-ink-2">Aucune photo</p>
            <!-- Preuve de prix (#315) jointe à la création du deal -->
            <PriceProofList v-if="dispute.price_proofs?.length" class="mt-3" :proofs="dispute.price_proofs" />
          </div>
          <div v-if="showsReception">
            <h3 class="mb-2 text-dash font-semibold text-ink">{{ isPrestation ? 'Photos du passage' : 'Photos de réception' }}</h3>
            <ProductPhotoGallery
              v-if="dispute.reception_photos.length > 0"
              :photos="dispute.reception_photos"
              :photo-label="isPrestation ? 'Photo du passage' : 'Photo de réception'"
              large
            />
            <p v-else class="text-dash text-ink-2">Aucune photo</p>
          </div>
          <!-- Produit abîmé ou différent (#314) : la photo de la Face, à comparer aux deux autres. -->
          <div v-if="dispute.damage_photos?.length" class="min-w-0" data-testid="ugc-dispute-damage-photos">
            <h3 class="mb-2 text-dash font-semibold text-ink">Photos du problème</h3>
            <ProductPhotoGallery :photos="dispute.damage_photos" photo-label="Photo du problème" large />
          </div>
          <!-- Sans photos de réception, le message prend leur colonne. -->
          <div class="min-w-0 self-start rounded-lg bg-gray-50 p-3.5 text-dash" :class="showsReception && '@md:col-span-2'">
            <h3 class="text-xs font-medium text-ink-2">Motif et message {{ author }}</h3>
            <p class="mt-1.5 font-semibold text-ink">{{ dispute.reason_label }}</p>
            <p v-if="dispute.message" class="mt-1 whitespace-pre-line break-words text-ink-2">{{ dispute.message }}</p>
            <p v-else-if="dispute.message_erased" class="mt-1 text-ink-2">Message effacé&nbsp;: son auteur a supprimé son compte.</p>
          </div>
          <!-- Vidéos du deal, retirées au Producteur comprises : l'admin garde la preuve (#313). -->
          <div v-if="dispute.videos?.length" class="min-w-0 @md:col-span-2" data-testid="ugc-dispute-videos">
            <h3 class="mb-2 text-dash font-semibold text-ink">Vidéos du deal</h3>
            <ul class="grid gap-3 @md:grid-cols-2">
              <li v-for="video in dispute.videos" :key="video.id" class="min-w-0" data-testid="ugc-dispute-video">
                <video
                  :src="video.video_url"
                  :poster="video.thumbnail_url ?? undefined"
                  controls
                  preload="none"
                  class="aspect-video w-full rounded-lg bg-black object-contain"
                  :aria-label="`Vidéo ${video.kind_label}`"
                />
                <p class="mt-1.5 text-dash font-medium text-ink">{{ video.kind_label }} · {{ video.validation_status_label }}</p>
                <p v-if="video.withdrawn_at" class="text-xs text-ink-2">Retirée au Producteur le {{ formatBusinessDateTime(video.withdrawn_at) }}</p>
              </li>
            </ul>
          </div>
        </div>
      </section>

      <AdminUgcDisputeDecisionPanel
        :dispute="dispute"
        class="xl:col-start-2 xl:row-span-2 xl:row-start-1 xl:self-start"
        @choose="$emit('choose', $event)"
      />

      <section class="@container rounded-xl border border-line bg-white p-4 sm:p-5 xl:self-start xl:rounded-t-none" aria-label="Informations du deal">
        <dl
          v-for="(facts, group) in [dealFacts, shipmentFacts]"
          :key="group"
          class="grid gap-2 text-dash @md:grid-cols-3 @md:gap-x-5 @md:gap-y-4"
          :class="group === 1 && facts.length > 0 ? 'mt-3 border-t border-line pt-3 @md:mt-4 @md:border-t-0 @md:pt-0' : ''"
        >
          <div v-for="fact in facts" :key="fact.label" class="flex min-w-0 justify-between gap-4 @md:block">
            <dt class="flex-none text-ink-2 @max-md:max-w-[60%] @md:text-xs">{{ fact.label }}</dt>
            <dd class="min-w-0 break-words text-right font-medium text-ink @md:mt-0.5 @md:text-left">
              <RouterLink v-if="fact.to" :to="fact.to" :class="linkClass" data-testid="ugc-dispute-fact-link">{{ fact.value }}</RouterLink>
              <template v-else>{{ fact.value }}</template>
            </dd>
          </div>
        </dl>
      </section>
    </div>
  </article>
</template>
