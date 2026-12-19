import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import UgcFaceTrackingCard from '../UgcFaceTrackingCard.vue'
import UgcFaceUploadPanel from '../UgcFaceUploadPanel.vue'
import StatusPill from '../StatusPill.vue'
import ChronoRing from '../ChronoRing.vue'
import type { UgcDisputeReport } from '../ugcDispute'
import { PAY_RETURNED_UPLOAD_TEXT, type Deliverable, type Shipment, type UgcUploadProgress } from '../ugc'

function makeShipment(overrides: Partial<Shipment> = {}): Shipment {
  return {
    id: 'shipment-uuid-1',
    transporteur: 'Gozem',
    numero_suivi: 'GZM-COT-882194',
    note_envoi: null,
    tunnel_status: 'shipped',
    tunnel_status_label: 'Produit expédié',
    shipped_at: '2026-06-12T10:00:00+00:00',
    recu_le: null,
    unboxing_deadline_at: null,
    avis_deadline_at: null,
    destinataire: { nom: 'Aïcha Bello', ville: 'Cotonou', pays: 'Bénin' },
    created_at: '2026-06-12T10:00:00+00:00',
    ...overrides,
  }
}

const receivedShipment = () =>
  makeShipment({
    tunnel_status: 'received',
    tunnel_status_label: 'Produit reçu',
    recu_le: '2026-06-12T12:00:00+00:00',
    unboxing_deadline_at: '2026-06-19T12:00:00+00:00',
  })

function mountCard(
  shipment: Shipment,
  extra: {
    current?: number
    isSubmitting?: boolean
    isUploading?: boolean
    uploadProgress?: UgcUploadProgress | null
    deliverables?: Deliverable[]
    unpaid?: boolean
  } = {},
) {
  return mount(UgcFaceTrackingCard, {
    props: {
      shipment,
      current: extra.current ?? 4,
      isSubmitting: extra.isSubmitting,
      isUploading: extra.isUploading,
      uploadProgress: extra.uploadProgress ?? null,
      deliverables: extra.deliverables ?? [],
      unpaid: extra.unpaid,
    },
  })
}

// --- Fixtures phase Avis (4.6) ---
const avisPendingShipment = () =>
  makeShipment({
    tunnel_status: 'avis_pending',
    tunnel_status_label: 'Avis en attente',
    recu_le: '2026-06-12T12:00:00+00:00',
    unboxing_deadline_at: '2026-06-19T12:00:00+00:00',
    avis_deadline_at: '2026-06-26T12:00:00+00:00',
  })

const avisInReviewShipment = () =>
  makeShipment({
    tunnel_status: 'avis_in_review',
    tunnel_status_label: 'Avis en validation',
    recu_le: '2026-06-12T12:00:00+00:00',
    avis_deadline_at: '2026-06-26T12:00:00+00:00',
  })

// Unboxing validé par défaut (start du chrono Avis = validated_at, D-4.6.d).
function makeDeliverable(overrides: Partial<Deliverable> = {}): Deliverable {
  return {
    id: 'deliverable-uuid-1',
    kind: 'unboxing',
    kind_label: 'Unboxing',
    validation_status: 'validated',
    validation_status_label: 'Validée',
    review_note: null,
    validated_at: '2026-06-13T12:00:00+00:00',
    chrono_started_at: '2026-06-12T12:00:00+00:00',
    deadline_at: '2026-06-19T12:00:00+00:00',
    duree_seconds: 42,
    created_at: '2026-06-12T13:00:00+00:00',
    ...overrides,
  }
}

const inReviewShipment = () =>
  makeShipment({
    tunnel_status: 'unboxing_in_review',
    tunnel_status_label: 'Unboxing en validation',
    recu_le: '2026-06-12T12:00:00+00:00',
    unboxing_deadline_at: '2026-06-19T12:00:00+00:00',
  })

