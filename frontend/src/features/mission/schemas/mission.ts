import { z } from 'zod'
import { MissionType, MissionGender } from '../types'
import { tomorrowIso } from '@/lib/dates'
import { CONTACT_DETAILS_MESSAGE, containsContactDetails } from '@/lib/contactDetails'
import { checkPrestation, isFilled } from '@/components/ugc/prestationSchema'
import { prestationDeadlineError, prestationPeriodError } from '@/components/ugc/prestationPeriod'

/** Mission UGC prestation (#333) : seuls ses champs sont exigés, jamais ceux d'un produit en plus. */
const isPrestation = (d: { type_mission: string; ugc_nature?: string }): boolean =>
  d.type_mission === 'ugc' && d.ugc_nature === 'prestation'

/** True only when the value is a real, finite number (not '', NaN or undefined). */
const isFilledNumber = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v)

export interface MissionSchemaOptions {
  /**
   * Édition : clôture des candidatures telle qu'elle est en base. Inchangée, elle peut être passée
   * (on déplace le tournage après la clôture) ; modifiée, elle garde la règle « postérieure à aujourd'hui ».
   */
  unchangedDeadline?: string | null
}

/**
 * Mission form validation schema
 * Mirrors backend validation rules in StoreMissionRequest (et UpdateMissionRequest en édition)
 */
