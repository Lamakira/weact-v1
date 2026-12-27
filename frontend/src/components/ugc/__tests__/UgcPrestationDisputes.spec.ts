import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import UgcDisputeFormDialog from '../UgcDisputeFormDialog.vue'
import UgcVisitConfirmedCard from '../UgcVisitConfirmedCard.vue'
import UgcVisitConfirmDialog from '../UgcVisitConfirmDialog.vue'
import UgcDisputeCard from '../UgcDisputeCard.vue'
import { disputeStatement, type DisputeReader } from '../ugcDisputeText'
import type { Shipment } from '../ugc'
import type { UgcDispute } from '../ugcDispute'

/**
 * Litiges d'un booking prestation (#321) : formulaires P4 (fausse confirmation, Producteur) et F6
 * (prestation non assurée, Face), bouton « Signaler » de la carte P3, ligne de F2, carte du litige.
 * Les dates viennent de l'API ; aucune n'est calculée ici.
 */
let wrapper: VueWrapper | null = null

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
  document.body.innerHTML = ''
})

const NBSP = '\u00A0'
const normalize = (text: string): string => text.replace(/[\u00A0\u202F]/g, ' ').replace(/\s+/g, ' ')

function mountForm(kind: 'false_visit' | 'not_provided', atHome = false) {
  wrapper = mount(UgcDisputeFormDialog, {
    props: {
      isOpen: false,
      subtitle: 'Soin visage éclat 60 min · Aïcha Dossou',
      faceName: 'Aïcha',
      prestation: {
        kind,
        otherName: kind === 'false_visit' ? 'Aïcha' : 'Spa Lumière',
        // Période finie le 5 janvier 2027 ; signalement possible encore 48 h.
        deadlineAt: kind === 'false_visit' ? '2026-12-29T09:20:00+00:00' : '2027-01-07T23:00:00+00:00',
        atHome,
      },
      isSubmitting: false,
      serverErrors: { reason: null, message: null },
      failure: null,
    },
    attachTo: document.body,
  })
  return wrapper
}

async function open(w: VueWrapper): Promise<string> {
  await w.setProps({ isOpen: true })
  await nextTick()
  return normalize(document.body.textContent ?? '')
}

describe('UgcDisputeFormDialog, fausse confirmation de passage (P4)', () => {
  it('names the Face in the first reason and keeps her delays', async () => {
    const text = await open(mountForm('false_visit'))

    expect(text).toContain('Signaler une fausse confirmation')
    expect(text).toContain('Quel est le problème ?')
    expect(text).toContain('Aïcha n’est pas venue')
    expect(text).toContain('Ces photos ne viennent pas de chez nous')
    expect(text).toContain('Seul l\'administrateur lit ce message ; Aïcha verra le motif.')
    expect(text).toContain('Aïcha peut continuer à livrer ses vidéos. Ses délais ne changent pas.')
    expect(text).toContain('Vous ne pouvez faire ce signalement qu’une seule fois pour ce deal.')
    expect(text).toContain('Envoyer le signalement')
    expect(document.querySelector('input[type="file"]')).toBeNull()
  })

  it('à domicile : la Face n’avait pas à venir, le Producteur se déplace', async () => {
    const text = await open(mountForm('false_visit', true))

    expect(text).toContain('Le passage n’a pas eu lieu')
    expect(text).toContain('Ces photos ne viennent pas de notre prestation')
    expect(text).not.toMatch(/n’est pas venue|de chez nous/)
  })

  it('sends the reason code and the trimmed message', async () => {
    const w = mountForm('false_visit')
    await open(w)
    ;(document.querySelector('[data-testid="ugc-dispute-form-reason-face_did_not_come"]') as HTMLInputElement).click()
    const textarea = document.querySelector('[data-testid="ugc-dispute-form-message"]') as HTMLTextAreaElement
    textarea.value = '  Aucun rendez-vous à son nom.  '
    textarea.dispatchEvent(new Event('input'))
    await nextTick()
    ;(document.querySelector('[data-testid="ugc-false-visit-submit"]') as HTMLButtonElement).click()

    expect(w.emitted('submit-prestation')).toEqual([[{ reason: 'face_did_not_come', message: 'Aucun rendez-vous à son nom.' }]])
    expect(w.emitted('submit')).toBeUndefined()
  })

  it('asks for a reason before sending', async () => {
    const w = mountForm('false_visit')
    await open(w)
    const textarea = document.querySelector('[data-testid="ugc-dispute-form-message"]') as HTMLTextAreaElement
    textarea.value = 'Message'
    textarea.dispatchEvent(new Event('input'))
    await nextTick()
    ;(document.querySelector('[data-testid="ugc-false-visit-submit"]') as HTMLButtonElement).click()
    await nextTick()

    expect(w.emitted('submit-prestation')).toBeUndefined()
    expect(document.body.textContent).toContain('Choisissez un motif.')
  })
})

