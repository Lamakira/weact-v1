import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ProducerCandidatureCard from '../ProducerCandidatureCard.vue'
import type { ProducerCandidature } from '../../types'

const NB = '\u00A0'
const REOPENS = 'La mission sera rouverte aux autres Faces.'

function card(overrides: Partial<ProducerCandidature>, compensation = 'hybrid') {
  const candidature = {
    id: 'cand-1',
    status: 'confirmed',
    status_label: 'Confirmée',
    message_motivation: null,
    created_at: '2026-12-01T10:00:00Z',
    conversation_id: null,
    face: { id: 'face-1', display_name: 'Aïcha Dossou', city: 'Cotonou' },
    ...overrides,
  } as ProducerCandidature
  return mount(ProducerCandidatureCard, {
    props: { candidature, isUgcMission: true, ugcCompensationType: compensation },
    global: {
      stubs: { RouterLink: { template: '<a><slot /></a>', props: ['to'] }, Teleport: true },
    },
  })
}

async function releaseText(overrides: Partial<ProducerCandidature>, compensation = 'hybrid'): Promise<string> {
  const wrapper = card(overrides, compensation)
  await wrapper.find('[data-testid="release-candidature-btn"]').trigger('click')
  return wrapper.find('[data-testid="release-dialog-text"]').text()
}

describe('ProducerCandidatureCard : libérer une place confirmée (#299)', () => {
  const amounts = { paid: 44000, refunded: 36000, kept: 8000 }
  const paid =
    'Cette Face a confirmé sa participation. Sa candidature sera annulée et elle sera prévenue. ' +
    `36\u202F000${NB}F${NB}CFA seront crédités sur votre portefeuille. ` +
    `WeAct garde 8\u202F000${NB}F${NB}CFA sur les 44\u202F000${NB}F${NB}CFA payés.`

  it('place payée : annonce les montants donnés par le serveur', async () => {
    expect(await releaseText({ release: { reopens_mission: false, amounts } })).toBe(paid)
  })

  it('place payée qui rouvre la mission : la fenêtre le dit', async () => {
    expect(await releaseText({ release: { reopens_mission: true, amounts } })).toBe(`${paid} ${REOPENS}`)
  })

  it('produit seul : la commission ne sera pas rendue', async () => {
    expect(await releaseText({ release: { reopens_mission: false, amounts: null } }, 'product')).toBe(
      'Cette Face a confirmé sa participation. Sa candidature sera annulée et elle sera prévenue. Votre commission de publication ne sera pas rendue.',
    )
  })

  it("Face acceptée : n'annonce la réouverture que si elle aura lieu", async () => {
    const accepted = { status: 'accepted' as const, status_label: 'Acceptée' }
    expect(await releaseText({ ...accepted, release: { reopens_mission: true, amounts } })).toContain('rouvrira la mission')
    expect(await releaseText({ ...accepted, release: { reopens_mission: false, amounts } })).not.toContain('rouvrira')
  })

  it('Face acceptée, place payée : mêmes montants que pour une Face confirmée', async () => {
    const accepted = { status: 'accepted' as const, status_label: 'Acceptée' }
    const text = await releaseText({ ...accepted, release: { reopens_mission: true, amounts } })

    expect(text).toContain(
      'Libérer sa place annulera sa candidature et rouvrira la mission aux autres Faces. ' +
        `36\u202F000${NB}F${NB}CFA seront crédités sur votre portefeuille. ` +
        `WeAct garde 8\u202F000${NB}F${NB}CFA sur les 44\u202F000${NB}F${NB}CFA payés.`,
    )
    expect(text).not.toContain('rembours')
  })

  it('Face acceptée, produit seul : aucun mot sur un remboursement', async () => {
    const accepted = { status: 'accepted' as const, status_label: 'Acceptée' }
    const text = await releaseText({ ...accepted, release: { reopens_mission: false, amounts: null } }, 'product')

    expect(text).toContain('Libérer sa place annulera sa candidature.')
    expect(text).not.toMatch(/rembours|crédit|rendu/)
  })

  it.each(['accepted', 'confirmed'] as const)('pas de bouton quand le serveur refuserait (%s)', (status) => {
    expect(card({ status, release: null }).find('[data-testid="release-candidature-btn"]').exists()).toBe(false)
  })
})
