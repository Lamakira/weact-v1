import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import ProducerCandidatureCard from '../ProducerCandidatureCard.vue'
import type { ProducerCandidature } from '../../types'

/** Passage confirmé sur une place de mission, vu par le Producteur (#336, maquette R3). */
const photo = (id: string, position: number) => ({
  id, url: `https://example.test/${id}.jpg`, thumbnail_url: null, large_url: null, original_url: null, position,
})

function place(id: string, shipment: Record<string, unknown> = {}, overrides: Partial<ProducerCandidature> = {}) {
  return {
    id, status: 'confirmed', status_label: 'Confirmée', message_motivation: null,
    created_at: '2027-01-02T10:00:00Z', conversation_id: null,
    face: { id: `face-${id}`, display_name: 'Aïcha Dossou', city: 'Cotonou' },
    shipment: {
      id: `s-${id}`, transporteur: null, numero_suivi: null, note_envoi: null, tunnel_status: 'received',
      tunnel_status_label: 'Passage confirmé', shipped_at: null, recu_le: '2027-01-14T10:20:00Z',
      unboxing_deadline_at: '2027-01-17T10:20:00Z', avis_deadline_at: null, destinataire: null,
      reception_photos: [photo('p1', 1), photo('p2', 2)], created_at: '2027-01-05T10:00:00Z', ...shipment,
    },
    ...overrides,
  } as unknown as ProducerCandidature
}

function card(candidature: ProducerCandidature, isPrestation = true) {
  return mount(ProducerCandidatureCard, {
    props: {
      candidature, isUgcMission: true, ugcCompensationType: 'product', isPrestation,
      ugcProductName: 'Soin visage éclat 60 min',
    },
    global: { stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] }, Teleport: true } },
  })
}
const plain = (text: string) => text.replace(/\s+/g, ' ')

describe('ProducerCandidatureCard : passage confirmé', () => {
  it('à domicile, le signalement ne dit pas que la Face devait venir', () => {
    const candidature = place('1', {}, { ugc_dispute: { disputes: [], false_visit: { allowed: true, deadline_at: null, blocked_reason: null } } } as unknown as Partial<ProducerCandidature>)
    const wrapper = mount(ProducerCandidatureCard, {
      props: { candidature, isUgcMission: true, isPrestation: true, isAtFaceHome: true },
      global: { stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] }, Teleport: true } },
    })

    expect(plain(wrapper.get('[data-testid="ugc-false-visit-zone"]').text())).toContain('Le passage n’a pas eu lieu, ou ces photos ne viennent pas de votre prestation ?')
  })

  it('dit quand la Face est passée, avec ses photos et les échéances des vidéos', () => {
    const wrapper = card(place('1'))
    const visit = wrapper.get('[data-testid="ugc-visit-confirmed-card"]')

    expect(plain(visit.text())).toContain('Aïcha a confirmé son passage le 14 janvier')
    expect(plain(visit.text())).toContain('Soin visage éclat 60 min · Mission prestation')
    expect(visit.findAll('img')).toHaveLength(2)
    expect(visit.get('[data-testid="ugc-visit-on-site-deadline"]').text()).toContain('17 janvier')
    expect(wrapper.text()).not.toMatch(/produit|booking|unboxing/i)
    // Sans droit donné par l'API (#340) : aucun bouton sans effet.
    expect(visit.findAll('[data-testid="ugc-false-visit-btn"]')).toHaveLength(0)
    // L'état du passage n'est écrit qu'une fois.
    expect(wrapper.find('[data-testid="candidature-shipment-info"]').exists()).toBe(false)
  })

  it('deux places sur la même page ont chacune leur titre', () => {
    const page = mount(() => ['1', '2'].map((id) => h(ProducerCandidatureCard, { candidature: place(id), isUgcMission: true, isPrestation: true })), {
      global: { stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] }, Teleport: true } },
    })
    const ids = page.findAll('[data-testid="ugc-visit-confirmed-card"]').map((visit) => visit.attributes('aria-labelledby'))

    expect(new Set(ids).size).toBe(2)
  })

  it('avant le passage : l’étape seule', () => {
    const wrapper = card(place('1', {
      tunnel_status: 'awaiting_visit', tunnel_status_label: 'En attente de passage', recu_le: null,
      unboxing_deadline_at: null, reception_photos: [],
    }))

    expect(wrapper.find('[data-testid="ugc-visit-confirmed-card"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="candidature-shipment-info"]').text()).toBe('En attente de passage')
  })

  it('place libérée après le passage : plus d’échéance', () => {
    const wrapper = card(place('1', { tunnel_status: 'suspended', tunnel_status_label: 'Suspendu' }, { status: 'cancelled', status_label: 'Annulée' }))
    const visit = wrapper.get('[data-testid="ugc-visit-confirmed-card"]')

    expect(visit.text()).toContain('Annulée')
    expect(visit.text()).not.toContain('Suspendu')
    expect(visit.find('[data-testid="ugc-visit-avis-deadline"]').exists()).toBe(false)
  })

  it('mission produit : les photos du produit reçu, inchangées', () => {
    const wrapper = card(place('1', { transporteur: 'DHL', numero_suivi: 'X1' }), false)

    expect(wrapper.find('[data-testid="ugc-visit-confirmed-card"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Photos du produit reçu')
  })
})