describe('UgcFaceTrackingCard', () => {
  it('renders the vertical timeline at the given step', () => {
    const wrapper = mountCard(makeShipment(), { current: 4 })
    const timeline = wrapper.find('[data-testid="ugc-timeline-v"]')
    expect(timeline.exists()).toBe(true)
    const active = timeline.findAll('[data-step-state="active"]')
    expect(active).toHaveLength(1)
    expect(active[0].text()).toContain('4')
  })

  it('renders the StatusPill with the server label', () => {
    const wrapper = mountCard(makeShipment())
    const pill = wrapper.findComponent(StatusPill)
    expect(pill.exists()).toBe(true)
    expect(pill.text()).toBe('Produit expédié')
  })

  it('renders carrier, tracking number and shipped date', () => {
    const wrapper = mountCard(makeShipment())
    expect(wrapper.text()).toContain('Gozem')
    expect(wrapper.text()).toContain('GZM-COT-882194')
    expect(wrapper.text()).toContain('12 juin 2026')
  })

  it('renders the note and the received date when present', () => {
    const wrapper = mountCard(
      { ...receivedShipment(), note_envoi: 'Colis remis au gardien' },
      { current: 5 },
    )
    expect(wrapper.text()).toContain('Colis remis au gardien')
    expect(wrapper.text()).toContain('Reçu le')
  })

  it('shows the confirm-receipt CTA while shipped', () => {
    const wrapper = mountCard(makeShipment())
    const btn = wrapper.find('[data-testid="confirm-receipt-btn"]')
    expect(btn.exists()).toBe(true)
    expect(btn.text()).toContain('Produit reçu')
    // Copy statique : « 7 jours » (UGC_UNBOXING_DAYS), jamais une date calculée.
    expect(wrapper.find('[data-testid="ugc-receipt-cta-zone"]').text()).toMatch(/7\sjours/)
    expect(wrapper.find('[data-testid="ugc-chrono-section"]').exists()).toBe(false)
  })

  it('emits confirm-receipt when the CTA is clicked', async () => {
    const wrapper = mountCard(makeShipment())
    await wrapper.find('[data-testid="confirm-receipt-btn"]').trigger('click')
    expect(wrapper.emitted('confirm-receipt')).toHaveLength(1)
  })

  it('disables the CTA while submitting', () => {
    const wrapper = mountCard(makeShipment(), { isSubmitting: true })
    const btn = wrapper.find('[data-testid="confirm-receipt-btn"]')
    expect(btn.attributes('disabled')).toBeDefined()
  })

  it('shows the chrono section with the ChronoRing once received', () => {
    const wrapper = mountCard(receivedShipment(), { current: 5 })
    expect(wrapper.find('[data-testid="ugc-chrono-section"]').exists()).toBe(true)
    expect(wrapper.findComponent(ChronoRing).exists()).toBe(true)
    expect(wrapper.find('[data-testid="confirm-receipt-btn"]').exists()).toBe(false)
  })

  it('renders the unboxing deadline and the suspension warning while the chrono runs', () => {
    const wrapper = mountCard(receivedShipment(), { current: 5 })
    const section = wrapper.find('[data-testid="ugc-chrono-section"]')
    // La deadline affichée vient de unboxing_deadline_at (serveur), jamais d'un calcul front.
    expect(section.text()).toContain('Avant le')
    expect(section.text()).toContain('19 juin 2026')
    expect(section.text()).toContain('automatiquement suspendu')
  })

  it('renders the upload dropzone in the chrono section while received', () => {
    const wrapper = mountCard(receivedShipment(), { current: 5 })
    const section = wrapper.find('[data-testid="ugc-chrono-section"]')
    expect(section.exists()).toBe(true)
    expect(section.find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(true)
    expect(section.find('[data-testid="ugc-upload-input"]').exists()).toBe(true)
    // Copy 8A réelle : « Uploade » (le placeholder « Prépare » de 3.4 est levé).
    expect(section.text()).toContain('Envoyez votre vidéo Unboxing')
    expect(section.text()).toContain('MP4, MOV ou AVI · 200\u00a0Mo au plus')
  })

  it('emits upload when a video file is selected', async () => {
    const wrapper = mountCard(receivedShipment(), { current: 5 })
    const file = new File(['x'], 'unboxing.mp4', { type: 'video/mp4' })
    const input = wrapper.find('[data-testid="ugc-upload-input"]')
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
    await input.trigger('change')
    expect(wrapper.emitted('upload')?.[0]).toEqual([file])
  })

  it('emits upload when a video file is dropped', async () => {
    const wrapper = mountCard(receivedShipment(), { current: 5 })
    const file = new File(['x'], 'unboxing.mp4', { type: 'video/mp4' })
    await wrapper
      .find('[data-testid="ugc-upload-dropzone"]')
      .trigger('drop', { dataTransfer: { files: [file] } })
    expect(wrapper.emitted('upload')?.[0]).toEqual([file])
  })

  it('does not emit upload while an upload is in progress', async () => {
    const wrapper = mountCard(receivedShipment(), { current: 5, isUploading: true })
    const file = new File(['x'], 'unboxing.mp4', { type: 'video/mp4' })
    const input = wrapper.find('[data-testid="ugc-upload-input"]')
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
    await input.trigger('change')
    await wrapper
      .find('[data-testid="ugc-upload-dropzone"]')
      .trigger('drop', { dataTransfer: { files: [file] } })
    expect(wrapper.emitted('upload')).toBeUndefined()
  })

  it('shows the upload progress overlay while uploading', () => {
    const wrapper = mountCard(receivedShipment(), {
      current: 5,
      isUploading: true,
      uploadProgress: { loaded: 42, total: 100, percentage: 42 },
    })
    const overlay = wrapper.find('[data-testid="ugc-upload-progress"]')
    expect(overlay.exists()).toBe(true)
    expect(overlay.text()).toContain('42%')
  })

  it('« produit abîmé » : une seule espace, insécable, avant les deux-points', () => {
    const wrapper = mount(UgcFaceTrackingCard, {
      props: {
        shipment: receivedShipment(),
        current: 4,
        damage: { allowed: true, blocked_reason: null, deadline_at: '2026-06-15T12:00:00+00:00' },
      },
    })

    expect(wrapper.get('[data-testid="ugc-damage-zone"] p').element.textContent).toMatch(/\S\u00A0: vos délais s'arrêteront\./)
  })

  it('shows the awaiting-validation block once the deliverable is in review', () => {
    const wrapper = mountCard(inReviewShipment(), { current: 5 })
    const section = wrapper.find('[data-testid="ugc-deliverable-review-section"]')
    expect(section.exists()).toBe(true)
    expect(section.text()).toContain('Vidéo Unboxing déposée')
    expect(section.text()).toContain('En attente de validation du Producteur')
    expect(section.text()).toContain('Vous recevrez une notification dès sa décision.')
    // Ni dropzone, ni ChronoRing : le chrono Unboxing est honoré (D-4.2.e).
    expect(wrapper.find('[data-testid="ugc-chrono-section"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(false)
    expect(wrapper.findComponent(ChronoRing).exists()).toBe(false)
  })

  it('shows neither CTA nor chrono for unknown tunnel statuses', () => {
    const wrapper = mountCard(
      makeShipment({ tunnel_status: 'some_future_status', tunnel_status_label: 'État réservé' }),
    )
    expect(wrapper.find('[data-testid="confirm-receipt-btn"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ugc-chrono-section"]').exists()).toBe(false)
    // Le bloc review est aussi absent : seuls received / unboxing_in_review l'activent (D-4.2.h).
    expect(wrapper.find('[data-testid="ugc-deliverable-review-section"]').exists()).toBe(false)
    // Timeline + tracking restent rendus (déploiement backend seul ne casse rien, D-3.2.i).
    expect(wrapper.find('[data-testid="ugc-timeline-v"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('GZM-COT-882194')
  })

  // ============================ Phase Avis & bandeau de refus (4.6) ============================

  it('shows the Avis chrono section and dropzone while avis_pending', () => {
    const wrapper = mountCard(avisPendingShipment(), {
      current: 6,
      deliverables: [makeDeliverable()], // Unboxing validé → start chrono Avis
    })
    const section = wrapper.find('[data-testid="ugc-chrono-section"]')
    expect(section.exists()).toBe(true)
    expect(wrapper.findComponent(ChronoRing).exists()).toBe(true)
    expect(section.find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(true)
    // Copy spécifique Avis (la phase Unboxing dit « Unboxing »).
    expect(section.text()).toContain('Envoyez votre vidéo Avis')
    expect(section.text()).not.toContain('Envoyez votre vidéo Unboxing')
    // La deadline rendue vient de avis_deadline_at (26 juin), JAMAIS d'unboxing_deadline_at
    // (19 juin) : verrouille la source de `activeDeadlineAt` en phase Avis (AC2 / D-4.6.d).
    expect(section.text()).toContain('Avant le')
    expect(section.text()).toContain('26 juin 2026')
    expect(section.text()).not.toContain('19 juin')
    // Pas de bandeau de refus au premier dépôt Avis (AC7).
    expect(wrapper.find('[data-testid="ugc-rejection-banner"]').exists()).toBe(false)
  })

  it('emits upload when an Avis video is selected', async () => {
    const wrapper = mountCard(avisPendingShipment(), { current: 6, deliverables: [makeDeliverable()] })
    const file = new File(['x'], 'avis.mp4', { type: 'video/mp4' })
    const input = wrapper.find('[data-testid="ugc-upload-input"]')
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
    await input.trigger('change')
    expect(wrapper.emitted('upload')?.[0]).toEqual([file])
  })

  it('shows the awaiting-validation block once the Avis is in review', () => {
    const wrapper = mountCard(avisInReviewShipment(), { current: 6 })
    const section = wrapper.find('[data-testid="ugc-deliverable-review-section"]')
    expect(section.exists()).toBe(true)
    expect(section.text()).toContain('Vidéo Avis déposée')
    expect(section.text()).toContain('En attente de validation du Producteur')
    expect(section.text()).toContain('Vous recevrez une notification dès sa décision.')
    // Ni dropzone, ni ChronoRing : le chrono Avis est honoré (calque D-4.2.e).
    expect(wrapper.find('[data-testid="ugc-chrono-section"]').exists()).toBe(false)
    expect(wrapper.findComponent(ChronoRing).exists()).toBe(false)
  })

  it('shows the rejection banner with the producer note on an Avis re-upload', () => {
    const wrapper = mountCard(avisPendingShipment(), {
      current: 6,
      deliverables: [
        makeDeliverable(), // Unboxing validé (start du chrono Avis)
        makeDeliverable({
          id: 'deliverable-uuid-2',
          kind: 'avis',
          kind_label: 'Avis',
          validation_status: 'rejected',
          validation_status_label: 'Refusée',
          review_note: 'Le cadrage est flou, refais la vidéo en lumière naturelle.',
          validated_at: null,
        }),
      ],
    })
    const banner = wrapper.find('[data-testid="ugc-rejection-banner"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain('Refusée')
    expect(banner.text()).toContain('Le cadrage est flou, refais la vidéo en lumière naturelle.')
    // La dropzone reste affichée pour re-déposer sous le même chrono (D-4.6.f).
    expect(wrapper.find('[data-testid="ugc-upload-dropzone"]').exists()).toBe(true)
  })

  it('shows the rejection banner for a retouche-requested Unboxing re-upload in received', () => {
    const wrapper = mountCard(receivedShipment(), {
      current: 5,
      deliverables: [
        makeDeliverable({
          validation_status: 'retouche_requested',
          validation_status_label: 'Retouche demandée',
          review_note: 'Ajoute un plan rapproché du logo.',
          validated_at: null,
        }),
      ],
    })
    const banner = wrapper.find('[data-testid="ugc-rejection-banner"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain('Retouche demandée')
    expect(banner.text()).toContain('Ajoute un plan rapproché du logo.')
  })

  it('does not show the rejection banner on a first Unboxing upload (received, no refused deliverable)', () => {
    const wrapper = mountCard(receivedShipment(), { current: 5, deliverables: [] })
    expect(wrapper.find('[data-testid="ugc-chrono-section"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ugc-rejection-banner"]').exists()).toBe(false)
  })

  it('unpaid : le panneau d\'envoi remplace l\'avertissement de suspension par « argent rendu au Producteur »', () => {
    const wrapper = mountCard(receivedShipment(), { current: 5, unpaid: true })
    const note = wrapper.get('[data-testid="ugc-upload-unpaid"]')
    expect(note.text()).toBe(PAY_RETURNED_UPLOAD_TEXT)
    expect(wrapper.text()).not.toContain('automatiquement suspendu')
  })

  it('sans unpaid : l\'avertissement de suspension reste, sans mention d\'argent rendu', () => {
    const wrapper = mountCard(receivedShipment(), { current: 5 })
    expect(wrapper.text()).toContain('automatiquement suspendu')
    expect(wrapper.find('[data-testid="ugc-upload-unpaid"]').exists()).toBe(false)
  })

  it('panneau compact : l\'encart n\'apparaît qu\'avec unpaid', () => {
    const compact = (unpaid: boolean) =>
      mount(UgcFaceUploadPanel, { props: { shipment: receivedShipment(), compact: true, unpaid } })

    expect(compact(true).get('[data-testid="ugc-upload-unpaid"]').text()).toBe(PAY_RETURNED_UPLOAD_TEXT)
    expect(compact(false).find('[data-testid="ugc-upload-unpaid"]').exists()).toBe(false)
    expect(compact(false).text()).not.toContain('automatiquement suspendu')
  })

  describe('signalement « produit non reçu » et litige déjà ouvert', () => {
    const OPEN_TEXT =
      "Un litige est déjà ouvert sur ce deal. Vous pourrez en ouvrir un autre une fois qu'il sera tranché ou retiré."
    const mountReport = (report: UgcDisputeReport) =>
      mount(UgcFaceTrackingCard, { props: { shipment: makeShipment(), current: 3, report } })

    it('autre litige ouvert : le bouton reste visible mais désactivé, avec la phrase dessous', () => {
      const wrapper = mountReport({ allowed: false, available_at: null, blocked_reason: 'ugc_dispute_already_open' })
      const button = wrapper.get('[data-testid="ugc-report-btn"]')

      expect(button.attributes('disabled')).toBeDefined()
      expect(wrapper.get('[data-testid="ugc-report-blocked"]').text()).toBe(OPEN_TEXT)
      expect(button.attributes('aria-describedby')).toBe('ugc-report-blocked')
    })

    it('un clic sur le bouton désactivé n\'émet rien', async () => {
      const wrapper = mountReport({ allowed: false, available_at: null, blocked_reason: 'ugc_dispute_already_open' })
      await wrapper.get('[data-testid="ugc-report-btn"]').trigger('click')

      expect(wrapper.emitted('report-not-received')).toBeUndefined()
    })

    it('signalement permis : bouton actif, aucune phrase de blocage', async () => {
      const wrapper = mountReport({ allowed: true, available_at: null, blocked_reason: null })
      const button = wrapper.get('[data-testid="ugc-report-btn"]')

      expect(button.attributes('disabled')).toBeUndefined()
      expect(wrapper.find('[data-testid="ugc-report-blocked"]').exists()).toBe(false)
      await button.trigger('click')
      expect(wrapper.emitted('report-not-received')).toHaveLength(1)
    })

    it('autre raison de blocage : pas de bouton', () => {
      const wrapper = mountReport({ allowed: false, available_at: null, blocked_reason: 'already_used' })

      expect(wrapper.find('[data-testid="ugc-report-btn"]').exists()).toBe(false)
    })
  })

  it('délais arrêtés : la validation n’annonce plus « sous 48 h »', () => {
    const inReview = { tunnel_status: 'unboxing_in_review', tunnel_status_label: 'Unboxing en validation', recu_le: '2026-06-12T12:00:00+00:00' }
    const running = mountCard(makeShipment(inReview)).get('[data-testid="ugc-deliverable-review-section"]').text()
    const paused = mountCard(makeShipment({ ...inReview, deadlines_paused: true })).get('[data-testid="ugc-deliverable-review-section"]').text()

    expect(running.replace(/\s+/g, ' ')).toContain('(sous 48 h)')
    expect(paused).not.toContain('48')
    expect(paused).toContain('Les délais sont arrêtés')
  })

  describe('prestation (#320)', () => {
    const awaitingVisit = () =>
      makeShipment({
        transporteur: null,
        numero_suivi: null,
        shipped_at: null,
        destinataire: null,
        tunnel_status: 'awaiting_visit',
        tunnel_status_label: 'En attente de passage',
      })

    it('offers to confirm the visit, without any parcel information', async () => {
      const wrapper = mount(UgcFaceTrackingCard, { props: { shipment: awaitingVisit(), current: 3, prestation: true } })
      const text = wrapper.text()

      expect(text).toContain('Suivi de la prestation')
      expect(text).not.toContain('Suivi du colis')
      expect(text).not.toContain('Transporteur')
      expect(text).not.toContain('Numéro de suivi')
      expect(text).toContain('3 jours pour envoyer la vidéo sur place')
      expect(wrapper.find('[data-testid="confirm-receipt-btn"]').exists()).toBe(false)

      await wrapper.get('[data-testid="confirm-visit-btn"]').trigger('click')
      expect(wrapper.emitted('confirm-visit')).toHaveLength(1)
    })

    it('offers no visit to confirm on a closed deal', () => {
      const wrapper = mount(UgcFaceTrackingCard, {
        props: { shipment: awaitingVisit(), current: 3, prestation: true, closedLabel: 'Clos' },
      })

      expect(wrapper.find('[data-testid="confirm-visit-btn"]').exists()).toBe(false)
    })

    describe('prestation non assurée (#321, maquette F6)', () => {
      const right = (allowed: boolean, blockedReason: string | null) => ({
        allowed,
        deadline_at: '2027-01-05T22:59:59+00:00',
        blocked_reason: blockedReason,
      })
      const mountWith = (notProvided: ReturnType<typeof right>, closedLabel: string | null = null) =>
        mount(UgcFaceTrackingCard, { props: { shipment: awaitingVisit(), current: 3, prestation: true, notProvided, closedLabel } })

      it('offers to report it next to the visit confirmation', async () => {
        const wrapper = mountWith(right(true, null))
        const button = wrapper.get('[data-testid="ugc-not-provided-btn"]')

        expect(button.text()).toBe('Signaler une prestation non assurée')
        expect(button.attributes('disabled')).toBeUndefined()
        await button.trigger('click')
        expect(wrapper.emitted('report-not-provided')).toHaveLength(1)
      })

      it('keeps the button disabled with its reason while another dispute is open', () => {
        const wrapper = mountWith(right(false, 'ugc_dispute_already_open'))

        expect(wrapper.get('[data-testid="ugc-not-provided-btn"]').attributes('disabled')).toBeDefined()
        expect(wrapper.get('[data-testid="ugc-not-provided-blocked"]').text()).toContain('Un litige est déjà ouvert sur ce deal.')
      })

      it('greys the visit confirmation, with its reason, while her own report is open', async () => {
        const wrapper = mount(UgcFaceTrackingCard, {
          props: { shipment: awaitingVisit(), current: 3, prestation: true, notProvided: right(false, 'already_used'), visitBlocked: true },
        })
        const button = wrapper.get('[data-testid="confirm-visit-btn"]')

        expect(button.attributes('disabled')).toBeDefined()
        expect(button.attributes('aria-describedby')).toBe('ugc-visit-blocked')
        expect(wrapper.get('#ugc-visit-blocked').text().replace(/\s+/g, ' ')).toBe(
          'Votre signalement est ouvert : retirez-le pour confirmer votre passage, ou attendez la décision.',
        )
        expect(wrapper.text()).not.toContain('Confirmez une fois la prestation reçue')
      })

      it('offers nothing once the period is over, or on a closed deal', () => {
        expect(mountWith(right(false, 'window_expired')).find('[data-testid="ugc-not-provided-btn"]').exists()).toBe(false)
        expect(mountWith(right(true, null), 'Clos').find('[data-testid="ugc-not-provided-btn"]').exists()).toBe(false)
      })
    })

    describe('avant, pendant et après la période de validité', () => {
      const period = { startsOn: '2026-12-22', endsOn: '2026-12-28', closesAt: '2026-12-30T23:00:00+00:00' }
      const right = (allowed: boolean) => ({ allowed, deadline_at: '2026-12-30T23:00:00+00:00', blocked_reason: allowed ? null : 'already_used' })
      const mountAt = (now: string, extra: Record<string, unknown> = {}) =>
        mount(UgcFaceTrackingCard, {
          props: { shipment: awaitingVisit(), current: 3, prestation: true, period, now: Date.parse(now), notProvided: right(true), ...extra },
        })
      const flat = (text: string) => text.replace(/\s+/g, ' ')

      it('avant le premier jour : bouton grisé, avec le jour où il s’ouvre', () => {
        const wrapper = mountAt('2026-12-21T22:30:00Z')
        const button = wrapper.get('[data-testid="confirm-visit-btn"]')

        expect(button.attributes('disabled')).toBeDefined()
        expect(button.attributes('aria-describedby')).toBe('ugc-visit-phase')
        expect(flat(wrapper.get('#ugc-visit-phase').text())).toBe('Vous pourrez confirmer votre passage à partir du 22 décembre.')
      })

      it('le premier jour au Bénin : le bouton s’ouvre sans rechargement', async () => {
        const wrapper = mountAt('2026-12-21T22:30:00Z')
        await wrapper.setProps({ now: Date.parse('2026-12-21T23:00:00Z') })

        expect(wrapper.get('[data-testid="confirm-visit-btn"]').attributes('disabled')).toBeUndefined()
      })

      it('après le dernier jour : plus de bouton, signaler ou booking clos et accès suspendu', () => {
        const wrapper = mountAt('2026-12-28T23:30:00Z')

        expect(wrapper.find('[data-testid="confirm-visit-btn"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="ugc-not-provided-btn"]').exists()).toBe(true)
        const text = flat(wrapper.get('[data-testid="ugc-visit-phase"]').text())
        expect(text).toContain('La période de validité est terminée.')
        expect(text).toContain("vous pouvez le signaler jusqu'au 31 décembre à 00:00")
        expect(text).toContain("le booking sera clos et votre accès à l'UGC suspendu 7 jours")
      })

      it('signalement ouvert et période finie : attendre la décision, jamais le retrait', () => {
        const wrapper = mountAt('2026-12-28T23:30:00Z', { notProvided: right(false), visitBlocked: true })

        expect(wrapper.find('[data-testid="confirm-visit-btn"]').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('retirez')
        expect(flat(wrapper.get('[data-testid="ugc-visit-phase"]').text())).toBe(
          'La période de validité est terminée. Votre signalement est ouvert : attendez la décision de l\'administrateur.',
        )
      })
    })

    it('after the visit, asks for the on-site video with its server deadline', () => {
      const wrapper = mount(UgcFaceTrackingCard, {
        props: {
          shipment: makeShipment({
            transporteur: null,
            numero_suivi: null,
            shipped_at: null,
            destinataire: null,
            tunnel_status: 'received',
            tunnel_status_label: 'Passage confirmé',
            recu_le: '2026-12-23T10:20:00+00:00',
            unboxing_deadline_at: '2026-12-26T10:20:00+00:00',
          }),
          current: 5,
          prestation: true,
        },
      })
      const text = wrapper.text()

      expect(text).toContain('Passage confirmé le')
      expect(text).toContain('Envoyez votre vidéo sur place')
      expect(text).not.toContain('Unboxing')
      expect(wrapper.find('[data-testid="confirm-visit-btn"]').exists()).toBe(false)
    })

    it('names the on-site video while the Producer reviews it', () => {
      const wrapper = mount(UgcFaceTrackingCard, {
        props: {
          shipment: makeShipment({
            transporteur: null,
            numero_suivi: null,
            shipped_at: null,
            destinataire: null,
            tunnel_status: 'unboxing_in_review',
            tunnel_status_label: 'Vidéo sur place en validation',
            recu_le: '2026-12-23T10:20:00+00:00',
          }),
          current: 5,
          prestation: true,
        },
      })

      expect(wrapper.get('[data-testid="ugc-deliverable-review-section"]').text()).toContain('Vidéo sur place déposée')
    })
  })
})
