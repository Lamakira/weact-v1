import { adminUgcPriceReviewsApi } from '../services/adminUgcPriceReviewsApi'
import { createAdminOpenCount } from './createAdminOpenCount'

/** Demandes UGC sans preuve de prix à vérifier : menu du back-office et page. */
const count = createAdminOpenCount(() => adminUgcPriceReviewsApi.getOpenCount())

export const useAdminPriceReviewCount = () => count

export const resetAdminPriceReviewCount = count.reset
