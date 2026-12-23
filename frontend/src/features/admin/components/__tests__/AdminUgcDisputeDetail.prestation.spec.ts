import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AdminUgcDispute } from '../../services/adminUgcDisputesApi'
import AdminUgcDisputeDetail from '../AdminUgcDisputeDetail.vue'

// Litiges d'une prestation sur la fiche admin (#321, maquette A6) : pas de transporteur, une période
// de validité, la date du passage et ses photos. La fiche réutilise le litige abîmé de #314.
function photo(id: string) {
  return { id, position: 1, photo_url: `https://x/${id}.jpg`, grid_url: `https://x/${id}-grid.webp`, large_url: `https://x/${id}-large.webp` }
}

const MESSAGE = 'Un des deux pots est arrivé fendu.'

function makeDispute(overrides: Partial<AdminUgcDispute> = {}): AdminUgcDispute {
  return {
    id: 'litige-aicha',
    type: 'product_damaged',
    type_label: 'Produit abîmé ou différent',
    status: 'open',
    status_label: 'Litige ouvert',
    opened_at: '2026-12-19T09:05:00+00:00',
    opened_by: 'face',
    opened_by_name: 'Aïcha Dossou',
    reason_label: 'Le produit est abîmé',
    message: MESSAGE,
    message_erased: false,
    face: { id: 'face-1', display_name: 'Aïcha Dossou' },
    producer: { id: 'producer-1', display_name: 'Nala Cosmétiques' },
    deal: { kind: 'booking', kind_label: 'Booking', formula_label: 'UGC payant', id: 'booking-1', product_name: 'Coffret karité', product_value: 60000 },
    amounts: { paid: 44000, paid_note: null, held: 36000, held_note: null },
    shipment: {
      transporteur: 'Gozem',
      numero_suivi: 'GZ-48213',
      note_envoi: null,
      shipped_at: '2026-12-15T08:30:00+00:00',
      recu_le: '2026-12-18T09:05:00+00:00',
      step_label: 'Unboxing attendu',
      face_deadline_at: null,
    },
    product_photos: [photo('envoi-1'), photo('envoi-2')],
    reception_photos: [photo('recu-1')],
    damage_photos: [photo('abime-1'), photo('abime-2')],
    price_proofs: [],
    options: [
      {
        outcome: 'favor_face',
        title: 'La Face a raison',
        action_label: 'Clore et rendre 36 000 F CFA',
        closes_deal: true,
        refund_amount: 36000,
        blocked_reason: null,
        summary: [
          { icon: 'x', lead: null, text: 'Le deal est clos' },
          { icon: 'wallet', lead: '36 000 F CFA', text: 'rendus à Nala Cosmétiques' },
        ],
        confirm: {
          title: 'Donner raison à Aïcha Dossou ?',
          consequences: [{ icon: 'x', lead: null, text: "Le deal est clos. Aïcha Dossou n'est pas sanctionnée." }],
          submit_label: 'Clore et rendre 36 000 F CFA',
        },
      },
      {
        outcome: 'favor_producer',
        title: 'Le Producteur a raison',
        action_label: 'Donner raison au Producteur',
        closes_deal: false,
        refund_amount: 0,
        blocked_reason: null,
        summary: [
          { icon: 'check', lead: null, text: 'Le deal reprend' },
          { icon: 'clock', lead: '6 jours', text: 'pour sa vidéo Unboxing' },
          { icon: 'wallet', lead: null, text: "Aucun mouvement d'argent" },
        ],
        confirm: {
          title: 'Donner raison à Nala Cosmétiques ?',
          consequences: [{ icon: 'check', lead: null, text: 'Le deal reprend.' }],
          submit_label: 'Reprendre le deal',
        },
      },
    ],
    outcome: null,
    outcome_label: null,
    admin_note: null,
    resolved_by_name: null,
    resolved_at: null,
    withdrawn_at: null,
    ...overrides,
  }
}

const stub = { template: '<div />' }
const router = createRouter({
  history: createMemoryHistory(),
  routes: [
    ...['admin-face-detail', 'admin-producer-detail', 'admin-booking-detail', 'admin-mission-detail']
      .map((name) => ({ path: `/${name}/:id`, name, component: stub })),
    { path: '/admin/ugc/suspensions', name: 'admin-ugc-suspensions', component: stub },
  ],
})

