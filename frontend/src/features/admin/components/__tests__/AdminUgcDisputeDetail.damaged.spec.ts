import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AdminUgcDispute } from '../../services/adminUgcDisputesApi'
import AdminUgcDisputeDetail from '../AdminUgcDisputeDetail.vue'

// Produit abîmé ou différent sur la fiche admin (#314, maquette A5) : la photo et le message de la
// Face, à côté des photos d'envoi du Producteur et des photos de réception.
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
      deadlines_paused: true,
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

describe('AdminUgcDisputeDetail, produit abîmé ou différent', () => {
  it('montre les photos de la Face, son motif et son message, et les photos d’envoi du Producteur', () => {
    const page = show(makeDispute())

    const damage = page.get('[data-testid="ugc-dispute-damage-photos"]')
    expect(read(damage.text())).toContain('Photos du problème')
    expect(images(page, 'Photo du problème')).toEqual(['https://x/abime-1-grid.webp', 'https://x/abime-2-grid.webp'])
    expect(images(page, 'Produit envoyé')).toEqual(['https://x/envoi-1-grid.webp', 'https://x/envoi-2-grid.webp'])
    expect(images(page, 'Photo de réception')).toEqual(['https://x/recu-1-grid.webp'])

    const text = read(page.text())
    expect(text).toContain('Le produit est abîmé')
    expect(text).toContain(MESSAGE)
    expect(text).toContain('Délai de la FaceArrêté jusqu’à la décision')
  })

  it('les deux décisions viennent de l’API : clore et rendre, ou reprendre le deal', () => {
    const text = read(show(makeDispute()).text())

    expect(text).toContain('Clore et rendre 36 000 F CFA')
    expect(text).toContain('Le deal reprend')
    expect(text).toContain('pour sa vidéo Unboxing')
  })

  it('sans photos du problème (réponse d’avant #314) : pas de section', () => {
    const page = show(makeDispute({ type: 'reception_contested', damage_photos: undefined }))

    expect(page.find('[data-testid="ugc-dispute-damage-photos"]').exists()).toBe(false)
  })
})
