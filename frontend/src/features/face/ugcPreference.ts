// Préférence « UGC payants uniquement » (GET/PUT /face/ugc-preference).
export interface UgcPreferenceInfo {
  ugc_paid_only: boolean
  /** Minimum de rémunération en FCFA, fourni par l'API (jamais écrit en dur). */
  min_amount: number
  /** Le palier de la Face donne accès aux UGC (Pro et Élite). */
  available: boolean
}

export interface UgcPreferenceResponse {
  data: UgcPreferenceInfo
  message?: string
}
