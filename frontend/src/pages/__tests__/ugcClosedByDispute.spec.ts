import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'
import type { Component } from 'vue'

/**
 * Litige UGC (#265) : un deal « Clos par litige », vu dans les pages entières de la Face et du
 * Producteur. Seule la couche HTTP est simulée ; pages, composables et composants sont réels.
 */
const http = vi.hoisted(() => ({ responses: {} as Record<string, unknown> }))

vi.mock('@/services/apiClient', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/apiClient')>()
  const empty = { data: [], meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 } }
  const get = vi.fn(async (url: string) => ({ data: http.responses[url.split('?')[0] ?? url] ?? empty }))
  const client = { get, post: vi.fn(async () => ({ data: {} })), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }
  return { ...actual, default: client, getCsrfCookie: vi.fn() }
})
vi.mock('@/plugins/echo', () => ({
  echo: {
    private: () => {
      const channel = { listen: vi.fn(() => channel), stopListening: vi.fn(() => channel) }
      return channel
    },
    leave: vi.fn(),
  },
}))

import appRouter from '@/router'
import { useAuthStore } from '@/stores/auth'
import FaceBookingDetailPage from '@/pages/face/booking/FaceBookingDetailPage.vue'
import FaceBookingsListPage from '@/pages/face/booking/FaceBookingsListPage.vue'
import ProducerBookingsListPage from '@/pages/producer/booking/ProducerBookingsListPage.vue'
import FaceCandidaturesPage from '@/pages/face/candidature/FaceCandidaturesPage.vue'
import FaceMissionDetailPage from '@/pages/face/mission/FaceMissionDetailPage.vue'
import ProducerMissionDetailPage from '@/pages/producer/mission/ProducerMissionDetailPage.vue'

type Json = Record<string, unknown>
const page = (data: Json[]) => ({ data, meta: { current_page: 1, last_page: 1, per_page: 15, total: data.length } })

/** Réponse de ShipmentResource pour un deal clos : réception connue, aucune échéance. */
const closedShipment: Json = {
  id: 'shipment-1',
  transporteur: 'Gozem',
  numero_suivi: 'GZM-COT-882194',
  note_envoi: null,
  tunnel_status: 'closed_by_dispute',
  tunnel_status_label: 'Clos par litige',
  shipped_at: '2026-12-01T10:00:00+00:00',
  recu_le: '2026-12-04T10:00:00+00:00',
  unboxing_deadline_at: null,
  avis_deadline_at: null,
  destinataire: { nom: 'Aïcha Bello', ville: 'Cotonou', pays: 'Bénin' },
  reception_photos: [],
  created_at: '2026-12-01T10:00:00+00:00',
}

/** Cas courant d'un litige : la dernière vidéo attendait encore la décision du Producteur. */
const videoInReview: Json = {
  id: 'deliverable-1',
  kind: 'avis',
  kind_label: 'Avis',
  validation_status: 'in_review',
  validation_status_label: 'En attente de validation',
  review_note: null,
  validated_at: null,
  created_at: '2026-12-08T10:00:00+00:00',
}

const closedBooking: Json = {
  id: 'booking-1',
  realtime_channel_key: 1,
  face_id: 1,
  producer_id: 2,
  status: 'cancelled_by_face',
  status_label: 'Annulé par la Face',
  type_contenu: 'UGC',
  type_compensation: 'hybrid',
  type_compensation_label: 'Produit + argent',
  nom_produit: 'Coffret Nala',
  valeur_produit: 20000,
  nombre_videos: 2,
  montant_remuneration: 40000,
  montant_face_recoit: 36000,
  montant_total_producteur: 44000,
  commission_ugc: 4000,
  date_debut: null,
  date_fin: null,
  duree_heures: null,
  accepted_at: '2026-11-30T10:00:00+00:00',
  created_at: '2026-11-29T10:00:00+00:00',
  cancellation_reason: null,
  custom_cancellation_reason: null,
  can_rate: false,
  requires_my_action: false,
  face: { id: 1, userable: { prenom: 'Aïcha', nom: 'Bello', username: 'aicha' } },
  producer: { id: 2, userable: { display_name: 'Nala Cosmétiques' } },
  shipment: closedShipment,
  deliverables: [videoInReview],
}

