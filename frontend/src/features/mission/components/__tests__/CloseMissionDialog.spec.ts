import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import CloseMissionDialog from '../CloseMissionDialog.vue'
import type { MissionPublicationCommission } from '../../types'

const NB = '\u00A0'

function textOf(commission?: MissionPublicationCommission | null): string {
  const wrapper = mount(CloseMissionDialog, {
    props: { isOpen: true, missionTitle: 'Coffret karité', commission },
    global: { stubs: { Teleport: true } },
  })
  const line = wrapper.find('[data-testid="close-dialog-commission"]')
  return line.exists() ? line.text() : ''
}

it('accorde « Face » au féminin', () => {
  const wrapper = mount(CloseMissionDialog, {
    props: { isOpen: true, missionTitle: 'Coffret karité' },
    global: { stubs: { Teleport: true } },
  })

  expect(wrapper.text()).toContain('Cette action empêchera les nouvelles Faces de postuler')
})

describe('CloseMissionDialog : commission de publication (#299)', () => {
  it('annonce quand la commission sera rendue si aucune Face ne confirme', () => {
    expect(textOf({ amount: 2500, deadline: '2026-12-20', face_confirmed: false })).toBe(
      `Si aucune Face ne confirme d'ici la date limite, votre commission de 2\u202F500${NB}F${NB}CFA sera créditée sur votre portefeuille après le 20 décembre 2026.`,
    )
  })

  it("dit qu'elle ne sera pas rendue quand une Face a confirmé", () => {
    expect(textOf({ amount: 2500, deadline: '2026-12-20', face_confirmed: true })).toBe(
      `Une Face a confirmé sa participation${NB}: votre commission de publication ne sera pas rendue.`,
    )
  })

  // Prestation (#339) : une place confirmée ne suffit pas, il faut qu'une Face soit venue.
  it.each([false, true])('prestation, personne encore venu (une Face a confirmé : %s) : dit quand elle est rendue', (faceConfirmed) => {
    expect(
      textOf({ amount: 3000, deadline: '2026-12-29', face_confirmed: faceConfirmed, prestation_commission_kept: false }),
    ).toBe(
      `WeAct garde la commission dès qu'une Face est venue. Si aucune Face ne vient, les 3\u202F000${NB}F${NB}CFA vous sont rendus en crédit sur votre portefeuille WeAct.`,
    )
  })

  it('prestation, commission acquise : ne promet plus de la rendre', () => {
    expect(
      textOf({ amount: 3000, deadline: '2026-12-29', face_confirmed: true, prestation_commission_kept: true }),
    ).toBe(`WeAct garde votre commission de publication${NB}: elle ne sera pas rendue.`)
  })

  it.each([undefined, null])("ne parle pas de commission quand le serveur n'en donne pas (%s)", (commission) => {
    expect(textOf(commission)).toBe('')
  })
})
