<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Enums\ErrorCodes;
use App\Enums\UgcNature;
use App\Exceptions\CodedValidationException;
use App\Models\Mission;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Nature et période de validité d'un deal UGC (#319, #332), portées par `Booking` et par `Mission`. Une
 * place de mission, un envoi ou un livrable passent par App\Support\UgcPrestation, qui trouve le porteur.
 *
 * @property \App\Enums\UgcNature $ugc_nature Ce que le Producteur offre : produit ou prestation
 * @property string|null $prestation_description
 * @property \App\Enums\PrestationLocation|null $prestation_location
 * @property string|null $prestation_address
 * @property \Carbon\CarbonInterface|null $validity_starts_on Premier jour de la période de validité
 * @property \Carbon\CarbonInterface|null $validity_ends_on Dernier jour de la période de validité, inclus
 */
trait HasPrestationTerms
{
    /** Heures laissées à la Face après la période de validité pour signaler une prestation non assurée (#322). */
    public const PRESTATION_NO_SHOW_GRACE_HOURS = 48;

    /** Durée de la période de validité, en jours, bornes comprises (#319). */
    public const PRESTATION_MIN_DAYS = 7;

    public const PRESTATION_MAX_DAYS = 60;

    /** Est-ce un deal UGC ? Une nature n'a de sens que là. */
    abstract protected function isUgcDeal(): bool;

    /** Deal UGC dont la contrepartie est une prestation : rien n'est jamais expédié. */
    public function isPrestation(): bool
    {
        $this->assertNatureIsLoaded();

        return $this->isUgcDeal() && $this->ugc_nature === UgcNature::Prestation;
    }

    /**
     * Fin de la période de validité d'une prestation : minuit au Bénin, au soir de son dernier jour.
     * Null sans période.
     */
    public function validityEndsAt(): ?CarbonInterface
    {
        if ($this->validity_ends_on === null) {
            return null;
        }

        return Carbon::createFromFormat('!Y-m-d', $this->validity_ends_on->toDateString(), (string) config('app.business_timezone'))
            ?->addDay()
            ->utc();
    }

    /**
     * Période de validité d'une prestation finie : le jour métier du Bénin est après son dernier jour.
     * Plus d'acceptation, de paiement de la commission, de validation ni de renvoi de la demande.
     */
    public function prestationPeriodIsOver(): bool
    {
        return $this->isPrestation()
            && $this->validity_ends_on !== null
            && Mission::businessToday() > $this->validity_ends_on->toDateString();
    }

    /**
     * Refus d'une action sur une prestation dont la période est finie, avec la suite de la phrase.
     *
     * @throws CodedValidationException
     */
    public function assertPrestationPeriodNotOver(string $consequence): void
    {
        if ($this->prestationPeriodIsOver()) {
            throw CodedValidationException::withCode(ErrorCodes::PrestationPeriodOver, [
                'status' => ["La période de validité de cette prestation est terminée\u{00A0}: {$consequence}"],
            ]);
        }
    }

    /** Instant où une prestation sans passage confirmé est close, Face suspendue (#322). Null sans période. */
    public function noShowClosesAt(): ?CarbonInterface
    {
        return $this->validityEndsAt()?->copy()->addHours(self::PRESTATION_NO_SHOW_GRACE_HOURS);
    }

    /**
     * Période trop courte ou trop longue : la phrase à montrer sous la date de fin, avec la date la plus
     * proche qui serait acceptée. Null si la durée convient (du 22/12 au 28/12 = 7 jours) ou si une date
     * est illisible (les règles de format la refusent déjà).
     */
    public static function prestationPeriodLengthError(string $startsOn, string $endsOn): ?string
    {
        if (! CarbonImmutable::canBeCreatedFromFormat($startsOn, 'Y-m-d') || ! CarbonImmutable::canBeCreatedFromFormat($endsOn, 'Y-m-d')) {
            return null;
        }

        $start = CarbonImmutable::parse($startsOn);
        $days = (int) $start->diffInDays(CarbonImmutable::parse($endsOn)) + 1;

        if ($days < self::PRESTATION_MIN_DAYS) {
            $earliest = $start->addDays(self::PRESTATION_MIN_DAYS - 1)->format('d/m/Y');

            return 'Choisissez une période d’au moins '.self::PRESTATION_MIN_DAYS."\u{00A0}jours\u{00A0}: le {$earliest} au plus tôt.";
        }

        if ($days > self::PRESTATION_MAX_DAYS) {
            $latest = $start->addDays(self::PRESTATION_MAX_DAYS - 1)->format('d/m/Y');

            return 'Choisissez une période de '.self::PRESTATION_MAX_DAYS."\u{00A0}jours au plus\u{00A0}: le {$latest} au plus tard.";
        }

        return null;
    }

    /**
     * Un modèle lu avec une partie de ses colonnes n'a pas sa nature et répondrait « produit » en silence.
     * Refusé en développement et dans les tests ; signalé en production, où la page reste servie.
     */
    private function assertNatureIsLoaded(): void
    {
        if (! $this->exists || array_key_exists('ugc_nature', $this->getAttributes())) {
            return;
        }

        $error = new \LogicException(sprintf('%s #%s a été lu sans sa colonne ugc_nature : produit ou prestation, la réponse serait fausse.', static::class, $this->getKey()));

        if (! app()->isProduction()) {
            throw $error;
        }

        report($error);
    }
}
