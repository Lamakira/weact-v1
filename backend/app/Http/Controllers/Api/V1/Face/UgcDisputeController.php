<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Face;

use App\Enums\ErrorCodes;
use App\Enums\UgcDisputeReason;
use App\Enums\UgcDisputeStatus;
use App\Enums\UgcDisputeType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ugc\ReportDamagedProductRequest;
use App\Http\Requests\Ugc\ReportNotReceivedRequest;
use App\Http\Requests\Ugc\ReportPrestationNotProvidedRequest;
use App\Http\Resources\UgcDisputeContextResource;
use App\Models\Booking;
use App\Models\Candidature;
use App\Models\UgcDispute;
use App\Models\User;
use App\Services\Ugc\UgcDisputeEligibility;
use App\Services\Ugc\UgcDisputeService;
use App\Support\UgcPrestation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

/**
 * Litiges UGC ouverts par la Face du deal : produit non reçu (sans retrait manuel, il se ferme
 * quand elle confirme la réception), produit abîmé ou différent (#314) et prestation non assurée
 * (#321, place de mission : #340), qu'elle peut retirer.
 */
class UgcDisputeController extends Controller
{
    private const NO_PRODUCT_TO_REPORT = "Ce deal est une prestation\u{00A0}: il n'y a pas de produit à signaler.";

    public function __construct(
        private readonly UgcDisputeService $disputes,
        private readonly UgcDisputeEligibility $eligibility,
    ) {}

    public function storeForBooking(ReportNotReceivedRequest $request, Booking $booking): JsonResponse
    {
        return $this->report($request, $booking);
    }

    public function storeForCandidature(ReportNotReceivedRequest $request, Candidature $candidature): JsonResponse
    {
        return $this->report($request, $candidature);
    }

    public function storeDamagedForBooking(ReportDamagedProductRequest $request, Booking $booking): JsonResponse
    {
        return $this->reportDamage($request, $booking);
    }

    public function storeDamagedForCandidature(ReportDamagedProductRequest $request, Candidature $candidature): JsonResponse
    {
        return $this->reportDamage($request, $candidature);
    }

    public function storeNotProvidedForBooking(ReportPrestationNotProvidedRequest $request, Booking $booking): JsonResponse
    {
        return $this->reportNotProvided($request, $booking);
    }

    public function storeNotProvidedForCandidature(ReportPrestationNotProvidedRequest $request, Candidature $candidature): JsonResponse
    {
        return $this->reportNotProvided($request, $candidature);
    }

    /** Retrait définitif d'un signalement (produit abîmé, prestation non assurée), tant que l'admin n'a pas tranché. */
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

