<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { computed } from 'vue'
import { Check, Receipt } from 'lucide-vue-next'
import {
  computeUgcCommission,
  UGC_COMMISSION_FLOOR,
  UGC_COMMISSION_RATE,
  UGC_PRODUCER_SERVICE_RATE,
  computeUgcHybridProducerTotal,
} from './ugc'

const props = withDefaults(
  defineProps<{
    productValue: number
    payAmount?: number
    onPlatform?: boolean
    /**
     * `'mission'` = récap de PUBLICATION d'une mission UGC (vs `'booking'` par défaut,
     * inchangé). En hybride, la publication est GRATUITE : la commission WeAct porte
     * sur le cash, prélevée par-Face à l'acceptation (cash + frais service, escrow),
     * jamais sur la valeur produit (D-8.4.c, MissionService::createUgcMission).
     */
    mode?: 'booking' | 'mission'
    /** Nombre de Faces recherchées — multiplie le coût cash par-Face (hybride mission). */
    nombreFaces?: number
    /**
     * Commission déjà réglée (booking `commission_paid` / `accepted` / `completed`) :
     * « À payer maintenant » devient « Commission réglée » (produit seul) ou « Réglé »
     * (hybride on-platform). Sans effet en mode mission.
     */
    paid?: boolean
    /**
     * Booking clos sans règlement (refus, expiration, annulation) : « À payer maintenant » devient
     * « Montant prévu » (hybride on-platform) ou « Commission prévue » (produit seul), sans coche.
     * `paid` reste prioritaire ; sans effet en mode mission.
     */
    closed?: boolean
    /**
     * Demande retenue par la vérification de prix (#316), en attente ou refusée : rien ne se paie encore.
     * Sans effet en mode mission.
     */
    afterReview?: boolean
    /** Prestation (booking #319, mission #333) : même calcul, mots de la prestation au lieu du produit. */
    prestation?: boolean
  }>(),
  {
    payAmount: 0,
    onPlatform: false,
    mode: 'booking',
    nombreFaces: 1,
    paid: false,
    closed: false,
    afterReview: false,
    prestation: false,
  },
)

const commission = computed(() => computeUgcCommission(props.productValue))
// Étiquette dérivée de la constante (« 5 % ») : aucun taux codé en dur dans le gabarit.
const commissionRateLabel = `${Math.round(UGC_COMMISSION_RATE * 100)} %`
const showPay = computed(() => !!props.payAmount && props.payAmount > 0)
// Publication d'une mission hybride : gratuit au publish, cash tarifé par-Face à l'acceptation.
const isMissionHybrid = computed(() => props.mode === 'mission' && showPay.value)
// Booking hybride réglé on-platform : WeAct encaisse cash + frais service, séquestre le net Face.
const isOnPlatformHybrid = computed(() => props.onPlatform && showPay.value && !isMissionHybrid.value)
const serviceFee = computed(() => Math.round((props.payAmount || 0) * UGC_PRODUCER_SERVICE_RATE))
// Coût cash par Face = rémunération + frais service (identique au règlement d'un booking cash).
const onPlatformTotal = computed(() => computeUgcHybridProducerTotal(props.payAmount || 0))
const missionFacesCount = computed(() => Math.max(1, Math.trunc(props.nombreFaces || 1)))
const dueLabel = computed(() => (props.afterReview ? 'À payer après vérification' : 'À payer maintenant'))
const missionHybridTotal = computed(() => onPlatformTotal.value * missionFacesCount.value)

</script>

