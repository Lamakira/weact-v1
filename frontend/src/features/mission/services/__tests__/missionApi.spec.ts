import { describe, it, expect, vi, beforeEach } from 'vitest'
import type { CreateMissionData } from '../../types'

const mockPost = vi.fn()
const mockGet = vi.fn()
const mockGetCsrfCookie = vi.fn()

vi.mock('@/services/apiClient', () => ({
  default: {
    post: (...args: unknown[]) => mockPost(...args),
    get: (...args: unknown[]) => mockGet(...args),
    put: vi.fn(),
    delete: vi.fn(),
  },
  getCsrfCookie: (...args: unknown[]) => mockGetCsrfCookie(...args),
}))

import { missionApi } from '../missionApi'

function makeUgcData(overrides: Partial<CreateMissionData> = {}): CreateMissionData {
  return {
    titre: 'Appel UGC — Unboxing Tenue Shade Fit',
    description: 'Unboxing + avis de notre nouvelle tenue.',
    profil_recherche: 'Créatrices lifestyle',
    date_limite_candidature: '2026-08-01',
    nombre_faces_voulu: 3,
    type_mission: 'ugc',
    genre_voulu: 'femme',
    type_compensation: 'product',
    nom_produit: 'Tenue Shade Fit',
    valeur_produit: 20000,
    ...overrides,
  }
}

describe('missionApi.createMission — preuve de prix (#315)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockPost.mockResolvedValue({ data: { data: { id: 'm-1' } } })
    mockGetCsrfCookie.mockResolvedValue(undefined)
  })

  it('envoie les fichiers et les liens de preuve en tableaux multipart', async () => {
    const pdf = new File(['%PDF-'], 'tarifs.pdf', { type: 'application/pdf' })

    await missionApi.createMission(makeUgcData({ price_proof_files: [pdf], price_proof_links: ['https://spa-lumiere.bj'] }))

    const formData = mockPost.mock.calls[0]![1] as FormData
    expect(formData.getAll('price_proof_files[]')).toEqual([pdf])
    expect(formData.getAll('price_proof_links[]')).toEqual(['https://spa-lumiere.bj'])
  })
})

describe('missionApi.createMission — FormData photos produit', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockPost.mockResolvedValue({ data: { data: { id: 'm-1' } } })
    mockGetCsrfCookie.mockResolvedValue(undefined)
  })

  it('sends plain JSON when no photo is attached (création inchangée)', async () => {
    await missionApi.createMission(makeUgcData())

    const [url, payload] = mockPost.mock.calls[0]!
    expect(url).toBe('/producer/missions')
    expect(payload).not.toBeInstanceOf(FormData)
    expect(payload).toMatchObject({ nom_produit: 'Tenue Shade Fit' })
    expect('product_photos' in (payload as Record<string, unknown>)).toBe(false)
  })

  it('switches to multipart FormData when photos are attached', async () => {
    const photo = new File(['a'], 'produit.jpg', { type: 'image/jpeg' })

    await missionApi.createMission(makeUgcData({ product_photos: [photo] }))

    const [url, payload, config] = mockPost.mock.calls[0]!
    expect(url).toBe('/producer/missions')
    expect(payload).toBeInstanceOf(FormData)

    const formData = payload as FormData
    expect(formData.get('titre')).toBe('Appel UGC — Unboxing Tenue Shade Fit')
    expect(formData.get('valeur_produit')).toBe('20000')
    expect(formData.get('nombre_faces_voulu')).toBe('3')
    expect(formData.getAll('product_photos[]')).toEqual([photo])
    expect((config as { headers: Record<string, string> }).headers['Content-Type']).toBe(
      'multipart/form-data',
    )
  })

  it('omits undefined optional fields from the FormData payload', async () => {
    const photo = new File(['a'], 'produit.jpg', { type: 'image/jpeg' })

    await missionApi.createMission(makeUgcData({ product_photos: [photo] }))

    const formData = mockPost.mock.calls[0]![1] as FormData
    expect(formData.has('budget')).toBe(false)
    expect(formData.has('date_tournage')).toBe(false)
    expect(formData.has('lieu')).toBe(false)
  })
})