        return match ($result['outcome']) {
            'withdrawn' => response()->json([
                'data' => $context,
                'message' => 'Votre signalement est retiré.',
            ]),
            'already_closed' => response()->json(
                ErrorCodes::Conflict->envelope(
                    $result['dispute']->status === UgcDisputeStatus::Withdrawn
                        ? 'Vous avez déjà retiré ce signalement.'
                        : "Un administrateur a déjà tranché ce litige\u{00A0}: votre signalement ne peut plus être retiré.",
                    ['ugc_dispute' => $context],
                ),
                409
            ),
            default => abort(403),
        };
    }

    private function reportNotProvided(ReportPrestationNotProvidedRequest $request, Booking|Candidature $deal): JsonResponse
    {
        Gate::authorize('report', [UgcDispute::class, $deal]);

        $result = $this->disputes->open(
            $deal,
            UgcDisputeType::PrestationNotProvided,
            $request->user(),
            UgcDisputeReason::from($request->string('reason')->toString()),
            $request->string('message')->toString(),
        );
        $this->loadForContext($deal);

        if ($result['dispute'] === null) {
            return response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $this->notProvidedRefusalMessage($result['outcome'], $deal),
                    ['blocked_reason' => $result['outcome']],
                ),
                422
            );
        }

        return response()->json([
            'data' => UgcDisputeContextResource::forViewer($deal, $request->user()),
            'message' => 'Votre signalement est envoyé.',
        ], 201);
    }

    private function reportDamage(ReportDamagedProductRequest $request, Booking|Candidature $deal): JsonResponse
    {
        Gate::authorize('report', [UgcDispute::class, $deal]);

        /** @var list<UploadedFile> $photos */
        $photos = array_values($request->file('damage_photos', []));
        $result = $this->disputes->open(
            $deal,
            UgcDisputeType::ProductDamaged,
            $request->user(),
            UgcDisputeReason::from($request->string('reason')->toString()),
            $request->string('message')->toString(),
            $photos,
        );
        $this->loadForContext($deal);

        if ($result['dispute'] === null) {
            return response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $this->damageRefusalMessage($result['outcome']),
                    ['blocked_reason' => $result['outcome']],
                ),
                422
            );
        }

        return response()->json([
            'data' => UgcDisputeContextResource::forViewer($deal, $request->user()),
            'message' => 'Votre signalement est envoyé.',
        ], 201);
    }

    private function notProvidedRefusalMessage(string $blockedReason, Booking|Candidature $deal): string
    {
        return match ($blockedReason) {
            UgcDisputeEligibility::WINDOW_EXPIRED => sprintf(
                "Le délai pour signaler cette prestation est passé\u{00A0}: il s'arrêtait %d\u{00A0}h après la fin de la période de validité, terminée le %s.",
                Booking::PRESTATION_NO_SHOW_GRACE_HOURS,
                UgcPrestation::terms($deal)?->validity_ends_on?->locale('fr')->translatedFormat('j F Y'),
            ),
            UgcDisputeEligibility::NOT_A_PRESTATION => "Ce deal porte sur un produit\u{00A0}: il n'y a pas de prestation à signaler.",
            UgcDisputeEligibility::VISIT_CONFIRMED => "Vous avez confirmé votre passage\u{00A0}: la prestation ne peut plus être signalée comme non assurée.",
            UgcDisputeEligibility::ALREADY_USED => 'Vous avez déjà signalé cette prestation. Un seul signalement est possible par deal.',
            UgcDisputeEligibility::OTHER_DISPUTE_OPEN => UgcDisputeEligibility::OTHER_DISPUTE_OPEN_MESSAGE,
            default => "Ce deal est terminé\u{00A0}: sa prestation ne peut plus être signalée.",
        };
    }

    private function damageRefusalMessage(string $blockedReason): string
    {
        return match ($blockedReason) {
            UgcDisputeEligibility::WINDOW_EXPIRED => sprintf(
                'Le délai de %d h pour signaler un produit abîmé ou différent est passé.',
                (int) config('ugc.damage_report_hours', 72),
            ),
            UgcDisputeEligibility::NO_PRODUCT => self::NO_PRODUCT_TO_REPORT,
            UgcDisputeEligibility::ALREADY_USED => 'Vous avez déjà signalé ce produit. Un seul signalement est possible par deal.',
            UgcDisputeEligibility::OTHER_DISPUTE_OPEN => UgcDisputeEligibility::OTHER_DISPUTE_OPEN_MESSAGE,
            UgcDisputeEligibility::NOT_RECEIVED_YET => "Confirmez d'abord la réception du produit\u{00A0}: vous pourrez ensuite le signaler abîmé ou différent.",
            default => "Ce deal est terminé\u{00A0}: son produit ne peut plus être signalé.",
        };
    }

    private function report(ReportNotReceivedRequest $request, Booking|Candidature $deal): JsonResponse
    {
        Gate::authorize('report', [UgcDispute::class, $deal]);

        $result = $this->disputes->open(
            $deal,
            UgcDisputeType::ProductNotReceived,
            $request->user(),
            null,
            $request->string('message')->toString(),
        );
        $this->loadForContext($deal);

        if ($result['dispute'] === null) {
            return response()->json(
                ErrorCodes::InvalidStatus->envelope(
                    $this->refusalMessage($result['outcome'], $deal),
                    ['blocked_reason' => $result['outcome']],
                ),
                422
            );
        }

        return response()->json([
            'data' => UgcDisputeContextResource::forViewer($deal, $request->user()),
            'message' => 'Votre signalement est envoyé.',
        ], 201);
    }

    private function refusalMessage(string $blockedReason, Booking|Candidature $deal): string
    {
        return match ($blockedReason) {
            UgcDisputeEligibility::TOO_EARLY => sprintf(
                'Vous pourrez signaler un produit non reçu à partir du %s.',
                $this->reportableFrom($deal),
            ),
            UgcDisputeEligibility::NO_PRODUCT => self::NO_PRODUCT_TO_REPORT,
            UgcDisputeEligibility::ALREADY_USED => 'Vous avez déjà signalé ce produit comme non reçu. Un seul signalement est possible par deal.',
            UgcDisputeEligibility::OTHER_DISPUTE_OPEN => UgcDisputeEligibility::OTHER_DISPUTE_OPEN_MESSAGE,
            UgcDisputeEligibility::ALREADY_RECEIVED => "La réception de ce produit est déjà enregistrée\u{00A0}: il ne peut plus être signalé comme non reçu.",
            default => $deal->shipment?->shipped_at === null
                ? 'Aucun produit n\'a encore été expédié pour ce deal.'
                : "Ce deal est terminé\u{00A0}: son produit ne peut plus être signalé comme non reçu.",
        };
    }

    /** Le bloc lit l'envoi et les litiges, et la mission d'une place : elle dit si c'est une prestation. */
    private function loadForContext(Booking|Candidature $deal): void
    {
        $deal->load($deal instanceof Candidature ? ['shipment', 'ugcDisputes', 'mission'] : ['shipment', 'ugcDisputes']);
    }

    private function reportableFrom(Booking|Candidature $deal): string
    {
        return (string) $this->eligibility->report($deal)['available_at']
            ?->copy()
            ->setTimezone((string) config('app.business_timezone'))
            ->locale('fr')
            ->isoFormat('D MMMM YYYY [à] HH:mm');
    }
}
