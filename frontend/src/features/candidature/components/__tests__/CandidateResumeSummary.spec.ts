import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import CandidateResumeSummary from '../CandidateResumeSummary.vue'
import type { CandidateFullProfile } from '../../types'

function createCandidate(overrides: Partial<CandidateFullProfile> = {}): CandidateFullProfile {
  return {
    id: 1,
    nom: 'Doe',
    prenom: 'John',
    username: 'johndoe',
    sexe: 'homme',
    sexe_label: 'Homme',
    age: 30,
    nationalite: 'Béninoise',
    langues: ['Français', 'Anglais'],
    profile_photo_url: null,
    thumbnail_url: null,
    presentation_video_url: null,
    presentation_video_thumbnail_url: null,
    bio: 'Acteur passionné avec 5 ans d\'expérience.',
    ville: 'Cotonou',
    pays: 'Bénin',
    formatted_location: 'Cotonou, Bénin',
    taille: 175,
    poids: 70,
    categories: [{ value: 'acteur', label: 'Acteur' }],
    niches: [{ value: 'cinema', label: 'Cinéma' }],
    tarif_horaire: 50000,
    tarif_journalier: 200000,
    formatted_tarif_horaire: '50 000 FCFA',
    formatted_tarif_journalier: '200 000 FCFA',
    is_available: true,
    availability_badge: 'Disponible',
    availability_badge_color: 'green',
    profile_completion_percentage: 100,
    profile_completion_is_complete: true,
    average_rating: 4.5,
    ratings_count: 10,
    experiences: [],
    photos: [],
    ...overrides,
  }
}

function mountComponent(candidate: CandidateFullProfile = createCandidate()) {
  return mount(CandidateResumeSummary, {
    props: { candidate },
  })
}

