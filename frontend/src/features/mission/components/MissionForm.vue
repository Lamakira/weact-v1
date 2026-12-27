<script setup lang="ts">
import { formatMoney } from '@/utils/money'
import { contrepartieLines } from '@/features/imageContract/utils/contrepartie'
import { ref, computed, watch, nextTick } from 'vue'
import { useForm, useField } from 'vee-validate'
import { toTypedSchema } from '@vee-validate/zod'
import { createMissionSchema } from '../schemas/mission'
import { useMissionCreate } from '../composables/useMissionCreate'
import {
  MISSION_DURATION_PRESETS,
  formatCustomDuration,
  parseDurationToPreset,
} from '../constants/missionDuration'
import { BENIN_CITY_OPTIONS } from '@/shared/constants/beninCities'
import {
  MissionType,
  MissionGender,
  MissionTypeLabel,
  getMissionTypeOptions,
  getMissionGenderOptions,
  type Mission,
  type CreateMissionData,
} from '../types'
import { Button } from '@/components/ui/button'
import { FloatingField, FloatingTextarea, FloatingSelect } from '@/components/ui/form'
import UgcDotationFields from './UgcDotationFields.vue'
import UgcCreationBlockedNotice from '@/components/ugc/UgcCreationBlockedNotice.vue'
import { ugcReliabilityApi, UGC_CREATION_BLOCKED } from '@/features/producer/services/ugcReliabilityApi'
import ImageTermsFields from '@/features/imageContract/components/ImageTermsFields.vue'
import ImageContractCodeNotice from '@/features/imageContract/components/ImageContractCodeNotice.vue'
import ImageContractSignDialog from '@/features/imageContract/components/ImageContractSignDialog.vue'
import { useImageContractsEnabled } from '@/features/imageContract/composables/useImageContractsEnabled'
import {
  FINALITE_MAX_LENGTH,
  FINALITE_PRESTATION,
  defaultFinalite,
  supportLabel,
  territoireLabel,
} from '@/features/imageContract/constants'
import type {
  ImageDuree,
  ImageSignature,
  ImageSupport,
  ImageTerritoire,
  SignatureSubmitOutcome,
} from '@/features/imageContract/types'
import { signatureFieldError } from '@/features/imageContract/utils/signatureErrors'
import { useAuthStore } from '@/stores/auth'
import {
  CommissionBreakdown,
  PrestationLocationChoice,
  PrestationPeriodFields,
  computeUgcCommission,
  type UgcCompensationType,
} from '@/components/ugc'
import { latestPrestationDeadline, PRESTATION_APPLICATION_MARGIN_DAYS } from '@/components/ugc/prestationPeriod'
import type { PrestationLocation, UgcNature } from '@/features/booking/types'
import {
  Film,
  Users,
  MapPin,
  Clock,
  Wallet,
  Calendar,
  UserCircle,
  AlertCircle,
  Info,
  Loader2,
  Send,
  Save,
  ShieldAlert,
  Mail,
  Type,
  AlignLeft,
} from 'lucide-vue-next'
import { authApi } from '@/features/auth/services/authApi'
import { useToast } from '@/composables/useToast'
import { addDaysIso, businessTodayIso, tomorrowIso } from '@/lib/dates'
import { focusFirstError } from '@/lib/formErrors'

const props = withDefaults(defineProps<{
  mode?: 'create' | 'edit'
  initialValues?: Partial<CreateMissionData>
  isSubmitting?: boolean
}>(), {
  mode: 'create',
  isSubmitting: false
})

const emit = defineEmits<{
  success: [mission: Mission]
  cancel: []
  submit: [data: CreateMissionData]
}>()

const { createMission, isSubmitting: isCreating, error, errorCode, clearError } = useMissionCreate()
const isProcessing = computed(() => props.isSubmitting || isCreating.value)
const toast = useToast()
const authStore = useAuthStore()
const imageContractsEnabled = useImageContractsEnabled()

// Autorisation d'image : seulement à la création (l'édition ne touche jamais aux conditions signées).
const showImageTerms = computed(() => props.mode === 'create' && imageContractsEnabled.value)

// Le compte vient de localStorage : sans relecture, une session ouverte avant l'activation
// publierait une mission sans conditions d'image, refusée par le serveur.
if (props.mode === 'create') void authStore.refreshUser?.()

// Email verification state
const isResendingVerification = ref(false)
const isEmailNotVerified = computed(() => errorCode.value === 'EMAIL_NOT_VERIFIED')

/**
 * Resend verification email
 */
async function handleResendVerification(): Promise<void> {
  isResendingVerification.value = true
  try {
    const result = await authApi.resendVerificationEmail()
    if (result.sent) {
      toast.success('Un email de vérification a été envoyé.')
    } else if (result.verified) {
      toast.success('Votre email est déjà vérifié. Vous pouvez réessayer.')
    }
  } catch (err) {
    if ((err as { response?: { status?: number } })?.response?.status === 429) {
      toast.warning('Veuillez patienter avant de renvoyer un email.')
    } else {
      toast.error("Impossible d'envoyer l'email. Veuillez réessayer.")
    }
  } finally {
    isResendingVerification.value = false
  }
}

const missionTypeOptions =
  props.mode === 'create'
    ? [...getMissionTypeOptions(), { value: 'ugc', label: 'UGC' }]
    : getMissionTypeOptions()
const genderOptions = getMissionGenderOptions()

// Duration preset state
const initialDuree = props.initialValues?.duree
  ? parseDurationToPreset(props.initialValues.duree)
  : { preset: MISSION_DURATION_PRESETS[0]!.value }
