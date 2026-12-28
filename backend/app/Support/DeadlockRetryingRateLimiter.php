<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Sleep;

/**
 * Quand plusieurs requêtes du même utilisateur arrivent ensemble sur un compteur expiré,
 * MySQL peut lever un interblocage sur `insert ignore into cache` (réponse 500). Réessayer
 * est sans danger : l'interblocage annule l'instruction (au pire, un appel compté deux fois,
 * ce qui va dans le sens prudent).
 */
class DeadlockRetryingRateLimiter extends RateLimiter
{
    use DetectsConcurrencyErrors;

    private const MAX_ATTEMPTS = 3;

    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return parent::increment($key, $decaySeconds, $amount);
            } catch (QueryException $e) {
                if ($attempt >= self::MAX_ATTEMPTS || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }

                Sleep::usleep(random_int(2_000, 15_000) * $attempt);
            }
        }
    }
}
