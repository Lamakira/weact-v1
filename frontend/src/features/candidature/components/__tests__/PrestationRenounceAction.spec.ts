import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { AxiosError, type AxiosResponse } from 'axios'
import PrestationRenounceAction from '../PrestationRenounceAction.vue'
import { candidatureApi } from '../../services/candidatureApi'

/** « Renoncer à ma place » et sa fenêtre (#337, maquettes F3 et F4). Dernier jour pour renoncer : le 2 février. */
vi.mock('../../services/candidatureApi', () => ({ candidatureApi: { renouncePlace: vi.fn() } }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

beforeEach(() => vi.clearAllMocks())

const plain = (text: string | null | undefined): string => (text ?? '').replace(/\s+/g, ' ').trim()
const LATE = 'La date pour renoncer sans sanction était le 2 février. Si vous ne venez pas avant le 9 février, votre accès aux missions UGC est suspendu 7 jours.'

function refusal(status: number, code: string, message: string): AxiosError {
  return new AxiosError('refus', undefined, undefined, undefined, { status, data: { error: { code, message } } } as AxiosResponse)
}

function mountAction(producerName = 'Spa Lumière') {
  return mount(PrestationRenounceAction, {
    props: { candidatureId: 'c-1', prestationName: 'Soin visage éclat 60 min', producerName, until: '2027-02-02' },
    global: { stubs: { teleport: true } },
    attachTo: document.body,
  })
}
type Wrapper = ReturnType<typeof mountAction>
const open = (wrapper: Wrapper) => wrapper.get('[data-testid="prestation-renounce-btn"]').trigger('click')
const confirm = async (wrapper: Wrapper) => {
  await wrapper.get('[data-testid="place-dialog-confirm"]').trigger('click')
  await flushPromises()
}
const dialog = (wrapper: Wrapper) => wrapper.find('[role="dialog"]')

describe('PrestationRenounceAction', () => {
  it('annonce les conséquences avant de renoncer, sans rien envoyer', async () => {
    const wrapper = mountAction()
    expect(plain(wrapper.text())).toBe('Renoncer à ma place')

    await open(wrapper)

    expect(plain(dialog(wrapper).get('h2').text())).toBe('Renoncer à votre place ?')
    expect(plain(wrapper.get('[data-testid="place-dialog-subtitle"]').text())).toBe('Soin visage éclat 60 min · Spa Lumière')
    expect(plain(wrapper.get('[data-testid="place-dialog-text"]').text())).toBe('Spa Lumière sera prévenu et votre place sera fermée.')
    expect(dialog(wrapper).findAll('li').map((item) => plain(item.text()))).toEqual([
      'Aucune sanction : vous pouvez renoncer jusqu’au 2 février.',
      'La place est proposée à une autre Face si les candidatures sont encore ouvertes.',
      'Vous ne pourrez pas reprendre cette place.',
    ])
    expect(candidatureApi.renouncePlace).not.toHaveBeenCalled()
  })

  it('un Producteur sans nom est appelé par son rôle', async () => {
    const wrapper = mountAction('Producteur inconnu')
    await open(wrapper)

    expect(plain(wrapper.get('[data-testid="place-dialog-text"]').text())).toBe('Le Producteur sera prévenu et votre place sera fermée.')
    expect(plain(wrapper.get('[data-testid="place-dialog-subtitle"]').text())).toBe('Soin visage éclat 60 min')
  })

  it('le focus entre dans la fenêtre sans se poser sur l’action, et revient au bouton', async () => {
    const wrapper = mountAction()
    const button = wrapper.get<HTMLButtonElement>('[data-testid="prestation-renounce-btn"]')
    button.element.focus()
    await open(wrapper)
    await flushPromises()
    expect(document.activeElement).toBe(dialog(wrapper).element)

    await dialog(wrapper).trigger('keydown', { key: 'Escape' })

    expect(dialog(wrapper).exists()).toBe(false)
    expect(document.activeElement).toBe(button.element)
    expect(wrapper.emitted('changed')).toBeUndefined()
  })

  it('« Garder ma place » ferme sans rien envoyer', async () => {
    const wrapper = mountAction()
    await open(wrapper)
    const keep = wrapper.get('[data-testid="place-dialog-cancel"]')
    expect(plain(keep.text())).toBe('Garder ma place')
    await keep.trigger('click')

    expect(dialog(wrapper).exists()).toBe(false)
    expect(candidatureApi.renouncePlace).not.toHaveBeenCalled()
  })

  it('renoncer : un seul envoi, un message, et la page relit la mission', async () => {
    let answer: (value: { message: string }) => void = () => {}
    vi.mocked(candidatureApi.renouncePlace).mockReturnValue(new Promise((resolve) => { answer = resolve }))
    const wrapper = mountAction()
    await open(wrapper)
    await confirm(wrapper)
    await confirm(wrapper)
    expect(wrapper.get('[data-testid="place-dialog-confirm"]').attributes('disabled')).toBeDefined()
    await dialog(wrapper).trigger('keydown', { key: 'Escape' })
    expect(dialog(wrapper).exists()).toBe(true)

    answer({ message: 'Vous avez renoncé à votre place.' })
    await flushPromises()

    expect(candidatureApi.renouncePlace).toHaveBeenCalledExactlyOnceWith('c-1')
    expect(toast.success).toHaveBeenCalledExactlyOnceWith('Vous avez renoncé à votre place.')
    expect(dialog(wrapper).exists()).toBe(false)
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('trop tard : la conséquence se lit dans la fenêtre, puis la page se met à jour à la fermeture', async () => {
    vi.mocked(candidatureApi.renouncePlace).mockRejectedValue(refusal(422, 'RENOUNCE_TOO_LATE', LATE))
    const wrapper = mountAction()
    await open(wrapper)
    await confirm(wrapper)

    expect(plain(dialog(wrapper).get('[role="alert"]').text())).toBe(LATE)
    expect(wrapper.find('[data-testid="place-dialog-confirm"]').exists()).toBe(false)
    expect(toast.error).not.toHaveBeenCalled()
    expect(wrapper.emitted('changed')).toBeUndefined()

    const close = wrapper.get('[data-testid="place-dialog-cancel"]')
    expect(plain(close.text())).toBe('Fermer')
    await close.trigger('click')
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('panne : la fenêtre reste ouverte et permet de réessayer', async () => {
    vi.mocked(candidatureApi.renouncePlace)
      .mockRejectedValueOnce(new AxiosError('Network Error', 'ERR_NETWORK'))
      .mockResolvedValueOnce({ message: 'Vous avez renoncé à votre place.' })
    const wrapper = mountAction()
    await open(wrapper)
    await confirm(wrapper)
    expect(dialog(wrapper).get('[role="alert"]').text()).not.toBe('')

    await confirm(wrapper)

    expect(candidatureApi.renouncePlace).toHaveBeenCalledTimes(2)
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })
})