const selectedDureePreset = ref<string>(initialDuree.preset)
const customDureeJours = ref<number>(initialDuree.customDays ?? 6)
const customDureeError = ref<string>('')
const isLegacyDuree = ref(initialDuree.isLegacy === true)

// Édition : la clôture initiale reste valable même passée (on peut déplacer le tournage après la clôture).
const initialDeadline = props.mode === 'edit' ? (props.initialValues?.date_limite_candidature ?? null) : null
const { handleSubmit, setFieldError } = useForm({
  validationSchema: toTypedSchema(createMissionSchema({ unchangedDeadline: initialDeadline })),
  initialValues: {
    titre: props.initialValues?.titre ?? '',
    description: props.initialValues?.description ?? '',
    date_tournage: props.initialValues?.date_tournage ?? '',
    profil_recherche: props.initialValues?.profil_recherche ?? '',
    budget: props.initialValues?.budget ?? undefined,
    date_limite_candidature: props.initialValues?.date_limite_candidature ?? '',
    nombre_faces_voulu: props.initialValues?.nombre_faces_voulu ?? 1,
    type_mission: props.initialValues?.type_mission ?? MissionType.PUBLICITE,
    type_mission_autre: props.initialValues?.type_mission_autre ?? '',
    genre_voulu: props.initialValues?.genre_voulu ?? MissionGender.TOUS,
    lieu: props.initialValues?.lieu ?? '',
    duree: props.initialValues?.duree ?? MISSION_DURATION_PRESETS[0]!.value,
    type_compensation: props.initialValues?.type_compensation ?? 'product',
    nom_produit: props.initialValues?.nom_produit ?? '',
    valeur_produit: props.initialValues?.valeur_produit ?? undefined,
    nombre_videos: props.initialValues?.nombre_videos ?? undefined,
    montant_remuneration: props.initialValues?.montant_remuneration ?? undefined,
    ugc_nature: props.initialValues?.ugc_nature ?? 'product',
    prestation_description: props.initialValues?.prestation_description ?? '',
    prestation_location: props.initialValues?.prestation_location ?? '',
    prestation_address: props.initialValues?.prestation_address ?? '',
    validity_starts_on: props.initialValues?.validity_starts_on ?? '',
    validity_ends_on: props.initialValues?.validity_ends_on ?? '',
  },
})

const { value: titre, errorMessage: titreError } = useField<string>('titre')
const { value: type_mission, errorMessage: typeMissionError } = useField<string>('type_mission')
const { value: type_mission_autre, errorMessage: typeMissionAutreError } = useField<string>('type_mission_autre')
const { value: description, errorMessage: descriptionError } = useField<string>('description')
const { value: profil_recherche, errorMessage: profilRechercheError } =
  useField<string>('profil_recherche')
const { value: budget, errorMessage: budgetError } = useField<number>('budget')
const { value: lieu, errorMessage: lieuError } = useField<string>('lieu')
const { value: duree, errorMessage: dureeError } = useField<string>('duree')
const { value: genre_voulu, errorMessage: genreVouluError } = useField<string>('genre_voulu')
const { value: nombre_faces_voulu, errorMessage: nombreFacesError } =
  useField<number>('nombre_faces_voulu')
const { value: date_limite_candidature, errorMessage: dateLimiteError } =
  useField<string>('date_limite_candidature')
const { value: date_tournage, errorMessage: dateTournageError } = useField<string>('date_tournage')

// Bornes alignées sur les règles backend : clôture après aujourd’hui (Bénin), tournage `after:date_limite_candidature`.
// Édition : la valeur initiale (même passée) reste sélectionnable ; une autre valeur garde cette règle.
const dateLimiteMin = (() => {
  const tomorrow = tomorrowIso()
  const initial = initialDeadline ? initialDeadline.slice(0, 10) : null
  return initial !== null && initial < tomorrow ? initial : tomorrow
})()
const dateLimiteMax = computed(() => {
  if (isPrestation.value) {
    // Aucune date possible : pas de borne, c'est la fin de la période qui se corrige.
    const latest = latestPrestationDeadline(validity_ends_on.value)
    return latest !== null && latest >= dateLimiteMin ? latest : undefined
  }
  return date_tournage.value && !isUgc.value ? addDaysIso(date_tournage.value, -1) : undefined
})
const dateTournageMin = computed(() => {
  const afterDeadline = addDaysIso(date_limite_candidature.value || dateLimiteMin, 1)
  // Édition avec clôture passée conservée : le tournage ne peut pas être aujourd'hui ni passé.
  return props.mode === 'edit' ? [afterDeadline, tomorrowIso()].sort().pop()! : afterDeadline
})

// UGC dotation fields (rendus uniquement quand type_mission === 'ugc')
const { value: type_compensation, errorMessage: typeCompensationError } =
  useField<UgcCompensationType>('type_compensation')
const { value: nom_produit, errorMessage: nomProduitError } = useField<string>('nom_produit')
const { value: valeur_produit, errorMessage: valeurProduitError } =
  useField<number | string | undefined>('valeur_produit')
const { value: nombre_videos, errorMessage: nombreVideosError } =
  useField<number | string | undefined>('nombre_videos')
const { value: montant_remuneration, errorMessage: montantRemunerationError } =
  useField<number | string | undefined>('montant_remuneration')

