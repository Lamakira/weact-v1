<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Producer;

use App\Enums\ErrorCodes;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ugc\ContestReceptionRequest;
use App\Http\Requests\Ugc\ReportFalseVisitRequest;
use App\Http\Resources\UgcDisputeContextResource;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use App\Models\User;
use App\Services\Ugc\UgcDisputeEligibility;
use App\Services\Ugc\UgcDisputeNotices;
use App\Services\Ugc\UgcDisputeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Litiges UGC ouverts par le Producteur du deal : contestation de la réception, signalement d'une
 * fausse confirmation de passage sur une prestation (booking : #321, place de mission : #340), et leur retrait.
 */
class UgcDisputeController extends Controller
{
    public function __construct(
        private readonly UgcDisputeService $disputes,
    ) {}

    public function storeForBooking(ContestReceptionRequest $request, Booking $booking): JsonResponse
    {
        return $this->contest($request, $booking);
    }

    public function storeForCandidature(ContestReceptionRequest $request, Candidature $candidature): JsonResponse
    {
        return $this->contest($request, $candidature);
    }

    public function storeFalseVisitForBooking(ReportFalseVisitRequest $request, Booking $booking): JsonResponse
    {
        return $this->reportFalseVisit($request, $booking);
    }

    public function storeFalseVisitForCandidature(ReportFalseVisitRequest $request, Candidature $candidature): JsonResponse
    {
        return $this->reportFalseVisit($request, $candidature);
    }

    /** Retrait définitif, tant que le litige est ouvert. */
    public function withdraw(Request $request, UgcDispute $ugcDispute): JsonResponse
    {
        Gate::authorize('withdraw', $ugcDispute);

        /** @var User $user */
        $user = $request->user();
        $result = $this->disputes->withdraw($ugcDispute, $user);
        $deal = $result['dispute']->owner;
        // Deal supprimé entre-temps : son litige n'existe plus pour personne.
        abort_if($deal === null, 404);
        $this->loadForContext($deal);
        $context = UgcDisputeContextResource::forViewer($deal, $user);
        // Le passage d'une prestation se signale (#321), la réception d'un produit se conteste.
        $isContest = $result['dispute']->type === UgcDisputeType::ReceptionContested;
        $goneFaceRefund = $result['dispute']->goneFaceRefund($deal);

        return match ($result['outcome']) {
            'withdrawn' => response()->json([
                'data' => $context,
                'message' => ($isContest ? 'Votre contestation est retirée.' : 'Votre signalement est retiré.')
                    .($goneFaceRefund === null ? '' : ' '.UgcDisputeNotices::closedWithoutFace($goneFaceRefund)),
            ]),
            'already_closed' => response()->json(
                ErrorCodes::Conflict->envelope(
                    match (true) {
                        $result['dispute']->status === UgcDisputeStatus::Withdrawn => $isContest
                            ? 'Vous avez déjà retiré cette contestation.'
                            : 'Vous avez déjà retiré ce signalement.',
                        $isContest => "Un administrateur a déjà tranché ce litige\u{00A0}: votre contestation ne peut plus être retirée.",
                        default => "Un administrateur a déjà tranché ce litige\u{00A0}: votre signalement ne peut plus être retiré.",
                    },
                    ['ugc_dispute' => $context],
                ),
                409
            ),
            default => abort(403),
        };
    }

    private function reportFalseVisit(ReportFalseVisitRequest $request, Booking|Candidature $deal): JsonResponse
    {
        Gate::authorize('contest', [UgcDispute::class, $deal]);

        $result = $this->disputes->open(
            $deal,
            UgcDisputeType::FalseVisitConfirmation,
            $request->user(),
            UgcDisputeReason::from($request->string('reason')->toString()),
            $request->string('message')->toString(),
        );

        if ($result['dispute'] === null) {
            return response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $this->falseVisitRefusalMessage($result['outcome']),
                    ['blocked_reason' => $result['outcome']],
                ),
                422
            );
        }

        return response()->json([
            'data' => UgcDisputeContextResource::forViewer($this->loadForContext($deal), $request->user()),
            'message' => 'Votre signalement est envoyé.',
        ], 201);
    }

    private function contest(ContestReceptionRequest $request, Booking|Candidature $deal): JsonResponse
    {
        Gate::authorize('contest', [UgcDispute::class, $deal]);

        $result = $this->disputes->open(
            $deal,
            UgcDisputeType::ReceptionContested,
            $request->user(),
            UgcDisputeReason::from($request->string('reason')->toString()),
            $request->string('message')->toString(),
        );

        if ($result['dispute'] === null) {
            return response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $this->refusalMessage($result['outcome']),
                    ['blocked_reason' => $result['outcome']],
                ),
                422
            );
        }

        return response()->json([
            'data' => UgcDisputeContextResource::forViewer($this->loadForContext($deal), $request->user()),
            'message' => 'Votre contestation est envoyée.',
        ], 201);
    }

    /** Le bloc lit l'envoi et les litiges, et la mission d'une place : son Producteur, et si c'est une prestation. */
    private function loadForContext(Booking|Candidature $deal): Booking|Candidature
    {
        return $deal->load($deal instanceof Candidature ? ['shipment', 'ugcDisputes', 'mission'] : ['shipment', 'ugcDisputes']);
    }

    private function falseVisitRefusalMessage(string $blockedReason): string
    {
        return match ($blockedReason) {
            UgcDisputeEligibility::WINDOW_EXPIRED => sprintf(
                'Le délai de %d h pour signaler une fausse confirmation de passage est passé.',
                (int) config('ugc.false_visit_report_hours', 72),
            ),
            UgcDisputeEligibility::NOT_A_PRESTATION => "Ce deal porte sur un produit\u{00A0}: il n'y a pas de passage à signaler.",
            UgcDisputeEligibility::ALREADY_USED => 'Vous avez déjà signalé ce passage. Un seul signalement est possible par deal.',
            UgcDisputeEligibility::OTHER_DISPUTE_OPEN => UgcDisputeEligibility::OTHER_DISPUTE_OPEN_MESSAGE,
            UgcDisputeEligibility::NOT_VISITED_YET => 'La Face n\'a pas encore confirmé son passage.',
            default => "Ce deal est terminé\u{00A0}: son passage ne peut plus être signalé.",
        };
    }

    private function refusalMessage(string $blockedReason): string
    {
        return match ($blockedReason) {
            UgcDisputeEligibility::WINDOW_EXPIRED => sprintf(
                'Le délai de %d h pour contester cette réception est passé.',
                (int) config('ugc.reception_contest_hours', 72),
            ),
            UgcDisputeEligibility::ALREADY_USED => 'Vous avez déjà contesté cette réception. Une seule contestation est possible par deal.',
            UgcDisputeEligibility::RECORDED_BY_ADMIN => "Un administrateur a enregistré cette réception\u{00A0}: elle ne peut pas être contestée.",
            UgcDisputeEligibility::OTHER_DISPUTE_OPEN => UgcDisputeEligibility::OTHER_DISPUTE_OPEN_MESSAGE,
            UgcDisputeEligibility::NOT_RECEIVED_YET => 'La Face n\'a pas encore confirmé la réception du produit.',
            UgcDisputeEligibility::NO_PRODUCT => "Aucun produit n'est livré sur une prestation\u{00A0}: le passage ne se conteste pas comme une réception.",
            default => "Ce deal est terminé\u{00A0}: sa réception ne peut plus être contestée.",
        };
    }
}
