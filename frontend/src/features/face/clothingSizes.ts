// Tailles de vêtement d'une Face, telles que l'API les expose (valeurs null si non renseignées).
export interface ClothingSizes {
  taille_tshirt: string | null
  taille_veste: string | null
  taille_pantalon: number | null
  pointure: number | null
}

export const EMPTY_CLOTHING_SIZES: ClothingSizes = {
  taille_tshirt: null,
  taille_veste: null,
  taille_pantalon: null,
  pointure: null,
}

/** Une taille par morceau, séparées par « · » ; seules les tailles renseignées. null si aucune. */
export function formatClothingSizes(sizes: Partial<ClothingSizes>): string | null {
  const parts = [
    sizes.taille_tshirt ? `T-shirt ${sizes.taille_tshirt}` : null,
    sizes.taille_veste ? `Veste ${sizes.taille_veste}` : null,
    sizes.taille_pantalon ? `Pantalon ${sizes.taille_pantalon}` : null,
    sizes.pointure ? `Pointure ${sizes.pointure}` : null,
  ].filter((part): part is string => part !== null)
  return parts.length ? parts.join(' · ') : null
}
