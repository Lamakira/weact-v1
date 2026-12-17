<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\GoogleAccountLinkedNotification;
use App\Rules\NotAnonymizedEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Turns a verified Google identity into one of three outcomes: log an existing
 * user in, link the identity to an existing local account, or hand the caller
 * enough to walk a brand-new user through the finalisation screen.
 *
 * These rules are the security core of the whole Google flow.
 */
class GoogleAccountLinker
{
    public const OUTCOME_AUTHENTICATED = 'authenticated';

    public const OUTCOME_NEEDS_COMPLETION = 'needs_completion';

    public const OUTCOME_ERROR = 'error';

    /**
     * @param  array{sub: string, email: string, email_verified: bool, given_name: string|null, family_name: string|null, name: string|null}  $identity
     * @return array{outcome: string, user?: User, is_new_user?: bool, profile?: array<string, mixed>, code?: string, message?: string, status?: int}
     */
    public function resolve(array $identity, string $intent): array
    {
        // 1. Known Google identity. The `sub` claim IS the identity — the handshake
        //    already proved it, so email_verified is irrelevant on this path.
        $byGoogleId = User::query()->where('google_id', $identity['sub'])->with('userable')->first();

        if ($byGoogleId !== null) {
            return $this->authenticateOrReject($byGoogleId, isNewUser: false);
        }

        // 2. Everything below leaps from "controls this Google account" to "owns
        //    this email address". That leap is only sound if Google attests the
        //    address — without the claim, anyone controlling a Workspace domain
        //    could claim victim@their-domain.
        if ($identity['email_verified'] !== true) {
            return [
                'outcome' => self::OUTCOME_ERROR,
                'code' => 'GOOGLE_EMAIL_UNVERIFIED',
                'message' => "Votre adresse Google n'est pas vérifiée. Vérifiez-la chez Google, puis réessayez.",
                'status' => 422,
            ];
        }

        // Reserved for deleted accounts: never linked, never registered.
        if (NotAnonymizedEmail::matches($identity['email'])) {
            return [
                'outcome' => self::OUTCOME_ERROR,
                'code' => 'EMAIL_NOT_ALLOWED',
                'message' => NotAnonymizedEmail::MESSAGE,
                'status' => 422,
            ];
        }

        // 3. Local account with the same address: link the identity to it.
        //    An anonymized account is correctly missed here — its email was
        //    rewritten to deleted_{id}@anonymized.weact.bj.
        $byEmail = User::query()->where('email', $identity['email'])->with('userable')->first();

        if ($byEmail !== null) {
            // Step 1 matched by google_id first, so a non-null google_id here is
            // necessarily a DIFFERENT `sub`: never overwrite someone's identity.
            if ($byEmail->google_id !== null) {
                return [
                    'outcome' => self::OUTCOME_ERROR,
                    'code' => 'GOOGLE_ACCOUNT_CONFLICT',
                    'message' => 'Cette adresse est déjà associée à un autre compte Google.',
                    'status' => 409,
                ];
            }

            $result = $this->authenticateOrReject($byEmail, isNewUser: false);

            if ($result['outcome'] !== self::OUTCOME_AUTHENTICATED) {
                return $result;
            }

            $this->link($byEmail, $identity['sub']);

            return $result;
        }

        // 4. Brand-new account. Nothing is created here: Google returns neither a
        //    role nor a date of birth, and consent must be collected explicitly.
        if (! config('app.registration_enabled', true)) {
            return [
                'outcome' => self::OUTCOME_ERROR,
                'code' => 'registration_disabled',
                'message' => 'Les inscriptions sont temporairement suspendues. Veuillez réessayer ultérieurement.',
                'status' => 403,
            ];
        }

        return [
            'outcome' => self::OUTCOME_NEEDS_COMPLETION,
            'profile' => [
                'google_id' => $identity['sub'],
                'email' => $identity['email'],
                'intent' => $intent,
            ] + $this->splitName($identity),
        ];
    }

