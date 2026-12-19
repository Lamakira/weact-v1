import { adminReliabilityReportsApi } from '../services/adminReliabilityReportsApi'
import { createAdminOpenCount } from './createAdminOpenCount'

/** Signalements de fiabilité à classer : menu du back-office et page. */
const count = createAdminOpenCount(() => adminReliabilityReportsApi.getOpenCount())

export const useAdminReliabilityReportCount = () => count

export const resetAdminReliabilityReportCount = count.reset
