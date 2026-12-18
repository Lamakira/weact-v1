import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import UgcVisitConfirmDialog from '../UgcVisitConfirmDialog.vue'

/**
 * Confirmation de passage (#320, maquette F2) : 1 ou 2 photos, question de valeur sur un deal du
 * nouveau régime, refus affichés à côté des champs, bouton toujours actif hors envoi.
 */
beforeAll(() => {
  // jsdom ne fournit pas les URL objet des aperçus.
  URL.createObjectURL = () => 'blob:preview'
  URL.revokeObjectURL = () => undefined
})

let wrapper: VueWrapper | null = null

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
  document.body.innerHTML = ''
})

function mountDialog(props: Partial<{ asksValue: boolean; isSubmitting: boolean; failure: string | null }> = {}) {
  wrapper = mount(UgcVisitConfirmDialog, {
    props: {
      isOpen: false,
      subtitle: 'Soin visage éclat 60 min · Spa Lumière',
      producerName: 'Spa Lumière',
      declaredValue: 60000,
      asksValue: props.asksValue ?? true,
      isSubmitting: props.isSubmitting ?? false,
      failure: props.failure ?? null,
    },
    attachTo: document.body,
  })
  return wrapper
}

async function open(w: VueWrapper): Promise<void> {
  await w.setProps({ isOpen: true })
  await nextTick()
}

const q = (testid: string): HTMLElement | null => document.body.querySelector(`[data-testid="${testid}"]`)

async function addPhoto(name = 'cabine.jpg'): Promise<void> {
  const input = q('product-photos-input') as HTMLInputElement
  const file = new File(['x'], name, { type: 'image/jpeg' })
  Object.defineProperty(input, 'files', { value: [file], configurable: true })
  input.dispatchEvent(new Event('change'))
  await nextTick()
}

async function chooseAnswer(answer: 'yes' | 'no' | 'unknown'): Promise<void> {
  const radio = document.body.querySelector(`[data-testid="ugc-value-answer-${answer}"] input`) as HTMLInputElement
  radio.checked = true
  radio.dispatchEvent(new Event('change'))
  await nextTick()
}

async function submit(): Promise<void> {
  ;(q('ugc-visit-submit') as HTMLButtonElement).click()
  await nextTick()
  await nextTick()
}

