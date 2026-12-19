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

  /** Compte de la Face supprimé pendant le litige : la décision ou le retrait a clos le booking. */
  it.each<[string, Partial<UgcDispute>, string]>([
    ['contestation, raison à la Face', { outcome: 'favor_face' }, 'Un administrateur a donné raison à la Face'],
    ['produit non reçu', { type: 'product_not_received', outcome: 'favor_producer' }, 'Un administrateur vous a donné raison'],
    ['produit abîmé', { type: 'product_damaged', outcome: 'favor_producer' }, 'Un administrateur vous a donné raison'],
    ['fausse confirmation', { type: 'false_visit_confirmation', outcome: 'favor_face' }, 'Un administrateur a donné raison à la Face'],
    ['prestation non assurée', { type: 'prestation_not_provided', outcome: 'favor_producer' }, 'Un administrateur vous a donné raison'],
    ['contestation retirée', { status: 'withdrawn', outcome: null }, 'Vous avez retiré votre contestation'],
    ['signalement retiré', { type: 'false_visit_confirmation', status: 'withdrawn', outcome: null }, 'Vous avez retiré votre signalement'],
  ])('Face au compte supprimé, %s : le booking est clos, avec le montant', (_name, dispute, title) => {
    const shown = text(
      { ...dispute, face_gone_refund: 3000 },
      {
        otherName: null,
        dealState: 'ended',
        dealNoun: 'booking',
        reception: { at: '2026-12-16T09:00:00+00:00', unboxingDeadlineAt: '2026-12-23T09:00:00+00:00' },
      },
    )

    expect(shown).toContain(title)
    expect(shown).toContain('Le booking est clos : la Face a supprimé son compte. 3 000 F CFA ont été crédités sur votre portefeuille.')
    expect(shown).toContain('Voir mon portefeuille')
    expect(shown).not.toContain('rien ne change')
    expect(shown).not.toContain('Unboxing')
  })

  /** Compte de la Face supprimé, litige encore ouvert : plus aucune vidéo n'est attendue. */
  it.each<[string, Partial<UgcDispute>]>([
    ['contestation', {}],
    ['fausse confirmation', { type: 'false_visit_confirmation' }],
    ['produit non reçu', { type: 'product_not_received', is_author: false }],
    ['produit abîmé', { type: 'product_damaged', is_author: false }],
  ])('Face au compte supprimé, %s ouvert : elle ne livrera plus de vidéo', (_name, dispute) => {
    const shown = text(
      { ...dispute, status: 'open', outcome: null, resolved_at: null },
      { otherName: null, isOtherDeleted: true, dealState: 'active', dealNoun: 'booking' },
    )

    expect(shown).toContain('La Face a supprimé son compte : elle ne livrera plus de vidéo.')
    expect(shown).not.toContain('peut continuer')
    expect(shown).not.toContain('vidéo Avis')
    expect(shown).not.toContain('confirmera la réception')
  })

  it('Face toujours là, contestation ouverte : elle peut continuer à livrer', () => {
    const shown = text({ status: 'open', outcome: null, resolved_at: null }, { dealState: 'active' })

    expect(shown).toContain('Mariam peut continuer à livrer ses vidéos.')
    expect(shown).toContain('Vous ne pouvez pas valider sa vidéo Avis avant la décision.')
    expect(shown).not.toContain('supprimé son compte')
  })

  /** Compte de la Face supprimé : retirer clôt le booking, la fenêtre le dit avec le montant de l'API. */
  it.each<[string, Partial<UgcDispute>, string]>([
    ['contestation', {}, 'La Face a supprimé son compte\u00A0: retirer votre contestation clôt le booking.'],
    ['signalement', { type: 'false_visit_confirmation' }, 'La Face a supprimé son compte\u00A0: retirer votre signalement clôt le booking.'],
  ])('retrait, Face au compte supprimé, %s : la fenêtre annonce la clôture et le montant', async (_name, dispute, closure) => {
    text({ ...dispute, status: 'open', outcome: null, resolved_at: null, withdrawal_refund: 44000 }, { otherName: null, dealState: 'active', dealNoun: 'booking' })
    await wrapper.get('[data-testid="ugc-withdraw-btn"]').trigger('click')

    const shown = document.querySelector('#ugc-withdraw-text')?.textContent ?? ''
    expect(shown).toContain(`${closure} 44\u202F000\u00A0F\u00A0CFA seront crédités sur votre portefeuille.`)
    expect(shown).toContain('Ce retrait est définitif')
    expect(shown).not.toContain('vidéo Avis')
  })

  it('retrait, Face toujours là : la fenêtre promet la validation, sans montant', async () => {
    text({ status: 'open', outcome: null, resolved_at: null, withdrawal_refund: null }, { dealState: 'active' })
    await wrapper.get('[data-testid="ugc-withdraw-btn"]').trigger('click')

    const shown = document.querySelector('#ugc-withdraw-text')?.textContent ?? ''
    expect(shown).toContain('vous pourrez valider la vidéo Avis de Mariam.')
    expect(shown).not.toContain('crédités')
  })

  it('type inconnu : libellés du serveur, sans texte de contestation', () => {
    const shown = text(
      { type: 'type_a_venir', type_label: 'Litige à venir', status: 'open', status_label: 'Litige ouvert', is_author: false },
      { dealState: 'active' },
    )

    expect(shown).toContain('Litige à venir')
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
