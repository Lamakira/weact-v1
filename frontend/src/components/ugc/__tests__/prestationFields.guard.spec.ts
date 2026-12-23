import { describe, expect, it } from 'vitest'

/**
 * Nature, description, lieu et période d'une prestation : un seul composant partagé par le booking et la
 * mission, jamais une version écrite à la main dans un formulaire.
 */
const sources = import.meta.glob('/src/**/*.vue', { query: '?raw', import: 'default', eager: true }) as Record<string, string>

const OWNERS: Array<[string, RegExp]> = [
  ['UgcNatureChoice.vue', /name="ugc_nature"/],
  ['PrestationLocationChoice.vue', /name="prestation_location"/],
  ['PrestationDescriptionField.vue', /id="prestation_description"/],
  ['PrestationPeriodFields.vue', /id="validity_(starts|ends)_on"/],
]

describe('champs d’une prestation : composants partagés', () => {
  it.each(OWNERS)('%s est le seul à les écrire', (owner, pattern) => {
    const files = Object.entries(sources)
      .filter(([, content]) => pattern.test(content))
      .map(([path]) => path.split('/').pop())

    expect(files).toEqual([owner])
  })
})
