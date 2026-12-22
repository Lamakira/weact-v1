<script setup lang="ts">
import { ref } from 'vue'
import { useForm, useField } from 'vee-validate'
import {
  FACE_NAME_MAX_LENGTH,
  faceRegistrationValidationSchema,
} from '../schemas/faceRegistration'
import { useAuth } from '../composables/useAuth'
import { captureAnalyticsEvent, isFormFieldTarget } from '@/lib/analytics'
import type { FaceRegistrationForm as FormData } from '../types'
import { FloatingField } from '@/components/ui/form'
import { focusFirstError } from '@/lib/formErrors'
import GoogleSignInButton from './GoogleSignInButton.vue'
import { User, Mail, Lock, Calendar } from 'lucide-vue-next'

// The Google button lives inside the form because it must stay disabled until the
// CGU checkbox is ticked — consent is never collected implicitly.
withDefaults(defineProps<{ googleEnabled?: boolean }>(), { googleEnabled: false })

const emit = defineEmits<{
  success: []
}>()

const { registerFace, isLoading } = useAuth()

// API error message (general)
const apiError = ref<string | null>(null)
const formRef = ref<HTMLFormElement | null>(null)

// Form setup with VeeValidate
const { handleSubmit, setFieldError } = useForm<FormData>({
  validationSchema: faceRegistrationValidationSchema,
  initialValues: {
    nom: '',
    prenom: '',
    email: '',
    date_naissance: '',
    password: '',
    accept_cgu: false,
  },
})

// Form fields
const { value: nom, errorMessage: nomError } = useField<string>('nom')
const { value: prenom, errorMessage: prenomError } = useField<string>('prenom')
const { value: email, errorMessage: emailError } = useField<string>('email')
const { value: date_naissance, errorMessage: dateNaissanceError } = useField<string>('date_naissance')
const { value: password, errorMessage: passwordError } = useField<string>('password')
const { value: accept_cgu, errorMessage: acceptCguError } = useField<boolean>('accept_cgu')

// Premier focus dans le formulaire = début d'inscription (une seule fois par montage)
let signupStarted = false
function handleFocusIn(event: FocusEvent): void {
  if (!isFormFieldTarget(event.target) || signupStarted) return
  signupStarted = true
  captureAnalyticsEvent('inscription_commencee', { compte: 'face', methode: 'email' })
}

// Submit handler
const onSubmit = handleSubmit(async (values) => {
  apiError.value = null

  captureAnalyticsEvent('inscription_soumise', { compte: 'face', methode: 'email' })
  const result = await registerFace(values)

  if (result.success) {
    emit('success')
  } else {
    // Set field-specific errors from API
    if (result.errors) {
      Object.entries(result.errors).forEach(([field, messages]) => {
        if (messages && messages.length > 0) {
          setFieldError(field as keyof FormData, messages[0])
        }
      })
    }

    // Set general error if no field-specific errors
    if (!result.errors || Object.keys(result.errors).length === 0) {
      apiError.value = result.message ?? 'Une erreur est survenue'
    }
    void focusFirstError(formRef.value)
  }
}, () => {
  void focusFirstError(formRef.value)
})
</script>