const mission: Json = {
  id: 'mission-1',
  titre: 'Unboxing du coffret Nala',
  description: 'Brief',
  date_tournage: '2027-01-15T00:00:00+00:00',
  profil_recherche: 'Créatrices lifestyle',
  budget: 0,
  date_limite_candidature: '2026-12-20T00:00:00+00:00',
  nombre_faces_voulu: 2,
  type_mission: 'ugc',
  type_mission_label: 'UGC',
  genre_voulu: 'tous',
  genre_voulu_label: 'Homme et Femme',
  lieu: 'Cotonou',
  duree: 'Livrables vidéo',
  status: 'published',
  status_label: 'Publiée',
  display_status_label: 'Publiée',
  type_compensation: 'product',
  nom_produit: 'Coffret Nala',
  valeur_produit: 20000,
  nombre_videos: 2,
  montant_remuneration: null,
  commission_ugc: 2500,
  commission_paid_at: '2026-11-29T10:00:00+00:00',
  is_accepting_candidatures: true,
  has_paid_payment: false,
  created_at: '2026-11-29T10:00:00+00:00',
  updated_at: '2026-11-29T10:00:00+00:00',
  producer: { id: 'producer-1', display_name: 'Nala Cosmétiques', type: 'agency' },
  summary: {
    step: 'recruiting',
    candidatures: {
      pending: 0, accepted: 0, confirmed: 0, in_progress: 0, completed: 0, rejected: 0, cancelled: 1, expired: 0,
    },
    selection: { faces_wanted: 2, faces_selected: 0, faces_confirmed: 0, freed_places: 0 },
    payment: { status: null, expires_at: null, paid_at: null, montant_total_producteur: null },
    attendance: null,
    ugc_deliverables: { to_review: 0, validated: 0, retouche_requested: 0 },
    ugc_shipments_to_send: 0,
    completion_blocker: null,
    faces_to_rate: 0,
    all_places_refunded: false,
    can_edit: false,
  },
}

const closedCandidature: Json = {
  id: 'candidature-1',
  mission_id: 'mission-1',
  face_id: 'face-1',
  status: 'cancelled',
  status_label: 'Annulée',
  display_status: 'cancelled',
  display_status_label: 'Annulée',
  message_motivation: null,
  conversation_id: null,
  created_at: '2026-11-30T10:00:00+00:00',
  updated_at: '2026-11-30T10:00:00+00:00',
  shipment: closedShipment,
  deliverables: [videoInReview],
}

const face: Json = {
  id: 'face-1',
  display_name: 'Aïcha Bello',
  profile_photo_url: null,
  profile_photo_thumbnail_url: null,
  city: 'Cotonou',
  category: null,
  tarif_horaire: null,
  tarif_journalier: null,
  has_elite_badge: false,
}

async function openPage(component: Component, role: 'Face' | 'Producer', path: string): Promise<VueWrapper> {
  const pinia = createPinia()
  setActivePinia(pinia)
  useAuthStore().user = {
    id: role === 'Face' ? 1 : 2,
    email: 'compte@test.bj',
    email_verified: true,
    userable_type: role,
    userable: { sexe: 'femme' },
  } as never

  // Mêmes noms et chemins de routes que l'app, sans ses gardes ni ses pages.
  const routes = appRouter
    .getRoutes()
    .filter((route) => !route.redirect)
    .map((route) => ({ path: route.path, name: route.name, component: { template: '<div />' } }) as RouteRecordRaw)
  const router = createRouter({ history: createMemoryHistory(), routes })
  await router.push(path)
  await router.isReady()

  const wrapper = mount(component, { global: { plugins: [pinia, router], stubs: { teleport: true } } })
  await flushPromises()
  await flushPromises()
  return wrapper
}

/** Rien à faire, rien à attendre : ni frise d'étapes, ni compte à rebours, ni action de livraison. */
function expectNoTunnel(wrapper: VueWrapper): void {
  for (const id of [
    'ugc-timeline-v',
    'ugc-timeline-h',
    'booking-steps',
    'hub-steps',
    'ugc-chrono-section',
    'chrono-reminder',
    'confirm-receipt-btn',
    'ugc-upload-dropzone',
    'ugc-deliverable-review-section',
    'ugc-shipment-panel',
  ]) {
    expect(wrapper.find(`[data-testid="${id}"]`).exists(), id).toBe(false)
  }
}

function expectNeutralPill(pill: DOMWrapper<Element>): void {
  expect(pill.text()).toBe('Clos par litige')
  expect(pill.attributes('style')).toContain('color: #4B5563')
  expect(pill.attributes('style')).toContain('background-color: #F3F4F6')
}

