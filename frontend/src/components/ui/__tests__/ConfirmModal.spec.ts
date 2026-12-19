import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import ConfirmModal from '../ConfirmModal.vue'

let wrapper: VueWrapper | null = null
afterEach(() => {
  wrapper?.unmount()
  wrapper = null
})

const open = (props: Record<string, unknown> = {}) => {
  wrapper = mount(ConfirmModal, { props: { isOpen: true, title: 'Titre', message: 'Message', ...props }, global: { stubs: { teleport: true } } })
  return wrapper
}

describe('ConfirmModal : envoi en cours et refus', () => {
  it('sans ces options, rien de plus à l’écran et tout ferme la fenêtre', async () => {
    const modal = open()

    expect(modal.find('[role="alert"]').exists()).toBe(false)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await modal.get('[aria-label="Fermer"]').trigger('click')
    expect(modal.emitted('cancel')).toHaveLength(2)
  })

  it('pendant l’envoi : ni fermeture, ni second envoi', async () => {
    const modal = open({ submitting: true })

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    for (const button of modal.findAll('button')) {
      expect(button.attributes('disabled')).toBeDefined()
    }
    await modal.get('.fixed').trigger('click')
    expect(modal.emitted('cancel')).toBeUndefined()
    expect(modal.emitted('confirm')).toBeUndefined()
  })

  it('le refus se lit dans la fenêtre, annoncé', () => {
    expect(open({ error: 'Les photos sont trop lourdes.' }).get('[role="alert"]').text()).toBe('Les photos sont trop lourdes.')
  })
})
