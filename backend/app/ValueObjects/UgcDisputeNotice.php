<?php

declare(strict_types=1);

namespace App\ValueObjects;

/**
 * Ce qu'une partie du deal apprend d'un litige UGC, dans l'app comme par e-mail.
 * Ne porte que des textes prêts à afficher : jamais le litige, dont le message reste privé.
 */
final readonly class UgcDisputeNotice
{
    /**
     * @param  string  $text  Le fait puis ses conséquences, phrase par phrase.
     * @param  string  $reasonTitle  Titre de `$reason` ; vide si rien à citer.
     * @param  string  $reason  Motif du Producteur, ou motif de la décision de l'administrateur.
     * @param  string  $url  Lien relatif vers le litige, sur la page du deal.
     */
    public function __construct(
        public ?int $userId,
        public string $email,
        public string $recipientName,
        public string $subject,
        public string $text,
        public string $reasonTitle,
        public string $reason,
        public string $url,
    ) {}

    /** Texte de la notification : le fait d'abord, car un push est coupé. */
    public function message(): string
    {
        return $this->reason === '' ? $this->text : "{$this->text} {$this->reasonTitle} : « {$this->reason} »";
    }
}
