import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import UgcReceptionNextSteps from '../UgcReceptionNextSteps.vue'

/**
 * Bloc « Après votre confirmation » de la réception d'un produit (#317, maquette F3) : les délais
 * partent de la réception, et un produit abîmé ou différent se signale pendant 72 h.
 */
afterEach(() => {
  vi.useRealTimers()
})

describe('UgcReceptionNextSteps', () => {
  it('dit les textes de la maquette, avec les espaces insécables', () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-18T10:00:00Z') })
    const wrapper = mount(UgcReceptionNextSteps)

    expect(wrapper.get('p').text()).toBe('Après votre confirmation')
    expect(wrapper.findAll('li').map((item) => item.text())).toEqual([
      'Vos délais commencent\u00A0: vidéo Unboxing avant le 25 décembre 2026.',
      'Produit abîmé ou différent\u00A0? Vous pourrez le signaler pendant 72\u00A0h.',
    ])
  })

  it('compte les 7 jours depuis le jour du Bénin : à 23:00 UTC, on est déjà le lendemain', () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-18T22:59:00Z') })
    expect(mount(UgcReceptionNextSteps).findAll('li')[0]!.text()).toContain('avant le 25 décembre 2026.')

    vi.setSystemTime(new Date('2026-12-18T23:00:00Z'))
    expect(mount(UgcReceptionNextSteps).findAll('li')[0]!.text()).toContain('avant le 26 décembre 2026.')
  })
})
