import { formatMoney } from '@/utils/money'

/**
 * Mission prestation seule : quand la commission de publication reste à WeAct, quand elle revient (texte de
 * la planche P1). Une seule phrase partout : création, paiement, « Et ensuite ? », clôture.
 */
export function prestationCommissionNote(commission: number): string {
  return `WeAct garde la commission dès qu'une Face est venue. Si aucune Face ne vient, les ${formatMoney(commission)} vous sont rendus en crédit sur votre portefeuille WeAct.`
}