// Prestation (#333) : nature et description dans « Détails UGC », lieu et période dans « Lieu et dates ».
const { value: ugc_nature } = useField<UgcNature>('ugc_nature')
const { value: prestation_description, errorMessage: prestationDescriptionError } = useField<string>('prestation_description')
const { value: prestation_location, errorMessage: prestationLocationError } = useField<PrestationLocation | ''>('prestation_location')
const { value: prestation_address, errorMessage: prestationAddressError } = useField<string>('prestation_address')
const { value: validity_starts_on, errorMessage: validityStartsOnError } = useField<string>('validity_starts_on')
const { value: validity_ends_on, errorMessage: validityEndsOnError } = useField<string>('validity_ends_on')
const validityMin = businessTodayIso()

// Photos produit (0-2, facultatives, création seulement — spec photos produit).
// Hors vee-validate : fichiers locaux avec préviews, envoyés en FormData.
const productPhotos = ref<File[]>([])
const productPhotosError = ref<string>('')
const PHOTOS_REQUIRED_MESSAGE = 'Au moins une photo du produit est requise.'
watch(productPhotos, (photos) => {
  if (photos.length > 0) productPhotosError.value = ''
})
// Preuve de prix (#315) : fichiers et liens facultatifs, envoyés à la création.
const priceProofFiles = ref<File[]>([])
const priceProofLinks = ref<string[]>([])
const priceProofError = ref<string>('')
// Une erreur du serveur s'efface dès que le Producteur corrige ses preuves.
watch([priceProofFiles, priceProofLinks], () => {
  priceProofError.value = ''
})

const isUgc = computed(() => type_mission.value === 'ugc')
const isPrestation = computed(() => isUgc.value && ugc_nature.value === 'prestation')
const isAtHome = computed(() => prestation_location.value === 'at_face_home')

// « Cotonou, Haie Vive » n'est pas une ville de la liste d'une mission standard : elle partirait sans être vue.
watch(isUgc, (ugc) => {
  if (!ugc && !BENIN_CITY_OPTIONS.some((option) => option.value === lieu.value)) lieu.value = ''
})

// Sanctions de fiabilité (#318) : un Producteur bloqué voit pourquoi dès qu'il choisit l'UGC. Le
// serveur reste le juge (refus `UGC_CREATION_BLOCKED`, clé `ugc`), lu aussi après un envoi.
const ugcRefusal = ref<string | null>(null)
const ugcRefusalNotice = ref<InstanceType<typeof UgcCreationBlockedNotice> | null>(null)

function focusUgcRefusal(): void {
  void nextTick(() => ugcRefusalNotice.value?.focus())
}
let ugcStandingRead = false

watch(
  isUgc,
  async (ugc) => {
    if (!ugc || props.mode !== 'create' || ugcStandingRead) return
    ugcStandingRead = true
    try {
      const standing = await ugcReliabilityApi.getStanding()
      ugcRefusal.value = standing.can_create ? null : standing.refusal
    } catch {
      ugcStandingRead = false
    }
  },
  { immediate: true },
)

// Conditions d'image (flag serveur) : saisies ici, signature dans la fenêtre dédiée.
const initialImageTerms = props.initialValues?.image_terms
const imageFinalite = ref(initialImageTerms?.finalite ?? '')
const imageFinaliteTouched = ref(initialImageTerms !== undefined)
const imageSupports = ref<ImageSupport[]>(initialImageTerms ? [...initialImageTerms.supports] : [])
const imageTerritoire = ref<ImageTerritoire>(initialImageTerms?.territoire ?? 'benin')
const imageDuree = ref<ImageDuree>(initialImageTerms?.duree_annees ?? 1)
const imageTermsError = ref<string | null>(null)
const showSignDialog = ref(false)
const pendingData = ref<CreateMissionData | null>(null)

const STALE_FORM_MESSAGE = "Une nouvelle étape est nécessaire : renseignez l'utilisation de l'image."
const IMAGE_TERMS_INTRO = 'Ces choix s\'appliquent à toutes les Faces que vous retiendrez.'

// Finalité proposée d'après le type de mission, sinon d'après le titre, tant que le Producteur n'y a pas touché.
const suggestedFinalite = computed(() => {
  if (isPrestation.value) return FINALITE_PRESTATION
  const label = isUgc.value ? 'UGC' : (MissionTypeLabel[type_mission.value as keyof typeof MissionTypeLabel] ?? '')
  return (defaultFinalite(label) || (titre.value ?? '').trim()).slice(0, FINALITE_MAX_LENGTH)
})
watch(
  suggestedFinalite,
  (value) => {
    if (!imageFinaliteTouched.value) imageFinalite.value = value
  },
  { immediate: true },
)

function updateImageFinalite(value: string): void {
  imageFinaliteTouched.value = true
  imageFinalite.value = value
}

const signerDefaultName = computed(() => {
  const userable = authStore.user?.userable as
    | { first_name?: string | null; last_name?: string | null; display_name?: string }
    | null
    | undefined
  const personal = `${userable?.first_name ?? ''} ${userable?.last_name ?? ''}`.trim()
  return personal || userable?.display_name || ''
})
// Photos produit obligatoires (1-2) pour l'UGC à la CRÉATION uniquement — calque la garde
// confirm-disabled de la modale de réception Face. Masquées/non requises en édition (v1).
const ugcPhotosMissing = computed(
  () => isUgc.value && !isPrestation.value && props.mode === 'create' && productPhotos.value.length === 0,
)
const ugcCommission = computed(() => computeUgcCommission(Number(valeur_produit.value) || 0))
const submitLabel = computed(() => {
  if (props.mode === 'edit') return 'Enregistrer les modifications'
  if (showImageTerms.value) return 'Lire, signer et publier'
  if (!isUgc.value) return 'Publier la mission'
  // UGC hybride : publié DIRECTEMENT, sans paiement (commission WeAct sur le cash, prélevée
  // par-Face à l'acceptation) — pas de « Payer la commission » au publish (D-8.4.c).
  if (type_compensation.value === 'hybrid') return 'Publier la mission'
  // UGC produit-seul : gate commission produit (pending_payment) → réglée au publish.
  return `Payer la commission · ${formatMoney(ugcCommission.value)}`
})

