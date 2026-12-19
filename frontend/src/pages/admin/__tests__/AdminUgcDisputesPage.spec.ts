import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import type { AdminUgcDispute, AdminUgcDisputeOption } from '@/features/admin/services/adminUgcDisputesApi'
import { resetAdminUgcDisputeCount, useAdminUgcDisputeCount } from '@/features/admin/composables/useAdminUgcDisputeCount'
import AdminUgcDisputesPage from '../AdminUgcDisputesPage.vue'

/** Page entière, seule l'API est simulée (client HTTP du back-office). */
const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))

vi.mock('@/features/admin/services/adminApiClient', () => ({
  default: http,
  getCsrfCookie: vi.fn().mockResolvedValue(undefined),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const NOW = new Date('2026-12-16T11:00:00Z')

function photo(id: string) {
  return { id, position: 1, photo_url: `https://x/${id}.jpg`, grid_url: `https://x/${id}-grid.webp`, large_url: `https://x/${id}-large.webp` }
}

function makeDispute(overrides: Partial<AdminUgcDispute> = {}): AdminUgcDispute {
  return {
    id: 'litige-aicha',
    type: 'reception_contested',
    type_label: 'Réception contestée',
    status: 'open',
    status_label: 'Litige ouvert',
    opened_at: '2026-12-15T10:40:00+00:00',
    opened_by: 'producer',
    opened_by_name: 'Nala Cosmétiques',
    reason_label: 'Le produit est différent de celui envoyé',
    message: 'Les photos montrent un tube en plastique d’une autre marque.',
    message_erased: false,
    face: { id: 'face-1', display_name: 'Aïcha Dossou' },
    producer: { id: 'producer-1', display_name: 'Nala Cosmétiques' },
    deal: { kind: 'booking', kind_label: 'Booking', formula_label: 'UGC payant', id: 'booking-1', product_name: 'Coffret karité', product_value: 60000 },
    amounts: { paid: 44000, paid_note: null, held: 36000, held_note: null },
    shipment: {
      transporteur: 'Gozem',
      numero_suivi: 'GZ-48213',
      note_envoi: null,
      shipped_at: '2026-12-08T08:30:00+00:00',
      recu_le: '2026-12-14T09:20:00+00:00',
      step_label: 'Unboxing attendu',
      face_deadline_at: '2026-12-21T09:20:00+00:00',
    },
    product_photos: [photo('envoi-1'), photo('envoi-2')],
    reception_photos: [photo('recu-1')],
    options: [
      {
        outcome: 'favor_face',
        title: 'La Face a raison',
        action_label: 'Donner raison à la Face',
        closes_deal: false,
        refund_amount: 0,
        blocked_reason: null,
        summary: [
          { icon: 'check', lead: null, text: 'Le deal continue' },
          { icon: 'wallet', lead: null, text: 'Aucun mouvement d\'argent' },
        ],
        confirm: {
          title: 'Donner raison à Aïcha Dossou ?',
          consequences: [
            { icon: 'check', lead: null, text: 'Le deal continue. Les délais de la Face ne changent pas.' },
            { icon: 'wallet', lead: null, text: 'Aucun mouvement d\'argent.' },
          ],
          submit_label: 'Confirmer la réception',
        },
      },
    ],
    outcome: null,
    outcome_label: null,
    admin_note: null,
    resolved_by_name: null,
    resolved_at: null,
    withdrawn_at: null,
    ...overrides,
  }
}

const OLDEST = makeDispute({
  id: 'litige-kossi',
  opened_at: '2026-12-12T09:00:00+00:00',
  face: { id: 'face-2', display_name: 'Kossi Amevor' },
  producer: { id: 'producer-2', display_name: 'Maison Tissée' },
  opened_by_name: 'Maison Tissée',
  deal: { kind: 'mission', kind_label: 'Mission', formula_label: 'UGC produit seul', id: 'mission-1', product_name: 'Pagne', product_value: 25000 },
  amounts: { paid: null, paid_note: '3 000 F CFA de commission pour toute la mission', held: null, held_note: null },
})

function serverHolds(disputes: AdminUgcDispute[]): void {
  http.get.mockImplementation((url: string) => {
    if (url !== '/admin/ugc/disputes') throw new Error(`Appel inattendu : ${url}`)
    return Promise.resolve({ data: { data: disputes } })
  })
}

function apiError(status: number, data: unknown): unknown {
  return Object.assign(new Error(`HTTP ${status}`), { isAxiosError: true, response: { status, data } })
}

let router: Router

async function openPage(url = '/admin/ugc/disputes'): Promise<VueWrapper> {
  const stub = { template: '<div />' }
  router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/ugc/disputes', name: 'admin-ugc-disputes', component: AdminUgcDisputesPage },
      { path: '/admin/ugc/suspensions', name: 'admin-ugc-suspensions', component: stub },
      { path: '/admin/faces/:id', name: 'admin-face-detail', component: stub },
      { path: '/admin/producers/:id', name: 'admin-producer-detail', component: stub },
      { path: '/admin/bookings/:id', name: 'admin-booking-detail', component: stub },
      { path: '/admin/missions/:id', name: 'admin-mission-detail', component: stub },
    ],
  })
  await router.push(url)
  const wrapper = mount(AdminUgcDisputesPage, { attachTo: document.body, global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

const cards = (page: VueWrapper) => page.findAll('[data-testid="ugc-dispute-card"]')
const detail = (page: VueWrapper) => page.get('[data-testid="ugc-dispute-detail"]')
const button = (label: string): HTMLButtonElement => {
  const found = [...document.querySelectorAll('button')].find((b) => b.textContent?.trim() === label)
  if (!found) throw new Error(`Bouton « ${label} » absent`)
  return found
}
const dialog = (): HTMLElement | null => document.querySelector('[role="dialog"]')

async function click(element: HTMLElement): Promise<void> {
  element.click()
  await flushPromises()
}

async function writeNote(text: string): Promise<void> {
  const field = document.querySelector<HTMLTextAreaElement>('[role="dialog"] textarea')!
  field.value = text
  field.dispatchEvent(new Event('input', { bubbles: true }))
  await flushPromises()
}

beforeEach(() => {
  vi.clearAllMocks()
  vi.useFakeTimers({ now: NOW, toFake: ['Date'] })
  resetAdminUgcDisputeCount()
  return () => vi.useRealTimers()
})

describe('AdminUgcDisputesPage : liste et détail', () => {
  it('liste les litiges dans l\'ordre du serveur, avec leur ancienneté, et ouvre le premier', async () => {
    serverHolds([OLDEST, makeDispute(), makeDispute({ id: 'litige-recent', opened_at: '2026-12-16T09:00:00+00:00' })])
    const page = await openPage()
    expect(page.text()).toContain('Litiges ouverts par les Producteurs et les Faces. Les plus anciens en premier.')

    expect(page.text()).toContain('À trancher (3)')
    expect(cards(page).map((card) => card.text().replace(/\u00A0/g, ' '))).toEqual([
      expect.stringMatching(/Réception contestée.*4 jours.*Kossi Amevor et Maison Tissée.*Mission · UGC produit seul/s),
      expect.stringMatching(/Réception contestée.*1 jour.*Aïcha Dossou et Nala Cosmétiques.*Booking · UGC payant/s),
      expect.stringContaining('2 h'),
    ])
    expect(detail(page).text()).toContain('Ouvert par Maison Tissée')
  })

  it('un message effacé est remplacé par une phrase, le reste du litige reste lisible', async () => {
    serverHolds([makeDispute({ message: null, message_erased: true, opened_by: 'face', opened_by_name: 'Utilisateur supprimé', type: 'product_not_received', type_label: 'Produit non reçu', reason_label: 'Produit non reçu' })])
    const page = await openPage()
    const text = detail(page).text().replace(/[\u00A0\u202F]/g, ' ')

    expect(text).toContain('Motif et message de la Face')
    expect(text).toContain('Produit non reçu')
    expect(text).toContain('Message effacé : son auteur a supprimé son compte.')
    expect(text).toContain('Ouvert par Utilisateur supprimé')
    expect(page.findAll('p').find((p) => p.text().startsWith('Message effacé'))?.classes()).toContain('text-ink-2')
  })

  it('un message présent ne montre jamais la phrase d\'effacement', async () => {
    serverHolds([makeDispute()])
    const page = await openPage()

    expect(detail(page).text()).not.toContain('Message effacé')
  })

  it('montre tout ce qu\'il faut pour décider', async () => {
    serverHolds([makeDispute()])
    const page = await openPage()
    const text = detail(page).text().replace(/[\u00A0\u202F]/g, ' ')

    expect(text).toContain('Ouvert par Nala Cosmétiques le 15 décembre 2026 à 11:40')
    expect(text).toContain('Motif et message du Producteur')
    expect(text).toContain('Le produit est différent de celui envoyé')
    expect(text).toContain('Les photos montrent un tube en plastique')
    for (const value of ['UGC payant, booking', '60 000 F CFA', '44 000 F CFA', '36 000 F CFA', 'Gozem', 'GZ-48213',
      '8 déc. 2026 à 09:30', '14 déc. 2026 à 10:20', 'Unboxing attendu', '21 déc. 2026 à 10:20']) {
      expect(text).toContain(value)
    }
    expect(page.findAll('img').map((img) => img.attributes('alt'))).toEqual([
      'Produit envoyé 1', 'Produit envoyé 2', 'Photo de réception 1',
    ])
    const links = Object.fromEntries(detail(page).findAll('a').map((a) => [a.text(), a.attributes('href')]))
    expect(links).toMatchObject({
      'Voir la réservation': '/admin/bookings/booking-1',
      'Aïcha Dossou': '/admin/faces/face-1',
      'Nala Cosmétiques': '/admin/producers/producer-1',
      'Suspensions UGC': '/admin/ugc/suspensions',
    })
  })

  it('un deal de mission ouvre la mission et explique les montants absents', async () => {
    serverHolds([OLDEST])
    const page = await openPage()

    expect(detail(page).text()).toContain('3 000 F CFA de commission pour toute la mission')
    expect(detail(page).text()).toContain('Aucun séquestre')
    expect(detail(page).findAll('a').find((a) => a.text() === 'Voir la mission')?.attributes('href')).toBe('/admin/missions/mission-1')
  })

  it('choisir un litige le met dans l\'adresse, et le lien de l\'e-mail l\'ouvre', async () => {
    serverHolds([OLDEST, makeDispute()])
    const page = await openPage()

    await cards(page)[1]!.trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.query.litige).toBe('litige-aicha')
    expect(detail(page).text()).toContain('Ouvert par Nala Cosmétiques')
    expect(cards(page)[1]!.attributes('aria-current')).toBe('true')

    page.unmount()
    const direct = await openPage('/admin/ugc/disputes?litige=litige-aicha')
    expect(detail(direct).text()).toContain('Ouvert par Nala Cosmétiques')
  })

  it('sur téléphone : la liste seule, puis le détail seul avec « Retour »', async () => {
    serverHolds([OLDEST, makeDispute()])
    const page = await openPage()
    const hiddenOnPhone = (testid: string) => page.get(`[data-testid="${testid}"]`).classes().includes('max-lg:hidden')

    expect(hiddenOnPhone('ugc-disputes-list')).toBe(false)
    expect(hiddenOnPhone('ugc-disputes-detail-column')).toBe(true)

    await cards(page)[0]!.trigger('click')
    await flushPromises()
    expect(hiddenOnPhone('ugc-disputes-list')).toBe(true)
    expect(hiddenOnPhone('ugc-disputes-detail-column')).toBe(false)

    await page.findAll('a').find((a) => a.text() === 'Retour')!.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.litige).toBeUndefined()
    expect(hiddenOnPhone('ugc-disputes-list')).toBe(false)
  })

  it('la décision se lit avant les informations du deal', async () => {
    serverHolds([makeDispute()])
    const text = detail(await openPage()).text()

    expect(text.indexOf('Motif et message')).toBeLessThan(text.indexOf('Votre décision'))
    expect(text.indexOf('Votre décision')).toBeLessThan(text.indexOf('Valeur du produit'))
  })
})

describe('AdminUgcDisputesPage : décision', () => {
  it('affiche les choix envoyés par le serveur, sans en ajouter', async () => {
    serverHolds([makeDispute()])
    const panel = (await openPage()).get('[data-testid="ugc-dispute-decision"]')

    expect(panel.findAll('button').map((b) => b.text())).toEqual(['Donner raison à la Face'])
    expect(panel.text()).toContain('Le deal continue')
    expect(panel.text()).toContain('Aucun mouvement d\'argent')
  })

  it('enregistre la décision, retire le litige de la liste et du compteur du menu', async () => {
    serverHolds([OLDEST, makeDispute()])
    const page = await openPage('/admin/ugc/disputes?litige=litige-aicha')
    expect(useAdminUgcDisputeCount().openCount.value).toBe(2)

    await click(button('Donner raison à la Face'))
    expect(dialog()?.textContent).toContain('Donner raison à Aïcha Dossou ?')
    expect(dialog()?.textContent).toContain('Les délais de la Face ne changent pas.')
    expect(dialog()?.textContent).toContain('Cette décision est définitive.')

    http.post.mockResolvedValue({ data: { data: {}, message: 'Décision enregistrée.' } })
    serverHolds([OLDEST])
    await writeNote('  Les photos montrent bien le coffret.  ')
    await click(button('Confirmer la réception'))

    expect(http.post).toHaveBeenCalledExactlyOnceWith('/admin/ugc/disputes/litige-aicha/resolve', {
      outcome: 'favor_face',
      notes: 'Les photos montrent bien le coffret.',
      expected_refund: 0,
    })
    expect(dialog()).toBeNull()
    expect(toast.success).toHaveBeenCalledWith('Décision enregistrée.')
    expect(page.text()).toContain('À trancher (1)')
    expect(cards(page)).toHaveLength(1)
    expect(useAdminUgcDisputeCount().openCount.value).toBe(1)
    expect(router.currentRoute.value.query.litige).toBeUndefined()
  })

  it.each([
    ['vide', '   ', 'Écrivez un motif d\'au moins 5 caractères.'],
    ['trop court', 'Non.', 'Écrivez un motif d\'au moins 5 caractères.'],
    ['trop long', 'é'.repeat(1001), 'Le motif ne peut pas dépasser 1 000 caractères.'],
  ])('motif %s : aucun envoi, l\'erreur est reliée au champ qui reprend le focus', async (_case, note, message) => {
    serverHolds([makeDispute()])
    await openPage()
    await click(button('Donner raison à la Face'))
    await writeNote(note)
    await click(button('Confirmer la réception'))

    const field = document.querySelector<HTMLTextAreaElement>('[role="dialog"] textarea')!
    const described = field.getAttribute('aria-describedby')!.split(' ').map((id) => document.getElementById(id)?.textContent?.trim())
    expect(described.join(' ').replace(/[\u00A0\u202F]/g, ' ')).toContain(message)
    expect(field.getAttribute('aria-invalid')).toBe('true')
    expect(document.activeElement).toBe(field)
    expect(http.post).not.toHaveBeenCalled()
  })

  it('un échec garde la fenêtre ouverte et le motif écrit', async () => {
    serverHolds([makeDispute()])
    await openPage()
    await click(button('Donner raison à la Face'))
    await writeNote('Les photos sont claires.')
    http.post.mockRejectedValue(new Error('Network Error'))
    await click(button('Confirmer la réception'))

    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toContain('La décision n\'a pas été enregistrée')
    expect(dialog()?.querySelector('textarea')?.value).toBe('Les photos sont claires.')
    expect(button('Confirmer la réception').disabled).toBe(false)
  })

  // jsdom ne calcule pas la mise en page : seules les classes sont vérifiables ici.
  it('au téléphone : plein écran, la décision au-dessus d\'« Annuler », sur toute la largeur', async () => {
    serverHolds([makeDispute()])
    await openPage()
    await click(button('Donner raison à la Face'))

    expect([...dialog()!.classList]).toEqual(expect.arrayContaining(['h-dvh', 'w-full']))
    const cancel = button('Annuler')
    expect([...cancel.parentElement!.classList]).toEqual(expect.arrayContaining(['flex-col-reverse', 'sm:flex-row']))
    expect(cancel.nextElementSibling).toBe(button('Confirmer la réception'))
  })

  it('au clavier : le focus entre dans la fenêtre, Échap ferme et le rend au bouton', async () => {
    serverHolds([makeDispute()])
    await openPage()
    const trigger = button('Donner raison à la Face')
    trigger.focus()
    await click(trigger)
    expect(dialog()?.contains(document.activeElement)).toBe(true)

    document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await flushPromises()

    expect(dialog()).toBeNull()
    expect(document.activeElement).toBe(trigger)
  })

  describe('raison au Producteur', () => {
    const producerRight: AdminUgcDisputeOption = {
      outcome: 'favor_producer',
      title: 'Le Producteur a raison',
      action_label: 'Donner raison au Producteur',
      closes_deal: true,
      refund_amount: 36000,
      blocked_reason: null,
      summary: [
        { icon: 'closed', lead: null, text: 'Deal clos par litige' },
        { icon: 'wallet', lead: '36 000 F CFA', text: 'rendus à Nala Cosmétiques' },
        { icon: 'fee', lead: null, text: 'WeAct garde 8 000 F CFA' },
      ],
      confirm: {
        title: 'Donner raison à Nala Cosmétiques ?',
        consequences: [
          { icon: 'closed', lead: null, text: 'Le deal est clos. Aïcha Dossou ne livre plus de vidéo.' },
          { icon: 'wallet', lead: '36 000 F CFA', text: 'sont crédités sur le portefeuille de Nala Cosmétiques.' },
          { icon: 'fee', lead: null, text: 'WeAct garde 8 000 F CFA : 4 000 F CFA de frais et 4 000 F CFA de part de palier.' },
          { icon: 'person', lead: null, text: 'Aïcha Dossou n\'est pas suspendue.' },
        ],
        submit_label: 'Clore et rendre 36 000 F CFA',
      },
    }
    /** Le séquestre a été rendu entre-temps : même choix, plus rien à rendre. */
    const nothingLeft: AdminUgcDisputeOption = {
      ...producerRight,
      refund_amount: 0,
      summary: [{ icon: 'wallet', lead: '0 F CFA', text: 'à rendre : 36 000 F CFA déjà rendus' }],
      confirm: {
        title: 'Donner raison à Nala Cosmétiques ?',
        consequences: [
          { icon: 'wallet', lead: '0 F CFA', text: 'à rendre : les 36 000 F CFA ont déjà été rendus le 22 décembre 2026, à la suspension d\'Aïcha Dossou.' },
        ],
        submit_label: 'Clore sans remboursement',
      },
    }
    const withOption = (option: AdminUgcDisputeOption) => makeDispute({ options: [option, ...makeDispute().options] })
    const CHANGED = 'Le montant à rendre a changé depuis l\'affichage de ce litige. Relisez ce qui va se passer, puis confirmez de nouveau.'

    it('montre le montant rendu et gardé avant d\'agir, puis envoie le montant affiché', async () => {
      serverHolds([withOption(producerRight)])
      const page = await openPage()
      const panel = page.get('[data-testid="ugc-dispute-decision"]')
      expect(panel.get('strong').text()).toBe('36 000 F CFA')
      expect(panel.text()).toContain('WeAct garde 8 000 F CFA')

      await click(button('Donner raison au Producteur'))
      for (const line of producerRight.confirm.consequences) expect(dialog()!.textContent).toContain(line.text)
      const submit = button('Clore et rendre 36 000 F CFA')
      expect(submit.className).toContain('bg-red-600')

      http.post.mockResolvedValue({ data: { data: {}, message: 'Décision enregistrée.' } })
      serverHolds([])
      await writeNote('Ce n\'est pas le produit envoyé.')
      await click(submit)

      expect(http.post).toHaveBeenCalledExactlyOnceWith('/admin/ugc/disputes/litige-aicha/resolve', {
        outcome: 'favor_producer',
        notes: 'Ce n\'est pas le produit envoyé.',
        expected_refund: 36000,
      })
      expect(dialog()).toBeNull()
      expect(toast.success).toHaveBeenCalledWith('Décision enregistrée.')
      expect(page.text()).toContain('Aucun litige à trancher')
    })

    it('montant changé entre-temps : la fenêtre montre la nouvelle conséquence et garde le motif', async () => {
      serverHolds([withOption(producerRight)])
      const page = await openPage()
      await click(button('Donner raison au Producteur'))
      await writeNote('Ce n\'est pas le produit envoyé.')
      http.post.mockRejectedValueOnce(apiError(409, {
        error: { code: 'CONFLICT', message: CHANGED, dispute: withOption(nothingLeft) },
      }))
      await click(button('Clore et rendre 36 000 F CFA'))

      expect(dialog()!.querySelector('[role="alert"]')!.textContent).toContain(CHANGED)
      expect(dialog()!.textContent).toContain('ont déjà été rendus le 22 décembre 2026')
      expect(dialog()!.textContent).not.toContain('sont crédités')
      expect(dialog()!.querySelector('textarea')!.value).toBe('Ce n\'est pas le produit envoyé.')
      // Le focus quitte le bouton : une seconde frappe ne confirme pas un texte non relu.
      expect(document.activeElement?.textContent).toContain('Ce qui va se passer')
      // Le litige reste à trancher, avec sa nouvelle conséquence.
      expect(page.text()).toContain('À trancher (1)')
      expect(page.get('[data-testid="ugc-dispute-decision"]').text()).toContain('36 000 F CFA déjà rendus')
      expect(toast.success).not.toHaveBeenCalled()

      http.post.mockResolvedValue({ data: { data: {}, message: 'Décision enregistrée.' } })
      await click(button('Clore sans remboursement'))
      expect(http.post.mock.lastCall![1]).toMatchObject({ outcome: 'favor_producer', expected_refund: 0 })
      expect(dialog()).toBeNull()
    })

    it('argent introuvable : la raison remplace le bouton, l\'autre choix reste possible', async () => {
      const reason = 'Le séquestre de ce booking n\'est ni bloqué ni déjà rendu. Faites vérifier le booking par l\'équipe technique avant de donner raison au Producteur.'
      serverHolds([withOption({ ...producerRight, refund_amount: 0, blocked_reason: reason })])
      const panel = (await openPage()).get('[data-testid="ugc-dispute-decision"]')

      expect(panel.text()).toContain(reason)
      expect(panel.text()).not.toContain('Deal clos par litige')
      expect(panel.findAll('button').map((b) => b.text())).toEqual(['Donner raison à la Face'])
    })

    it.each([
      ['rouverte', 'La place est rouverte aux candidatures jusqu\'au 20 décembre 2026.'],
      ['non rouverte', 'La place n\'est pas rouverte : les candidatures sont closes depuis le 12 décembre 2026.'],
    ])('mission produit seul, place %s : explique les 0 F et annonce la place avant de confirmer', async (_case, place) => {
      const missionPlace: AdminUgcDisputeOption = {
        ...producerRight,
        refund_amount: 0,
        summary: [
          { icon: 'closed', lead: null, text: 'Deal clos par litige' },
          { icon: 'wallet', lead: '0 F CFA', text: 'à rendre : la commission couvre toutes les places' },
          { icon: 'place', lead: null, text: 'Résumé de la place' },
        ],
        confirm: {
          title: 'Donner raison à Maison Tissée ?',
          consequences: [
            { icon: 'closed', lead: null, text: 'Le deal est clos. Kossi Amevor ne livre plus de vidéo.' },
            { icon: 'wallet', lead: '0 F CFA', text: 'à rendre : la commission couvre toutes les places de la mission.' },
            { icon: 'place', lead: null, text: place },
            { icon: 'person', lead: null, text: 'Kossi Amevor n\'est pas suspendu.' },
          ],
          submit_label: 'Clore sans remboursement',
        },
      }
      serverHolds([{ ...OLDEST, options: [missionPlace] }])
      const page = await openPage()
      const panel = page.get('[data-testid="ugc-dispute-decision"]')
      expect(panel.text()).toContain('0 F CFA à rendre : la commission couvre toutes les places')
      const placeLine = panel.findAll('li').find((line) => line.text() === 'Résumé de la place')!
      expect(placeLine.get('svg').classes()).toContain('lucide-users')

      await click(button('Donner raison au Producteur'))
      expect([...dialog()!.querySelectorAll('li')].map((line) => line.textContent!.trim())).toEqual([
        'Le deal est clos. Kossi Amevor ne livre plus de vidéo.',
        '0 F CFA à rendre : la commission couvre toutes les places de la mission.',
        place,
        'Kossi Amevor n\'est pas suspendu.',
      ])

      http.post.mockResolvedValue({ data: { data: {}, message: 'Décision enregistrée.' } })
      serverHolds([])
      await writeNote('Ce n\'est pas le pagne envoyé.')
      await click(button('Clore sans remboursement'))

      expect(http.post).toHaveBeenCalledExactlyOnceWith('/admin/ugc/disputes/litige-kossi/resolve', {
        outcome: 'favor_producer',
        notes: 'Ce n\'est pas le pagne envoyé.',
        expected_refund: 0,
      })
      expect(page.text()).toContain('Aucun litige à trancher')
    })

    it('refus du serveur : le message reste dans la fenêtre', async () => {
      serverHolds([withOption(producerRight)])
      await openPage()
      await click(button('Donner raison au Producteur'))
      await writeNote('Ce n\'est pas le produit envoyé.')
      http.post.mockRejectedValue(apiError(422, { error: { code: 'INVALID_STATUS', message: 'Le séquestre de ce booking n\'est ni bloqué ni déjà rendu.' } }))
      await click(button('Clore et rendre 36 000 F CFA'))

      expect(dialog()!.querySelector('[role="alert"]')!.textContent).toContain('ni bloqué ni déjà rendu')
    })
  })
})

describe('AdminUgcDisputesPage : produit non reçu', () => {
  const producerRight: AdminUgcDisputeOption = {
    outcome: 'favor_producer',
    title: 'Le Producteur a raison',
    action_label: 'Donner raison au Producteur',
    closes_deal: false,
    refund_amount: 0,
    blocked_reason: null,
    summary: [
      { icon: 'check', lead: null, text: 'Réception enregistrée, sans photo' },
      { icon: 'clock', lead: null, text: '7 jours pour envoyer la vidéo Unboxing' },
      { icon: 'wallet', lead: null, text: 'Aucun mouvement d\'argent' },
    ],
    confirm: {
      title: 'Donner raison à Nala Cosmétiques ?',
      consequences: [
        { icon: 'check', lead: null, text: 'La réception est enregistrée à la date de votre décision, sans photo.' },
        { icon: 'clock', lead: null, text: 'Aïcha Dossou a 7 jours pour envoyer sa vidéo Unboxing.' },
        { icon: 'wallet', lead: null, text: 'Aucun mouvement d\'argent.' },
        { icon: 'lock', lead: null, text: 'Nala Cosmétiques ne pourra pas contester cette réception.' },
      ],
      submit_label: 'Enregistrer la réception',
    },
  }
  const faceRight: AdminUgcDisputeOption = {
    outcome: 'favor_face',
    title: 'La Face a raison',
    action_label: 'Donner raison à la Face',
    closes_deal: true,
    refund_amount: 36000,
    blocked_reason: null,
    summary: [
      { icon: 'closed', lead: null, text: 'Deal clos par litige' },
      { icon: 'wallet', lead: '36 000 F CFA', text: 'rendus à Nala Cosmétiques' },
      { icon: 'fee', lead: null, text: 'WeAct garde 8 000 F CFA' },
    ],
    confirm: {
      title: 'Donner raison à Aïcha Dossou ?',
      consequences: [
        { icon: 'closed', lead: null, text: 'Le deal est clos. Aïcha Dossou n\'a pas de vidéo à livrer et garde son accès à l\'UGC.' },
        { icon: 'wallet', lead: '36 000 F CFA', text: 'sont crédités sur le portefeuille de Nala Cosmétiques.' },
      ],
      submit_label: 'Clore et rendre 36 000 F CFA',
    },
  }
  const notReceived = (overrides: Partial<AdminUgcDispute> = {}) => makeDispute({
    type: 'product_not_received',
    type_label: 'Produit non reçu',
    opened_by: 'face',
    opened_by_name: 'Aïcha Dossou',
    reason_label: 'Produit non reçu',
    message: 'Le point relais n\'a aucun colis à mon nom.',
    shipment: { ...makeDispute().shipment!, recu_le: null, step_label: 'Produit expédié', face_deadline_at: null },
    reception_photos: [],
    options: [producerRight, faceRight],
    ...overrides,
  })
  const receptionTitle = (page: VueWrapper) => detail(page).findAll('h3').filter((h) => h.text() === 'Photos de réception')

  it('montre le message de la Face et l\'envoi, sans rubrique de photos de réception', async () => {
    serverHolds([notReceived()])
    const page = await openPage()
    const text = detail(page).text().replace(/[\u00A0\u202F]/g, ' ')

    expect(detail(page).get('h2').text()).toBe('Produit non reçu')
    expect(text).toContain('Ouvert par Aïcha Dossou')
    expect(text).toContain('Motif et message de la Face')
    expect(text).toContain('Le point relais n\'a aucun colis à mon nom.')
    expect(text).toMatch(/Reçu le\s*Pas encore/)
    expect(receptionTitle(page)).toHaveLength(0)
    expect(page.findAll('img').map((img) => img.attributes('alt'))).toEqual(['Produit envoyé 1', 'Produit envoyé 2'])
  })

  it('une réception contestée sans photo garde sa rubrique', async () => {
    serverHolds([makeDispute({ reception_photos: [] })])
    const page = await openPage()

    expect(receptionTitle(page)).toHaveLength(1)
    expect(detail(page).text()).toContain('Aucune photo')
  })

  it('raison au Producteur : enregistre la réception, sans bouton rouge ni argent', async () => {
    serverHolds([notReceived()])
    const page = await openPage()
    const panel = page.get('[data-testid="ugc-dispute-decision"]')
    expect(panel.findAll('button').map((b) => b.text())).toEqual(['Donner raison au Producteur', 'Donner raison à la Face'])

    await click(button('Donner raison au Producteur'))
    const lines = [...dialog()!.querySelectorAll('li')]
    expect(lines.map((line) => line.textContent!.trim())).toEqual(producerRight.confirm.consequences.map((line) => line.text))
    expect(lines.map((line) => /lucide-(check|clock|wallet|lock)\b/.exec(line.querySelector('svg')!.getAttribute('class')!)?.[1]))
      .toEqual(['check', 'clock', 'wallet', 'lock'])
    const submit = button('Enregistrer la réception')
    expect(submit.className).not.toContain('bg-red-600')

    http.post.mockResolvedValue({ data: { data: {}, message: 'Décision enregistrée.' } })
    serverHolds([])
    await writeNote('Le transporteur fournit un bon de livraison signé.')
    await click(submit)

    expect(http.post).toHaveBeenCalledExactlyOnceWith('/admin/ugc/disputes/litige-aicha/resolve', {
      outcome: 'favor_producer',
      notes: 'Le transporteur fournit un bon de livraison signé.',
      expected_refund: 0,
    })
    expect(page.text()).toContain('Aucun litige à trancher')
  })

  it('raison à la Face : clôture en rouge, avec le montant affiché', async () => {
    serverHolds([notReceived()])
    await openPage()
    await click(button('Donner raison à la Face'))
    expect(dialog()!.textContent).toContain('n\'a pas de vidéo à livrer et garde son accès à l\'UGC.')
    const submit = button('Clore et rendre 36 000 F CFA')
    expect(submit.className).toContain('bg-red-600')

    http.post.mockResolvedValue({ data: { data: {}, message: 'Décision enregistrée.' } })
    serverHolds([])
    await writeNote('Le transporteur confirme la perte.')
    await click(submit)

    expect(http.post).toHaveBeenCalledExactlyOnceWith('/admin/ugc/disputes/litige-aicha/resolve', {
      outcome: 'favor_face',
      notes: 'Le transporteur confirme la perte.',
      expected_refund: 36000,
    })
  })

  it('la Face a confirmé entre-temps : le dit, et montre ses photos', async () => {
    const CONFIRMED = 'La Face a confirmé la réception du produit : ce litige est fermé. Votre décision n\'a pas été enregistrée.'
    serverHolds([notReceived()])
    const page = await openPage()
    await click(button('Donner raison à la Face'))
    await writeNote('Le transporteur confirme la perte.')
    http.post.mockRejectedValue(apiError(409, {
      error: {
        code: 'CONFLICT',
        message: CONFIRMED,
        dispute: notReceived({
          status: 'withdrawn',
          status_label: 'Litige retiré',
          withdrawn_at: '2026-12-16T10:58:00+00:00',
          options: [],
          reception_photos: [photo('recu-1')],
        }),
      },
    }))
    await click(button('Clore et rendre 36 000 F CFA'))

    expect(dialog()).toBeNull()
    expect(page.text()).toContain(CONFIRMED)
    expect(receptionTitle(page)).toHaveLength(1)
    expect(page.findAll('img').map((img) => img.attributes('alt'))).toContain('Photo de réception 1')
    expect(toast.success).not.toHaveBeenCalled()
  })
})

describe('AdminUgcDisputesPage : litige déjà tranché', () => {
  const decided = makeDispute({
    status: 'resolved',
    options: [],
    outcome: 'favor_face',
    outcome_label: 'La Face a raison',
    admin_note: 'Le coffret est visible sur la première photo.',
    resolved_by_name: 'Afi Mensah',
    resolved_at: '2026-12-16T10:30:00+00:00',
  })

  it('montre la décision de l\'autre administrateur à la place du panneau', async () => {
    serverHolds([makeDispute()])
    const page = await openPage()
    await click(button('Donner raison à la Face'))
    await writeNote('Les photos sont claires.')
    http.post.mockRejectedValue(apiError(409, {
      error: {
        code: 'CONFLICT',
        message: 'Ce litige vient d\'être tranché par Afi Mensah. Votre décision n\'a pas été enregistrée.',
        dispute: decided,
      },
    }))
    serverHolds([])
    await click(button('Confirmer la réception'))

    expect(dialog()).toBeNull()
    const banner = page.get('[role="alert"]')
    expect(banner.text()).toContain('Ce litige vient d\'être tranché par Afi Mensah.')
    expect(document.activeElement).toBe(banner.element)

    const target = banner.get('a').attributes('href')!.split('#')[1]!
    const decision = document.getElementById(target)!.textContent!
    expect(decision).toContain('La Face a raison')
    expect(decision).toContain('Le coffret est visible sur la première photo.')
    expect(decision).toContain('Afi Mensah')
    expect(decision).toContain('16 déc. 2026 à 11:30')
    expect(page.find('[data-testid="ugc-dispute-decision"] button').exists()).toBe(false)
    expect(page.text()).toContain('À trancher (0)')
    expect(useAdminUgcDisputeCount().openCount.value).toBe(0)
  })

  it('le lien d\'un litige qui n\'est plus ouvert le dit, sans en montrer un autre', async () => {
    serverHolds([OLDEST])
    const page = await openPage('/admin/ugc/disputes?litige=litige-aicha')

    expect(page.text()).toContain('Ce litige n\'est plus à trancher')
    expect(page.find('[data-testid="ugc-dispute-detail"]').exists()).toBe(false)
    expect(cards(page)).toHaveLength(1)
  })
})

describe('AdminUgcDisputesPage : états', () => {
  it('chargement : des squelettes annoncés, pas d\'état vide', async () => {
    http.get.mockReturnValue(new Promise(() => {}))
    const page = await openPage()

    expect(page.get('[role="status"]').text()).toBe('Chargement des litiges…')
    expect(page.text()).not.toContain('Aucun litige à trancher')
    expect(page.text()).not.toContain('À trancher (')
  })

  it('aucun litige', async () => {
    serverHolds([])
    const page = await openPage()

    expect(page.text()).toContain('Aucun litige à trancher')
    expect(page.text()).toContain('Un e-mail et un push vous préviennent.')
    expect(page.text()).toContain('À trancher (0)')
  })

  it('échec : message distinct du vide, « Réessayer » recharge', async () => {
    http.get.mockRejectedValue(new Error('Network Error'))
    const page = await openPage()

    expect(page.text()).toContain('Les litiges ne s\'affichent pas')
    expect(page.text()).not.toContain('Aucun litige à trancher')

    serverHolds([makeDispute()])
    await click(button('Réessayer'))
    expect(cards(page)).toHaveLength(1)
  })
})
