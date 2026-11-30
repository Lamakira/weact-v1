import { describe, it, expect } from 'vitest'
import { formatClothingSizes, EMPTY_CLOTHING_SIZES } from '../clothingSizes'

describe('formatClothingSizes', () => {
  it('liste les quatre tailles dans l\'ordre, séparées par « · »', () => {
    expect(
      formatClothingSizes({ taille_tshirt: 'M', taille_veste: 'L', taille_pantalon: 40, pointure: 42 }),
    ).toBe('T-shirt M · Veste L · Pantalon 40 · Pointure 42')
  })

  it('ne liste que les tailles renseignées', () => {
    expect(formatClothingSizes({ taille_tshirt: 'M', pointure: 42 })).toBe('T-shirt M · Pointure 42')
  })

  it('rend null sans aucune taille', () => {
    expect(formatClothingSizes(EMPTY_CLOTHING_SIZES)).toBeNull()
    expect(formatClothingSizes({})).toBeNull()
  })
})
