import { describe, it, expect } from 'vitest'
import { clothingSizeEntries, formatClothingSizes, EMPTY_CLOTHING_SIZES } from '../clothingSizes'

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

describe('clothingSizeEntries', () => {
  it('rend les tailles renseignées dans l\'ordre T-shirt, Veste, Pantalon, Pointure', () => {
    expect(
      clothingSizeEntries({ pointure: 42, taille_pantalon: 40, taille_veste: 'L', taille_tshirt: 'M' }),
    ).toEqual([
      { label: 'T-shirt', value: 'M' },
      { label: 'Veste', value: 'L' },
      { label: 'Pantalon', value: '40' },
      { label: 'Pointure', value: '42' },
    ])
  })

  it('ignore les tailles absentes et rend une liste vide sans aucune taille', () => {
    expect(clothingSizeEntries({ taille_veste: 'S', pointure: null })).toEqual([{ label: 'Veste', value: 'S' }])
    expect(clothingSizeEntries(EMPTY_CLOTHING_SIZES)).toEqual([])
  })
})
