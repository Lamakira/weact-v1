import { adminUgcDisputesApi } from '../services/adminUgcDisputesApi'
import { createAdminOpenCount } from './createAdminOpenCount'

/** Litiges UGC à trancher : menu du back-office et page. */
const count = createAdminOpenCount(() => adminUgcDisputesApi.getOpenCount())

export const useAdminUgcDisputeCount = () => count

export const resetAdminUgcDisputeCount = count.reset
