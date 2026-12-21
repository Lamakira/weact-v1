import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { AdminUgcDispute } from '../../services/adminUgcDisputesApi'
import AdminUgcDisputeDetail from '../AdminUgcDisputeDetail.vue'

// Vidéos du deal sur la fiche admin d'un litige, retirées au Producteur comprises (#313, user story 74).
function photo(id: string) {
  return { id, position: 1, photo_url: `https://x/${id}.jpg`, grid_url: `https://x/${id}-grid.webp`, large_url: `https://x/${id}-large.webp` }
}

function makeDispute(overrides: Partial<AdminUgcDispute> = {}): AdminUgcDispute {
  return {
    id: 'litige-aicha',
    type: 'reception_contested',
    type_label: 'Réception contestée',
    status: 'open',
    status_label: 'Litige ouvert',
    opened_at: '2026-12-15T10:40:00+00:00',
    opened_by: 'producer',
    opened_by_name: 'Nala Cosmétiques',
    reason_label: 'Le produit est différent de celui envoyé',
    message: 'Les photos montrent un tube en plastique d’une autre marque.',
    message_erased: false,
    face: { id: 'face-1', display_name: 'Aïcha Dossou' },
    producer: { id: 'producer-1', display_name: 'Nala Cosmétiques' },
    deal: { kind: 'booking', kind_label: 'Booking', formula_label: 'UGC payant', id: 'booking-1', product_name: 'Coffret karité', product_value: 60000 },
    amounts: { paid: 44000, paid_note: null, held: 36000, held_note: null },
    shipment: {
      transporteur: 'Gozem',
      numero_suivi: 'GZ-48213',
      note_envoi: null,
      shipped_at: '2026-12-08T08:30:00+00:00',
      recu_le: '2026-12-14T09:20:00+00:00',
      step_label: 'Unboxing attendu',
      face_deadline_at: '2026-12-21T09:20:00+00:00',
    },
    product_photos: [photo('envoi-1'), photo('envoi-2')],
    reception_photos: [photo('recu-1')],
    options: [
      {
        outcome: 'favor_face',
        title: 'La Face a raison',
        action_label: 'Donner raison à la Face',
        closes_deal: false,
        refund_amount: 0,
        blocked_reason: null,
        summary: [
          { icon: 'check', lead: null, text: 'Le deal continue' },
          { icon: 'wallet', lead: null, text: 'Aucun mouvement d\'argent' },
        ],
        confirm: {
          title: 'Donner raison à Aïcha Dossou ?',
          consequences: [
            { icon: 'check', lead: null, text: 'Le deal continue. Les délais de la Face ne changent pas.' },
            { icon: 'wallet', lead: null, text: 'Aucun mouvement d\'argent.' },
          ],
          submit_label: 'Confirmer la réception',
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

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
})

describe('AdminUgcDisputeDetail, vidéos du deal', () => {
  it('montre chaque vidéo avec son type et son état, et la date du retrait au Producteur', () => {
    const page = show(makeDispute({
      status: 'resolved',
      options: [],
      videos: [
        {
          id: 'v1',
          kind_label: 'Unboxing',
          validation_status_label: 'Validée',
          validated_at: '2026-12-08T09:00:00+00:00',
          withdrawn_at: '2026-12-18T10:00:00+00:00',
          video_url: 'https://x/admin/v1/video?signature=a',
          thumbnail_url: 'https://x/admin/v1/thumbnail?signature=b',
        },
        {
          id: 'v2',
          kind_label: 'Avis',
          validation_status_label: 'En attente de validation',
          validated_at: null,
          withdrawn_at: null,
          video_url: 'https://x/admin/v2/video?signature=c',
          thumbnail_url: null,
        },
      ],
    }))

    const items = page.findAll('[data-testid="ugc-dispute-video"]')
    expect(items).toHaveLength(2)
    expect(items[0]!.text()).toContain('Unboxing')
    expect(items[0]!.text()).toContain('Validée')
    expect(items[0]!.text()).toContain('Retirée au Producteur le 18 déc. 2026 à 11:00')
    expect(items[0]!.get('video').attributes('src')).toBe('https://x/admin/v1/video?signature=a')
    expect(items[0]!.get('video').attributes('poster')).toBe('https://x/admin/v1/thumbnail?signature=b')
    expect(items[1]!.text()).toContain('En attente de validation')
    expect(items[1]!.text()).not.toContain('Retirée')
  })

  it("n'affiche pas la section sans vidéo", () => {
    const page = show(makeDispute({ videos: [] }))

    expect(page.find('[data-testid="ugc-dispute-videos"]').exists()).toBe(false)
  })
})