<template>
  <div class="rounded-lg border border-gray-200 bg-white p-4" data-testid="commission-breakdown">
    <div class="mb-3 flex items-center gap-2">
      <Receipt :size="14" class="text-weact" />
      <div class="text-xs font-semibold uppercase tracking-wider text-gray-900">Récapitulatif</div>
    </div>

    <div class="space-y-2">
      <!-- Valeur produit -->
      <div class="flex items-center justify-between text-xs">
        <span class="text-gray-500">{{ prestation ? 'Valeur déclarée de la prestation' : 'Valeur déclarée du produit' }}</span>
        <span class="text-gray-700">{{ formatMoney(productValue) }}</span>
      </div>

      <!-- Rémunération de la Face (hybride uniquement) -->
      <div v-if="showPay" class="flex items-center justify-between text-xs">
        <span class="text-gray-500">Rémunération de la Face</span>
        <span class="text-gray-700">{{ formatMoney(payAmount) }}</span>
      </div>

      <!-- Publication d'une mission HYBRIDE : gratuit au publish, cash tarifé par-Face à
           l'acceptation (cash + frais service, escrow). Commission WeAct sur le cash, jamais
           sur la valeur produit ; le coût total scale avec le nombre de Faces. -->
      <template v-if="isMissionHybrid">
        <div class="flex items-center justify-between text-xs">
          <span class="text-gray-500">Commission WeAct</span>
          <span class="text-gray-700">{{ formatMoney(serviceFee) }}</span>
        </div>

        <div class="mt-2 border-t border-gray-100 pt-2 space-y-2">
          <div class="flex items-center justify-between text-xs">
            <span class="text-gray-500">Coût par Face à l'acceptation</span>
            <span class="font-medium text-gray-700">{{ formatMoney(onPlatformTotal) }}</span>
          </div>
          <template v-if="missionFacesCount > 1">
            <div class="flex items-center justify-between text-xs">
              <span class="text-gray-500">Nombre de Faces</span>
              <span class="text-gray-700">× {{ missionFacesCount }}</span>
            </div>
            <div class="flex items-center justify-between text-xs">
              <span class="font-semibold text-gray-900">Total si toutes les Faces acceptent</span>
              <span class="text-base font-bold text-gray-900">{{ formatMoney(missionHybridTotal) }}</span>
            </div>
          </template>
        </div>

        <div class="mt-2 border-t border-gray-100 pt-2">
          <div class="flex items-center justify-between text-xs">
            <span class="font-semibold text-gray-900">À payer maintenant</span>
            <span class="text-base font-bold text-weact">Gratuit</span>
          </div>
          <p v-if="prestation" class="mt-1 text-xs text-gray-500" data-testid="prestation-refund-note">
            Si une Face renonce ou ne vient pas, les {{ formatMoney(onPlatformTotal) }} payés pour elle vous sont rendus en crédit sur votre portefeuille WeAct.
          </p>
          <p v-else class="mt-1 text-[10px] text-gray-400">
            Publication gratuite. À l'acceptation de chaque Face, vous réglez la rémunération
            + la commission WeAct. La rémunération est séquestrée par WeAct puis versée
            à la Face après validation des vidéos ; le produit reste géré directement par vous.
          </p>
        </div>
      </template>

      <!-- Booking hybride réglé on-platform : frais de service + total + footer escrow honnête -->
      <template v-else-if="isOnPlatformHybrid">
        <div class="flex items-center justify-between text-xs">
          <span class="text-gray-500">Frais de service</span>
          <span class="text-gray-700">{{ formatMoney(serviceFee) }}</span>
        </div>

        <div class="mt-2 border-t border-gray-100 pt-2">
          <div class="flex items-center justify-between text-xs">
            <span v-if="paid" class="flex items-center gap-1.5 font-semibold text-gray-900">
              <Check :size="14" class="text-weact" />
              Réglé
            </span>
            <span v-else-if="closed" class="font-semibold text-gray-900">Montant prévu</span>
            <span v-else class="font-semibold text-gray-900">{{ dueLabel }}</span>
            <span class="text-base font-bold text-gray-900">{{ formatMoney(onPlatformTotal) }}</span>
          </div>
          <p class="mt-1 text-[10px] text-gray-400">
            La rémunération est encaissée et séquestrée par WeAct, puis versée à la Face après
            validation des vidéos. {{ prestation ? 'La prestation reste gérée directement par vous.' : 'Le produit reste géré directement par vous.' }}
          </p>
        </div>
      </template>

      <!-- Produit seul + mission (comportement strictement inchangé) -->
      <template v-else>
        <!-- Commission WeAct -->
        <div class="flex items-center justify-between gap-x-3 text-xs max-[359px]:flex-wrap">
          <span class="flex items-center gap-1.5 font-medium text-weact">
            Commission WeAct
            <!-- Le taux n'est pas affiché dans le récap de PUBLICATION d'une mission ;
                 il reste visible sur les récaps booking (périmètre validé PO 2026-07-03). -->
            <span
              v-if="mode !== 'mission'"
              class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-500"
            >
              {{ commissionRateLabel }} min. {{ formatMoney(UGC_COMMISSION_FLOOR) }}
            </span>
          </span>
          <span class="font-semibold text-weact">{{ formatMoney(commission) }}</span>
        </div>

        <!-- À payer maintenant -->
        <div class="mt-2 border-t border-gray-100 pt-2">
          <div class="flex items-center justify-between text-xs">
            <span v-if="paid && mode !== 'mission'" class="flex items-center gap-1.5 font-semibold text-gray-900">
              <Check :size="14" class="text-weact" />
              Commission réglée
            </span>
            <span v-else-if="closed && mode !== 'mission'" class="font-semibold text-gray-900">Commission prévue</span>
            <span v-else class="font-semibold text-gray-900">{{ dueLabel }}</span>
            <span class="text-base font-bold text-gray-900">{{ formatMoney(commission) }}</span>
          </div>
          <!-- Mission prestation (#333) : quand la commission reste à WeAct, quand elle revient -->
          <p v-if="prestation && mode === 'mission'" class="mt-1 text-xs text-gray-500" data-testid="prestation-refund-note">
            WeAct garde la commission dès qu'une Face est venue. Si aucune Face ne vient, les {{ formatMoney(commission) }} vous sont rendus en crédit sur votre portefeuille WeAct.
          </p>
          <p v-else class="mt-1 text-[10px] text-gray-400">
            {{ prestation ? 'La prestation est gérée directement par vous.' : 'Le produit et la rémunération sont gérés directement par vous.' }} WeAct ne facture que sa commission.
          </p>
        </div>
      </template>
    </div>
  </div>
</template>
