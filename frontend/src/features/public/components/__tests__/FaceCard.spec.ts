import { describe, it, expect, beforeEach } from 'vitest'
import { mount } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import FaceCard from '../FaceCard.vue'
import WBadge from '@/components/ui/WBadge.vue'
import type { PublicFace } from '../../services/publicFacesApi'

// Mock router
const router = createRouter({
  history: createMemoryHistory(),
  routes: [
    { path: '/', name: 'home', component: { template: '<div>Home</div>' } },
    { path: '/faces', name: 'public-faces-list', component: { template: '<div>Faces List</div>' } },
    { path: '/faces/:username', name: 'public-face-profile', component: { template: '<div>Face Profile</div>' } },
    {
      path: '/producer',
      component: { template: '<div><router-view /></div>' },
      children: [
        { path: 'faces', name: 'producer-faces-list', component: { template: '<div>Producer Faces</div>' } },
        { path: 'faces/:username', name: 'producer-face-profile', component: { template: '<div>Producer Profile</div>' } },
      ],
    },
  ],
})

const mockFace: PublicFace = {
  id: 1,
  username: 'adjoua-dossou',
  prenom: 'Adjoua',
  nom: 'Dossou',
  ville: 'Cotonou',
  pays: 'Bénin',
  categories: [{ value: 'acteur', label: 'Acteur' }],
  is_available: true,
  profile_photo_thumbnail_url: 'https://example.com/photo.jpg',
  average_rating: 4.5,
  has_elite_badge: false,
}