describe('UgcDisputeFormDialog, prestation non assurée (F6)', () => {
  it('lists the four reasons and the end of the period from the API', async () => {
    const text = await open(mountForm('not_provided'))

    expect(text).toContain('Signaler une prestation non assurée')
    expect(text).toContain('Que s’est-il passé ?')
    for (const label of [
      'Le Producteur n’a pas pu me recevoir',
      'Le Producteur ne répond plus pour fixer un créneau',
      'L’établissement était fermé',
      'Autre',
    ]) {
      expect(text).toContain(label)
    }
    expect(text).toContain('Seul l\'administrateur lit ce message ; Spa Lumière verra le motif.')
    expect(text).toContain('Un administrateur vérifie avec vous et Spa Lumière, puis tranche.')
    // Contrat A3 : jusqu'à 48 h après la fin de la période, à 00:00 au Bénin.
    expect(text).toContain('Possible jusqu\'au 7 janvier 2027, 48 h après la fin de la période de validité.')
  })
})

it('prestation non assurée à domicile : le Producteur n’est pas venu, aucun établissement', async () => {
  const text = await open(mountForm('not_provided', true))

  expect(text).toContain('Le Producteur n’est pas venu')
  expect(text).toContain('Le Producteur ne répond plus pour fixer un créneau')
  expect(text).not.toMatch(/me recevoir|établissement/)
})

function visited(overrides: Partial<Shipment> = {}): Shipment {
  return {
    id: 'shipment-1',
    transporteur: null,
    numero_suivi: null,
    note_envoi: null,
    tunnel_status: 'received',
    tunnel_status_label: 'Passage confirmé',
    shipped_at: null,
    recu_le: '2026-12-26T09:20:00+00:00',
    unboxing_deadline_at: '2026-12-29T09:20:00+00:00',
    avis_deadline_at: null,
    destinataire: null,
    reception_photos: [],
    created_at: '2026-12-20T10:00:00+00:00',
    ...overrides,
  } as Shipment
}

describe('UgcVisitConfirmedCard, fausse confirmation (P3)', () => {
  const mountCard = (falseVisit: { allowed: boolean; deadline_at: string | null; blocked_reason: string | null } | null, atHome = false) =>
    mount(UgcVisitConfirmedCard, {
      props: { shipment: visited(), faceName: 'Aïcha', prestationName: 'Soin visage éclat 60 min', falseVisit, atHome },
    })

  it('offers to report until the deadline given by the API', async () => {
    const card = mountCard({ allowed: true, deadline_at: '2026-12-29T09:20:00+00:00', blocked_reason: null })
    const text = normalize(card.text())

    // 09:20 UTC = 10:20 au Bénin.
    expect(text).toContain('Aïcha n’est pas venue, ou ces photos ne viennent pas de chez vous ?')
    expect(text).toContain('Vous pouvez le signaler jusqu’au 29 décembre à 10:20.')
    await card.get('[data-testid="ugc-false-visit-btn"]').trigger('click')
    expect(card.emitted('report-false-visit')).toHaveLength(1)
  })

  it('à domicile : les photos ne viennent pas de la prestation, pas « de chez vous »', () => {
    const text = normalize(mountCard({ allowed: true, deadline_at: null, blocked_reason: null }, true).text())

    expect(text).toContain('Le passage n’a pas eu lieu, ou ces photos ne viennent pas de votre prestation ?')
    expect(text).not.toMatch(/n’est pas venue|chez vous/)
  })

  it('keeps the button disabled with its reason while another dispute is open', () => {
    const card = mountCard({ allowed: false, deadline_at: '2026-12-29T09:20:00+00:00', blocked_reason: 'ugc_dispute_already_open' })

    expect(card.get('[data-testid="ugc-false-visit-btn"]').attributes('disabled')).toBeDefined()
    expect(card.get('[data-testid="ugc-false-visit-blocked"]').text()).toContain('Un litige est déjà ouvert sur ce deal.')
  })

  it('offers nothing once the delay is over', () => {
    const card = mountCard({ allowed: false, deadline_at: '2026-12-29T09:20:00+00:00', blocked_reason: 'window_expired' })

    expect(card.find('[data-testid="ugc-false-visit-zone"]').exists()).toBe(false)
  })
})

describe('UgcVisitConfirmDialog (F2)', () => {
  it('tells the Face the Producer can report a false confirmation for 3 days', async () => {
    wrapper = mount(UgcVisitConfirmDialog, {
      props: {
        isOpen: false,
        subtitle: 'Soin visage éclat 60 min · Spa Lumière',
        producerName: 'Spa Lumière',
        declaredValue: 60000,
        asksValue: true,
        isSubmitting: false,
      },
      attachTo: document.body,
    })
    const text = await open(wrapper)

    expect(text).toContain('Spa Lumière voit vos photos et peut signaler une fausse confirmation pendant 3 jours.')
  })
})

