import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils'
import { AxiosError, type AxiosResponse } from 'axios'
import { createPinia, setActivePinia } from 'pinia'
import type { Component } from 'vue'
import type { Mission } from '@/features/mission/types'
import { missionApi } from '@/features/mission/services/missionApi'
import DeleteMissionDialog from '@/features/mission/components/DeleteMissionDialog.vue'
import MissionsTable from '@/features/mission/components/MissionsTable.vue'
import MissionsListPage from '../MissionsListPage.vue'
import ProducerMissionDetailPage from '../ProducerMissionDetailPage.vue'
import EditMissionPage from '../EditMissionPage.vue'

/** Refus renvoyé par l'API quand un produit est déjà parti (Mission::PRODUCT_SHIPPED_MESSAGE). */
const REFUSAL =
  'Un produit a déjà été envoyé à une Face : cette mission ne peut plus être supprimée. Vous pouvez la clôturer pour ne plus recevoir de candidatures.'

const spies = vi.hoisted(() => ({
  toastError: vi.fn(),
  toastSuccess: vi.fn(),
  push: vi.fn().mockResolvedValue(undefined),
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ name: 'producer-missions', params: { id: 'm1' }, query: {}, hash: '' }),
  useRouter: () => ({ push: spies.push, replace: vi.fn().mockResolvedValue(undefined) }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ error: spies.toastError, success: spies.toastSuccess, warning: vi.fn(), info: vi.fn() }),
}))

vi.mock('@/features/mission/services/missionApi', () => ({
  missionApi: { getMission: vi.fn(), getMissionsPage: vi.fn(), deleteMission: vi.fn() },
}))

const mission = {
  id: 'm1',
  titre: 'Mission test',
  type_mission: 'publicite',
  status: 'published',
  date_limite_candidature: '2026-04-25',
  created_at: '2026-01-01T00:00:00Z',
} as unknown as Mission

function refusal(text = REFUSAL): AxiosError {
  const details = { mission: [text] }
  const message = 'Les données fournies ne sont pas valides'
  return new AxiosError('Request failed', 'ERR_BAD_REQUEST', undefined, undefined, {
    status: 422,
    data: { error: { code: 'VALIDATION_ERROR', message, details }, errors: details, message },
  } as AxiosResponse)
}

describe('refus de suppression après l’envoi du produit', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    setActivePinia(createPinia())
    vi.mocked(missionApi.getMission).mockResolvedValue({ data: mission, message: 'ok' })
    vi.mocked(missionApi.getMissionsPage).mockResolvedValue({
      data: [mission],
      meta: { current_page: 1, last_page: 1, total: 1 },
    } as never)
    vi.mocked(missionApi.deleteMission).mockRejectedValue(refusal())
  })

  it.each<[string, Component, (w: VueWrapper) => void]>([
    ['MissionsListPage', MissionsListPage, (w) => w.findComponent(MissionsTable).vm.$emit('delete', 'm1')],
    ['ProducerMissionDetailPage', ProducerMissionDetailPage, () => {}],
    ['EditMissionPage', EditMissionPage, () => {}],
  ])('%s affiche le message de l’API et reste sur la page', async (_name, page, openDialog) => {
    const wrapper = shallowMount(page)
    await flushPromises()
    openDialog(wrapper)
    await flushPromises()

    wrapper.findComponent(DeleteMissionDialog).vm.$emit('confirm')
    await flushPromises()

    expect(missionApi.deleteMission).toHaveBeenCalledWith('m1')
    expect(spies.toastError).toHaveBeenCalledExactlyOnceWith(REFUSAL)
    expect(spies.toastSuccess).not.toHaveBeenCalled()
    expect(spies.push).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it.each([
    ['déjà payé', 'Vous avez déjà payé sur cette mission\u00A0: elle ne peut plus être supprimée. Vous pouvez la clôturer pour ne plus recevoir de candidatures.'],
    ['paiement en cours', 'Un paiement est en cours sur cette mission. Attendez son résultat avant de la supprimer.'],
  ])('affiche mot pour mot le refus « %s » (#299)', async (_name, text) => {
    vi.mocked(missionApi.deleteMission).mockRejectedValue(refusal(text))
    const wrapper = shallowMount(MissionsListPage)
    await flushPromises()
    wrapper.findComponent(MissionsTable).vm.$emit('delete', 'm1')
    await flushPromises()
    wrapper.findComponent(DeleteMissionDialog).vm.$emit('confirm')
    await flushPromises()

    expect(spies.toastError).toHaveBeenCalledExactlyOnceWith(text)
    wrapper.unmount()
  })
})
