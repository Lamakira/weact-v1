import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import type { AdminUgcSuspension, AdminUgcSuspensionDeal } from '../../services/adminUgcSuspensionsApi'
import AdminUgcSuspensionsTable from '../AdminUgcSuspensionsTable.vue'

const suspension = (uuid: string, deal: Partial<AdminUgcSuspensionDeal>): AdminUgcSuspension => ({
  uuid, reason: 'visit_not_confirmed', reason_label: 'Passage non confirmé', suspended_at: '2027-02-11T23:00:00Z', reactivated_at: null,
  appeal_status: 'pending', appeal_status_label: 'En attente', face: { id: 1, prenom: 'Aïcha', nom: 'Dossou' },
  deal: { owner_kind: 'candidature', product_name: 'Soin visage éclat 60 min', closed_by_dispute: false, ...deal },
})

describe('AdminUgcSuspensionsTable', () => {
  it('nature et période d’une prestation (#341), un produit garde son libellé', () => {
    const period = { validity_starts_on: '2027-01-11', validity_ends_on: '2027-02-09' }
    const table = mount(AdminUgcSuspensionsTable, {
      props: {
        suspensions: [
          suspension('1', { nature: 'prestation', ...period }),
          suspension('2', { nature: 'prestation', owner_kind: 'booking', ...period }),
          suspension('3', { nature: 'product', validity_starts_on: null, validity_ends_on: null }),
        ],
        pagination: null, isLoading: false, isActing: false, error: null,
      },
    })

    expect(table.findAll('[data-testid="ugc-suspension-deal"]').map((line) => line.text())).toEqual([
      'Mission · Prestation · Du 11 janv. au 9 févr.', 'Booking · Prestation · Du 11 janv. au 9 févr.', 'candidature',
    ])
  })
})
