<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Pourquoi une place de mission UGC a été close (`candidatures.place_closed_reason`). Raison interne, jamais
 * montrée telle quelle : PrestationPlaceClosure donne la phrase du Producteur et celle de la Face, une par cas.
 */
enum PlaceClosedReason: string
{
    case FaceRenounced = 'ugc_face_renounced';
    /** Même valeur que UgcSuspensionReason::VisitNotConfirmed, sa cause. */
    case VisitNotConfirmed = 'visit_not_confirmed';
    case ProducerReleased = 'producer_released';
    case ReconfirmExpired = 'reconfirm_window_expired';
    case FaceDeclined = 'ugc_face_declined';
    case VideosNeverFinished = 'late_completion_window_passed';
    case FaceAccountDeleted = 'face_account_deleted';
    case ProducerAccountDeleted = 'producer_account_deleted';
    case UgcDispute = 'ugc_dispute';
}
