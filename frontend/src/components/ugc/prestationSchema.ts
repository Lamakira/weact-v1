import type { z } from 'zod'
import { CONTACT_DETAILS_MESSAGE, containsContactDetails } from '@/lib/contactDetails'
import { businessTodayIso } from '@/lib/dates'
import { prestationPeriodError } from './prestationPeriod'

/** Champs d'une prestation communs au booking (#319) et à la mission (#333). */
export interface PrestationFormValues {
  nom_produit?: string
  valeur_produit?: number | string
  prestation_description?: string
  prestation_location?: string
  validity_starts_on?: string
  validity_ends_on?: string
}

export const isFilled = (value: unknown): value is string => typeof value === 'string' && value.trim().length > 0

/**
 * Miroir du trait serveur PrestationRules : nom, valeur, description, lieu et période, avec ses textes.
 * L'adresse n'a pas la même règle des deux côtés : elle reste dans chaque schéma.
 */
export function checkPrestation(d: PrestationFormValues, ctx: z.RefinementCtx): void {
  const refuse = (path: keyof PrestationFormValues, message: string): void =>
    ctx.addIssue({ code: 'custom', message, path: [path] })

  if (!isFilled(d.nom_produit)) refuse('nom_produit', 'Le nom de la prestation est obligatoire.')

  if (!isFilled(d.prestation_description)) {
    refuse('prestation_description', 'La description de la prestation est obligatoire.')
  } else if (d.prestation_description.length > 1000) {
    refuse('prestation_description', 'La description ne peut pas dépasser 1000 caractères.')
  } else if (containsContactDetails(d.prestation_description)) {
    refuse('prestation_description', CONTACT_DETAILS_MESSAGE)
  }

  if (typeof d.valeur_produit !== 'number' || !Number.isInteger(d.valeur_produit) || d.valeur_produit < 1) {
    refuse('valeur_produit', 'La valeur déclarée doit être un entier supérieur ou égal à 1')
  }

  if (d.prestation_location !== 'on_site' && d.prestation_location !== 'at_face_home') {
    refuse('prestation_location', 'Indiquez où se passe la prestation.')
  }

  if (!isFilled(d.validity_starts_on)) {
    refuse('validity_starts_on', 'La date de début de la période de validité est obligatoire.')
  } else if (d.validity_starts_on < businessTodayIso()) {
    refuse('validity_starts_on', 'La période de validité ne peut pas commencer avant aujourd’hui.')
  }

  if (!isFilled(d.validity_ends_on)) {
    refuse('validity_ends_on', 'La date de fin de la période de validité est obligatoire.')
  } else if (isFilled(d.validity_starts_on) && d.validity_ends_on < d.validity_starts_on) {
    refuse('validity_ends_on', 'La fin de la période de validité doit venir après son début.')
  } else {
    const error = prestationPeriodError(d.validity_starts_on, d.validity_ends_on)
    if (error) refuse('validity_ends_on', error)
  }
}
