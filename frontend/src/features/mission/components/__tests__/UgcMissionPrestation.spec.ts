import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { MapPin } from 'lucide-vue-next'
import UgcDeliverablesPreview from '../UgcDeliverablesPreview.vue'
import UgcMissionCard from '../UgcMissionCard.vue'
import UgcMissionPrestation from '../UgcMissionPrestation.vue'
import UgcMissionStats from '../UgcMissionStats.vue'
import type { Mission, UgcMissionTeaser } from '../../types'

/** Mission prestation vue avant d'être retenue (#334, planches F1) : carte, bloc « La prestation », livrables. */
const plain = (wrapper: { text: () => string }): string => wrapper.text().replace(/\s+/g, ' ')

const PRESTATION = {
  ugc_nature: 'prestation',
  type_compensation: 'product',
  type_compensation_label: 'UGC prestation seule',
  nom_produit: 'Soin visage éclat 60 min',
  valeur_produit: 60000,
  nombre_videos: 2,
  lieu: 'Cotonou, Haie Vive',
  prestation_location: 'on_site',
  prestation_location_label: 'Sur place',
  validity_starts_on: '2027-01-11',
  validity_ends_on: '2027-02-09',
} as const

function makeMission(overrides: Partial<Mission> = {}): Mission {
  return {
    id: 'mission-1',
    titre: 'Soin visage offert contre 2 vidéos',
    description: 'Nous cherchons 3 Faces pour filmer leur soin.',
    prestation_description: 'Nettoyage, gommage, masque à l’argile et massage du visage.',
    montant_remuneration: null,
    is_accepting_candidatures: true,
    product_photos: [],
    producer: { display_name: 'Spa Lumière' },
    ...PRESTATION,
    ...overrides,
  } as Mission
}

const TEASER: UgcMissionTeaser = {
  id: 'mission-1',
  titre: 'Soin visage offert contre 2 vidéos',
  date_limite_candidature: null,
  created_at: null,
  ...PRESTATION,
}

const AT_HOME = { prestation_location: 'at_face_home', prestation_location_label: 'À domicile', lieu: 'Cotonou' } as const

describe('carte d’une mission prestation', () => {
  it.each([
    ['complète', makeMission(), false],
    ['verrouillée', TEASER, true],
  ])('%s : nature, valeur, vidéos, lieu et période', (_name, item, locked) => {
    const text = plain(mount(UgcMissionCard, { props: { item, locked } }))

    expect(text).toMatch(/UGC ?Prestation seule/) // planche : deux pastilles, « UGC » écrit une seule fois
    expect(text).toContain('Soin visage éclat 60 min')
    expect(text).toContain('60 000 F CFA de prestation')
    expect(text).toContain('2 vidéos')
    expect(text).toContain('Sur place · Cotonou, Haie Vive')
    expect(text).toContain('Du 11 janvier au 9 février')
    expect(text).not.toMatch(/produit/i)
  })

  it('UGC payant : la pastille ne répète pas « UGC »', () => {
    const paid = makeMission({ type_compensation: 'hybrid', type_compensation_label: 'UGC payant' })
    const text = plain(mount(UgcMissionCard, { props: { item: paid, locked: false } }))

    expect(text).toMatch(/UGC ?Payant/)
    expect(text).not.toMatch(/UGC ?UGC/)
  })

  it('à domicile : la ville où le Producteur se déplace', () => {
    const text = plain(mount(UgcMissionCard, { props: { item: makeMission(AT_HOME), locked: false } }))

    expect(text).toContain('À domicile · Cotonou')
  })

  it('une mission produit n’a ni période ni lieu de prestation', () => {
    const wrapper = mount(UgcMissionCard, {
      props: {
        item: makeMission({ ugc_nature: 'product', prestation_location: null, prestation_location_label: null, validity_starts_on: null, validity_ends_on: null, lieu: null as unknown as string }),
        locked: false,
      },
    })

    expect(plain(wrapper)).toContain('60 000 F CFA de produit')
    expect(wrapper.findComponent(MapPin).exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-card-period"]').exists()).toBe(false)
  })
})

describe('bloc « La prestation »', () => {
  it('nom, description, lieu, période avec l’année, valeur, et quand l’adresse est donnée', () => {
    const wrapper = mount(UgcMissionPrestation, { props: { mission: makeMission() } })
    const text = plain(wrapper)

    expect(wrapper.get('h2').text()).toBe('La prestation')
    expect(wrapper.get('h3').text()).toBe('Soin visage éclat 60 min')
    expect(text).toContain('Nettoyage, gommage, masque à l’argile et massage du visage.')
    expect(wrapper.findAll('dt').map((dt) => dt.text())).toEqual(['Lieu', 'Période de validité', 'Valeur'])
    expect(wrapper.findAll('dd').map((dd) => plain(dd))).toEqual([
      'Sur place · Cotonou, Haie Vive',
      'Du 11 janvier au 9 février 2027',
      '60 000 F CFA',
    ])
    expect(text).toContain(
      'L’adresse exacte vous est donnée quand vous confirmez votre place. Vous fixez ensuite votre créneau avec le Producteur dans la conversation.',
    )
    expect(text).not.toContain('Booking')
  })

  it('à cheval sur deux années : les deux sont écrites', () => {
    const wrapper = mount(UgcMissionPrestation, {
      props: { mission: makeMission({ validity_starts_on: '2026-12-24', validity_ends_on: '2027-01-05' }) },
    })

    expect(plain(wrapper.get('[data-testid="prestation-period"]'))).toBe('Du 24 décembre 2026 au 5 janvier 2027')
  })

  it('à domicile : aucune adresse à recevoir, la Face donne la sienne', () => {
    const text = plain(mount(UgcMissionPrestation, { props: { mission: makeMission(AT_HOME) } }))

    expect(text).toContain('À domicile · Cotonou')
    expect(text).toContain('Le Producteur vient chez vous. Vous lui donnez votre adresse et fixez votre créneau dans la conversation.')
    expect(text).not.toContain('L’adresse exacte')
  })
})

describe('chiffres et livrables d’une mission prestation', () => {
  it('« Prestation offerte », jamais « Produit »', () => {
    const wrapper = mount(UgcMissionStats, {
      props: { valeurProduit: 60000, montantRemuneration: null, nombreVideos: 2, prestation: true },
    })

    expect(wrapper.get('[data-testid="ugc-stat-product"]').findAll('p').map(plain)).toEqual(['Prestation offerte', '60 000 F CFA'])
    expect(plain(wrapper)).not.toContain('Produit')
  })

  it('vidéo sur place sous 3 jours, avis sous 7 jours', () => {
    const wrapper = mount(UgcDeliverablesPreview, { props: { nombreVideos: 3, prestation: true } })
    const text = plain(wrapper)

    expect(wrapper.findAll('span.font-semibold').map(plain)).toEqual(['1. Vidéo sur place', '2. Vidéo Avis'])
    expect(text).toContain('3 jours après votre passage')
    expect(text).toContain('7 jours après la validation de la première')
    expect(text).toContain('+ 1 vidéo supplémentaire : détails dans le brief du Producteur')
    expect(text).not.toMatch(/unboxing|produit|—/i)
  })
})