export function createMissionSchema(options: MissionSchemaOptions = {}) {
  const unchangedDeadline = options.unchangedDeadline ? options.unchangedDeadline.slice(0, 10) : null

  return z
    .object({
      titre: z
        .string({ message: 'Le titre est obligatoire' })
        .min(1, 'Le titre est obligatoire')
        .max(150, 'Le titre ne peut pas dépasser 150 caractères'),

      description: z
        .string({ message: 'La description est obligatoire' })
        .min(1, 'La description est obligatoire'),

      date_tournage: z
        .string({ message: 'La date de tournage est obligatoire' }),

      profil_recherche: z
        .string({ message: 'Le profil recherché est obligatoire' })
        .min(1, 'Le profil recherché est obligatoire'),

      budget: z
        .union([z.number(), z.nan(), z.literal(''), z.undefined()])
        .refine((val) => val === undefined || val === '' || Number.isNaN(val) || Number.isInteger(val), {
          message: 'Le budget doit être un nombre entier',
        })
        .refine((val) => val === undefined || val === '' || Number.isNaN(val) || val >= 1, {
          message: 'Le budget doit être un nombre positif',
        }),

      date_limite_candidature: z
        .string({ message: 'La date limite de candidature est obligatoire' })
        .min(1, 'La date limite de candidature est obligatoire'),

      nombre_faces_voulu: z
        .number({ message: 'Le nombre de profils doit être un nombre' })
        .int('Le nombre de profils doit être un nombre entier')
        .min(1, 'Le nombre de profils doit être au moins 1')
        .optional(),

      type_mission: z.enum(
        [
          MissionType.PUBLICITE,
          MissionType.FILM,
          MissionType.COURT_METRAGE,
          MissionType.CLIP_MUSICAL,
          MissionType.SHOOTING_PHOTO,
          MissionType.AUTRE,
          'ugc',
        ],
        { message: 'Le type de mission est obligatoire' },
      ),

      type_mission_autre: z.string().max(200, 'Le type de mission ne peut pas dépasser 200 caractères').optional().or(z.literal('')),

      genre_voulu: z.enum(
        [MissionGender.HOMME, MissionGender.FEMME, MissionGender.TOUS],
        { message: 'Le genre voulu est obligatoire' },
      ),

      lieu: z
        .string({ message: 'Le lieu est obligatoire' })
        .max(150, 'Le lieu ne peut pas dépasser 150 caractères'),

      duree: z
        .string({ message: 'La durée est obligatoire' })
        .max(100, 'La durée ne peut pas dépasser 100 caractères'),

      // --- Champs UGC (optionnels au niveau objet ; requis conditionnellement via refines) ---
      type_compensation: z.string().optional(),
      nom_produit: z.string().optional().or(z.literal('')),
      valeur_produit: z.union([z.number(), z.nan(), z.literal(''), z.undefined()]),
      nombre_videos: z.union([z.number(), z.nan(), z.literal(''), z.undefined()]),
      montant_remuneration: z.union([z.number(), z.nan(), z.literal(''), z.undefined()]),

      // --- Prestation (#333) : requis seulement si ugc_nature === 'prestation' (superRefine plus bas) ---
      ugc_nature: z.string().optional(),
      prestation_description: z.string().optional(),
      prestation_location: z.string().optional(),
      prestation_address: z.string().optional(),
      validity_starts_on: z.string().optional(),
      validity_ends_on: z.string().optional(),
    })
    .refine(
      (data) => {
        // Skip validation if date is empty (required check handles that)
        if (!data.date_limite_candidature) return true
        // Édition : une clôture inchangée n'est pas revalidée (elle peut être passée)
        if (unchangedDeadline !== null && data.date_limite_candidature.slice(0, 10) === unchangedDeadline) return true
        const today = new Date()
        today.setHours(0, 0, 0, 0)
        // Parse date explicitly to avoid timezone issues with YYYY-MM-DD format
        const dateLimite = new Date(data.date_limite_candidature + 'T00:00:00')
        return dateLimite > today
      },
      {
        message: 'La date limite de candidature doit être postérieure à aujourd\'hui',
        path: ['date_limite_candidature'],
      },
    )
    .refine(
      (data) => {
        // Clôture passée conservée : sa borne « après la clôture » ne suffit plus, le tournage reste dans le futur.
        if (unchangedDeadline === null || !data.date_tournage || !data.date_limite_candidature) return true
        if (data.date_limite_candidature.slice(0, 10) !== unchangedDeadline) return true
        return data.date_tournage.slice(0, 10) >= tomorrowIso()
      },
      {
        message: 'La date de tournage doit être postérieure à aujourd\'hui',
        path: ['date_tournage'],
      },
    )
    .refine(
      (data) => {
        // Skip validation if either date is empty (required checks handle that)
        if (!data.date_tournage || !data.date_limite_candidature) return true
        // Parse dates explicitly to avoid timezone issues
        const dateTournage = new Date(data.date_tournage + 'T00:00:00')
        const dateLimite = new Date(data.date_limite_candidature + 'T00:00:00')
        return dateTournage > dateLimite
      },
      {
        message: 'La date de tournage doit être postérieure à la date limite de candidature',
        path: ['date_tournage'],
      },
    )
    .refine(
      (data) => data.type_mission !== 'autre' || (data.type_mission_autre && data.type_mission_autre.trim().length > 0),
      {
        message: 'Veuillez préciser le type de mission',
        path: ['type_mission_autre'],
      },
    )
    // budget requis seulement pour les types standard (UGC dérive le budget serveur — D-1.4.d)
    .refine(
      (d) => d.type_mission === 'ugc' || isFilledNumber(d.budget),
      {
        message: 'Le budget est obligatoire',
        path: ['budget'],
      },
    )
    // Champs de tournage (date/lieu/durée) requis seulement pour les types standard
    // (une mission UGC est une dotation sans tournage — D-8.1.d)
    .refine(
      (d) => d.type_mission === 'ugc' || d.date_tournage.trim().length >= 1,
      {
        message: 'La date de tournage est obligatoire',
        path: ['date_tournage'],
      },
    )
    .refine(
      (d) => d.type_mission === 'ugc' || d.lieu.trim().length >= 1,
      {
        message: 'Le lieu est obligatoire',
        path: ['lieu'],
      },
    )
    .refine(
      (d) => d.type_mission === 'ugc' || d.duree.trim().length >= 1,
      {
        message: 'La durée est obligatoire',
        path: ['duree'],
      },
    )
    // --- Refines UGC (gardés par type_mission === 'ugc') ---
    .refine(
      (d) => d.type_mission !== 'ugc' || d.type_compensation === 'product' || d.type_compensation === 'hybrid',
      {
        message: 'Le type de compensation est obligatoire',
        path: ['type_compensation'],
      },
    )
    .refine(
      (d) => d.type_mission !== 'ugc' || isPrestation(d) || (typeof d.nom_produit === 'string' && d.nom_produit.trim().length > 0),
      {
        message: 'Le nom du produit est obligatoire',
        path: ['nom_produit'],
      },
    )
    .refine(
      (d) => d.type_mission !== 'ugc' || isPrestation(d) || typeof d.nom_produit !== 'string' || d.nom_produit.trim().length <= 255,
      {
        message: 'Le nom du produit ne peut pas dépasser 255 caractères',
        path: ['nom_produit'],
      },
    )
    .refine(
      (d) =>
        d.type_mission !== 'ugc' ||
        isPrestation(d) ||
        (isFilledNumber(d.valeur_produit) && Number.isInteger(d.valeur_produit) && d.valeur_produit >= 1),
      {
        message: 'La valeur du produit doit être un entier supérieur ou égal à 1',
        path: ['valeur_produit'],
      },
    )
    .refine(
      (d) =>
        d.type_mission !== 'ugc' ||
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
        d.type_mission !== 'ugc' ||
        d.type_compensation !== 'hybrid' ||
        (isFilledNumber(d.montant_remuneration) &&
          Number.isInteger(d.montant_remuneration) &&
          d.montant_remuneration >= 1),
      {
        message: 'Le montant de la rémunération doit être un entier supérieur ou égal à 1',
        path: ['montant_remuneration'],
      },
    )
    // --- Prestation (#333), textes du serveur (StoreMissionRequest) ---
    .superRefine((d, ctx) => {
      if (!isPrestation(d)) return
      const refuse = (path: string, message: string): void => ctx.addIssue({ code: 'custom', message, path: [path] })

      checkPrestation(d, ctx)

      if ((d.nom_produit ?? '').trim().length > 255) {
        refuse('nom_produit', 'Le nom de la prestation ne peut pas dépasser 255 caractères.')
      }
      // Textes lus avant l'ouverture de la conversation ; l'adresse exacte, elle, peut porter un numéro.
      if (containsContactDetails(d.description)) refuse('description', CONTACT_DETAILS_MESSAGE)

      const onSite = d.prestation_location !== 'at_face_home'
      if (!isFilled(d.lieu)) {
        refuse('lieu', onSite ? 'La ville et le quartier sont obligatoires.' : 'La ville où vous vous déplacez est obligatoire.')
      } else if (containsContactDetails(d.lieu)) {
        refuse('lieu', CONTACT_DETAILS_MESSAGE)
      }
      if (onSite && !isFilled(d.prestation_address)) {
        refuse('prestation_address', 'L\'adresse exacte est obligatoire.')
      } else if (onSite && (d.prestation_address ?? '').length > 255) {
        refuse('prestation_address', 'L\'adresse ne peut pas dépasser 255 caractères.')
      }

      // Même avec une période refusée : le Producteur corrige les deux dates d'un coup.
      const deadline = prestationDeadlineError(d.date_limite_candidature, d.validity_ends_on)
      const periodRefused = prestationPeriodError(d.validity_starts_on, d.validity_ends_on) !== null
      if (deadline && !(deadline.field === 'validity_ends_on' && periodRefused)) refuse(deadline.field, deadline.message)
    })
}

export const missionSchema = createMissionSchema()
