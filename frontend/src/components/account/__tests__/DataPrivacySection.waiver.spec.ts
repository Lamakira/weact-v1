import { beforeEach, describe, expect, it, vi } from 'vitest'
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils'
import DataPrivacySection from '../DataPrivacySection.vue'
import { setGoogleReauthTicket } from '@/features/auth/googleReauth'

const h = vi.hoisted(() => ({ hasPassword: true, get: vi.fn(), del: vi.fn(), clearAuth: vi.fn() }))

vi.mock('vue-router', () => ({
  useRouter: () => ({ replace: vi.fn().mockResolvedValue(undefined) }),
  isNavigationFailure: () => false,
}))
vi.mock('@/services/apiClient', () => ({
  default: { get: h.get, delete: h.del },
  getCsrfCookie: vi.fn().mockResolvedValue(undefined),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    get hasPassword() {
      return h.hasPassword
    },
    user: { id: 5 },
    clearAuth: h.clearAuth,
  }),
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

const CHECKBOX = '[data-testid="waive-balance-checkbox"]'
const NBSP = ' '

function wallet(balance: { amount: number; minimum: number } | null) {
  h.get.mockResolvedValue({ data: { data: { waivable_balance: balance } } })
}

function refusal(code: string, message: string, details?: unknown) {
  return { isAxiosError: true, response: { status: 409, data: { error: { code, message, details } } } }
}

async function openDialog() {
  const wrapper = mount(DataPrivacySection, {
    attachTo: document.body,
    global: { stubs: { GoogleSignInButton: true, Teleport: { template: '<div><slot /></div>' } } },
  })
  await wrapper.find('[data-testid="delete-account-button"]').trigger('click')
  await flushPromises()
  return wrapper
}

async function confirm(wrapper: Pick<DOMWrapper<Element>, 'find'>) {
  await wrapper.find('#delete-password').setValue('secret')
  await wrapper.find('[data-testid="confirm-delete-button"]').trigger('click')
  await flushPromises()
}

describe('DataPrivacySection : renoncer à un petit solde', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    sessionStorage.clear()
    h.hasPassword = true
    h.del.mockResolvedValue({ data: {} })
    document.body.innerHTML = ''
  })

  it('propose la case décochée, avec le montant et le minimum du serveur', async () => {
    wallet({ amount: 200, minimum: 700 })
    const wrapper = await openDialog()

    expect(h.get).toHaveBeenCalledWith('/wallet')
    const block = wrapper.find('[data-testid="waive-balance"]')
    expect(block.find('label').text()).toBe(`Je renonce à mes 200${NBSP}F${NBSP}CFA`)
    expect(block.text()).toContain(`le minimum de retrait est de 700${NBSP}F${NBSP}CFA.`)
    expect(wrapper.find<HTMLInputElement>(CHECKBOX).element.checked).toBe(false)
  })

  it('ne montre rien sans petit solde, ni quand le portefeuille ne répond pas', async () => {
    wallet(null)
    expect((await openDialog()).find(CHECKBOX).exists()).toBe(false)

    h.get.mockRejectedValue(new Error('réseau'))
    expect((await openDialog()).find(CHECKBOX).exists()).toBe(false)
  })

  it('envoie le montant affiché quand la case est cochée', async () => {
    wallet({ amount: 200, minimum: 500 })
    const wrapper = await openDialog()
    await wrapper.find(CHECKBOX).setValue(true)

    await confirm(wrapper)

    expect(h.del).toHaveBeenCalledWith('/user/account', { data: { password: 'secret', waived_balance: 200 } })
    expect(h.clearAuth).toHaveBeenCalled()
  })

  it('sans la case, le serveur refuse : le message est sous la case, qui prend le focus', async () => {
    wallet({ amount: 200, minimum: 500 })
    h.del.mockRejectedValue(
      refusal('BALANCE_WAIVER_REQUIRED', 'Cochez la case.', { waivable_balance: { amount: 200, minimum: 500 } }),
    )
    // Vrai Teleport : la doublure recrée le dialogue à chaque rendu, et perdrait le focus.
    const section = mount(DataPrivacySection, { attachTo: document.body, global: { stubs: { GoogleSignInButton: true } } })
    await section.find('[data-testid="delete-account-button"]').trigger('click')
    await flushPromises()

    await confirm(new DOMWrapper(document.body))

    expect(h.del).toHaveBeenCalledWith('/user/account', { data: { password: 'secret' } })
    expect(document.querySelector('[data-testid="waive-balance-error"]')?.textContent).toBe('Cochez la case.')
    expect(document.activeElement).toBe(document.querySelector(CHECKBOX))
    expect(h.clearAuth).not.toHaveBeenCalled()
  })

  it('un solde qui a changé affiche le nouveau montant et décoche la case', async () => {
    wallet({ amount: 200, minimum: 500 })
    h.del.mockRejectedValue(
      refusal('BALANCE_WAIVER_REQUIRED', 'Votre solde a changé.', { waivable_balance: { amount: 300, minimum: 500 } }),
    )
    const wrapper = await openDialog()
    await wrapper.find(CHECKBOX).setValue(true)

    await confirm(wrapper)

    expect(wrapper.find('[data-testid="waive-balance"] label').text()).toContain(`300${NBSP}F`)
    expect(wrapper.find<HTMLInputElement>(CHECKBOX).element.checked).toBe(false)
  })

  it('un solde retombé à zéro retire la case et garde le message', async () => {
    wallet({ amount: 200, minimum: 500 })
    h.del.mockRejectedValue(refusal('BALANCE_WAIVER_REQUIRED', 'Votre solde a changé.', { waivable_balance: null }))
    const wrapper = await openDialog()
    await wrapper.find(CHECKBOX).setValue(true)

    await confirm(wrapper)

    expect(wrapper.find(CHECKBOX).exists()).toBe(false)
    expect(wrapper.text()).toContain('Votre solde a changé.')
  })

  it('garde la confirmation Google après ce refus', async () => {
    h.hasPassword = false
    setGoogleReauthTicket('ticket', 'delete_account', 5)
    wallet({ amount: 200, minimum: 500 })
    h.del.mockRejectedValueOnce(
      refusal('BALANCE_WAIVER_REQUIRED', 'Cochez la case.', { waivable_balance: { amount: 200, minimum: 500 } }),
    )
    const wrapper = mount(DataPrivacySection, {
      global: { stubs: { GoogleSignInButton: true, Teleport: { template: '<div><slot /></div>' } } },
    })
    await flushPromises()
    await wrapper.find('[data-testid="confirm-delete-button"]').trigger('click')
    await flushPromises()

    await wrapper.find(CHECKBOX).setValue(true)
    await wrapper.find('[data-testid="confirm-delete-button"]').trigger('click')
    await flushPromises()

    expect(h.del).toHaveBeenLastCalledWith('/user/account', { data: { reauth_token: 'ticket', waived_balance: 200 } })
  })
})
