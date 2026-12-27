import type { ImageDuree, ImageSupport, ImageTerritoire } from './types'
import type { UgcNature } from '@/features/booking/types'
import type { UgcCompensationType } from '@/components/ugc'

export const SUPPORT_OPTIONS: { value: ImageSupport; label: string }[] = [
  { value: 'social', label: 'Réseaux sociaux' },
  { value: 'web', label: 'Site web' },
  { value: 'tv', label: 'Télévision' },
  { value: 'print', label: 'Affichage' },
  { value: 'cinema', label: 'Cinéma' },
  { value: 'all', label: 'Tous supports' },
]

export const TERRITOIRE_OPTIONS: { value: ImageTerritoire; label: string }[] = [
  { value: 'benin', label: 'Bénin' },
  { value: 'west_africa', label: "Afrique de l'Ouest" },
  { value: 'world', label: 'Monde entier' },
]

export const DUREE_OPTIONS: { value: ImageDuree; label: string }[] = [
  { value: 1, label: '1 an' },
  { value: 3, label: '3 ans' },
  { value: 5, label: '5 ans' },
  { value: 10, label: '10 ans' },
]

export const FINALITE_MAX_LENGTH = 200

export function supportLabel(value: ImageSupport): string {
  return SUPPORT_OPTIONS.find((option) => option.value === value)?.label ?? value
}

export function territoireLabel(value: ImageTerritoire): string {
  return TERRITOIRE_OPTIONS.find((option) => option.value === value)?.label ?? value
}

export function dureeLabel(years: number): string {
  return years > 1 ? `${years} ans` : `${years} an`
}

/** Finalité proposée d'après le type de contenu ; vide si le type est trop vague (« Autre »). */
const FINALITE_BY_CONTENT_TYPE: Record<string, string> = {
  'Publicité': 'Publicité',
  'Film': 'Film',
  'Clip musical': 'Clip musical',
  'Court-métrage': 'Court-métrage',
  'Shooting photo': 'Shooting photo',
  'Contenu réseaux sociaux': 'Contenu pour les réseaux sociaux',
  'UGC': 'Vidéos de présentation du produit (UGC)',
}

/** Finalité proposée pour une mission prestation : il n'y a pas de produit à présenter. */
export const FINALITE_PRESTATION = 'Vidéos de présentation de la prestation (UGC)'

export function defaultFinalite(contentType: string): string {
  return FINALITE_BY_CONTENT_TYPE[contentType] ?? ''
}

/**
 * Sous-titre des conditions d'image d'un booking sans rémunération, calqué sur
 * ImageContractService::effectiveMoment ; `undefined` : formulation par défaut (après paiement).
 */
export function bookingImageTermsIntro(
  isUgc: boolean,
  compensation: UgcCompensationType,
  nature: UgcNature,
): string | undefined {
  if (!isUgc || compensation !== 'product') return undefined
  const moment =
    nature === 'prestation' ? 'à la confirmation du passage de la Face' : 'à la réception du produit par la Face'
  return `La Face verra ces conditions avant d'accepter. Les droits démarrent ${moment}.`
}