describe('FaceCard', () => {
  beforeEach(async () => {
    await router.push('/faces?page=5&search=Adjoua')
  })

  const mountCard = (face: Partial<PublicFace> = {}) => {
    return mount(FaceCard, {
      props: {
        face: { ...mockFace, ...face },
      },
      global: {
        plugins: [router],
      },
    })
  }

  describe('Rendering', () => {
    it('renders all required fields', () => {
      const wrapper = mountCard()

      expect(wrapper.text()).toContain('Adjoua')
      expect(wrapper.text()).toContain('Cotonou')
      expect(wrapper.text()).toContain('Acteur')
      expect(wrapper.text()).toContain('Disponible')
    })

    it('displays the correct data-testid', () => {
      const wrapper = mountCard()
      expect(wrapper.attributes('data-testid')).toBe('face-card-1')
    })

    it('displays profile photo with correct alt text', () => {
      const wrapper = mountCard()
      const img = wrapper.find('img')

      expect(img.exists()).toBe(true)
      expect(img.attributes('alt')).toBe('Photo de Adjoua')
      expect(img.attributes('src')).toBe('https://example.com/photo.jpg')
    })

    it('uses lazy loading for images', () => {
      const wrapper = mountCard()
      const img = wrapper.find('img')

      expect(img.attributes('loading')).toBe('lazy')
    })

    it('prefers the grid variant over medium and original', () => {
      const wrapper = mountCard({
        profile_photo_grid_url: 'https://example.com/grid.webp',
        profile_photo_medium_url: 'https://example.com/medium.webp',
        profile_photo_url: 'https://example.com/original.jpg',
      })

      expect(wrapper.find('img').attributes('src')).toBe('https://example.com/grid.webp')
    })

    it('exposes grid/medium variants as srcset with dimensions and async decoding', () => {
      const wrapper = mountCard({
        profile_photo_grid_url: 'https://example.com/grid.webp',
        profile_photo_medium_url: 'https://example.com/medium.webp',
      })
      const img = wrapper.find('img')

      expect(img.attributes('srcset')).toBe('https://example.com/grid.webp 400w, https://example.com/medium.webp 800w')
      expect(img.attributes('sizes')).toContain('50vw')
      expect(img.attributes('width')).toBe('400')
      expect(img.attributes('height')).toBe('500')
      expect(img.attributes('decoding')).toBe('async')
    })

    it('omits srcset when only one variant is available', () => {
      const wrapper = mountCard({ profile_photo_grid_url: 'https://example.com/grid.webp', profile_photo_medium_url: null })

      expect(wrapper.find('img').attributes('srcset')).toBeUndefined()
      expect(wrapper.find('img').attributes('sizes')).toBeUndefined()
    })

    it('loads eagerly with high priority when flagged as first row', () => {
      const wrapper = mount(FaceCard, {
        props: { face: mockFace, priority: true },
        global: { plugins: [router] },
      })
      const img = wrapper.find('img')

      expect(img.attributes('loading')).toBe('eager')
      expect(img.attributes('fetchpriority')).toBe('high')
    })

    it('falls back to medium then original when grid is missing', () => {
      const withMedium = mountCard({
        profile_photo_grid_url: null,
        profile_photo_medium_url: 'https://example.com/medium.webp',
        profile_photo_url: 'https://example.com/original.jpg',
      })
      expect(withMedium.find('img').attributes('src')).toBe('https://example.com/medium.webp')

      const originalOnly = mountCard({
        profile_photo_grid_url: null,
        profile_photo_medium_url: null,
        profile_photo_url: 'https://example.com/original.jpg',
      })
      expect(originalOnly.find('img').attributes('src')).toBe('https://example.com/original.jpg')
    })

    it('displays placeholder when no photo provided', () => {
      const wrapper = mountCard({ profile_photo_thumbnail_url: null })

      // Should not render img element
      expect(wrapper.find('img').exists()).toBe(false)

      // Should show placeholder with "Pas de photo" text
      expect(wrapper.text()).toContain('Pas de photo')

      // Should have aria-label for accessibility
      const placeholder = wrapper.find('[aria-label="Pas de photo pour Adjoua"]')
      expect(placeholder.exists()).toBe(true)
    })

    it('displays category badges from categories array', () => {
      const wrapper = mountCard()
      expect(wrapper.text()).toContain('Acteur')
    })

    it('displays multiple category badges', () => {
      const wrapper = mountCard({
        categories: [
          { value: 'acteur', label: 'Acteur' },
          { value: 'mannequin', label: 'Mannequin' },
        ],
      })
      expect(wrapper.text()).toContain('Acteur')
      expect(wrapper.text()).toContain('Mannequin')
    })

    it('hides ville when not provided', () => {
      const wrapper = mountCard({ ville: null })
      expect(wrapper.text()).not.toContain('Cotonou')
    })
  })

  describe('Availability indicator', () => {
    it('shows green indicator when available', () => {
      const wrapper = mountCard({ is_available: true })

      expect(wrapper.text()).toContain('Disponible')
      expect(wrapper.find('.bg-green-500').exists()).toBe(true)
    })

    it('shows gray indicator when unavailable', () => {
      const wrapper = mountCard({ is_available: false })

      expect(wrapper.text()).toContain('Indisponible')
      expect(wrapper.find('.bg-gray-400').exists()).toBe(true)
    })
  })

  describe('Navigation', () => {
    it('links to the correct face profile page', () => {
      const wrapper = mountCard()

      expect(wrapper.attributes('href')).toBe('/faces/adjoua-dossou?returnTo=%2Ffaces%3Fpage%3D5%26search%3DAdjoua')
    })

    it('links to the frontier-local profile when browsed from the producer dashboard', async () => {
      await router.push('/producer/faces?page=2')
      const wrapper = mountCard()

      // Same-frontier target keeps ProducerLayout mounted so the list stays cached.
      expect(wrapper.attributes('href')).toBe(
        '/producer/faces/adjoua-dossou?returnTo=%2Fproducer%2Ffaces%3Fpage%3D2',
      )
    })

    it('is keyboard accessible with RouterLink', () => {
      const wrapper = mountCard()

      // RouterLink is inherently focusable and keyboard accessible
      expect(wrapper.element.tagName).toBe('A')
      expect(wrapper.attributes('aria-label')).toBe('Voir le profil de Adjoua')
    })
  })

  describe('Accessibility', () => {
    it('has proper aria-label for screen readers', () => {
      const wrapper = mountCard()
      expect(wrapper.attributes('aria-label')).toBe('Voir le profil de Adjoua')
    })

    it('has focus-visible styles', () => {
      const wrapper = mountCard()
      expect(wrapper.classes()).toContain('focus-visible:outline-none')
      expect(wrapper.classes()).toContain('focus-visible:ring-2')
    })
  })

  describe('FP-2.12.1 — Élite badge (WBadge, inline après le prénom)', () => {
    it('renders WBadge in elite tier with halo when face.has_elite_badge is true', () => {
      const wrapper = mountCard({ has_elite_badge: true })
      const badge = wrapper.findComponent(WBadge)
      expect(badge.exists()).toBe(true)
      expect(badge.props('tier')).toBe('elite')
      expect(badge.props('size')).toBe(18)
      // Inline with the name, not a top-left overlay.
      expect(badge.classes()).not.toContain('top-3')
      expect(badge.classes()).not.toContain('left-3')
      // White drop-shadow halo for contrast against the dark bottom gradient.
      expect(badge.classes()).toContain('drop-shadow-[0_0_3px_rgba(255,255,255,0.95)]')
    })

    it('places the badge after the name in document order', () => {
      const wrapper = mountCard({ has_elite_badge: true, prenom: 'Adjoua' })
      const badge = wrapper.findComponent(WBadge)
      const name = wrapper.get('p.font-bold')
      // The name must precede the badge — "le nom puis le badge".
      expect(
        name.element.compareDocumentPosition(badge.element) &
          Node.DOCUMENT_POSITION_FOLLOWING,
      ).toBeTruthy()
    })

    it('does not render WBadge when face.has_elite_badge is false', () => {
      const wrapper = mountCard({ has_elite_badge: false })
      expect(wrapper.findComponent(WBadge).exists()).toBe(false)
    })
  })

  describe('Hover effects', () => {
    it('has hover scale class', () => {
      const wrapper = mountCard()
      expect(wrapper.classes()).toContain('hover:scale-[1.02]')
    })

    it('has hover shadow class', () => {
      const wrapper = mountCard()
      expect(wrapper.classes()).toContain('hover:shadow-lg')
    })

    it('has hover border color class', () => {
      const wrapper = mountCard()
      expect(wrapper.classes()).toContain('hover:border-[#198496]/30')
    })
  })

  describe('Nom affiché (lot B13)', () => {
    it('affiche le nom complet quand l\'API le fournit (Producer connecté)', () => {
      const wrapper = mountCard({ nom: 'Dossou' })
      expect(wrapper.find('[data-testid="face-card-name"]').text()).toBe('Adjoua Dossou')
    })

    it('affiche le prénom seul pour un invité (initiale non affichée)', () => {
      const wrapper = mountCard({ nom: 'D.' })
      expect(wrapper.find('[data-testid="face-card-name"]').text()).toBe('Adjoua')
    })

    it('affiche le prénom seul sans nom', () => {
      const wrapper = mountCard({ nom: null })
      expect(wrapper.find('[data-testid="face-card-name"]').text()).toBe('Adjoua')
    })
  })

  describe('Localisation et pays de résidence', () => {
    it('ne montre que la ville pour une Face du Bénin', () => {
      const wrapper = mountCard({ ville: 'Cotonou', pays: 'Bénin' })

      expect(wrapper.get('[data-testid="face-card-location"]').text()).toBe('Cotonou')
      expect(wrapper.find('[data-testid="face-card-country"]').exists()).toBe(false)
    })

    it('montre la ville puis le pays hors du Bénin', () => {
      const wrapper = mountCard({ ville: 'Lomé', pays: 'Togo' })

      expect(wrapper.get('[data-testid="face-card-location"]').text()).toBe('Lomé\u00A0·\u00A0Togo')
    })

    it('montre le pays seul quand la ville est vide', () => {
      const wrapper = mountCard({ ville: null, pays: 'France' })

      const location = wrapper.get('[data-testid="face-card-location"]')
      expect(location.text()).toBe('France')
      expect(wrapper.find('[data-testid="face-card-city"]').exists()).toBe(false)
    })

    it('ne change rien quand le pays est vide', () => {
      const wrapper = mountCard({ ville: 'Cotonou', pays: null })

      expect(wrapper.get('[data-testid="face-card-location"]').text()).toBe('Cotonou')
    })

    it('ne montre aucune ligne sans ville ni pays étranger', () => {
      const wrapper = mountCard({ ville: null, pays: 'Bénin' })

      expect(wrapper.find('[data-testid="face-card-location"]').exists()).toBe(false)
    })

    it('coupe la ville, jamais le pays', () => {
      const wrapper = mountCard({ ville: 'Yamoussoukro-Centre', pays: "Côte d'Ivoire" })

      expect(wrapper.get('[data-testid="face-card-city"]').classes()).toEqual(
        expect.arrayContaining(['min-w-0', 'truncate']),
      )
      const country = wrapper.get('[data-testid="face-card-country"]')
      expect(country.classes()).toContain('shrink-0')
      expect(country.classes()).not.toContain('truncate')
    })
  })
})
