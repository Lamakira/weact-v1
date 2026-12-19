<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Preuves de prix jointes à une demande UGC (#315) : fichiers et liens, qui voyagent toujours ensemble.
 * Créées par la requête validée et passées aux services. Sans aucune preuve, l'admin vérifie la valeur
 * déclarée avant que la demande parte (#316, C9).
 */
final readonly class PriceProofs
{
    /**
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $links
     */
    public function __construct(
        public array $files = [],
        public array $links = [],
    ) {}

    /** Depuis les données validées d'une requête (clés `price_proof_files` et `price_proof_links`). */
    public static function fromValidated(array $validated): self
    {
        $files = $validated['price_proof_files'] ?? [];
        $links = $validated['price_proof_links'] ?? [];

        return new self(
            is_array($files) ? array_values($files) : [],
            is_array($links) ? array_values(array_map('strval', $links)) : [],
        );
    }

    public function isEmpty(): bool
    {
        return $this->files === [] && $this->links === [];
    }

    public function count(): int
    {
        return count($this->files) + count($this->links);
    }
}