    /**
     * @return array{outcome: string, user?: User, is_new_user?: bool, code?: string, message?: string, status?: int}
     */
    private function authenticateOrReject(User $user, bool $isNewUser): array
    {
        // Google must never be a way around deactivation: mirror LoginService.
        if (! $user->is_active) {
            return [
                'outcome' => self::OUTCOME_ERROR,
                'code' => 'ACCOUNT_DEACTIVATED',
                'message' => 'Ce compte a été désactivé.',
                'status' => 403,
            ];
        }

        return [
            'outcome' => self::OUTCOME_AUTHENTICATED,
            'user' => $user,
            'is_new_user' => $isNewUser,
        ];
    }

    private function link(User $user, string $sub): void
    {
        // An account whose address was never verified may have been pre-registered
        // by someone who does NOT own it (pre-account hijack): they hold its
        // password, possibly live sessions, and possibly a still-valid signed
        // email-change link. Google attests the address, so the real owner takes
        // the account over — and every credential the squatter could hold is purged.
        // A verified account keeps its password, tokens and pending email change
        // (the verified owner's own action).
        //
        // One transaction on a re-read, locked row: the "unverified" decision and the
        // purge must see the same state, or a concurrent password login could slip a
        // token in between.
        $secured = DB::transaction(function () use ($user, $sub): bool {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $wasUnverified = $locked->email_verified_at === null;

            // Explicit assignment: google_id is deliberately not mass assignable.
            $locked->google_id = $sub;
            $locked->google_linked_at = now();

            if ($wasUnverified) {
                // Google just attested the address; our own verification mail would
                // prove the same fact with weaker assurance.
                $locked->email_verified_at = now();
                $locked->password = null;
                $locked->pending_email = null;
            }

            $locked->save();

            if ($wasUnverified) {
                $locked->tokens()->delete();
                $locked->pushSubscriptions()->delete();
            }

            return $wasUnverified;
        });

        // Hand the caller the state that was actually written.
        $user->refresh();

        if ($secured) {
            Log::info('auth.google.linked_unverified_account_secured', ['user_id' => $user->id]);
        }

        // Every NEW link is announced (not only the takeover of an unverified
        // account): a verified owner must learn that a Google identity was attached
        // to their account. Later logins through that identity never reach link().
        // After commit, and never fatal: the owner is informed, the login proceeds.
        try {
            $user->notify(new GoogleAccountLinkedNotification(accountSecured: $secured));
        } catch (\Throwable $e) {
            Log::warning('auth.google.linked_notification_failed', [
                'user_id' => $user->id,
                'message' => $e->getMessage(),
            ]);
        }

        Log::info('auth.google.linked', ['user_id' => $user->id]);
    }

    /**
     * Best-effort first/last name, used to prefill the finalisation screen.
     *
     * @param  array{sub: string, email: string, email_verified: bool, given_name: string|null, family_name: string|null, name: string|null}  $identity
     * @return array{prenom: string, nom: string}
     */
    private function splitName(array $identity): array
    {
        $given = trim((string) ($identity['given_name'] ?? ''));
        $family = trim((string) ($identity['family_name'] ?? ''));

        if ($given !== '' || $family !== '') {
            return ['prenom' => $given, 'nom' => $family];
        }

        $full = trim((string) ($identity['name'] ?? ''));

        if ($full !== '') {
            $tokens = preg_split('/\s+/', $full, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if (count($tokens) >= 2) {
                $last = array_pop($tokens);

                return ['prenom' => implode(' ', $tokens), 'nom' => $last];
            }

            return ['prenom' => $tokens[0] ?? '', 'nom' => ''];
        }

        // Last resort: the local part of the email. Face::displayName trims, so an
        // empty `nom` renders fine, and the completion meter picks it up.
        return ['prenom' => Str::before($identity['email'], '@'), 'nom' => ''];
    }
}
