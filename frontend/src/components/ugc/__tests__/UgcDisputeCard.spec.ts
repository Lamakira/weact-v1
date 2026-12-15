import { afterEach, describe, expect, it } from 'vitest'
import { mount, RouterLinkStub, type VueWrapper } from '@vue/test-utils'
import UgcDisputeCard from '../UgcDisputeCard.vue'
import type { UgcDispute } from '../ugcDispute'
import { ofName, type DisputeReader } from '../ugcDisputeText'

/** Cas de la carte que la page booking ne montre pas : missions, deal suspendu, produit non reçu. */

const base: UgcDispute = {
  id: 'litige-1',
  type: 'reception_contested',
  type_label: 'Réception contestée',
  status: 'resolved',
  status_label: 'Litige tranché',
  opened_by: 'producer',
  is_author: true,
  reason: 'other',
  reason_label: 'Autre',
  opened_at: '2026-12-15T10:40:00+00:00',
  withdrawn_at: null,
  resolved_at: '2026-12-16T09:00:00+00:00',
  outcome: 'favor_producer',
  admin_note: null,
  amounts: null,
  place: null,
}

const producer: DisputeReader = {
  role: 'producer',
  otherName: 'Mariam',
  dealState: 'closed',
  dealNoun: 'deal',
  uploadDeadlineAt: null,
  expectedAmount: null,
}

let wrapper: VueWrapper
afterEach(() => wrapper.unmount())

function text(dispute: Partial<UgcDispute>, reader: Partial<DisputeReader> = {}, missionTo: string | null = null): string {
  wrapper = mount(UgcDisputeCard, {
    props: { dispute: { ...base, ...dispute }, reader: { ...producer, ...reader }, missionTo },
    global: { stubs: { RouterLink: RouterLinkStub } },
  })
  return wrapper.text().replace(/\s+/g, ' ')
}

describe('UgcDisputeCard', () => {
  it('mission produit seul : place rouverte, et pourquoi la commission n’est pas rendue', () => {
    const shown = text(
      {
        amounts: { refunded: 0, already_refunded: 0, kept: null, paid: null },
        place: { reopened: true, apply_until: '2026-12-20' },
      },
      {},
      '/producer/missions/m1',
    )

    expect(shown).toContain("La place de Mariam est rouverte : d'autres Faces peuvent postuler jusqu'au 20 décembre 2026.")
    expect(shown).toContain("La commission de la mission couvre toutes les places, elle n'est donc pas rendue.")
    expect(shown).toContain('Voir la mission')
    expect(shown).not.toContain('portefeuille')
  })

  it('mission payante : argent rendu, place libérée sans nouvelles candidatures', () => {
    const shown = text({
      amounts: { refunded: 36000, already_refunded: 0, kept: 8000, paid: 44000 },
      place: { reopened: false, apply_until: null },
    })

    expect(shown).toContain('36 000 F CFA ont été crédités sur votre portefeuille le 16 décembre 2026.')
    expect(shown).toContain('La place de Mariam est libérée. La mission ne reçoit plus de candidatures.')
  })

  it('deal suspendu : la réception est confirmée, sans dire que le deal continue', () => {
    const shown = text({ outcome: 'favor_face' }, { dealState: 'suspended' })

    expect(shown).toContain('La réception est confirmée. Le deal est suspendu.')
    expect(shown).not.toContain('continue')
  })

  it('deal déjà terminé : une décision pour le Producteur ne promet rien', () => {
    expect(text({}, { dealState: 'ended' })).toContain('Le deal était déjà terminé : rien ne change.')
  })

  it('produit non reçu : libellés du serveur, sans texte de contestation', () => {
    const shown = text(
      { type: 'product_not_received', type_label: 'Produit non reçu', status: 'open', status_label: 'Litige ouvert', is_author: false },
      { dealState: 'active' },
    )

    expect(shown).toContain('Produit non reçu')
    expect(shown).not.toContain('contest')
    expect(wrapper.find('[data-testid="ugc-withdraw-btn"]').exists()).toBe(false)
  })
})

describe('ofName', () => {
  it.each([
    ['Aïcha', "d'Aïcha"],
    ['Élodie', "d'Élodie"],
    ['Nala', 'de Nala'],
    ['Yasmine', 'de Yasmine'],
    ['cette Face', 'de cette Face'],
  ])('%s', (name, expected) => {
    expect(ofName(name)).toBe(expected)
  })
})