<template>
  <form ref="formRef" novalidate @submit="onSubmit" @focusin="handleFocusIn" class="space-y-6" data-testid="face-registration-form">
    <!-- General API error -->
    <div
      v-if="apiError"
      class="rounded-lg bg-red-50 p-4 border border-red-200"
      role="alert"
      data-testid="api-error"
    >
      <p class="text-sm text-red-700">{{ apiError }}</p>
    </div>

    <!-- Nom + Prénom (same row) -->
    <div class="grid grid-cols-2 gap-4">
      <FloatingField
        id="nom"
        v-model="nom"
        label="Nom"
        :icon="User"
        :error="nomError"
        required
        autocomplete="family-name"
        :maxlength="FACE_NAME_MAX_LENGTH"
        data-testid="nom-input"
      />
      <FloatingField
        id="prenom"
        v-model="prenom"
        label="Prénom"
        :icon="User"
        :error="prenomError"
        required
        autocomplete="given-name"
        :maxlength="FACE_NAME_MAX_LENGTH"
        data-testid="prenom-input"
      />
    </div>

    <!-- Email -->
    <FloatingField
      id="email"
      v-model="email"
      type="email"
      label="Email"
      :icon="Mail"
      :error="emailError"
      required
      autocomplete="email"
      data-testid="email-input"
    />

    <!-- Date de naissance -->
    <FloatingField
      id="date_naissance"
      v-model="date_naissance"
      type="date"
      label="Date de naissance"
      :icon="Calendar"
      :error="dateNaissanceError"
      required
      data-testid="date-naissance-input"
    />

    <!-- Password -->
    <div>
      <FloatingField
        id="password"
        v-model="password"
        type="password"
        label="Mot de passe"
        :icon="Lock"
        :error="passwordError"
        required
        autocomplete="new-password"
        password-toggle
        data-testid="password-input"
      />
      <p class="mt-1 text-xs text-gray-500">
        Min. 8 car., 1 majuscule, 1 chiffre
      </p>
    </div>

    <!-- CGU Consent Checkbox -->
    <div class="space-y-1" data-testid="accept-cgu-field">
      <label class="flex items-start gap-2.5 cursor-pointer">
        <input
          v-model="accept_cgu"
          type="checkbox"
          class="mt-0.5 h-4 w-4 rounded border-gray-300 text-primary-500 focus:ring-primary-500 cursor-pointer"
          data-testid="accept-cgu-checkbox"
        />
        <span class="text-xs text-gray-600 leading-relaxed">
          J'ai 16 ans ou plus et j'accepte les
          <router-link to="/cgu" target="_blank" class="text-primary-500 hover:underline font-medium">Conditions Générales d'Utilisation</router-link>
          et la
          <router-link to="/politique-confidentialite" target="_blank" class="text-primary-500 hover:underline font-medium">Politique de Confidentialité</router-link>
          de WEACT.
        </span>
      </label>
      <p v-if="acceptCguError" class="text-xs text-red-500 ml-6" data-testid="accept-cgu-error">{{ acceptCguError }}</p>
    </div>

    <!-- Submit Button -->
    <button
      type="submit"
      :disabled="isLoading"
      class="w-full py-3 bg-primary-500 text-white font-medium rounded-lg hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-primary-500 disabled:opacity-50 disabled:cursor-not-allowed transition-colors"
      data-testid="submit-button"
    >
      <span v-if="isLoading" class="flex items-center justify-center gap-2">
        <svg
          class="animate-spin h-5 w-5 text-white"
          xmlns="http://www.w3.org/2000/svg"
          fill="none"
          viewBox="0 0 24 24"
        >
          <circle
            class="opacity-25"
            cx="12"
            cy="12"
            r="10"
            stroke="currentColor"
            stroke-width="4"
          ></circle>
          <path
            class="opacity-75"
            fill="currentColor"
            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
          ></path>
        </svg>
        Inscription en cours...
      </span>
      <span v-else>S'inscrire en tant que Face</span>
    </button>

    <!-- Google Sign-In: same consent gate as the form itself -->
    <template v-if="googleEnabled">
      <div class="relative">
        <div class="absolute inset-0 flex items-center">
          <div class="w-full border-t border-gray-200" />
        </div>
        <div class="relative flex justify-center text-sm">
          <span class="px-2 bg-white text-gray-500">ou</span>
        </div>
      </div>
      <GoogleSignInButton
        intent="face"
        signup-account="face"
        :disabled="!accept_cgu"
        label="S'inscrire avec Google"
      />
      <p v-if="!accept_cgu" class="text-xs text-gray-500 text-center" data-testid="google-cgu-hint">
        Acceptez les CGU ci-dessus pour continuer avec Google.
      </p>
    </template>
  </form>
</template>
