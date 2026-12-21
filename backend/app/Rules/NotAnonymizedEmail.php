<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuse le domaine réservé aux comptes supprimés (User::ANONYMIZED_EMAIL_DOMAIN) : aucune boîte n'y
 * existe, et une adresse de ce domaine ferait passer un compte vivant pour un compte supprimé.
 * À poser partout où une adresse s'enregistre.
 */
final class NotAnonymizedEmail implements ValidationRule
{
    public const MESSAGE = 'Cette adresse email ne peut pas être utilisée. Choisissez-en une autre.';

    public static function matches(string $email): bool
    {
        return str_ends_with(mb_strtolower(trim($email)), User::ANONYMIZED_EMAIL_DOMAIN);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && self::matches($value)) {
            $fail(self::MESSAGE);
        }
    }
}
