<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\UgcDispute;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Litige UGC tranché par l'admin. Dispatché APRÈS le commit. */
final class UgcDisputeResolved
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly UgcDispute $dispute,
    ) {}
}
