import { z } from 'zod'
import { CONTACT_DETAILS_MESSAGE, containsContactDetails } from '@/lib/contactDetails'
import { businessTodayIso } from '@/lib/dates'
import { formatMoney } from '@/utils/money'
import { prestationPeriodError } from '@/components/ugc/prestationPeriod'

const filled = (v: unknown): boolean => typeof v === 'string' && v.trim().length > 0

/** Booking UGC prestation (#319) : seuls ses champs sont exigés, jamais ceux d'un produit en plus. */
const isPrestation = (d: { type_contenu?: string; ugc_nature?: string }): boolean =>
  d.type_contenu === 'UGC' && d.ugc_nature === 'prestation'

/** True only when the value is a real, finite number (not '', NaN or undefined). */
const isFilledNumber = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v)

/**
 * Booking form validation schema
 * Mirrors backend validation rules in CreateBookingRequest
 */
export const bookingSchema = z
  .object({
    face_id: z.string({ message: 'La Face est obligatoire' }).uuid(),

    // Optionnels au niveau objet ; requis conditionnellement (non-UGC) via refines plus bas.
    // Une dotation UGC n'a ni date ni lieu de tournage (la Face filme chez elle).
    date_debut: z.string().optional().or(z.literal('')),

    date_fin: z.string().optional().or(z.literal('')),

    duree_heures: z
      .number({ message: 'La durée est obligatoire' })
      .int('La durée doit être un nombre entier')
      .min(4, 'La durée minimale est de 4 heures')
      .max(720, 'La durée ne peut pas dépasser 720 heures'),

    type_contenu: z
      .string({ message: 'Le type de contenu est obligatoire' })
      .min(1, 'Le type de contenu est obligatoire')
      .max(100, 'Le type de contenu ne peut pas dépasser 100 caractères'),

    lieu: z
      .string()
      .max(100, 'Le lieu ne peut pas dépasser 100 caractères')
      .optional()
      .or(z.literal('')),

    // Lot B12 : brief facultatif, sans coordonnées (miroir de la règle backend NoContactDetails).
    message: z
      .string()
      .max(1000, 'Le brief ne peut pas dépasser 1000 caractères')
      .refine((value) => !containsContactDetails(value), CONTACT_DETAILS_MESSAGE)
      .optional()
      .or(z.literal('')),

    // --- Champs UGC (optionnels au niveau objet ; requis conditionnellement via refines) ---
    type_compensation: z.string().optional(),
    nom_produit: z
      .string()
      .optional()
      .or(z.literal('')),
    valeur_produit: z.union([z.number(), z.nan(), z.literal(''), z.undefined()]),
    nombre_videos: z.union([z.number(), z.nan(), z.literal(''), z.undefined()]),
    montant_remuneration: z.union([z.number(), z.nan(), z.literal(''), z.undefined()]),

    // --- Prestation (#319) : requis seulement si ugc_nature === 'prestation' (refines plus bas) ---
    ugc_nature: z.string().optional(),
    prestation_description: z.string().optional().or(z.literal('')),
    prestation_location: z.string().optional().or(z.literal('')),
    prestation_address: z.string().optional().or(z.literal('')),
    validity_starts_on: z.string().optional().or(z.literal('')),
    validity_ends_on: z.string().optional().or(z.literal('')),
  })
  .refine(
    (data) => {
      if (!data.date_debut) return true
      // Demande de dernière minute : aujourd'hui (heure du Bénin) est accepté.
      return data.date_debut >= businessTodayIso()
    },
    {
      message: 'La date de début ne peut pas être dans le passé',
      path: ['date_debut'],
    },
  )
  .refine(
    (data) => {
      if (!data.date_debut || !data.date_fin) return true
      const dateDebut = new Date(data.date_debut + 'T00:00:00')
      const dateFin = new Date(data.date_fin + 'T00:00:00')
      return dateFin >= dateDebut
    },
    {
      message: 'La date de fin doit être le jour même ou après la date de début',
      path: ['date_fin'],
    },
  )
  .refine(
    (data) => {
      if (!data.date_debut || !data.date_fin) return true
      const dateDebut = new Date(data.date_debut + 'T00:00:00')
      const dateFin = new Date(data.date_fin + 'T00:00:00')
      const millisecondsPerDay = 24 * 60 * 60 * 1000
      const inclusiveDays = Math.floor((dateFin.getTime() - dateDebut.getTime()) / millisecondsPerDay) + 1
      return data.duree_heures <= inclusiveDays * 8
    },
    {
      message: 'La durée sélectionnée dépasse le maximum autorisé pour cette plage de dates',
      path: ['duree_heures'],
    },
  )
  // --- Refines UGC (gardés par type_contenu === 'UGC') ---
  .refine(
    (d) => d.type_contenu !== 'UGC' || d.type_compensation === 'product' || d.type_compensation === 'hybrid',
    {
      message: 'Le type de compensation est obligatoire',
      path: ['type_compensation'],
    },
  )
  .refine(
    (d) => d.type_contenu !== 'UGC' || isPrestation(d) || (typeof d.nom_produit === 'string' && d.nom_produit.trim().length > 0),
    {
      message: 'Le nom du produit est obligatoire',
      path: ['nom_produit'],
    },
  )
  // --- Refines prestation (#319), textes du serveur ---
  .refine((d) => !isPrestation(d) || filled(d.nom_produit), {
    message: 'Le nom de la prestation est obligatoire.',
    path: ['nom_produit'],
  })
  .refine((d) => !isPrestation(d) || filled(d.prestation_description), {
    message: 'La description de la prestation est obligatoire.',
    path: ['prestation_description'],
  })
  .refine((d) => !isPrestation(d) || (d.prestation_description ?? '').length <= 1000, {
    message: 'La description ne peut pas dépasser 1000 caractères.',
    path: ['prestation_description'],
  })
  .refine((d) => !isPrestation(d) || !containsContactDetails(d.prestation_description ?? ''), {
    message: CONTACT_DETAILS_MESSAGE,
    path: ['prestation_description'],
  })
  .refine((d) => !isPrestation(d) || d.prestation_location === 'on_site' || d.prestation_location === 'at_face_home', {
    message: 'Indiquez où se passe la prestation.',
    path: ['prestation_location'],
  })
  .refine((d) => !isPrestation(d) || filled(d.prestation_address), {
    message: 'L\'adresse de la prestation est obligatoire.',
    path: ['prestation_address'],
  })
  .refine((d) => !isPrestation(d) || filled(d.validity_starts_on), {
    message: 'La date de début de la période de validité est obligatoire.',
    path: ['validity_starts_on'],
  })
  .refine((d) => !isPrestation(d) || !d.validity_starts_on || d.validity_starts_on >= businessTodayIso(), {
    message: 'La période de validité ne peut pas commencer avant aujourd’hui.',
    path: ['validity_starts_on'],
  })
  .refine((d) => !isPrestation(d) || filled(d.validity_ends_on), {
    message: 'La date de fin de la période de validité est obligatoire.',
    path: ['validity_ends_on'],
  })
  .refine(
    (d) => !isPrestation(d) || !d.validity_starts_on || !d.validity_ends_on || d.validity_ends_on >= d.validity_starts_on,
    {
      message: 'La fin de la période de validité doit venir après son début.',
      path: ['validity_ends_on'],
    },
  )
  .superRefine((d, ctx) => {
    if (!isPrestation(d)) return
    const error = prestationPeriodError(d.validity_starts_on, d.validity_ends_on)
    if (error) ctx.addIssue({ code: 'custom', message: error, path: ['validity_ends_on'] })
  })
  .refine(
    (d) => d.type_contenu !== 'UGC' || typeof d.nom_produit !== 'string' || d.nom_produit.length <= 255,
    {
      message: 'Le nom du produit ne peut pas dépasser 255 caractères',
      path: ['nom_produit'],
    },
  )
  .refine(
    (d) =>
      d.type_contenu !== 'UGC' ||
      isPrestation(d) ||
      (isFilledNumber(d.valeur_produit) && Number.isInteger(d.valeur_produit) && d.valeur_produit >= 1),
    {
      message: 'La valeur du produit doit être un entier supérieur ou égal à 1',
      path: ['valeur_produit'],
    },
  )
  .refine(
    (d) =>
      !isPrestation(d) ||
      (isFilledNumber(d.valeur_produit) && Number.isInteger(d.valeur_produit) && d.valeur_produit >= 1),
    {
      message: 'La valeur déclarée doit être un entier supérieur ou égal à 1',
      path: ['valeur_produit'],
    },
  )
  .refine(
    (d) =>
      d.type_contenu !== 'UGC' ||
      d.type_compensation !== 'hybrid' ||
      (isFilledNumber(d.nombre_videos) &&
        Number.isInteger(d.nombre_videos) &&
        d.nombre_videos >= 2 &&
        d.nombre_videos <= 20),
    {
      message: 'Le nombre de vidéos doit être un entier entre 2 et 20',
      path: ['nombre_videos'],
    },
  )
  .refine(
    (d) =>
      d.type_contenu !== 'UGC' ||
      d.type_compensation !== 'hybrid' ||
      (isFilledNumber(d.montant_remuneration) &&
        Number.isInteger(d.montant_remuneration) &&
        d.montant_remuneration >= 1),
    {
      message: 'Le montant de la rémunération doit être un entier supérieur ou égal à 1',
      path: ['montant_remuneration'],
    },
  )
  // --- Refines « champs de tournage requis si NON-UGC » (l'UGC n'a ni date ni lieu) ---
  .refine(
    (d) => d.type_contenu === 'UGC' || (typeof d.date_debut === 'string' && d.date_debut.length > 0),
    {
      message: 'La date de début est obligatoire',
      path: ['date_debut'],
    },
  )
  .refine(
    (d) => d.type_contenu === 'UGC' || (typeof d.date_fin === 'string' && d.date_fin.length > 0),
    {
      message: 'La date de fin est obligatoire',
      path: ['date_fin'],
    },
  )
  .refine(
    (d) => d.type_contenu === 'UGC' || (typeof d.lieu === 'string' && d.lieu.length > 0),
    {
      message: 'Le lieu de tournage est obligatoire',
      path: ['lieu'],
    },
  )

/** Message du minimum « UGC payants uniquement », identique à celui du serveur (CreateBookingRequest). */
export function paidOnlyMinMessage(minAmount: number): string {
  return `Le montant minimum pour cette Face est de ${formatMoney(minAmount)}.`
}

/**
 * Schéma du formulaire pour une Face donnée. Pour une Face en « UGC payants uniquement », le minimum
 * de rémunération est une règle du schéma : vee-validate en reste maître. Une erreur posée à la main
 * après la validation pouvait être effacée par la validation du champ encore en cours (montant tapé
 * puis envoi immédiat) : le formulaire ne partait pas et n'affichait rien.
 */
export function bookingSchemaFor(paidOnlyMinAmount: number | null) {
  if (paidOnlyMinAmount == null) return bookingSchema

  return bookingSchema.refine(
    (d) =>
      d.type_contenu !== 'UGC' ||
      d.type_compensation !== 'hybrid' ||
      !isFilledNumber(d.montant_remuneration) ||
      d.montant_remuneration >= paidOnlyMinAmount,
    {
      message: paidOnlyMinMessage(paidOnlyMinAmount),
      path: ['montant_remuneration'],
    },
  )
}