describe('UgcVisitConfirmDialog', () => {
  it('shows the title, the deal, the photo field, the value question and what happens next', async () => {
    const w = mountDialog()
    await open(w)

    const dialog = q('ugc-visit-dialog')
    expect(dialog?.getAttribute('role')).toBe('dialog')
    expect(dialog?.textContent).toContain('Confirmer mon passage')
    expect(dialog?.textContent).toContain('Soin visage éclat 60 min · Spa Lumière')
    expect(dialog?.textContent).toContain('Photos de votre passage')
    expect(dialog?.textContent).toContain('La valeur annoncée correspond-elle\u00A0?')
    expect(dialog?.textContent).toContain('Spa Lumière annonce')
    expect(dialog?.textContent).toContain('Spa Lumière ne voit pas qui a répondu.')
    expect(dialog?.textContent).toContain('Après votre confirmation')
    expect(dialog?.textContent).toContain('Vous avez 3\u00A0jours pour livrer la vidéo sur place.')
    // Le recours du Producteur (#321) : signaler une fausse confirmation pendant 3 jours.
    expect(dialog?.textContent).toContain('Spa Lumière voit vos photos et peut signaler une fausse confirmation pendant 3\u00A0jours.')
  })

  it('keeps the submit button enabled and shows both errors when nothing is filled in', async () => {
    const w = mountDialog()
    await open(w)

    expect((q('ugc-visit-submit') as HTMLButtonElement).disabled).toBe(false)
    await submit()

    expect(q('product-photos-error')?.textContent).toContain('Ajoutez au moins une photo de votre passage.')
    expect(q('ugc-visit-answer-error')?.textContent).toContain('Dites si la valeur annoncée correspond à la prestation reçue.')
    expect(w.emitted('submit')).toBeUndefined()
  })

  it('focuses the first error, links the answer error to its question and announces it', async () => {
    const w = mountDialog()
    await open(w)
    await submit()
    await nextTick()

    // Pas de photo : le focus va sur « Ajouter une photo ».
    expect(document.activeElement).toBe(q('add-product-photo'))
    const question = q('ugc-value-question')
    expect(question?.getAttribute('aria-describedby')).toBe('ugc-visit-answer-error')
    expect(question?.getAttribute('aria-invalid')).toBe('true')
    expect(q('ugc-visit-answer-error')?.getAttribute('aria-live')).toBe('polite')

    // Photo ajoutée, réponse manquante : le focus va sur la question.
    await addPhoto()
    await submit()
    await nextTick()
    expect((document.activeElement as HTMLInputElement | null)?.type).toBe('radio')
    expect(q('ugc-value-question')?.contains(document.activeElement)).toBe(true)
  })

  it('keeps its label while sending and adds a spinner', async () => {
    const w = mountDialog({ isSubmitting: true })
    await open(w)

    const button = q('ugc-visit-submit') as HTMLButtonElement
    expect(button.textContent).toContain('Confirmer mon passage')
    expect(button.querySelector('svg.animate-spin')).not.toBeNull()
  })

  it('tells that an administrator will check the value after a No, and sends the photo and the answer', async () => {
    const w = mountDialog()
    await open(w)
    await addPhoto()
    await chooseAnswer('no')

    expect(q('ugc-visit-answer-no')?.textContent).toContain('Un administrateur vérifiera la valeur. Votre deal continue normalement.')

    await submit()
    const payload = w.emitted('submit')?.[0]?.[0] as { photos: File[]; valueAnswer: string | null }
    expect(payload.photos).toHaveLength(1)
    expect(payload.photos[0]?.name).toBe('cabine.jpg')
    expect(payload.valueAnswer).toBe('no')
  })

  it('does not ask the value question on an older deal', async () => {
    const w = mountDialog({ asksValue: false })
    await open(w)
    expect(q('ugc-value-question')).toBeNull()

    await addPhoto()
    await submit()
    const payload = w.emitted('submit')?.[0]?.[0] as { valueAnswer: string | null }
    expect(payload.valueAnswer).toBeNull()
  })

  it('accepts at most 2 photos', async () => {
    const w = mountDialog()
    await open(w)
    await addPhoto('1.jpg')
    await addPhoto('2.jpg')

    expect(q('add-product-photo')).toBeNull()
    expect(document.body.querySelectorAll('[data-testid="product-photo-preview"]')).toHaveLength(2)
    expect(document.body.querySelector('[data-testid="product-photo-preview"] img')?.getAttribute('alt')).toBe('Photo de votre passage 1')

    // Une troisième photo choisie d'un coup est refusée avec le bon nom.
    await w.setProps({ isOpen: false })
    await open(w)
    const input = q('product-photos-input') as HTMLInputElement
    const files = ['1.jpg', '2.jpg', '3.jpg'].map((name) => new File(['x'], name, { type: 'image/jpeg' }))
    Object.defineProperty(input, 'files', { value: files, configurable: true })
    input.dispatchEvent(new Event('change'))
    await nextTick()
    expect(q('product-photos-error')?.textContent).toContain('Vous ne pouvez joindre que 2 photos de votre passage.')
  })

  it('shows the server refusal inside the dialog and keeps it open', async () => {
    const w = mountDialog({ failure: 'Vous pourrez confirmer votre passage à partir du 24 décembre 2026, premier jour de la période de validité.' })
    await open(w)

    const failure = q('ugc-visit-failure')
    expect(failure?.getAttribute('role')).toBe('alert')
    expect(failure?.textContent).toContain('à partir du 24 décembre 2026')
  })

  it('cannot be closed while sending', async () => {
    const w = mountDialog({ isSubmitting: true })
    await open(w)

    expect((q('ugc-visit-submit') as HTMLButtonElement).disabled).toBe(true)
    ;(q('ugc-visit-cancel') as HTMLButtonElement).click()
    await nextTick()
    expect(w.emitted('close')).toBeUndefined()
  })
})
