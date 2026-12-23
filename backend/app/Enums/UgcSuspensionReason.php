<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Motif d'une suspension douce UGC (épic 5, story 5.1). Dérivé de l'état actif
 * du shipment au dépassement du chrono : Received → Unboxing, AvisPending → Avis. Prestation sans
 * passage confirmé 48 h après la fin de sa période de validité : VisitNotConfirmed (#322).
 */
enum UgcSuspensionReason: string
{
    case UnboxingDeadlineMissed = 'unboxing_deadline_missed';
    case AvisDeadlineMissed = 'avis_deadline_missed';
    case VisitNotConfirmed = 'visit_not_confirmed';

    /** Sur une prestation, la première vidéo est la vidéo sur place, jamais un Unboxing (#336). */
    public function label(bool $prestation = false): string
    {
        return match ($this) {
            self::UnboxingDeadlineMissed => $prestation ? 'Vidéo sur place non livrée dans les délais' : 'Unboxing non livré dans les délais',
            self::AvisDeadlineMissed => 'Avis non livré dans les délais',
            self::VisitNotConfirmed => 'Passage non confirmé pendant la période de validité',
        };
    }
}
