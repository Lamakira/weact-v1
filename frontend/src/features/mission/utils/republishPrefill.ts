import type { ImageDuree, ImageSupport, ImageTerritoire } from '@/features/imageContract/types'
import type { CreateMissionData, Mission } from '../types'

/**
 * Lot C9 : pré-remplissage du formulaire de publication à partir d'une mission clôturée sans Face
 * (`/producer/missions/publish?from={uuid}`). On ne reprend que le brief : titre, description,
 * type, budget, nombre de Faces, profil/genre, ville/lieu et dotation UGC (produit ou prestation). Les dates restent
 * VIDES (le Producteur les ajuste) ; paiement, candidatures, statuts et photos produit ne sont
 * jamais copiés — la nouvelle mission repart de zéro. Les conditions d'image sont reprises
 * (sans la signature : le Producteur signe de nouveau).
 */
export function buildRepublishValues(mission: Mission): Partial<CreateMissionData> {
  const values: Partial<CreateMissionData> = {
    titre: mission.titre,
    description: mission.description,
    profil_recherche: mission.profil_recherche,
    nombre_faces_voulu: mission.nombre_faces_voulu,
    type_mission: mission.type_mission,
    type_mission_autre: mission.type_mission_autre ?? undefined,
    genre_voulu: mission.genre_voulu,
    date_tournage: '',
    date_limite_candidature: '',
  }

  if (mission.image_terms) {
    values.image_terms = {
      finalite: mission.image_terms.finalite,
      supports: mission.image_terms.supports.map((support) => support.value as ImageSupport),
      territoire: mission.image_terms.territoire.value as ImageTerritoire,
      duree_annees: mission.image_terms.duree_annees as ImageDuree,
    }
  }

  if ((mission.type_mission as string) === 'ugc') {
    // Mission UGC : le budget est dérivé par le serveur, les champs de tournage sont masqués.
    values.type_compensation = (mission.type_compensation as CreateMissionData['type_compensation']) ?? undefined
    values.nom_produit = mission.nom_produit ?? undefined
    values.valeur_produit = mission.valeur_produit ?? undefined
    values.nombre_videos = mission.nombre_videos ?? undefined
    values.montant_remuneration = mission.montant_remuneration ?? undefined
    if (mission.ugc_nature === 'prestation') {
      values.ugc_nature = 'prestation'
      values.prestation_description = mission.prestation_description ?? undefined
      values.prestation_location = mission.prestation_location ?? undefined
      values.lieu = mission.lieu
      values.prestation_address = mission.prestation_address ?? undefined
      // Période à choisir de nouveau, comme les autres dates.
      values.validity_starts_on = ''
      values.validity_ends_on = ''
    }
    return values
  }

  values.budget = mission.budget
  values.lieu = mission.lieu
  values.duree = mission.duree
  return values
}
