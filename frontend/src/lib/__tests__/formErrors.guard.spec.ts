import { describe, expect, it } from 'vitest'

/**
 * Un formulaire vee-validate plus haut que l'écran doit amener à la première erreur :
 * `focusFirstError` (lib/formErrors), jamais une version écrite à la main.
 */
const sources = import.meta.glob('/src/**/*.vue', { query: '?raw', import: 'default', eager: true }) as Record<
  string,
  string
>

// Formulaires courts, entièrement visibles à l'écran.
const SHORT_FORMS = [
  'LoginForm.vue', // connexion
  'PasswordChangeForm.vue', // changement de mot de passe
  'AdminResetPasswordPage.vue', // réinitialisation admin
  'AdminForgotPasswordPage.vue', // oubli admin
  'AdminLoginPage.vue', // connexion admin
  'AdminCreatePage.vue', // création d'un admin
]

const forms = Object.entries(sources).filter(
  ([, content]) => /import\s*\{[^}]*\buseForm\b[^}]*\}\s*from\s*'vee-validate'/.test(content),
)
const fileName = (path: string): string => path.split('/').pop()!

describe('formulaires : la première erreur reçoit le focus', () => {
  it('trouve les formulaires vee-validate', () => {
    expect(forms.length).toBeGreaterThanOrEqual(10)
  })

  it('tout formulaire hors exceptions appelle focusFirstError', () => {
    const offenders = forms
      .filter(([path, content]) => !SHORT_FORMS.includes(fileName(path)) && !content.includes('focusFirstError('))
      .map(([path]) => path)

    expect(offenders).toEqual([])
  })

  it('coupe la validation du navigateur, qui bloquerait l\'envoi avant nos messages', () => {
    const offenders = forms
      .filter(([, content]) => content.includes('focusFirstError('))
      .filter(([, content]) => !/<form\b[^>]*\bnovalidate\b/.test(content))
      .map(([path]) => path)

    expect(offenders).toEqual([])
  })

  it('aucune exception périmée', () => {
    const names = forms.map(([path]) => fileName(path))
    expect(SHORT_FORMS.filter((name) => !names.includes(name))).toEqual([])
  })
})