describe('CandidateResumeSummary', () => {
  it('renders the component with RÉSUMÉ title', () => {
    const wrapper = mountComponent()

    expect(wrapper.find('[data-testid="candidate-resume-summary"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="resume-title"]').text()).toBe('Résumé')
  })

  it('displays all fields with values when candidate has full data', () => {
    const wrapper = mountComponent()

    expect(wrapper.find('[data-testid="resume-sexe"]').text()).toContain('Homme')
    expect(wrapper.find('[data-testid="resume-age"]').text()).toContain('30 ans')
    expect(wrapper.find('[data-testid="resume-taille"]').text()).toContain('175 cm')
    expect(wrapper.find('[data-testid="resume-nationalite"]').text()).toContain('Béninoise')
    expect(wrapper.find('[data-testid="resume-langues"]').text()).toContain('Français, Anglais')
    expect(wrapper.find('[data-testid="resume-pays"]').text()).toContain('Bénin')
    expect(wrapper.find('[data-testid="resume-talents"]').text()).toContain('Acteur')
  })

  it('displays "Non renseigné" for missing optional fields', () => {
    const wrapper = mountComponent(
      createCandidate({
        sexe_label: null,
        age: null,
        taille: null,
        nationalite: null,
        langues: null,
        pays: null,
        categories: [],
      }),
    )

    expect(wrapper.find('[data-testid="resume-sexe"]').text()).toContain('Non renseigné')
    expect(wrapper.find('[data-testid="resume-age"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="resume-taille"]').text()).toContain('Non renseignée')
    expect(wrapper.find('[data-testid="resume-nationalite"]').text()).toContain('Non renseigné')
    expect(wrapper.find('[data-testid="resume-langues"]').text()).toContain('Non renseigné')
    expect(wrapper.find('[data-testid="resume-pays"]').text()).toContain('Non renseigné')
    expect(wrapper.find('[data-testid="resume-talents"]').text()).toContain('Non renseigné')
  })

  it('displays bio when present', () => {
    const wrapper = mountComponent()

    expect(wrapper.find('[data-testid="resume-bio-text"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="resume-bio-text"]').text()).toContain(
      'Acteur passionné avec 5 ans',
    )
    expect(wrapper.find('[data-testid="resume-bio-empty"]').exists()).toBe(false)
  })

  it('displays "Non renseigné" for missing bio', () => {
    const wrapper = mountComponent(createCandidate({ bio: null }))

    expect(wrapper.find('[data-testid="resume-bio-empty"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="resume-bio-empty"]').text()).toContain('Non renseigné')
    expect(wrapper.find('[data-testid="resume-bio-text"]').exists()).toBe(false)
  })

  it('displays multiple categories as comma-separated talents', () => {
    const wrapper = mountComponent(
      createCandidate({
        categories: [
          { value: 'acteur', label: 'Acteur' },
          { value: 'mannequin', label: 'Mannequin' },
        ],
      }),
    )

    expect(wrapper.find('[data-testid="resume-talents"]').text()).toContain('Acteur, Mannequin')
  })

  it('displays multiple languages as comma-separated', () => {
    const wrapper = mountComponent(
      createCandidate({
        langues: ['Français', 'Anglais', 'Fon'],
      }),
    )

    expect(wrapper.find('[data-testid="resume-langues"]').text()).toContain(
      'Français, Anglais, Fon',
    )
  })

  it('treats empty langues array as "Non renseigné"', () => {
    const wrapper = mountComponent(createCandidate({ langues: [] }))

    expect(wrapper.find('[data-testid="resume-langues"]').text()).toContain('Non renseigné')
  })

  it('range les champs sur deux colonnes, sans case vide quand ils sont en nombre impair', () => {
    const wrapper = mountComponent()
    expect(wrapper.get('[data-testid="resume-fields"]').classes()).toContain('sm:grid-cols-2')
    expect(wrapper.get('[data-testid="resume-talents"]').classes()).toContain('sm:col-span-2')

    const noAge = mountComponent(createCandidate({ age: null }))
    expect(noAge.get('[data-testid="resume-talents"]').classes()).not.toContain('sm:col-span-2')
  })

  it('la biographie prend toute la largeur sans tarifs', () => {
    const wrapper = mountComponent()
    expect(wrapper.get('[data-testid="resume-bio-section"]').classes()).toContain('sm:col-span-2')

    const withTarifs = mount(CandidateResumeSummary, {
      props: { candidate: createCandidate(), tarifJournalier: '25 000 F CFA' },
    })
    expect(withTarifs.get('[data-testid="resume-bio-section"]').classes()).not.toContain('sm:col-span-2')
  })

  it('nomme la stature et le pays de résidence', () => {
    const wrapper = mountComponent()

    expect(wrapper.get('[data-testid="resume-taille"]').text()).toContain('Stature')
    expect(wrapper.get('[data-testid="resume-taille"]').text()).not.toContain('Taille')
    expect(wrapper.get('[data-testid="resume-pays"]').text()).toContain('Pays de résidence')
  })

  it('affiche les tailles renseignées sur une ligne Vêtements pleine largeur', () => {
    const wrapper = mountComponent(
      createCandidate({
        taille_tshirt: 'M',
        taille_veste: 'L',
        taille_pantalon: 40,
        pointure: 42,
      }),
    )

    const row = wrapper.get('[data-testid="resume-vetements"]')
    expect(row.text()).toContain('Vêtements')
    expect(row.text()).toContain('T-shirt M · Veste L · Pantalon 40 · Pointure 42')
    expect(row.classes()).toContain('sm:col-span-2')
  })

  it('ne liste que les tailles renseignées', () => {
    const wrapper = mountComponent(createCandidate({ taille_tshirt: 'M', pointure: 42 }))

    const text = wrapper.get('[data-testid="resume-vetements"]').text()
    expect(text).toContain('T-shirt M · Pointure 42')
    expect(text).not.toContain('Veste')
    expect(text).not.toContain('Pantalon')
  })

  it('cache la ligne Vêtements sans aucune taille, ou pour le profil invité', () => {
    expect(mountComponent().find('[data-testid="resume-vetements"]').exists()).toBe(false)
    expect(
      mountComponent(
        createCandidate({ taille_tshirt: null, taille_veste: null, taille_pantalon: null, pointure: null }),
      ).find('[data-testid="resume-vetements"]').exists(),
    ).toBe(false)
  })

  it('affiche la ligne UGC avec le minimum formaté quand la préférence « payants uniquement » est active', () => {
    const wrapper = mountComponent(createCandidate({ ugc_paid_only: true, ugc_paid_only_min_amount: 5000 }))

    const row = wrapper.get('[data-testid="resume-ugc"]')
    expect(row.text()).toContain('UGC')
    expect(row.text().replace(/\u00A0|\u202F/g, ' ')).toContain('Payants uniquement, à partir de 5 000 F CFA')
    expect(row.classes()).toContain('sm:col-span-2')
  })

  it('cache la ligne UGC sans préférence active, sans montant, ou pour le profil invité', () => {
    expect(mountComponent().find('[data-testid="resume-ugc"]').exists()).toBe(false)
    expect(
      mountComponent(createCandidate({ ugc_paid_only: false, ugc_paid_only_min_amount: 5000 }))
        .find('[data-testid="resume-ugc"]').exists(),
    ).toBe(false)
    expect(
      mountComponent(createCandidate({ ugc_paid_only: true, ugc_paid_only_min_amount: null }))
        .find('[data-testid="resume-ugc"]').exists(),
    ).toBe(false)
  })

  it('compte le dernier champ impair hors ligne Vêtements, sans case vide', () => {
    const sizes = { taille_tshirt: 'M' }

    // 7 champs en colonnes : Talents (le dernier) prend la largeur, Vêtements aussi.
    const odd = mountComponent(createCandidate(sizes))
    expect(odd.get('[data-testid="resume-talents"]').classes()).toContain('sm:col-span-2')
    expect(odd.get('[data-testid="resume-vetements"]').classes()).toContain('sm:col-span-2')

    // 6 champs en colonnes (sans âge) : Talents reste en colonne, Vêtements en pleine largeur.
    const even = mountComponent(createCandidate({ ...sizes, age: null }))
    expect(even.get('[data-testid="resume-talents"]').classes()).not.toContain('sm:col-span-2')
    expect(even.get('[data-testid="resume-vetements"]').classes()).toContain('sm:col-span-2')
  })

  it('élargit la colonne des libellés pour « Pays de résidence »', () => {
    const wrapper = mountComponent()

    const label = wrapper.get('[data-testid="resume-pays"] span.font-medium')
    expect(label.classes()).toContain('w-32')
  })
})