let wrapper: VueWrapper | null = null

function show(dispute: AdminUgcDispute): VueWrapper {
  wrapper = mount(AdminUgcDisputeDetail, { props: { dispute }, global: { plugins: [router] } })
  return wrapper
}

const read = (text: string): string => text.replace(/\s+/g, ' ').trim()
const images = (page: VueWrapper, label: string): string[] =>
  page.findAll('img').filter((img) => (img.attributes('alt') ?? '').startsWith(label)).map((img) => img.attributes('src') ?? '')

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
})

describe('AdminUgcDisputeDetail, litiges d’une prestation', () => {
  const prestationDeal = {
    kind: 'booking' as const,
    kind_label: 'Booking',
    formula_label: 'UGC payant',
    id: 'booking-1',
    product_name: 'Soin visage éclat 60 min',
    product_value: 60000,
    nature: 'prestation' as const,
    validity_starts_on: '2026-12-24',
    validity_ends_on: '2027-01-05',
  }
  const visitShipment = {
    transporteur: null,
    numero_suivi: null,
    note_envoi: null,
    shipped_at: null,
    recu_le: '2026-12-26T09:20:00+00:00',
    step_label: 'Vidéo sur place attendue',
    face_deadline_at: null,
  }

  it('montre la période, le passage et ses photos, jamais un transporteur', () => {
    const page = show(makeDispute({
      type: 'false_visit_confirmation',
      type_label: 'Fausse confirmation de passage',
      opened_by: 'producer',
      reason_label: 'La Face n’est pas venue',
      deal: prestationDeal,
      shipment: visitShipment,
      damage_photos: [],
    }))
    const text = read(page.text())

    expect(text).toContain('Période de validitéDu 24 décembre 2026 au 5 janvier 2027')
    expect(text).toContain('Passage confirmé le')
    expect(text).toContain('Photos du passage')
    expect(text).not.toContain('Transporteur')
    expect(text).not.toContain('Expédié le')
    expect(images(page, 'Photo du passage')).toEqual(['https://x/recu-1-grid.webp'])
  })

  it('n’affiche pas de photos du passage quand la Face signale une prestation non assurée', () => {
    const page = show(makeDispute({
      type: 'prestation_not_provided',
      type_label: 'Prestation non assurée',
      reason_label: 'Le Producteur ne répond plus pour fixer un créneau',
      deal: prestationDeal,
      shipment: { ...visitShipment, recu_le: null, step_label: 'Passage attendu' },
      reception_photos: [],
      damage_photos: [],
    }))
    const text = read(page.text())

    expect(text).toContain('Le Producteur ne répond plus pour fixer un créneau')
    expect(text).not.toContain('Photos du passage')
  })

  // Place de mission (#340, maquettes A3 et A4) : ses mots sont écrits par l'écran autant que par l'API.
  it.each([
    ['false_visit_confirmation', 'Fausse confirmation de passage', 'La Face n’est pas venue', visitShipment, true],
    ['prestation_not_provided', 'Prestation non assurée', 'Le Producteur ne répond plus pour fixer un créneau', { ...visitShipment, recu_le: null, step_label: 'En attente de passage' }, false],
  ] as const)('place de mission, %s : aucun mot de produit ni de booking', (type, type_label, reason_label, shipment, visited) => {
    const page = show(makeDispute({
      type,
      type_label,
      reason_label,
      message: 'Aucun rendez-vous à son nom.',
      deal: { ...prestationDeal, kind: 'mission', kind_label: 'Mission', id: 'mission-1' } as AdminUgcDispute['deal'],
      shipment,
      damage_photos: [],
      product_photos: [],
      reception_photos: visited ? [photo('recu-1')] : [],
      options: [],
    }))
    const text = read(page.text())

    expect(text).toContain(type_label)
    expect(text).toContain('Période de validitéDu 24 décembre 2026 au 5 janvier 2027')
    expect(text).not.toMatch(/produit|colis|unboxing|booking|réception/i)
  })
})
