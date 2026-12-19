import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import UgcVisitConfirmedCard from '../UgcVisitConfirmedCard.vue'
import type { Shipment } from '../ugc'

/**
 * Passage confirmé, côté Producteur (#320, maquette P3) : qui est passé et quand, les photos, les
 * échéances des vidéos. Jamais la réponse de la Face à la question de valeur.
 */
function visitedShipment(overrides: Partial<Shipment> = {}): Shipment {
  return {
    id: 'shipment-uuid-1',
    transporteur: null,
    numero_suivi: null,
    note_envoi: null,
    tunnel_status: 'received',
    tunnel_status_label: 'Passage confirmé',
    shipped_at: null,
    recu_le: '2026-12-23T10:20:00+00:00',
    unboxing_deadline_at: '2026-12-26T10:20:00+00:00',
    avis_deadline_at: null,
    destinataire: null,
    reception_photos: [
      { id: 'p1', url: 'https://example.test/1.jpg', thumbnail_url: null, large_url: null, original_url: null, position: 1 },
      { id: 'p2', url: 'https://example.test/2.jpg', thumbnail_url: null, large_url: null, original_url: null, position: 2 },
    ] as unknown as Shipment['reception_photos'],
    created_at: '2026-12-20T10:00:00+00:00',
    ...overrides,
  }
}

function mountCard(shipment: Shipment) {
  return mount(UgcVisitConfirmedCard, {
    props: { shipment, faceName: 'Aïcha', prestationName: 'Soin visage éclat 60 min' },
  })
}

describe('UgcVisitConfirmedCard', () => {
  it('says who came and when, with the label and the photos of the visit', () => {
    const text = mountCard(visitedShipment()).text()

    // 10:20 UTC = 11:20 au Bénin.
    expect(text).toContain('Aïcha a confirmé son passage le 23 décembre')
    expect(text).toContain('11:20')
    expect(text).toContain('Soin visage éclat 60 min · Booking prestation')
    expect(text).toContain('Passage confirmé')
    expect(text).toContain('Photos du passage')
  })

  it('shows the on-site video deadline from the server and the review rule', () => {
    const wrapper = mountCard(visitedShipment())

    expect(wrapper.get('[data-testid="ugc-visit-on-site-deadline"]').text()).toContain('Avant le 26 décembre')
    expect(wrapper.get('[data-testid="ugc-visit-avis-deadline"]').text()).toBe('7\u00A0jours après la validation de la vidéo sur place')
  })

  it('never shows the answer of the Face to the value question', () => {
    const text = mountCard(visitedShipment()).text()

    expect(text).not.toContain('Valeur annoncée')
    expect(text).not.toContain('a répondu')
  })

  it('shows the review deadline once the on-site video is validated', () => {
    const wrapper = mountCard(
      visitedShipment({ tunnel_status: 'avis_pending', tunnel_status_label: 'Avis attendu', avis_deadline_at: '2027-01-02T14:00:00+00:00' }),
    )

    expect(wrapper.find('[data-testid="ugc-visit-on-site-deadline"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="ugc-visit-avis-deadline"]').text()).toContain('Avant le 2 janvier')
  })

  it('dit l’Avis envoyé, à valider, pendant sa validation', () => {
    const wrapper = mountCard(
      visitedShipment({ tunnel_status: 'avis_in_review', tunnel_status_label: 'Avis en validation', avis_deadline_at: '2027-01-02T14:00:00+00:00' }),
    )

    expect(wrapper.get('[data-testid="ugc-visit-avis-deadline"]').text()).toBe('Envoyé, à valider')
  })

  it('shows no deadline once the deal is completed', () => {
    const wrapper = mountCard(visitedShipment({ tunnel_status: 'completed', tunnel_status_label: 'Terminé' }))

    expect(wrapper.find('[data-testid="ugc-visit-avis-deadline"]').exists()).toBe(false)
  })

  it('renders nothing before the visit', () => {
    const wrapper = mountCard(visitedShipment({ tunnel_status: 'awaiting_visit', recu_le: null, unboxing_deadline_at: null }))

    expect(wrapper.find('[data-testid="ugc-visit-confirmed-card"]').exists()).toBe(false)
  })
})
