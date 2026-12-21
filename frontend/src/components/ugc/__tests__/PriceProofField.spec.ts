import { describe, it, expect, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PriceProofField from '../PriceProofField.vue'

function makeFile(name: string, type: string, sizeBytes = 1024): File {
  const file = new File(['x'], name, { type })
  Object.defineProperty(file, 'size', { value: sizeBytes })
  return file
}

async function selectFiles(wrapper: ReturnType<typeof mount>, files: File[]): Promise<void> {
  const input = wrapper.find('[data-testid="price-proof-file-input"]')
  Object.defineProperty(input.element, 'files', { value: files, writable: true })
  await input.trigger('change')
}

const MB = 1024 * 1024

describe('PriceProofField', () => {
  it('explique la preuve et propose un fichier ou un lien', () => {
    const wrapper = mount(PriceProofField)

    expect(wrapper.text()).toContain('Preuve de prix')
    expect(wrapper.text()).toContain('Photo ou PDF de votre carte, d’un devis ou d’une facture, ou un lien vers votre site.')
    expect(wrapper.text()).toContain('L’administrateur la voit, et la Face aussi dès que la conversation s’ouvre.')
    expect(wrapper.text()).not.toContain('La Face et l’administrateur la voient.')
    expect(wrapper.find('[data-testid="price-proof-add-file"]').text()).toBe('Ajouter un fichier')
    expect(wrapper.find('[data-testid="price-proof-add-link"]').text()).toBe('Ajouter un lien')
    // #316 : une demande sans preuve passe d'abord par l'administrateur.
    expect(wrapper.text()).toContain('Sans preuve, un administrateur vérifie votre demande avant de l’envoyer.')
  })

  it('ajoute une photo et un PDF, et les montre avec leur type et leur taille', async () => {
    const wrapper = mount(PriceProofField, { props: { files: [] } })
    const photo = makeFile('carte.jpg', 'image/jpeg', 2 * MB)
    const pdf = makeFile('carte-des-soins-2026.pdf', 'application/pdf', 412 * 1024)

    await selectFiles(wrapper, [photo, pdf])
    expect(wrapper.emitted('update:files')![0]![0]).toEqual([photo, pdf])

    await wrapper.setProps({ files: [photo, pdf] })
    const rows = wrapper.findAll('[data-testid="price-proof-item"]')
    expect(rows).toHaveLength(2)
    expect(rows[1]!.text()).toContain('carte-des-soins-2026.pdf')
    expect(rows[1]!.text()).toContain('PDF · 412 Ko')
    expect(rows[0]!.text()).toContain('Photo · 2 Mo')
  })

  it.each([
    ['un document Word', makeFile('devis.docx', 'application/msword'), 'Chaque preuve doit être une photo (JPG ou PNG) ou un PDF.'],
    ['un PDF de plus de 10 Mo', makeFile('catalogue.pdf', 'application/pdf', 11 * MB), 'Chaque PDF ne doit pas dépasser 10 Mo.'],
    ['une photo de plus de 8 Mo', makeFile('carte.png', 'image/png', 9 * MB), 'Chaque photo ne doit pas dépasser 8 Mo.'],
  ])('refuse %s avec un message clair', async (_label, file, message) => {
    const wrapper = mount(PriceProofField)

    await selectFiles(wrapper, [file])

    expect(wrapper.emitted('update:files')).toBeUndefined()
    expect(wrapper.find('[data-testid="price-proof-error"]').text()).toBe(message)
  })

  it('ajoute un lien https et refuse une adresse sans https', async () => {
    const wrapper = mount(PriceProofField)

    await wrapper.find('[data-testid="price-proof-add-link"]').trigger('click')
    const input = wrapper.find('[data-testid="price-proof-link-input"]')
    expect(wrapper.find('label[for="price-proof-link"]').text()).toBe('Lien vers vos prix')

    await input.setValue('http://spa-lumiere.bj')
    await wrapper.find('[data-testid="price-proof-link-confirm"]').trigger('click')
    expect(wrapper.emitted('update:links')).toBeUndefined()
    expect(wrapper.find('[data-testid="price-proof-error"]').text()).toBe('Le lien doit commencer par https://, par exemple https://votre-site.com.')

    await input.setValue('  https://spa-lumiere.bj/tarifs  ')
    await wrapper.find('[data-testid="price-proof-link-confirm"]').trigger('click')
    expect(wrapper.emitted('update:links')![0]![0]).toEqual(['https://spa-lumiere.bj/tarifs'])
    expect(wrapper.find('[data-testid="price-proof-error"]').exists()).toBe(false)
  })

  it('retire une preuve', async () => {
    const pdf = makeFile('devis.pdf', 'application/pdf')
    const wrapper = mount(PriceProofField, { props: { files: [pdf], links: ['https://spa-lumiere.bj'] } })

    const remove = wrapper.findAll('[data-testid="price-proof-remove"]')
    expect(remove[0]!.attributes('aria-label')).toBe('Retirer devis.pdf')
    await remove[1]!.trigger('click')

    expect(wrapper.emitted('update:links')![0]![0]).toEqual([])
  })

  it('ne propose plus d’ajout au-delà de 5 preuves', () => {
    const files = [1, 2, 3].map((n) => makeFile(`devis-${n}.pdf`, 'application/pdf'))
    const wrapper = mount(PriceProofField, { props: { files, links: ['https://a.bj', 'https://b.bj'] } })

    expect(wrapper.find('[data-testid="price-proof-add-file"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="price-proof-add-link"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('5 preuves au plus : retirez-en une pour en ajouter une autre.')
  })

  it('affiche l’erreur renvoyée par le serveur', () => {
    const wrapper = mount(PriceProofField, { props: { error: 'Chaque PDF ne doit pas dépasser 10 Mo.' } })

    expect(wrapper.find('[data-testid="price-proof-error"]').attributes('role')).toBe('alert')
    expect(wrapper.find('[data-testid="price-proof-error"]').text()).toBe('Chaque PDF ne doit pas dépasser 10 Mo.')
  })

  it('Échap ferme la saisie du lien sans fermer le formulaire autour, et rend le focus', async () => {
    const parentKeydown = vi.fn()
    const wrapper = mount(
      { components: { PriceProofField }, template: '<div @keydown="onKey"><PriceProofField /></div>', methods: { onKey: parentKeydown } },
      { attachTo: document.body },
    )

    await wrapper.find('[data-testid="price-proof-add-link"]').trigger('click')
    await wrapper.find('[data-testid="price-proof-link-input"]').trigger('keydown', { key: 'Escape' })
    await flushPromises()

    expect(parentKeydown).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="price-proof-link-input"]').exists()).toBe(false)
    expect(document.activeElement).toBe(wrapper.find('[data-testid="price-proof-add-link"]').element)
    wrapper.unmount()
  })
})