/** Carte d'une liste : « Clos par litige » tient lieu de statut, une seule fois (#273). */
function expectNeutralCard(wrapper: VueWrapper): void {
  const pills = wrapper.findAll('[data-testid="status-pill"]')
  expect(pills).toHaveLength(1)
  expectNeutralPill(pills[0]!)
  const tracking = wrapper.get('[data-testid="candidature-shipment-info"]')
  expect(tracking.text()).toBe('Gozem · GZM-COT-882194')
  // « Annulées » reste le nom d'un filtre ; aucune carte ne dit « Annulée ».
  expect(wrapper.text()).not.toMatch(/Annulée(?!s)/)
}

function expectNeutralTracking(wrapper: VueWrapper, container: string): void {
  const block = wrapper.get(`[data-testid="${container}"]`)
  expectNeutralPill(block.get('[data-testid="status-pill"]'))
  expect(block.text()).toContain('Gozem')
  expect(block.text()).toContain('GZM-COT-882194')
}

// C'est un administrateur qui a clos le deal : aucune des deux parties ne l'a annulé.
const BLAMES_A_PARTY = /a annulé|avez annulé|annulée? par/i

beforeEach(() => {
  http.responses = {
    '/bookings/booking-1': { data: closedBooking },
    '/bookings': page([closedBooking]),
    '/face/candidatures': page([
      {
        ...closedCandidature,
        mission,
        producer: {
          id: 'producer-1',
          display_name: 'Nala Cosmétiques',
          type: 'agency',
          profile_photo_url: null,
          profile_photo_thumbnail_url: null,
        },
      },
    ]),
    '/face/missions/mission-1': { data: mission, candidature: closedCandidature },
    '/producer/missions/mission-1': { data: mission },
    '/producer/missions/mission-1/candidatures': page([{ ...closedCandidature, face }]),
  }
})

describe('booking UGC clos par litige', () => {
  const facePage = { role: 'Face' as const, path: '/face/bookings/booking-1', card: 'ugc-face-tracking-card' }
  const producerPage = {
    role: 'Producer' as const,
    path: '/producer/bookings/booking-1',
    card: 'ugc-shipment-tracking-card',
  }

  it.each([
    { ...facePage, status: 'cancelled_by_face' },
    { ...facePage, status: 'cancelled_by_producer' },
    { ...producerPage, status: 'cancelled_by_face' },
    { ...producerPage, status: 'cancelled_by_producer' },
  ])('page du booking $status, côté $role : état neutre, sans étapes, délai ni action', async ({ role, path, card, status }) => {
    http.responses['/bookings/booking-1'] = { data: { ...closedBooking, status } }
    const wrapper = await openPage(FaceBookingDetailPage, role, path)

    expectNeutralTracking(wrapper, card)
    expectNoTunnel(wrapper)
    expect(wrapper.find('[data-testid="booking-primary-action"]').exists()).toBe(false)
    expect(wrapper.text()).not.toMatch(/Valider|Demander une retouche|Annuler le booking/)
    expect(wrapper.get('[data-testid="booking-title"]').text()).toBe('Booking clos par litige')
    expect(wrapper.get('[data-testid="booking-pill"]').text()).toBe('Clos par litige')
    expect(wrapper.text()).not.toMatch(BLAMES_A_PARTY)
  })

  const faceList = { role: 'Face' as const, component: FaceBookingsListPage, path: '/face/bookings' }
  const producerList = { role: 'Producer' as const, component: ProducerBookingsListPage, path: '/producer/bookings' }

  it.each([
    { ...faceList, status: 'cancelled_by_face' },
    { ...faceList, status: 'cancelled_by_producer' },
    { ...producerList, status: 'cancelled_by_face' },
    { ...producerList, status: 'cancelled_by_producer' },
  ])('liste des bookings $status, côté $role : « Clos par litige », sans action', async ({ role, component, path, status }) => {
    http.responses['/bookings'] = page([{ ...closedBooking, status, status_label: 'Annulée par une partie' }])
    const wrapper = await openPage(component, role, path)

    expect(wrapper.text()).toContain('Coffret Nala')
    expect(wrapper.text()).toContain('Clos par litige')
    expect(wrapper.text()).not.toMatch(BLAMES_A_PARTY)
    expect(wrapper.text()).not.toMatch(/Envoyer la vidéo|Confirmer la réception|Valider la vidéo/)
    // « Annulé » est rouge ; un deal clos par litige reste neutre, en tableau comme en carte.
    expect(wrapper.html()).not.toMatch(/bg-state-danger|bg-red-100/)
  })
})