describe('missionApi.createMission — autorisation d\'image', () => {
  const imageTerms = {
    finalite: 'Publicité',
    supports: ['social', 'web'] as ('social' | 'web')[],
    territoire: 'west_africa' as const,
    duree_annees: 5 as const,
  }
  const signature = { name: 'Jean Producteur', code: '123456' }

  beforeEach(() => {
    vi.clearAllMocks()
    mockPost.mockResolvedValue({ data: { data: { id: 'm-1' } } })
    mockGetCsrfCookie.mockResolvedValue(undefined)
  })

  it('JSON : image_terms et signature partent en objets imbriqués', async () => {
    await missionApi.createMission(makeUgcData({ image_terms: imageTerms, signature }))

    const payload = mockPost.mock.calls[0]![1] as Record<string, unknown>
    expect(payload).not.toBeInstanceOf(FormData)
    expect(payload.image_terms).toEqual(imageTerms)
    expect(payload.signature).toEqual(signature)
  })

  it('multipart : notation à crochets, jamais « [object Object] »', async () => {
    const photo = new File(['a'], 'produit.jpg', { type: 'image/jpeg' })

    await missionApi.createMission(makeUgcData({ product_photos: [photo], image_terms: imageTerms, signature }))

    const formData = mockPost.mock.calls[0]![1] as FormData
    expect(formData.has('image_terms')).toBe(false)
    expect(formData.has('signature')).toBe(false)
    expect(formData.get('image_terms[finalite]')).toBe('Publicité')
    expect(formData.getAll('image_terms[supports][]')).toEqual(['social', 'web'])
    expect(formData.get('image_terms[territoire]')).toBe('west_africa')
    expect(formData.get('image_terms[duree_annees]')).toBe('5')
    expect(formData.get('signature[name]')).toBe('Jean Producteur')
    expect(formData.get('signature[code]')).toBe('123456')
    expect(formData.getAll('product_photos[]')).toEqual([photo])
    expect([...formData.values()]).not.toContain('[object Object]')
  })

  it('sans conditions : aucune clé image_terms ni signature (JSON et multipart)', async () => {
    await missionApi.createMission(makeUgcData())
    const json = mockPost.mock.calls[0]![1] as Record<string, unknown>
    expect(json).not.toHaveProperty('image_terms')
    expect(json).not.toHaveProperty('signature')

    const photo = new File(['a'], 'produit.jpg', { type: 'image/jpeg' })
    await missionApi.createMission(makeUgcData({ product_photos: [photo] }))
    const formData = mockPost.mock.calls[1]![1] as FormData
    expect([...formData.keys()].some((key) => key.startsWith('image_terms') || key.startsWith('signature'))).toBe(false)
  })
})

describe('missionApi.getMissions / getMissionsPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockGet.mockResolvedValue({ data: { data: [], meta: {} } })
  })

  it('getMissions keeps the historical unpaginated call (no query string)', async () => {
    await missionApi.getMissions()
    expect(mockGet).toHaveBeenCalledWith('/producer/missions')
  })

  it('getMissionsPage always opts in to pagination (page + per_page)', async () => {
    await missionApi.getMissionsPage({ page: 2, perPage: 25 })
    expect(mockGet).toHaveBeenCalledWith('/producer/missions?page=2&per_page=25')
  })

  it('getMissionsPage adds status, sort and direction when provided', async () => {
    await missionApi.getMissionsPage({
      page: 1,
      perPage: 15,
      status: 'closed',
      sort: 'candidatures_count',
      direction: 'desc',
    })
    expect(mockGet).toHaveBeenCalledWith(
      '/producer/missions?page=1&per_page=15&status=closed&sort=candidatures_count&direction=desc',
    )
  })

  it('getMissionsPage omits direction without sort', async () => {
    await missionApi.getMissionsPage({ page: 1, perPage: 15, sort: null, direction: 'desc' })
    expect(mockGet).toHaveBeenCalledWith('/producer/missions?page=1&per_page=15')
  })
})

describe('missionApi.cancelSelection — lot B1', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockPost.mockResolvedValue({ data: { data: { mission_status: 'published' }, message: 'ok' } })
    mockGetCsrfCookie.mockResolvedValue(undefined)
  })

  it('POSTs cancel-selection after fetching the CSRF cookie', async () => {
    const result = await missionApi.cancelSelection('m-uuid')

    expect(mockGetCsrfCookie).toHaveBeenCalled()
    expect(mockPost).toHaveBeenCalledWith('/producer/missions/m-uuid/cancel-selection')
    expect(result.data.mission_status).toBe('published')
  })
})

describe('missionApi.addPlaces', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockPost.mockResolvedValue({ data: { data: { id: 'm-uuid', nombre_faces_voulu: 3 }, message: '2 places ajoutées.' } })
    mockGetCsrfCookie.mockResolvedValue(undefined)
  })

  it('POSTs add-places with the places count after fetching the CSRF cookie', async () => {
    const result = await missionApi.addPlaces('m-uuid', 2)

    expect(mockGetCsrfCookie).toHaveBeenCalled()
    expect(mockPost).toHaveBeenCalledWith('/producer/missions/m-uuid/add-places', { places: 2 })
    expect(result.message).toBe('2 places ajoutées.')
  })
})
