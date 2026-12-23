import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ProducerCandidatureCard from '../ProducerCandidatureCard.vue'
import type { ProducerCandidature } from '../../types'

/** Une place de mission prestation vue par le Producteur (#341, maquette P2). Période du 11 janvier au 9 février 2027. */
function place(overrides: Record<string, unknown> = {}, tracking: Record<string, unknown> = {}): ProducerCandidature {
  return {
    id: 'c1', status: 'confirmed', status_label: 'Confirmée', message_motivation: null, created_at: '2027-01-02T10:00:00Z', conversation_id: 'conv',
    face: { id: 'f1', display_name: 'Inès Agbo', city: 'Cotonou', tarif_journalier: 50000 },
    release: null,
    shipment: {
      id: 's1', transporteur: null, numero_suivi: null, note_envoi: null, tunnel_status: 'awaiting_visit', tunnel_status_label: 'En attente de passage',
      shipped_at: null, recu_le: null, unboxing_deadline_at: null, avis_deadline_at: null, destinataire: null, reception_photos: [], created_at: '2027-01-06T09:00:00Z',
    },
    place: { accepted_at: '2027-01-05T09:00:00Z', confirmed_at: '2027-01-06T09:00:00Z', renounce_until: '2027-02-02', visit_until: '2027-02-09', closed: null, ...tracking },
    ...overrides,
  } as unknown as ProducerCandidature
}

const card = (candidature: ProducerCandidature) => mount(ProducerCandidatureCard, {
  props: { candidature, isUgcMission: true, ugcCompensationType: 'product', isPrestation: true, ugcProductName: 'Soin visage éclat 60 min' },
  global: { stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] }, Teleport: true } },
})
const pills = (wrapper: ReturnType<typeof card>) => wrapper.findAll('[data-testid="status-pill"]').map((pill) => pill.text())
const lines = (wrapper: ReturnType<typeof card>) => wrapper.findAll('[data-testid="candidature-place-lines"] li').map((line) => line.text())

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-20T10:00:00Z') })
})
afterEach(() => {
  vi.useRealTimers()
})

describe('ProducerCandidatureCard : place prestation', () => {
  it('en attente de passage : l’état une seule fois, ses dates, et pourquoi elle ne se libère plus', () => {
    const wrapper = card(place({ release_period_started: { starts_on: '2027-01-11', ends_on: '2027-02-09', closes_on: '2027-02-12' } }))

    expect(pills(wrapper)).toEqual(['En attente de passage'])
    expect(lines(wrapper)).toEqual(['Place confirmée le 6 janvier', 'Peut passer jusqu\'au 9 février'])
    expect(wrapper.get('[data-testid="release-period-started"]').text().replace(/\s/g, ' ')).toBe(
      'La période a commencé le 11 janvier : cette place ne peut plus être libérée. Si Inès Agbo ne vient pas, la place est fermée le 12 février.',
    )
    expect(wrapper.text()).toContain('Discuter')
    expect(wrapper.text()).not.toMatch(/Confirmée|[Pp]ostulé|[Tt]arif|[Pp]roduit|[Ee]nvoi/)
  })

  it('« Voir le passage » ouvre la carte du passage, sans répéter l’état', async () => {
    const wrapper = card(place({
      shipment: { ...place().shipment, tunnel_status: 'received', tunnel_status_label: 'Passage confirmé', recu_le: '2027-01-14T10:20:00Z', unboxing_deadline_at: '2027-01-17T10:20:00Z' },
    }))
    const toggle = wrapper.get('[data-testid="candidature-visit-toggle"]')

    expect(lines(wrapper)).toEqual(['Passée le 14 janvier à 11:20', 'Vidéo sur place attendue avant le 17 janvier à 11:20'])
    expect(toggle.text()).toBe('Voir le passage')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    expect(wrapper.find('[data-testid="ugc-visit-confirmed-card"]').exists()).toBe(false)

    await toggle.trigger('click')

    expect(toggle.text()).toBe('Masquer le passage')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    expect(wrapper.get('[data-testid="ugc-visit-confirmed-card"]').attributes('id')).toBe(toggle.attributes('aria-controls'))
    expect(pills(wrapper)).toEqual(['Passage confirmé'])
    // Sans droit donné par l'API (#340) : aucun bouton sans effet.
    expect(wrapper.find('[data-testid="ugc-false-visit-btn"]').exists()).toBe(false)
  })

  it('place close : la phrase neutre du serveur, aucune action ni étape restante', () => {
    const closed = { kind: 'no_visit', text: 'N\'a pas confirmé de passage avant la fin de la période', reopening: null, is_open: false }
    const wrapper = card(place({ status: 'cancelled', status_label: 'Annulée', face_ugc_available: false }, { closed }))

    expect(pills(wrapper)).toEqual(['Place fermée'])
    expect(lines(wrapper)).toEqual([closed.text])
    expect(wrapper.findAll('button')).toHaveLength(0)
    expect(wrapper.text()).not.toMatch(/suspen|indisponible|annulée|attente/i)
  })

  it('place close après le passage : la carte du passage reste lisible', async () => {
    const wrapper = card(place({
      status: 'cancelled', status_label: 'Annulée',
      shipment: { ...place().shipment, tunnel_status: 'overdue', tunnel_status_label: 'Délai dépassé', recu_le: '2027-01-14T10:20:00Z' },
    }, { closed: { kind: 'videos_missing', text: 'N\'a pas terminé ses vidéos', reopening: null, is_open: false } }))

    await wrapper.get('[data-testid="candidature-visit-toggle"]').trigger('click')

    expect(pills(wrapper)).toEqual(['Place fermée'])
    expect(wrapper.find('[data-testid="ugc-visit-avis-deadline"]').exists()).toBe(false)
    expect(wrapper.text()).not.toMatch(/suspen/i)
  })
})
