import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ProducerCandidatureCard from '../ProducerCandidatureCard.vue'
import type { CandidatureRelease, ProducerCandidature } from '../../types'

/** Libérer une place prestation (#337, maquette P3), ou lire pourquoi c'est trop tard (P2, « période commencée »). */
const plain = (text: string): string => text.replace(/\s+/g, ' ').trim()

const prestation: NonNullable<CandidatureRelease['prestation']> = {
  name: 'Soin visage éclat 60 min', open_until: null, closed_since: '2027-01-04', period_starts_on: '2027-01-11',
}

function card(overrides: Partial<ProducerCandidature>, compensation = 'product', isAtFaceHome = false) {
  return mount(ProducerCandidatureCard, {
    props: {
      candidature: {
        id: 'cand-1', status: 'confirmed', status_label: 'Confirmée', message_motivation: null,
        created_at: '2027-01-02T10:00:00Z', conversation_id: null,
        face: { id: 'face-1', display_name: 'Aïcha Dossou', city: 'Cotonou' },
        ...overrides,
      } as ProducerCandidature,
      isUgcMission: true,
      ugcCompensationType: compensation,
      isAtFaceHome,
    },
    global: { stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] }, Teleport: true } },
  })
}

async function openRelease(release: CandidatureRelease, overrides: Partial<ProducerCandidature> = {}, compensation = 'product') {
  const wrapper = card({ release, ...overrides }, compensation)
  await wrapper.get('[data-testid="release-candidature-btn"]').trigger('click')
  const text = (id: string): string => plain(wrapper.get(`[data-testid="${id}"]`).text())
  return { wrapper, text, points: wrapper.findAll('[role="dialog"] li').map((item) => plain(item.text())) }
}

describe('ProducerCandidatureCard : libérer une place prestation (#337)', () => {
  it('prestation seule, candidatures closes : la fenêtre de la maquette', async () => {
    const { wrapper, text, points } = await openRelease({ reopens_mission: false, amounts: null, prestation })

    expect(wrapper.findAll('[role="dialog"]')).toHaveLength(1)
    expect(plain(wrapper.get('[role="dialog"] h2').text())).toBe('Libérer la place de cette Face ?')
    expect(text('place-dialog-subtitle')).toBe('Soin visage éclat 60 min · Aïcha Dossou')
    expect(text('place-dialog-text')).toBe('Aïcha Dossou a confirmé sa place. Sa candidature sera annulée et elle sera prévenue.')
    expect(points).toEqual([
      'La place ne se rouvre pas : les candidatures sont closes depuis le 4 janvier.',
      'Votre commission de publication reste liée à la mission. Elle vous est rendue seulement si aucune Face ne vient.',
      'Vous ne pourrez plus libérer de place à partir du 11 janvier, début de la période.',
    ])
    expect(text('place-dialog-cancel')).toBe('Annuler')
    expect(text('place-dialog-confirm')).toBe('Confirmer la libération')
  })

  it('mission payante, candidatures ouvertes : les montants du serveur et la date limite', async () => {
    const { points } = await openRelease({
      reopens_mission: false,
      amounts: { paid: 44000, refunded: 36000, kept: 8000 },
      prestation: { ...prestation, open_until: '2027-01-04', closed_since: null },
    }, {}, 'hybrid')

    expect(points).toEqual([
      'La place est ouverte à une autre Face : les candidatures durent jusqu’au 4 janvier.',
      '36 000 F CFA seront crédités sur votre portefeuille WeAct. WeAct garde 8 000 F CFA sur les 44 000 F CFA payés.',
      'Vous ne pourrez plus libérer de place à partir du 11 janvier, début de la période.',
    ])
  })

  it('mission clôturée par le Producteur : aucune date inventée', async () => {
    const { points } = await openRelease({ reopens_mission: false, amounts: null, prestation: { ...prestation, closed_since: null } })

    expect(points[0]).toBe('La place ne se rouvre pas : les candidatures sont closes.')
  })

  it('Face retenue qui n’a pas encore confirmé', async () => {
    const { text } = await openRelease({ reopens_mission: false, amounts: null, prestation }, { status: 'accepted', status_label: 'Acceptée' })

    expect(text('place-dialog-text')).toBe('Aïcha Dossou n’a pas encore confirmé sa place. Sa candidature sera annulée et elle sera prévenue.')
  })

  it('confirmer envoie une seule libération et ferme la fenêtre', async () => {
    const { wrapper } = await openRelease({ reopens_mission: false, amounts: null, prestation })
    await wrapper.get('[data-testid="place-dialog-confirm"]').trigger('click')

    expect(wrapper.emitted('release')).toEqual([['cand-1']])
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
  })

  it('période commencée, à domicile : la Face n’a pas à venir', () => {
    const wrapper = card({ release: null, release_period_started: { starts_on: '2027-01-11', ends_on: '2027-02-09', closes_on: '2027-02-12' } }, 'product', true)

    expect(plain(wrapper.get('[data-testid="release-period-started"]').text())).toBe(
      'La période a commencé le 11 janvier : cette place ne peut plus être libérée. Si aucun passage n’est confirmé, la place est fermée le 12 février.',
    )
  })

  it('période commencée : la raison remplace le bouton', () => {
    const wrapper = card({ release: null, release_period_started: { starts_on: '2027-01-11', ends_on: '2027-02-09', closes_on: '2027-02-12' } })

    expect(wrapper.find('[data-testid="release-candidature-btn"]').exists()).toBe(false)
    expect(plain(wrapper.get('[data-testid="release-period-started"]').text())).toBe(
      'La période a commencé le 11 janvier : cette place ne peut plus être libérée. Si Aïcha Dossou ne vient pas, la place est fermée le 12 février.',
    )
  })

  it('période commencée, Face pas encore confirmée : aucune clôture annoncée', () => {
    const wrapper = card({ status: 'accepted', release: null, release_period_started: { starts_on: '2027-01-11', ends_on: '2027-02-09', closes_on: null } })

    expect(plain(wrapper.get('[data-testid="release-period-started"]').text())).toBe('La période a commencé le 11 janvier : cette place ne peut plus être libérée.')
  })

  it('mission produit : ni période ni nouvelle fenêtre', async () => {
    const { wrapper } = await openRelease({ reopens_mission: true, amounts: null })

    expect(wrapper.find('[data-testid="place-dialog-text"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="release-dialog-text"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="release-period-started"]').exists()).toBe(false)
  })
})
