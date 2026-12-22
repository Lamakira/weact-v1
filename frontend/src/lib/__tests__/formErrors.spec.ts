import { describe, it, expect, vi, afterEach } from 'vitest'
import { focusFirstError } from '../formErrors'

function mountForm(inner: string): HTMLFormElement {
  document.body.innerHTML = `<form>${inner}</form>`
  return document.body.querySelector('form')!
}

const byId = (id: string): HTMLElement => document.getElementById(id)!

const textField = `
  <div id="zone-nom">
    <div><input id="nom" aria-invalid="true" aria-describedby="nom-error" /></div>
    <p id="nom-error" data-testid="nom-error">Requis</p>
  </div>`

const banner = `<div id="banner" role="alert" data-testid="api-error"><p>Refusé</p></div>`

afterEach(() => {
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
})

describe('focusFirstError', () => {
  it('champ texte : focus sur le champ, défilement centré sur le champ et son message', async () => {
    const form = mountForm(textField)
    const scroll = vi.fn()
    byId('zone-nom').scrollIntoView = scroll
    const focus = vi.spyOn(byId('nom'), 'focus')

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('nom'))
    expect(focus).toHaveBeenCalledWith({ preventScroll: true })
    expect(scroll).toHaveBeenCalledWith({ block: 'center', behavior: 'smooth' })
  })

  it('mouvement réduit : défilement immédiat', async () => {
    vi.stubGlobal('matchMedia', () => ({ matches: true }))
    const form = mountForm(textField)
    const scroll = vi.fn()
    byId('zone-nom').scrollIntoView = scroll

    await focusFirstError(form)

    expect(scroll).toHaveBeenCalledWith({ block: 'center', behavior: 'auto' })
  })

  it('liste sans aria-invalid : le déclencheur à côté du message', async () => {
    const form = mountForm(`
      <input id="avant" />
      <div>
        <div><button type="button" id="lieu">Sélectionnez</button></div>
        <p id="lieu-error">Choisissez un lieu</p>
      </div>`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('lieu'))
  })

  it('liste Reka : le déclencheur, pas le select natif caché qui le suit', async () => {
    const form = mountForm(`
      <div>
        <div>
          <button type="button" id="lieu">Sélectionnez</button>
          <select aria-hidden="true" tabindex="-1"><option></option></select>
        </div>
        <p id="lieu-error">Choisissez un lieu</p>
      </div>`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('lieu'))
  })

  it('groupe radio : le bouton radio le plus proche du message', async () => {
    const form = mountForm(`
      <div>
        <fieldset>
          <legend>Où ?</legend>
          <input type="radio" id="sur-place" name="lieu" />
          <input type="radio" id="domicile" name="lieu" />
          <p role="alert" data-testid="location-error">Choisissez</p>
        </fieldset>
      </div>`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('domicile'))
  })

  it('groupe non focalisable en erreur : le premier contrôle qu’il contient', async () => {
    const form = mountForm(`
      <div>
        <div role="group" aria-invalid="true" aria-describedby="type-error">
          <button type="button" id="seul">Produit seul</button>
          <button type="button" id="argent">Produit + argent</button>
        </div>
        <p id="type-error">Choisissez</p>
      </div>`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('seul'))
  })

  it('photos : le bouton d’ajout à côté du paragraphe, pas le champ fichier', async () => {
    const form = mountForm(`
      <input id="nom-produit" />
      <div>
        <button type="button" id="ajouter">Ajouter une photo</button>
        <p role="alert" data-testid="product-photos-error">Au moins une photo</p>
        <input type="file" id="fichier" />
      </div>`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('ajouter'))
  })

  it('bannière seule : rendue focalisable et visée', async () => {
    const form = mountForm(`${banner}<div><input id="nom" /></div>`)

    await focusFirstError(form)

    expect(byId('banner').getAttribute('tabindex')).toBe('-1')
    expect(document.activeElement).toBe(byId('banner'))
  })

  it('bannière et champ : le champ passe avant', async () => {
    const form = mountForm(`${banner}${textField}`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('nom'))
  })

  it('bannière dans le fieldset englobant tout le formulaire : reste une bannière', async () => {
    const form = mountForm(`
      <fieldset class="contents">
        ${banner}
        <div><input id="titre" /></div>
      </fieldset>`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('banner'))
  })

  it('bannière dans le fieldset englobant, avec un champ plus bas : le champ', async () => {
    const form = mountForm(`
      <fieldset class="contents">
        ${banner}
        <div><input id="titre" /></div>
        ${textField}
      </fieldset>`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('nom'))
  })

  it('alerte qui gère son focus (tabindex -1) : une bannière, pas le champ voisin', async () => {
    const form = mountForm(`
      <div>
        <div role="alert" tabindex="-1">Vous ne pouvez plus proposer d’UGC</div>
        <input id="voisin" />
      </div>
      ${textField}`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('nom'))
  })

  it('plusieurs erreurs : la première dans l’ordre du DOM', async () => {
    const form = mountForm(`
      <div><button type="button" id="premier">x</button><p id="premier-error">A</p></div>
      ${textField}`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('premier'))
  })

  it('contrôle désactivé par un fieldset : ignoré', async () => {
    const form = mountForm(`
      <div>
        <fieldset disabled><legend>x</legend><input id="bloque" aria-invalid="true" /></fieldset>
      </div>
      ${textField}`)

    await focusFirstError(form)

    expect(document.activeElement).toBe(byId('nom'))
  })

  it('rien en erreur, ou pas de racine : le focus ne bouge pas', async () => {
    const form = mountForm('<input id="nom" />')

    await focusFirstError(form)
    await focusFirstError(null)

    expect(document.activeElement).toBe(document.body)
  })
})