function dispute(overrides: Partial<UgcDispute>): UgcDispute {
  return {
    id: 'litige-1',
    type: 'prestation_not_provided',
    type_label: 'Prestation non assurée',
    status: 'open',
    status_label: 'Litige ouvert',
    opened_by: 'face',
    is_author: false,
    reason: 'producer_unreachable',
    reason_label: 'Le Producteur ne répond plus pour fixer un créneau',
    opened_at: '2026-12-28T09:00:00+00:00',
    withdrawn_at: null,
    resolved_at: null,
    outcome: null,
    admin_note: null,
    amounts: null,
    place: null,
    ...overrides,
  }
}

const reader = (role: 'producer' | 'face', otherName: string, dealState: DisputeReader['dealState'] = 'active'): DisputeReader => ({
  role,
  otherName,
  dealState,
  dealNoun: 'booking',
  uploadDeadlineAt: null,
  expectedAmount: null,
})

describe('Carte du litige d’une prestation', () => {
  it('tells the Producer the reason of the Face, never her message', () => {
    const statement = disputeStatement(dispute({}), reader('producer', 'Aïcha'))

    expect(statement.title).toBe('Aïcha signale une prestation non assurée')
    expect(statement.text.join('')).toBe(
      `Motif${NBSP}: «${NBSP}Le Producteur ne répond plus pour fixer un créneau${NBSP}». Un administrateur vérifie avec vous deux, puis tranche.`,
    )
  })

  it('tells the Face a false confirmation is reported against her', () => {
    const statement = disputeStatement(
      dispute({ type: 'false_visit_confirmation', opened_by: 'producer', reason_label: 'La Face n’est pas venue' }),
      reader('face', 'Spa Lumière'),
    )

    expect(statement.title).toBe('Spa Lumière signale une fausse confirmation de passage')
    expect(normalize(statement.text.join(''))).toContain('Un administrateur compare vos photos et va trancher.')
  })

  it('says the deal continues without a visit when the Producer is right', () => {
    const statement = disputeStatement(
      dispute({ status: 'resolved', outcome: 'favor_producer' }),
      reader('face', 'Spa Lumière'),
    )

    expect(statement.title).toBe('Un administrateur a donné raison à Spa Lumière')
    expect(statement.text).toEqual(["Le deal continue. Aucun passage n'est enregistré."])
  })

  it.each(['face', 'producer'] as const)('période finie, %s : le deal ne continue pas', (role) => {
    const statement = disputeStatement(
      dispute({ status: 'resolved', outcome: 'favor_producer' }),
      { ...reader(role, 'X'), isPeriodOver: true },
    )

    expect(statement.text).toEqual(["Aucun passage n'est enregistré et la période de validité est terminée."])
  })

  it('lets the author withdraw her report', async () => {
    const card = mount(UgcDisputeCard, {
      props: { dispute: dispute({ is_author: true, message: 'Trois créneaux proposés.' }), reader: reader('face', 'Spa Lumière') },
    })

    expect(card.get('[data-testid="ugc-withdraw-btn"]').text()).toBe('Retirer mon signalement')
    await card.get('[data-testid="ugc-withdraw-btn"]').trigger('click')
    expect(normalize(document.body.textContent ?? '')).toContain('vous ne pourrez plus signaler cette prestation.')
    card.unmount()
  })

  it('période finie : retirer clôt le booking et suspend l’accès, le deal ne continue pas', async () => {
    const card = mount(UgcDisputeCard, {
      props: { dispute: dispute({ is_author: true, withdrawal_closes_booking: true }), reader: reader('face', 'Spa Lumière') },
    })

    await card.get('[data-testid="ugc-withdraw-btn"]').trigger('click')
    const text = normalize(document.body.textContent ?? '')
    expect(text).toContain("La période de validité est terminée : si vous retirez votre signalement, le booking sera clos et votre accès à l'UGC suspendu 7 jours.")
    expect(text).not.toContain('le deal continue')
    card.unmount()
  })

  it.each(['producer', 'face'] as const)('retrait relu par %s : « le deal continue » seulement s’il continue', (role) => {
    const withdrawn = dispute({ status: 'withdrawn' })
    const text = (r: DisputeReader) => disputeStatement(withdrawn, r).text.join('')

    expect(text(reader(role, 'X'))).toBe('Le litige est fermé et le deal continue.')
    expect(text(reader(role, 'X', 'ended'))).toBe('Le litige est fermé.')
    // Période finie, booking pas encore clos : il va l'être.
    expect(text({ ...reader(role, 'X'), isPeriodOver: true })).toBe('Le litige est fermé.')
  })
})
