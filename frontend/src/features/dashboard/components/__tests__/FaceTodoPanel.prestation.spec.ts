import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import FaceTodoPanel from '../FaceTodoPanel.vue'
import type { FaceTodoItem } from '../../types'

const push = vi.hoisted(() => vi.fn())
vi.mock('vue-router', () => ({
  useRouter: () => ({ push }),
  RouterLink: defineComponent({ props: { to: { type: [String, Object], required: true } }, setup: (props, { slots }) => () => h('a', { href: props.to as string }, slots.default?.()) }),
}))

/** Passage à confirmer d'une mission prestation (#341, maquette F6). */
const visit: FaceTodoItem = {
  type: 'ugc_visit',
  category: 'candidatures',
  title: 'Confirmer mon passage',
  meta: 'Soin visage offert contre 2 vidéos · Spa Lumière',
  urgent_meta: 'Avant le 9 février',
  action_label: 'Confirmer',
  url: '/face/missions/m-1',
} as FaceTodoItem

describe('FaceTodoPanel : place prestation', () => {
  it('titre, mission, date limite, et une action qui ouvre la mission', async () => {
    const panel = mount(FaceTodoPanel, { props: { items: [visit] } })

    expect(panel.text()).toContain('Confirmer mon passage')
    expect(panel.text()).toContain('Soin visage offert contre 2 vidéos · Spa Lumière')
    expect(panel.text()).toContain('Avant le 9 février')
    const action = panel.findAll('button').find((button) => button.text() === 'Confirmer')
    await action!.trigger('click')
    expect(push).toHaveBeenCalledWith('/face/missions/m-1')
  })
})