describe('contrôles : les autres états ne changent pas', () => {
  const openShipment: Json = {
    ...closedShipment,
    tunnel_status: 'received',
    tunnel_status_label: 'Produit reçu',
    unboxing_deadline_at: '2099-01-01T10:00:00+00:00',
  }

  it('un deal en cours garde sa frise, son délai et son dépôt de vidéo', async () => {
    http.responses['/bookings/booking-1'] = {
      data: { ...closedBooking, status: 'accepted', status_label: 'Accepté', shipment: openShipment },
    }
    const wrapper = await openPage(FaceBookingDetailPage, 'Face', '/face/bookings/booking-1')

    for (const id of ['ugc-timeline-v', 'ugc-chrono-section', 'ugc-upload-dropzone']) {
      expect(wrapper.find(`[data-testid="${id}"]`).exists(), id).toBe(true)
    }
    expect(wrapper.get('[data-testid="booking-pill"]').text()).toBe('Livraison en cours')
  })

  it('un booking annulé sans litige garde « Annulée » et la barre qui montre où il s’est arrêté', async () => {
    http.responses['/bookings/booking-1'] = { data: { ...closedBooking, shipment: null } }
    const wrapper = await openPage(FaceBookingDetailPage, 'Face', '/face/bookings/booking-1')

    expect(wrapper.get('[data-testid="booking-pill"]').text()).toBe('Annulée')
    expect(wrapper.find('[data-testid="booking-steps"]').exists()).toBe(true)
  })

  it('une candidature en cours garde ses étapes et sa frise', async () => {
    http.responses['/face/missions/mission-1'] = {
      data: mission,
      candidature: { ...closedCandidature, status: 'confirmed', display_status: 'confirmed', shipment: openShipment },
    }
    const wrapper = await openPage(FaceMissionDetailPage, 'Face', '/face/missions/mission-1')

    expect(wrapper.find('[data-testid="hub-steps"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-timeline-v"]').exists()).toBe(true)
  })

  it('un état que l’écran ne connaît pas encore affiche le libellé du serveur, sans casser la page', async () => {
    http.responses['/bookings/booking-1'] = {
      data: {
        ...closedBooking,
        status: 'accepted',
        status_label: 'Accepté',
        shipment: { ...openShipment, tunnel_status: 'etat_futur', tunnel_status_label: 'Nouvel état' },
      },
    }
    const wrapper = await openPage(FaceBookingDetailPage, 'Face', '/face/bookings/booking-1')

    expect(wrapper.get('[data-testid="status-pill"]').text()).toBe('Nouvel état')
  })
})

/** Bouton d'envoi du produit, sur la carte candidature du Producteur. */
const SHIP_BUTTON = '[data-testid="confirm-shipment-card-btn"]'

describe('candidature UGC close par litige', () => {
  it('contrôle : une candidature confirmée sans colis propose bien l’expédition au Producteur', async () => {
    http.responses['/producer/missions/mission-1/candidatures'] = page([
      { ...closedCandidature, face, status: 'confirmed', display_status: 'confirmed', shipment: null, deliverables: [] },
    ])
    const wrapper = await openPage(ProducerMissionDetailPage, 'Producer', '/producer/missions/mission-1?tab=candidatures')

    expect(wrapper.find(SHIP_BUTTON).exists()).toBe(true)
  })

  it('« Mes candidatures » de la Face : pastille neutre et suivi du colis', async () => {
    const wrapper = await openPage(FaceCandidaturesPage, 'Face', '/face/candidatures')

    expectNeutralCard(wrapper)
  })

  it('page mission de la Face : carte de suivi close, sans étapes, délai ni action', async () => {
    const wrapper = await openPage(FaceMissionDetailPage, 'Face', '/face/missions/mission-1')

    expectNeutralTracking(wrapper, 'ugc-face-tracking-card')
    expectNoTunnel(wrapper)
    expect(wrapper.get('[data-testid="hub-pill"]').text()).toBe('Clos par litige')
    expect(wrapper.get('[data-testid="hub-next-headline"]').text()).toBe('Candidature close par litige')
  })

  it('page mission du Producteur : pastille neutre et suivi du colis, sans action de livraison', async () => {
    const wrapper = await openPage(ProducerMissionDetailPage, 'Producer', '/producer/missions/mission-1?tab=candidatures')

    expectNeutralCard(wrapper)
    expect(wrapper.find(SHIP_BUTTON).exists()).toBe(false)
  })
})