// Sync duration preset / custom days → duree field
const CUSTOM_DAYS_MESSAGE = 'Entrez un nombre de jours entier supérieur à 5'
const isCustomDureeValid = (): boolean => {
  const days = Number(customDureeJours.value)
  return Number.isInteger(days) && days > 5
}
watch([selectedDureePreset, customDureeJours], () => {
  // Ancienne durée en texte libre : gardée telle quelle tant que personne n'y touche.
  isLegacyDuree.value = false
  if (selectedDureePreset.value === 'custom') {
    if (!isCustomDureeValid()) {
      customDureeError.value = CUSTOM_DAYS_MESSAGE
      return
    }
    customDureeError.value = ''
    duree.value = formatCustomDuration(Number(customDureeJours.value))
  } else {
    customDureeError.value = ''
    duree.value = selectedDureePreset.value
  }
})

const apiError = computed(() => (errorCode.value === UGC_CREATION_BLOCKED ? null : error.value))

const pricingHint = computed(() => {
  const b = Number(budget.value) || 0
  const n = Number(nombre_faces_voulu.value) || 0
  if (b <= 0 || n <= 0) return null
  const sousTotal = b * n
  const commission = Math.round(sousTotal * 0.10)
  const total = sousTotal + commission
  return { total, n }
})

const formRef = ref<HTMLFormElement | null>(null)

/** Le fieldset est désactivé tant que la page envoie : le focus attend sa réactivation. */
function showFirstError(): void {
  if (!props.isSubmitting) {
    void focusFirstError(formRef.value)
    return
  }
  const stop = watch(
    () => props.isSubmitting,
    (busy) => {
      if (busy) return
      stop()
      void focusFirstError(formRef.value)
    },
  )
}

const onSubmit = handleSubmit(async (values) => {
  const prestation = values.type_mission === 'ugc' && values.ugc_nature === 'prestation'

  // Sanctions de fiabilité (#318) : le refus est déjà affiché, l'envoi y ramène sans appeler le serveur.
  if (values.type_mission === 'ugc' && props.mode === 'create' && ugcRefusal.value) {
    focusUgcRefusal()
    return
  }

  // Nombre de jours refusé : `duree` garde l'ancienne valeur, la mission partirait avec elle.
  if (values.type_mission !== 'ugc' && selectedDureePreset.value === 'custom' && !isLegacyDuree.value && !isCustomDureeValid()) {
    customDureeError.value = CUSTOM_DAYS_MESSAGE
    showFirstError()
    return
  }

  // Garde photos produit UGC à la création : au moins une photo requise (miroir du
  // backend `product_photos.required`).
  if (values.type_mission === 'ugc' && !prestation && props.mode === 'create' && productPhotos.value.length === 0) {
    productPhotosError.value = PHOTOS_REQUIRED_MESSAGE
    showFirstError()
    return
  }

  // Base payload WITHOUT budget ni champs de tournage (ajoutés conditionnellement ci-dessous —
  // budget dérivé serveur + date/lieu/durée masqués pour l'UGC, D-1.4.d / D-8.1.e)
  const data: CreateMissionData = {
    titre: values.titre,
    description: values.description,
    profil_recherche: values.profil_recherche,
    date_limite_candidature: values.date_limite_candidature,
    nombre_faces_voulu: values.nombre_faces_voulu,
    type_mission: values.type_mission as CreateMissionData['type_mission'],
    type_mission_autre: values.type_mission_autre || undefined,
    genre_voulu: values.genre_voulu as CreateMissionData['genre_voulu'],
  }

  if (values.type_mission === 'ugc') {
    data.type_compensation = values.type_compensation as 'product' | 'hybrid'
    data.nom_produit = values.nom_produit?.trim()
    data.valeur_produit = Number(values.valeur_produit)
    if (values.type_compensation === 'hybrid') {
      data.nombre_videos = Number(values.nombre_videos)
      data.montant_remuneration = Number(values.montant_remuneration)
    }
    if (prestation) {
      data.ugc_nature = 'prestation'
      data.prestation_description = values.prestation_description?.trim()
      data.prestation_location = values.prestation_location as PrestationLocation
      data.lieu = values.lieu.trim()
      if (values.prestation_location === 'on_site') data.prestation_address = values.prestation_address?.trim()
      data.validity_starts_on = values.validity_starts_on
      data.validity_ends_on = values.validity_ends_on
    }
    // Upload uniquement à la création (v1) — jamais joint au payload d'édition.
    if (props.mode === 'create' && !prestation && productPhotos.value.length > 0) {
      data.product_photos = productPhotos.value
    }
    if (props.mode === 'create' && priceProofFiles.value.length > 0) data.price_proof_files = priceProofFiles.value
    if (props.mode === 'create' && priceProofLinks.value.length > 0) data.price_proof_links = priceProofLinks.value
  } else {
    data.budget = values.budget as number // Validated by schema before submit
    data.date_tournage = values.date_tournage
    data.lieu = values.lieu
    data.duree = values.duree
  }

  // In edit mode, emit the data to parent for handling
  if (props.mode === 'edit') {
    emit('submit', data)
    return
  }

  // Autorisation d'image : la mission part depuis la fenêtre de signature.
  if (showImageTerms.value) {
    if (!validateImageTerms()) {
      showFirstError()
      return
    }
    pendingData.value = data
    showSignDialog.value = true
    return
  }

  // In create mode, handle the API call directly
  const result = await createMission(data)

  if (result.success && result.data) {
    emit('success', result.data)
  } else {
    if (result.errors) {
      // Seuls image_terms / signature eux-mêmes réclamés (absents) trahissent un formulaire périmé ;
      // `signature.name` etc. sont de vraies erreurs de saisie traitées dans la fenêtre de signature.
      const staleForm = Object.keys(result.errors).some(
        (key) => key.startsWith('image_terms') || key === 'signature',
      )
      if (staleForm) {
        // Formulaire resté ouvert à l'activation : relire le compte fait apparaître la section.
        await authStore.refreshUser?.()
        imageTermsError.value = STALE_FORM_MESSAGE
        toast.error(STALE_FORM_MESSAGE)
        showFirstError()
        return
      }
      applyServerErrors(result.errors)
    }
    // Le refus de fiabilité (clé `ugc`) a déjà son focus.
    if (!result.errors?.ugc?.length) showFirstError()
  }
}, () => {
  if (ugcPhotosMissing.value) productPhotosError.value = PHOTOS_REQUIRED_MESSAGE
  showFirstError()
})

