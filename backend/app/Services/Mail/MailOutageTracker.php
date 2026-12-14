<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Jobs\SendAdminWebPush;
use App\Models\MailOutage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

/**
 * Détecte une panne d'envoi d'e-mails (le serveur SMTP refuse tout) et prévient les admins
 * par web push : les alertes par e-mail ne peuvent pas signaler leur propre panne.
 *
 * Alimenté par OutageReportingTransport. Ne doit JAMAIS lever ni logger à un niveau
 * critical+ (CriticalLogAlerter enverrait un e-mail, donc boucle) : au pire un Log::warning.
 */
class MailOutageTracker
{
    /** Refus consécutifs avant de confirmer la panne. */
    public const THRESHOLD = 3;

    private const OPEN = 1;

    /** Ouvre la page Sécurité sur la carte « Alertes » (sous la ligne de flottaison sur téléphone). */
    private const URL = '/admin/security#alertes';

    private const TAG = 'mail-outage';

    private const TTL = 86400;

    public function recordFailure(Throwable $e): void
    {
        if ($this->isRecipientRefusal($e)) {
            return;
        }

        try {
            $detected = DB::transaction(function () use ($e): ?MailOutage {
                $outage = $this->openForUpdate() ?? $this->createOpen() ?? $this->openForUpdate();

                if ($outage === null) {
                    return null;
                }

                $outage->failure_count++;
                $outage->last_failure_at = now();
                $outage->last_error = $this->sanitize($e->getMessage());

                $confirmed = $outage->detected_at === null && $outage->failure_count >= self::THRESHOLD;

                if ($confirmed) {
                    $outage->detected_at = now();
                }

                $outage->save();

                return $confirmed ? $outage : null;
            });

            if ($detected !== null) {
                SendAdminWebPush::dispatch($this->detectedPayload($detected));
            }
        } catch (Throwable $t) {
            $this->warn('Suivi de panne e-mail : refus non enregistré', $t);
        }
    }

    public function recordSuccess(): void
    {
        try {
            $outage = MailOutage::where('open_key', self::OPEN)->first();

            if ($outage === null) {
                return;
            }

            if ($outage->detected_at === null) {
                // Série interrompue : ce n'était pas une panne.
                MailOutage::whereKey($outage->id)->whereNull('detected_at')->delete();

                return;
            }

            $resolved = MailOutage::whereKey($outage->id)
                ->whereNotNull('open_key')
                ->update(['resolved_at' => now(), 'open_key' => null]);

            if ($resolved === 1) {
                SendAdminWebPush::dispatch($this->restoredPayload($outage->refresh()));
            }
        } catch (Throwable $t) {
            $this->warn('Suivi de panne e-mail : succès non enregistré', $t);
        }
    }

    /**
     * La panne ouverte, seulement une fois confirmée.
     */
    public function current(): ?MailOutage
    {
        return MailOutage::where('open_key', self::OPEN)->whereNotNull('detected_at')->first();
    }

    /**
     * Rappel quotidien : au plus un push par 24 h tant que la panne dure.
     */
    public function remindIfDue(): bool
    {
        try {
            $outage = $this->current();

            if ($outage === null) {
                return false;
            }

            $since = $outage->last_reminded_at ?? $outage->detected_at;

            if ($since->gt(now()->subDay())) {
                return false;
            }

            // Écriture conditionnelle : deux exécutions simultanées n'envoient qu'un rappel.
            $claimed = MailOutage::whereKey($outage->id)
                ->whereNotNull('open_key')
                ->where(fn ($q) => $q->where('last_reminded_at', $outage->last_reminded_at)->orWhereNull('last_reminded_at'))
                ->update(['last_reminded_at' => now()]);

            if ($claimed !== 1) {
                return false;
            }

            SendAdminWebPush::dispatch($this->reminderPayload($outage));

            return true;
        } catch (Throwable $t) {
            $this->warn('Suivi de panne e-mail : rappel non envoyé', $t);

            return false;
        }
    }

    private function openForUpdate(): ?MailOutage
    {
        return MailOutage::where('open_key', self::OPEN)->lockForUpdate()->first();
    }

    /**
     * Crée la ligne ouverte ; null si une autre requête l'a créée entre-temps (clé unique).
     */
    private function createOpen(): ?MailOutage
    {
        try {
            return MailOutage::create([
                'started_at' => now(),
                'last_failure_at' => now(),
                'failure_count' => 0,
                'open_key' => self::OPEN,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Refus d'un destinataire précis (RCPT TO) : l'adresse est mauvaise, pas le serveur.
     * Si Symfony change ce message, ces refus seront comptés (fausse alerte possible, pas de
     * panne manquée). Limite connue : un serveur qui refuserait TOUT à l'étape RCPT TO ne
     * déclencherait pas l'alerte ; la panne mesurée (554 à MAIL FROM) n'est pas dans ce cas.
     */
    private function isRecipientRefusal(Throwable $e): bool
    {
        return $e instanceof UnexpectedResponseException
            && str_contains($e->getMessage(), 'Expected response code "250/251/252" but got');
    }

    private function sanitize(string $message): string
    {
        $message = preg_replace('/[^\s<>"\',;:()]+@[^\s<>"\',;:()]+/u', '[adresse]', $message) ?? '[message illisible]';

        return mb_substr($message, 0, 255);
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string, ttl: int}
     */
    private function detectedPayload(MailOutage $outage): array
    {
        return $this->payload(
            "Envoi d'e-mails en panne",
            "Le serveur d'envoi refuse les e-mails depuis {$this->local($outage->started_at)->isoFormat('HH:mm')}. Les inscrits ne reçoivent plus leur e-mail de vérification.",
        );
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string, ttl: int}
     */
    private function reminderPayload(MailOutage $outage): array
    {
        return $this->payload(
            "Envoi d'e-mails toujours en panne",
            "Panne en cours depuis le {$this->local($outage->started_at)->isoFormat('D MMM [à] HH:mm')}. {$outage->failure_count} e-mails refusés.",
        );
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string, ttl: int}
     */
    private function restoredPayload(MailOutage $outage): array
    {
        $duration = $outage->resolved_at->locale('fr')->diffForHumans($outage->started_at, [
            'syntax' => Carbon::DIFF_ABSOLUTE,
            'parts' => 2,
            'join' => true,
        ]);

        return $this->payload(
            "Envoi d'e-mails rétabli",
            "Un e-mail vient d'être accepté. La panne a duré {$duration}.",
        );
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string, ttl: int}
     */
    private function payload(string $title, string $body): array
    {
        return ['title' => $title, 'body' => $body, 'url' => self::URL, 'tag' => self::TAG, 'ttl' => self::TTL];
    }

    private function local(Carbon $date): Carbon
    {
        return $date->copy()->timezone((string) config('app.business_timezone', config('app.timezone')))->locale('fr');
    }

    private function warn(string $message, Throwable $t): void
    {
        try {
            Log::warning($message, ['exception' => $t::class, 'message' => $t->getMessage()]);
        } catch (Throwable) {
            // Rien de plus à faire : ne jamais casser l'envoi d'e-mail.
        }
    }
}
