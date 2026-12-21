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

/** Tailles renseignées, dans l'ordre T-shirt, Veste, Pantalon, Pointure. */
export function clothingSizeEntries(sizes: Partial<ClothingSizes>): Array<{ label: string; value: string }> {
  const entries: Array<[string, string | number | null | undefined]> = [
    ['T-shirt', sizes.taille_tshirt],
    ['Veste', sizes.taille_veste],
    ['Pantalon', sizes.taille_pantalon],
    ['Pointure', sizes.pointure],
  ]
  return entries.flatMap(([label, value]) => (value ? [{ label, value: String(value) }] : []))
}

/** Une taille par morceau, séparées par « · » ; seules les tailles renseignées. null si aucune. */
export function formatClothingSizes(sizes: Partial<ClothingSizes>): string | null {
  const parts = clothingSizeEntries(sizes).map(({ label, value }) => `${label} ${value}`)
  return parts.length ? parts.join(' · ') : null
}