const validFields = [
  'titre',
  'description',
  'date_tournage',
  'profil_recherche',
  'budget',
  'date_limite_candidature',
  'nombre_faces_voulu',
  'type_mission',
  'type_mission_autre',
  'genre_voulu',
  'lieu',
  'duree',
  'type_compensation',
  'nom_produit',
  'valeur_produit',
  'nombre_videos',
  'montant_remuneration',
  'ugc_nature',
  'prestation_description',
  'prestation_location',
  'prestation_address',
  'validity_starts_on',
  'validity_ends_on',
] as const
type ValidField = (typeof validFields)[number]

function applyServerErrors(errors: Record<string, string[]>): void {
  Object.entries(errors).forEach(([field, messages]) => {
    if (messages && messages.length > 0 && field === 'ugc') {
      ugcRefusal.value = messages[0] ?? null
      focusUgcRefusal()
    }
    if (messages && messages.length > 0 && validFields.includes(field as ValidField)) {
      setFieldError(field as ValidField, messages[0])
    }
    // Erreurs photos produit (clés `product_photos` ou `product_photos.N`) —
    // hors vee-validate, affichées sous l'uploader.
    if (messages && messages.length > 0 && field.startsWith('product_photos')) {
      productPhotosError.value = messages[0] ?? ''
    }
    // Preuve de prix : `price_proof_files.N`, `price_proof_links.N` ou `price_proofs` (plafond commun).
    if (messages && messages.length > 0 && field.startsWith('price_proof')) {
      priceProofError.value = messages[0] ?? ''
    }
    if (messages && messages.length > 0 && field.startsWith('image_terms')) {
      imageTermsError.value = messages[0] ?? null
    }
  })
}

function validateImageTerms(): boolean {
  if (imageFinalite.value.trim() === '') {
    imageTermsError.value = "Indiquez la finalité de l'utilisation de l'image."
    return false
  }
  if (imageSupports.value.length === 0) {
    imageTermsError.value = 'Choisissez au moins un support.'
    return false
  }
  imageTermsError.value = null
  return true
}

// Contrepartie : cachet brut par Face avant commission, ou produit (+ cachet par Face en hybride). Pas de net côté Producteur.
const signCompensation = computed(() => {
  if (isUgc.value) {
    return contrepartieLines(
      {
        kind: type_compensation.value === 'hybrid' ? 'ugc_hybrid' : 'ugc_product',
        nom_produit: nom_produit.value,
        valeur_produit: Number(valeur_produit.value) || 0,
        cachet: type_compensation.value === 'hybrid' ? Number(montant_remuneration.value) || 0 : null,
        prestation: isPrestation.value,
      },
      { parFace: true },
    )
  }
  return contrepartieLines({ kind: 'cash', cachet: Number(budget.value) || 0 }, { parFace: true })
})

const signSummary = computed(() => ({
  projet: (titre.value ?? '').trim(),
  finalite: imageFinalite.value.trim(),
  supports: imageSupports.value.map(supportLabel),
  territoire: territoireLabel(imageTerritoire.value),
  dureeAnnees: imageDuree.value,
  contrepartie: signCompensation.value,
}))

async function submitSigned(signature: ImageSignature): Promise<SignatureSubmitOutcome> {
  if (!pendingData.value) {
    return { ok: false, message: 'La mission est introuvable. Fermez la fenêtre et recommencez.' }
  }

  const result = await createMission({
    ...pendingData.value,
    image_terms: {
      finalite: imageFinalite.value.trim(),
      supports: imageSupports.value,
      territoire: imageTerritoire.value,
      duree_annees: imageDuree.value,
    },
    signature,
  })

  if (result.success && result.data) {
    showSignDialog.value = false
    pendingData.value = null
    emit('success', result.data)
    return { ok: true }
  }

  // Erreur sur la signature (ex. nom refusé) : la fenêtre reste ouverte, le code reste valide côté serveur.
  const signatureError = signatureFieldError(result.errors)
  if (signatureError) return { ok: false, code: signatureError.code, message: signatureError.message }

  const isSignatureError = (result.errorCode ?? '').startsWith('SIGNATURE_CODE')
  if (!isSignatureError && result.errors && Object.keys(result.errors).length > 0) {
    // Erreur sur un champ de la mission : retour au formulaire pour la corriger.
    showSignDialog.value = false
    applyServerErrors(result.errors)
    if (!result.errors.ugc?.length) showFirstError()
  }
  return { ok: false, code: result.errorCode, message: result.message }
}

