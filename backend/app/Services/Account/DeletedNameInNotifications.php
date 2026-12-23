<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Booking;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\Mission;
use App\Models\MissionPaymentCandidature;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\UgcDispute;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Remplace le nom d'un compte supprimé dans les notifications reçues par les autres parties de ses deals.
 *
 * Le nom n'est jamais cherché dans le texte : dans la notification d'un de ses deals, on remplace la place
 * que la phrase réserve à l'autre partie. Un nom changé depuis l'envoi est donc remplacé, un homonyme ou
 * le même mot ailleurs ne l'est pas, et l'étape se rejoue sans connaître le nom (il n'est plus en base).
 */
final class DeletedNameInNotifications
{
    public const REPLACEMENT = 'Utilisateur supprimé';

    /** Écrits à la place d'un nom inconnu : ils ne désignent personne. */
    private const NEUTRAL = ['La Face', 'la Face', 'Une Face', 'Le Producteur', 'le Producteur', 'L\'autre partie', 'Un utilisateur', self::REPLACEMENT];

    /** Place prestation close sans passage : sur place, puis à domicile. */
    private const PLACE_WITHOUT_VISIT = [
        ['.*pas confirmé de passage chez ', ' avant le '],
        ['.*pas confirmé le passage d(?:e |\')', ' avant le '],
    ];

    /**
     * Par type, les phrases qui nomment l'autre partie : ce qui précède le nom, puis ce qui le suit.
     * Un nouveau texte qui porte un nom s'ajoute ici.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    private const SENTENCES = [
        'booking_received' => [['', ' souhaite vous booker pour ']],
        'booking_response_reminder' => [['Rappel : ', ' attend votre réponse ']],
        'booking_accepted' => [['', ' a accepté votre booking']],
        'booking_refused' => [['', ' a refusé votre booking'], ['', ' n\'est plus disponible sur ces dates']],
        'booking_cancelled' => [['', ' a annulé le booking\.'], ['Votre booking a été annulé par ', '\. Vous ']],
        'booking_expired' => [['Votre booking avec ', ' a expiré car ']],
        'booking_payment_reminder' => [['Rappel : votre booking avec ', ' expire dans environ ']],
        'shooting_day_reminder' => [['Rappel : votre tournage avec ', ' a lieu demain']],
        'booking_rating_received' => [['', ' vous a laissé une évaluation ']],
        'booking_date_change_proposed' => [['', ' propose de déplacer ']],
        'booking_date_change_withdrawn' => [['', ' a retiré sa proposition']],
        'booking_date_change_accepted' => [['', ' a accepté la nouvelle date']],
        'booking_date_change_kept' => [['', ' a refusé la nouvelle date']],
        'ugc_commission_paid' => [['', ' a réglé la commission '], ['', ' a réglé le paiement\x{a0}:']],
        'ugc_shipment_confirmed' => [['', ' a expédié votre produit ']],
        'ugc_product_received' => [['', ' a confirmé la réception ']],
        'ugc_visit_confirmed' => [['', ' a confirmé son passage ']],
        'ugc_place_renounced' => [['', ' a renoncé à sa place ']],
        'ugc_deal_accepted' => [['', ' a accepté votre mission UGC ']],
        'ugc_dispute_opened' => [
            ['', ' conteste la réception '], ['', ' signale ne pas avoir reçu '], ['', ' signale un problème sur '],
            ['', ' conteste votre passage '], ['', ' signale une prestation non assurée '],
        ],
        'ugc_dispute_withdrawn' => [['', ' a retiré sa contestation '], ['', ' a confirmé la réception'], ['', ' a retiré son signalement ']],
        'ugc_dispute_resolved' => [
            ['Un administrateur a donné raison à ', '(?: sur (?:«|votre produit|votre prestation)| et a enregistré )'],
            ['.*(?:»|votre produit)\. (?!Le deal reprend)', ' a jusqu\'au [^.]+ pour envoyer sa vidéo Unboxing\.(?: Motif de l\'administrateur|$)'],
            ['.*»\. Le deal reprend\x{a0}: ', ' a jusqu\'au [^.]+ pour envoyer sa vidéo (?:Unboxing|Avis)\.(?: Motif de l\'administrateur|$)'],
            ['.*(?:»|votre prestation)\. Le deal continue\x{a0}: ', ' peut confirmer son passage jusqu\'au [^.]+\.(?: Motif de l\'administrateur|$)'],
        ],
        'ugc_video_withdrawn' => [
            ['.*a clos le deal\. L(?:a|es) vidéos? [^.]*? d(?:e |\')', ' vous (?:est|sont) retirées?\x{a0}:'],
            ['.*a clos le deal\. Vo(?:tre|s) vidéos? [^.]*? été retirées? à ', '\x{a0}:'],
        ],
        'ugc_place_closed_no_visit' => [['', ' n\'a pas confirmé de passage ']],
        'ugc_account_suspended' => self::PLACE_WITHOUT_VISIT,
        'mission_candidature_slot_released' => self::PLACE_WITHOUT_VISIT,
        'mission_place_freed' => [['', ' n\'a pas confirmé sa participation ']],
        'mission_face_confirmation_expired' => [['', ' n\'a pas confirmé sa participation ']],
        'mission_date_change_withdrawn' => [['', ' a quitté la mission ']],
        'candidature_withdrawn_unavailable' => [['', ' n\'a pas terminé ses vidéos ']],
        'mission_attendance_absent' => [['Le Producer ', ' vous a déclarée absente ']],
        'mission_attendance_disputed' => [['', ' conteste son absence ']],
        'face_confirmed_participation' => [['', ' a confirmé sa participation ']],
    ];

    /** Envoyées au Producteur avec la mission seule : elles ne disent pas de quelle Face il s'agit. */
    private const MISSION_ONLY = ['face_confirmed_participation', 'ugc_deal_accepted'];

    /**
     * Après le commit, et à chaque reprise : par petits lots, sans transaction d'ensemble.
     */
    public function replace(User $user): void
    {
        foreach ($this->dealsByRecipient($user) as $recipientId => $deals) {
            DB::table('notifications')
                ->where('user_id', $recipientId)
                ->whereIn('type', array_keys(self::SENTENCES))
                ->select(['id', 'type', 'data'])
                ->chunkById(500, function ($notifications) use ($deals): void {
                    foreach ($notifications as $notification) {
                        $data = (array) json_decode((string) $notification->data, true);

                        if ($this->concerns($data, $deals)) {
                            $this->rewrite($notification->id, $notification->type, $data);
                        }
                    }
                });
        }
    }

    /**
     * Avant l'anonymisation, dans sa transaction : les notifications qui ne portent que la mission se
     * reconnaissent au prénom, encore connu ici. Un prénom partagé avec une autre Face de la mission ne
     * désigne personne de sûr : il reste.
     */
    public function replaceWhereOnlyTheMissionIsKnown(Face $face): void
    {
        $firstName = trim((string) $face->prenom);
        $missions = Mission::query()
            ->whereHas('candidatures', fn (Builder $candidature) => $candidature->where('face_id', $face->id))
            ->whereDoesntHave('candidatures', fn (Builder $candidature) => $candidature
                ->where('face_id', '!=', $face->id)
                ->whereHas('face', fn (Builder $other) => $other->where('prenom', $firstName)))
            ->with('producer.user')
            ->get();

        foreach ($missions as $mission) {
            $producerUser = $mission->producer?->user;
            if ($producerUser === null) {
                continue;
            }

            DB::table('notifications')
                ->where('user_id', $producerUser->id)
                ->whereIn('type', self::MISSION_ONLY)
                ->where('data->mission_id', $mission->id)
                ->get(['id', 'type', 'data'])
                ->each(function (object $notification) use ($firstName): void {
                    $data = (array) json_decode((string) $notification->data, true);

                    if (! isset($data['candidature_id'])) {
                        $this->rewrite($notification->id, $notification->type, $data, $firstName);
                    }
                });
        }
    }

    /**
     * L'autre compte de chaque deal, avec les repères que ses notifications portent.
     *
     * @return array<int, array<string, true>> Compte => « clé:valeur »
     */
    private function dealsByRecipient(User $user): array
    {
        $deals = [];
        $isFace = $user->userable_type === Face::class;
        $add = function (?int $recipientId, string $key, int|string $value) use (&$deals): void {
            if ($recipientId !== null) {
                $deals[$recipientId]["{$key}:{$value}"] = true;
            }
        };

        $bookings = Booking::query()->where($isFace ? 'face_id' : 'producer_id', $user->id)->get(['id', 'face_id', 'producer_id']);
        $recipients = [Booking::class => $bookings->pluck($isFace ? 'producer_id' : 'face_id', 'id')->all()];
        foreach ($recipients[Booking::class] as $bookingId => $recipientId) {
            $add($recipientId, 'booking_id', $bookingId);
        }

        $candidatures = Candidature::query()
            ->when($isFace,
                fn (Builder $query) => $query->where('face_id', $user->userable_id),
                fn (Builder $query) => $query->whereHas('mission', fn (Builder $mission) => $mission->where('producer_id', $user->userable_id)))
            ->with($isFace ? 'mission:id,producer_id' : 'face:id')
            ->get(['id', 'face_id', 'mission_id']);
        $accounts = User::query()
            ->where('userable_type', $isFace ? Producer::class : Face::class)
            ->whereIn('userable_id', $candidatures->map(fn (Candidature $candidature) => $isFace ? $candidature->mission?->producer_id : $candidature->face_id)->unique())
            ->pluck('id', 'userable_id');
        $missionsWithoutLivingFace = $isFace ? $this->missionsWithoutLivingFace($candidatures->pluck('mission_id')->all()) : [];

        foreach ($candidatures as $candidature) {
            $recipientId = $accounts[$isFace ? $candidature->mission?->producer_id : $candidature->face_id] ?? null;
            $recipients[Candidature::class][$candidature->id] = $recipientId;
            $add($recipientId, 'candidature_id', $candidature->id);

            // La mission suffit à désigner son Producteur ; une Face, seulement si aucune autre n'est vivante.
            if (! $isFace || in_array($candidature->mission_id, $missionsWithoutLivingFace, true)) {
                $add($recipientId, 'mission_id', $candidature->mission_id);
            }
        }

        foreach ($recipients as $type => $byDeal) {
            foreach (array_chunk(array_keys($byDeal), 1000) as $ids) {
                foreach (['shipment_id' => Shipment::class, 'ugc_dispute_id' => UgcDispute::class] as $key => $model) {
                    foreach ($model::query()->where('owner_type', $type)->whereIn('owner_id', $ids)->get(['uuid', 'owner_id']) as $item) {
                        $add($byDeal[$item->owner_id], $key, $item->uuid);
                    }
                }

                if ($type === Candidature::class) {
                    foreach (MissionPaymentCandidature::query()->whereIn('candidature_id', $ids)->get(['id', 'candidature_id']) as $entry) {
                        $add($byDeal[$entry->candidature_id], 'entry_id', $entry->id);
                    }
                }
            }
        }

        return $deals;
    }

    /**
     * @param  list<int>  $missionIds
     * @return list<int>
     */
    private function missionsWithoutLivingFace(array $missionIds): array
    {
        return Mission::query()
            ->whereKey($missionIds)
            ->whereDoesntHave('candidatures', fn (Builder $candidature) => $candidature
                ->whereHas('face', fn (Builder $face) => $face->scopes('withoutDeletedAccounts')))
            ->pluck('id')
            ->all();
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, true>  $deals
     */
    private function concerns(array $data, array $deals): bool
    {
        foreach (['booking_id', 'candidature_id', 'mission_id', 'entry_id', 'shipment_id', 'ugc_dispute_id'] as $key) {
            if (isset($data[$key], $deals[$key.':'.$data[$key]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Seul le texte change : ni la date, ni l'état lu.
     *
     * @param  array<array-key, mixed>  $data
     * @param  string|null  $only  Ne remplacer que ce nom
     */
    private function rewrite(int $id, string $type, array $data, ?string $only = null): void
    {
        $message = $data['message'] ?? null;
        if (! is_string($message)) {
            return;
        }

        $rewritten = $message;
        foreach (self::SENTENCES[$type] as [$before, $after]) {
            $rewritten = (string) preg_replace_callback(
                "/^({$before})(.+?)(?={$after})/us",
                fn (array $found): string => in_array($found[2], self::NEUTRAL, true) || ($only !== null && $found[2] !== $only)
                    ? $found[0]
                    : $found[1].self::REPLACEMENT,
                $rewritten,
            );
        }

        if ($rewritten !== '' && $rewritten !== $message) {
            DB::table('notifications')->where('id', $id)->update(['data->message' => $rewritten]);
        }
    }
}
