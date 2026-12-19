import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import type { AdminUgcDisputeOption } from '../../services/adminUgcDisputesApi'
import AdminUgcDisputeDecisionDialog from '../AdminUgcDisputeDecisionDialog.vue'

// Avertissement avant une décision qui retire une vidéo validée au Producteur (#313, maquette A5).
const WARNING = {
  title: 'Cette décision retire une vidéo',
  text: "La vidéo Unboxing d'Aïcha Dossou, validée le 8 décembre, sera retirée à Nala Cosmétiques. "
    + 'Il ne pourra plus la voir ni la télécharger. Vous la verrez toujours.',
}

function option(warning?: typeof WARNING): AdminUgcDisputeOption {
  return {
    outcome: 'favor_producer',
    title: 'Le Producteur a raison',
    action_label: 'Donner raison au Producteur',
    closes_deal: true,
    refund_amount: 36000,
    blocked_reason: null,
    summary: [{ icon: 'closed', lead: null, text: 'Deal clos par litige' }],
    confirm: {
      title: 'Donner raison à Nala Cosmétiques ?',
      consequences: [{ icon: 'closed', lead: null, text: 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.' }],
      submit_label: 'Clore et rendre 36 000 F CFA',
      ...(warning ? { warning } : {}),
    },
  }
}

let wrapper: VueWrapper | null = null

function mountDialog(opt: AdminUgcDisputeOption): VueWrapper {
  wrapper = mount(AdminUgcDisputeDecisionDialog, {
    props: { option: opt, isSubmitting: false, noteError: null, submitError: null },
    attachTo: document.body,
  })
  return wrapper
}

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
})

describe('AdminUgcDisputeDecisionDialog, à qui part le motif', () => {
  const hint = () => document.querySelector('#ugc-decision-hint')?.textContent?.replace(/\s+/g, ' ').trim()

  it('aux deux parties', () => {
    mountDialog(option())
    expect(hint()).toBe('Envoyé aux deux parties. Entre 5 et 1 000 caractères.')
  })

  it('à la seule partie dont le compte existe encore', () => {
    const opt = option()
    mountDialog({ ...opt, confirm: { ...opt.confirm, note_audience: 'Envoyé à Nala Cosmétiques.' } })
    expect(hint()).toBe('Envoyé à Nala Cosmétiques. Entre 5 et 1 000 caractères.')
  })
})

describe('AdminUgcDisputeDecisionDialog, vidéo retirée', () => {
  it('nomme la vidéo qui sera retirée avant les conséquences', () => {
    mountDialog(option(WARNING))

    const warning = document.querySelector('[data-testid="ugc-decision-video-warning"]')
    expect(warning?.textContent).toContain('Cette décision retire une vidéo')
    expect(warning?.textContent).toContain(WARNING.text)

    // Lu avant « Ce qui va se passer » : l'admin le voit avant de confirmer.
    const dialog = document.querySelector('[data-testid="ugc-decision-dialog"]')!.textContent ?? ''
    expect(dialog.indexOf('Cette décision retire une vidéo')).toBeLessThan(dialog.indexOf('Ce qui va se passer'))
  })

  it("n'affiche aucun avertissement sans vidéo à retirer", () => {
    mountDialog(option())

    expect(document.querySelector('[data-testid="ugc-decision-video-warning"]')).toBeNull()
  })
})