function closeSignDialog(): void {
  showSignDialog.value = false
  // L'erreur de code déjà affichée dans la fenêtre ne doit pas rester en bandeau sur le formulaire.
  clearError()
}

const sectionClasses = 'bg-white rounded-2xl border border-gray-100 p-6 mb-6'
</script>

<template>
  <form ref="formRef" novalidate @submit.prevent="onSubmit" class="pb-24" data-testid="mission-form">
    <fieldset :disabled="isSubmitting" class="contents">

    <!-- Email Not Verified Error -->
    <div
      v-if="isEmailNotVerified"
      role="alert"
      class="mb-6 rounded-lg border border-amber-200 bg-amber-50 p-4"
      data-testid="email-not-verified-alert"
    >
      <div class="flex items-start gap-3">
        <div class="flex-shrink-0 w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center">
          <ShieldAlert class="h-5 w-5 text-amber-600" />
        </div>
        <div class="flex-1">
          <h4 class="text-sm font-semibold text-amber-800">Email non vérifié</h4>
          <p class="mt-1 text-sm text-amber-700">
            Vous devez vérifier votre adresse email avant de pouvoir publier une mission.
          </p>
          <button
            type="button"
            class="mt-3 inline-flex items-center gap-2 px-3 py-1.5 text-sm font-medium rounded-lg bg-amber-600 text-white hover:bg-amber-700 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
            :disabled="isResendingVerification"
            @click="handleResendVerification"
            data-testid="resend-verification-button"
          >
            <Mail v-if="!isResendingVerification" class="h-4 w-4" />
            <Loader2 v-else class="h-4 w-4 animate-spin" />
            {{ isResendingVerification ? 'Envoi en cours...' : "Renvoyer l'email de vérification" }}
          </button>
        </div>
      </div>
    </div>

    <!-- Generic API Errors -->
    <div
      v-else-if="apiError"
      class="mb-6 p-4 bg-red-50 border border-red-100 rounded-lg flex items-start gap-3 text-red-700"
      role="alert"
      data-testid="api-error"
    >
      <AlertCircle class="w-5 h-5 mt-0.5 shrink-0" />
      <p class="text-sm font-medium">{{ apiError }}</p>
    </div>

    <!-- Section 1: Informations Générales -->
    <div :class="sectionClasses">
      <div
        class="flex items-center gap-2 mb-6 text-weact font-semibold uppercase tracking-wider text-xs"
      >
        <div class="w-8 h-8 rounded-lg bg-weact/10 flex items-center justify-center">
          <Film class="w-4 h-4" />
        </div>
        Informations Générales
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
        <!-- Titre -->
        <div class="md:col-span-2">
          <FloatingField
            id="titre"
            v-model="titre"
            label="Titre de la mission"
            :icon="Type"
            :error="titreError"
            required
            data-testid="titre-input"
          />
        </div>

        <!-- Type de mission -->
        <FloatingSelect
          id="type_mission"
          v-model="type_mission"
          label="Type de mission"
          :icon="Film"
          :error="typeMissionError"
          :options="missionTypeOptions"
          required
          data-testid="type-mission-select"
        />

        <!-- Précision type de mission (conditionnel) -->
        <FloatingField
          v-if="type_mission === MissionType.AUTRE"
          id="type_mission_autre"
          v-model="type_mission_autre"
          label="Précisez le type de mission"
          :icon="Type"
          :error="typeMissionAutreError"
          required
          data-testid="type-mission-autre-input"
        />

        <!-- Rémunération + Nombre de profils (rémunération masquée pour l'UGC — D-1.4.d) -->
        <FloatingField
          v-if="!isUgc"
          id="budget"
          v-model="budget"
          type="number"
          label="Rémunération par Face (F CFA)"
          :icon="Wallet"
          :error="budgetError"
          required
          min="1"
          data-testid="budget-input"
        />

        <FloatingField
          id="nombre_faces_voulu"
          v-model="nombre_faces_voulu"
          type="number"
          label="Nombre de profils voulus"
          :icon="UserCircle"
          :error="nombreFacesError"
          min="1"
          data-testid="nombre-faces-input"
        />

        <!-- Hint tarifaire réactif (masqué pour l'UGC) -->
        <div
          v-if="pricingHint && !isUgc"
          data-testid="pricing-hint"
          class="md:col-span-2 flex items-start gap-3 rounded-xl border border-primary/20 bg-primary/5 px-4 py-3 text-sm"
        >
          <Wallet class="mt-0.5 h-4 w-4 shrink-0 text-primary" />
          <div class="space-y-0.5 text-muted-foreground">
            <p>Chaque Face sélectionnée recevra <span class="font-semibold text-foreground">{{ formatMoney(Number(budget)) }}</span>.</p>
            <p>
              Total à payer, frais de service inclus :
              <span class="font-semibold text-foreground">{{ formatMoney(pricingHint.total) }}</span>
              <span class="text-xs"> pour {{ pricingHint.n }} profil{{ pricingHint.n > 1 ? 's' : '' }}</span>
            </p>
          </div>
        </div>

        <!-- Description -->
        <div class="md:col-span-2">
          <FloatingTextarea
            id="description"
            v-model="description"
            label="Description détaillée"
            :icon="AlignLeft"
            :error="descriptionError"
            required
            :rows="4"
            data-testid="description-input"
          />
        </div>

        <!-- Bloc Dotation UGC (création + type UGC) -->
        <div v-if="isUgc" class="md:col-span-2 space-y-4">
          <UgcCreationBlockedNotice v-if="ugcRefusal && mode === 'create'" ref="ugcRefusalNotice" :message="ugcRefusal" />
          <UgcDotationFields
            v-model:nature="ugc_nature"
            v-model:prestation-description="prestation_description"
            v-model:compensation-type="type_compensation"
            v-model:nom-produit="nom_produit"
            v-model:valeur-produit="valeur_produit"
            v-model:nombre-videos="nombre_videos"
            v-model:montant-remuneration="montant_remuneration"
            v-model:product-photos="productPhotos"
            v-model:price-proof-files="priceProofFiles"
            v-model:price-proof-links="priceProofLinks"
            :show-product-photos="mode === 'create'"
            :compensation-type-error="typeCompensationError"
            :nom-produit-error="nomProduitError"
            :valeur-produit-error="valeurProduitError"
            :nombre-videos-error="nombreVideosError"
            :montant-remuneration-error="montantRemunerationError"
            :product-photos-error="productPhotosError || undefined"
            :prestation-description-error="prestationDescriptionError"
            :price-proof-error="priceProofError || undefined"
          />
          <CommissionBreakdown
            mode="mission"
            :product-value="Number(valeur_produit) || 0"
            :pay-amount="type_compensation === 'hybrid' ? (Number(montant_remuneration) || 0) : 0"
            :nombre-faces="Number(nombre_faces_voulu) || 1"
            :prestation="isPrestation"
          />
        </div>
      </div>
    </div>

    <!-- Section 2: Casting & Profils -->
    <div :class="sectionClasses">
      <div
        class="flex items-center gap-2 mb-6 text-weact font-semibold uppercase tracking-wider text-xs"
      >
        <div class="w-8 h-8 rounded-lg bg-weact/10 flex items-center justify-center">
          <Users class="w-4 h-4" />
        </div>
        Casting & Profils
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
        <!-- Genre recherché -->
        <FloatingSelect
          id="genre_voulu"
          v-model="genre_voulu"
          label="Genre recherché"
          :icon="Users"
          :error="genreVouluError"
          :options="genderOptions"
          required
          data-testid="genre-voulu-select"
        />

        <!-- Profil recherché -->
        <div class="md:col-span-2">
          <FloatingTextarea
            id="profil_recherche"
            v-model="profil_recherche"
            label="Profil recherché"
            :icon="UserCircle"
            :error="profilRechercheError"
            required
            :rows="3"
            data-testid="profil-recherche-input"
          />
        </div>
      </div>
    </div>

    <!-- Section 3: Dates & Lieu -->
    <div :class="sectionClasses">
      <div
        class="flex items-center gap-2 mb-6 text-weact font-semibold uppercase tracking-wider text-xs"
      >
        <div class="w-8 h-8 rounded-lg bg-weact/10 flex items-center justify-center">
          <MapPin class="w-4 h-4" />
        </div>
        {{ isPrestation ? 'Lieu et dates' : 'Dates & Lieu' }}
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
        <!-- Lieu (masqué pour l'UGC : dotation sans tournage — D-8.1.e) -->
        <FloatingSelect
          v-if="!isUgc"
          id="lieu"
          v-model="lieu"
          label="Lieu du tournage"
          :icon="MapPin"
          :error="lieuError"
          :options="BENIN_CITY_OPTIONS"
          required
          data-testid="lieu-select"
        />

        <!-- Durée (masquée pour l'UGC : dotation sans tournage — D-8.1.e) -->
        <div v-if="!isUgc">
          <FloatingSelect
            id="duree_preset"
            v-model="selectedDureePreset"
            label="Durée du tournage"
            :icon="Clock"
            :error="dureeError"
            :options="MISSION_DURATION_PRESETS"
            required
            data-testid="duree-select"
          />
          <template v-if="selectedDureePreset === 'custom'">
            <FloatingField
              id="duree_custom_jours"
              v-model="customDureeJours"
              type="number"
              label="Nombre de jours"
              :icon="Clock"
              :error="customDureeError"
              required
              min="6"
              class="mt-3"
              data-testid="duree-custom-days"
            />
            <div class="flex items-start gap-2 text-xs text-gray-500 mt-1">
              <Info :size="14" class="shrink-0 mt-0.5 text-blue-400" />
              <span>Au-delà de 5 jours, seuls des jours entiers sont possibles.</span>
            </div>
          </template>
        </div>

        <!-- Date de tournage (masquée pour l'UGC : dotation sans tournage — D-8.1.e) -->
        <FloatingField
          v-if="!isUgc"
          id="date_tournage"
          v-model="date_tournage"
          type="date"
          label="Date de tournage"
          :min="dateTournageMin"
          :icon="Calendar"
          :error="dateTournageError"
          required
          data-testid="date-tournage-input"
        />

        <!-- Prestation (#333) : lieu public, adresse exacte et période, avant la clôture -->
        <div v-if="isPrestation" class="space-y-6 md:col-span-2" data-testid="mission-prestation-place">
          <PrestationLocationChoice v-model="prestation_location" :error="prestationLocationError" />
          <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
            <div>
              <FloatingField
                id="lieu"
                v-model="lieu"
                :label="isAtHome ? 'Ville où vous vous déplacez' : 'Ville et quartier'"
                :icon="MapPin"
                :error="lieuError"
                required
                maxlength="150"
                :aria-describedby="lieuError ? 'lieu-error' : 'lieu-hint'"
              />
              <p v-if="!lieuError" id="lieu-hint" class="mt-1 px-0.5 text-xs text-gray-500">
                Visible par tout le monde sur la mission.<template v-if="isAtHome"> Chaque Face vous donne son adresse dans la conversation.</template>
              </p>
            </div>
            <div v-if="!isAtHome">
              <FloatingField
                id="prestation_address"
                v-model="prestation_address"
                label="Adresse exacte"
                :icon="MapPin"
                :error="prestationAddressError"
                required
                maxlength="255"
                :aria-describedby="prestationAddressError ? 'prestation_address-error' : 'prestation_address-hint'"
              />
              <p v-if="!prestationAddressError" id="prestation_address-hint" class="mt-1 px-0.5 text-xs text-gray-500">
                Visible seulement par les Faces qui ont confirmé leur place.
              </p>
            </div>
          </div>
          <PrestationPeriodFields
            v-model:starts-on="validity_starts_on"
            v-model:ends-on="validity_ends_on"
            :min="validityMin"
            :starts-on-error="validityStartsOnError"
            :ends-on-error="validityEndsOnError"
            mission
          />
        </div>

        <!-- Date limite de candidature -->
        <div>
          <FloatingField
            id="date_limite_candidature"
            v-model="date_limite_candidature"
            type="date"
            label="Clôture des candidatures"
            :min="dateLimiteMin"
            :max="dateLimiteMax"
            :icon="Calendar"
            :error="dateLimiteError"
            required
            :aria-describedby="dateLimiteError ? 'date_limite_candidature-error' : isPrestation ? 'date_limite_candidature-hint' : undefined"
            data-testid="date-limite-input"
          />
          <p
            v-if="isPrestation && !dateLimiteError"
            id="date_limite_candidature-hint"
            class="mt-1 px-0.5 text-xs text-gray-500"
          >
            Au moins {{ PRESTATION_APPLICATION_MARGIN_DAYS }} jours avant la fin de la période, pour que chaque Face ait le temps de venir.
          </p>
        </div>
      </div>
    </div>

    <!-- Section 4: Utilisation de l'image (création, drapeau serveur) -->
    <div
      v-if="showImageTerms"
      class="mb-6 grid grid-cols-1 items-start gap-4 lg:grid-cols-[minmax(0,1fr)_320px]"
      data-testid="mission-image-terms"
    >
      <ImageTermsFields
        :finalite="imageFinalite"
        :supports="imageSupports"
        :territoire="imageTerritoire"
        :duree-annees="imageDuree"
        :error="imageTermsError"
        :intro="IMAGE_TERMS_INTRO"
        @update:finalite="updateImageFinalite"
        @update:supports="imageSupports = $event"
        @update:territoire="imageTerritoire = $event"
        @update:duree-annees="imageDuree = $event"
      />
      <div
        class="flex items-start gap-3 rounded-xl border border-blue-100 bg-blue-50 p-4 text-sm text-blue-900"
        data-testid="mission-image-terms-info"
      >
        <Info :size="18" class="mt-0.5 shrink-0 text-blue-500" aria-hidden="true" />
        <p>
          Les Faces voient ces conditions avant de candidater. Elles s'appliquent à toutes les Faces retenues
          et ne changent plus après la publication.
        </p>
      </div>
    </div>

    </fieldset>

    <!-- Actions -->
    <div class="mt-8 space-y-4">
      <ImageContractCodeNotice v-if="showImageTerms" />
      <div class="flex justify-end gap-3">
        <Button
          type="button"
          variant="outline"
          @click="emit('cancel')"
          :disabled="isProcessing"
          class="min-w-[120px]"
          data-testid="cancel-button"
        >
          Annuler
        </Button>
        <Button
          type="submit"
          :disabled="isProcessing"
          class="min-w-[180px] bg-weact hover:bg-weact/90 text-white shadow-lg shadow-weact/20"
          data-testid="submit-button"
        >
          <template v-if="isProcessing">
            <Loader2 class="w-4 h-4 mr-2 animate-spin" />
            {{ props.mode === 'edit' ? 'Enregistrement...' : 'Publication...' }}
          </template>
          <template v-else>
            <component :is="props.mode === 'edit' ? Save : Send" class="w-4 h-4 mr-2" />
            {{ submitLabel }}
          </template>
        </Button>
      </div>
    </div>

    <!-- Fenêtre de signature (téléportée dans body) -->
    <ImageContractSignDialog
      v-if="showImageTerms"
      flow="mission"
      :is-open="showSignDialog"
      role="producer"
      :summary="signSummary"
      :default-name="signerDefaultName"
      :submit="submitSigned"
      @close="closeSignDialog"
    />
  </form>
</template>

<style scoped>
input,
select,
textarea {
  transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
}

input::-webkit-outer-spin-button,
input::-webkit-inner-spin-button {
  -webkit-appearance: none;
  margin: 0;
}
input[type='number'] {
  -moz-appearance: textfield;
}
</style>
