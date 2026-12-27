<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Enums\MissionStatus;
use App\Enums\MissionType;
use App\Enums\PrestationLocation;
use App\Exceptions\AccountDeletionRefusedException;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\BookingMessage;
use App\Models\Candidature;
use App\Models\Face;
use App\Models\FacePhoto;
use App\Models\FaceVideo;
use App\Models\Message;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Producer;
use App\Models\Shipment;
use App\Models\SignatureChallenge;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WhatsappMessage;
use App\Models\WithdrawalRequest;
use App\Services\AgencyLogoService;
use App\Services\FaceVideoService;
use App\Services\MissionService;
use App\Services\PhotoAlbumService;
use App\Services\PresentationVideoService;
use App\Services\ProducerProfilePhotoService;
use App\Services\ProfilePhotoService;
use App\Services\Ugc\UgcDisputeErasure;
use App\Support\ImageVariantGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Suppression d'un compte, par la personne ou par l'admin : identité, contacts, photos et messages
 * effacés, paiements gardés. Une seule règle pour les deux chemins.
 */
final class AccountErasure
{
    /** Pour l'admin ; la personne reçoit la même information (UserDataController::destroy). */
    public const FILES_LEFT_WARNING = 'Le compte a bien été supprimé, mais certains fichiers n\'ont pas pu être effacés. Un nouvel essai a lieu chaque nuit.';

    /** Replacement text for every message the deleted user authored. */
    private const DELETED_MESSAGE_PLACEHOLDER = '[message supprimé]';

    /** Content placeholder plus any shared location wiped, for messages the deleted user authored. */
    private const DELETED_MESSAGE_ATTRIBUTES = [
        'content' => self::DELETED_MESSAGE_PLACEHOLDER,
        'location_lat' => null,
        'location_lng' => null,
        'location_accuracy_m' => null,
    ];

    public function __construct(
        private readonly DeletedAccountCleanup $cleanup,
        private readonly MissionService $missions,
        private readonly DeletedNameInNotifications $names,
        private readonly SmallBalanceWaiver $waiver,
    ) {}

    /**
     * Un compte déjà supprimé n'est pas modifié : seule la suite est rejouée (finish). Un profil sans
     * compte utilisateur est anonymisé aussi.
     *
     * @param  \Closure(User|null): void  $assertDeletable  Contrôles refaits sous verrou : lève
     *                                                      AccountDeletionRefusedException, et rien n'est modifié. Reçoit le compte verrouillé.
     * @param  int|null  $waivedBalance  Solde auquel la personne renonce (SmallBalanceWaiver)
     * @return list<string> Fichiers qui n'ont pas pu être effacés
     *
     * @throws AccountDeletionRefusedException
     */
    public function erase(User|Face|Producer $account, \Closure $assertDeletable, ?int $waivedBalance = null): array
    {
        $user = $account instanceof User ? $account : $account->user;
        $profile = $account instanceof User ? $account->userable : $account;

        // Anonymize DB first (atomic), then delete media files after success.
        // This avoids partial-failure data loss: if DB fails, media is untouched.
        DB::transaction(function () use ($user, $profile, $assertDeletable, $waivedBalance): void {
            // Authoritative guard, under the user row lock (the callers' early checks run
            // outside): a credit or payment landing between the two checks must not be
            // anonymized away.
            $lockedUser = $user === null ? null : User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $lockedProfile = $profile === null ? null : $profile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();

            if ($lockedProfile?->anonymized_at !== null
                || $lockedUser?->hasAnonymizedEmail() === true) {
                return;
            }

            $assertDeletable($lockedUser);

            // Filet commun : aucun compte n'est supprimé avec un solde, même si l'appelant l'a oublié.
            if ($lockedUser !== null) {
                $this->waiver->settle($lockedUser, $waivedBalance);
            }

            // Relus à chaque essai : après un essai annulé, les modèles en mémoire se croient déjà
            // anonymisés et n'écriraient plus rien.
            $user?->refresh();
            $profile?->refresh();

            if ($profile instanceof Face) {
                $this->anonymizeFace($profile, $user);
            }

            if ($profile instanceof Producer) {
                $this->anonymizeProducer($profile);
            }

            if ($user !== null) {
                $this->anonymizeUser($user);
            }
            // Trois essais : un webhook de paiement verrouille la mission puis l'utilisateur, l'inverse d'ici.
        }, 3);

        return $this->finish($user, $profile);
    }

    /**
     * Reprend ce qu'une suppression a laissé : arrêt entre le commit et la suite, fichier qui n'a pas pu
     * être effacé, envoi ou écriture arrivés pendant la suppression. Un compte vivant n'est pas touché.
     *
     * @return list<string> Fichiers qui n'ont toujours pas pu être effacés
     */
    public function resume(Face|Producer $profile): array
    {
        return User::isDeletedProfile($profile::class, $profile->id) ? $this->finish($profile->user, $profile) : [];
    }

    /**
     * Après le commit. Chaque étape peut être rejouée sans effet de plus.
     *
     * @return list<string>
     */
    private function finish(?User $user, Face|Producer|null $profile): array
    {
        $failures = $profile === null ? [] : $this->deleteFiles($profile->refresh());

        if ($user !== null) {
            $this->deleteNotifications($user);
            $this->cleanup->run($user);
            $this->eraseRecipientOfParcels($user);
            $this->eraseHomeAddressOfPrestations($user);
            $this->eraseOnSiteAddressOfMissions($user);
            $this->replaceNameForOthers($user);
        }

        return $failures;
    }

    /** Nom, ville et pays recopiés sur les colis reçus par la Face : l'autre partie les voit toujours. */
    private function eraseRecipientOfParcels(User $user): void
    {
        if ($user->userable_type !== Face::class) {
            return;
        }

        Shipment::query()
            ->where('destinataire_nom', '!=', DeletedNameInNotifications::REPLACEMENT)
            ->where(fn (Builder $parcels) => $parcels
                ->whereHasMorph('owner', [Booking::class], fn (Builder $booking) => $booking->where('face_id', $user->id))
                ->orWhereHasMorph('owner', [Candidature::class], fn (Builder $place) => $place->where('face_id', $user->userable_id)))
            ->update([
                'destinataire_nom' => DeletedNameInNotifications::REPLACEMENT,
                'destinataire_ville' => null,
                'destinataire_pays' => null,
            ]);
    }

    /** Prestation à domicile : l'adresse est la ville et le quartier de la Face. Sur place, c'est celle du Producteur. */
    private function eraseHomeAddressOfPrestations(User $user): void
    {
        if ($user->userable_type !== Face::class) {
            return;
        }

        Booking::query()
            ->where('face_id', $user->id)
            ->where('prestation_location', PrestationLocation::AtFaceHome->value)
            ->whereNotNull('prestation_address')
            ->update(['prestation_address' => null]);
    }

    /** Missions prestation sur place (#335) : l'adresse exacte est celle du Producteur. La ville et le quartier restent. */
    private function eraseOnSiteAddressOfMissions(User $user): void
    {
        if ($user->userable_type !== Producer::class) {
            return;
        }

        Mission::query()
            ->where('producer_id', $user->userable_id)
            ->whereNotNull('prestation_address')
            ->update(['prestation_address' => null]);
    }

    /** Un échec est repris la nuit suivante : il n'empêche ni la suppression ni les autres étapes. */
    private function replaceNameForOthers(User $user): void
    {
        try {
            $this->names->replace($user);
        } catch (\Throwable $e) {
            // Sans le message de l'erreur : il pourrait citer le texte d'une notification, donc un nom.
            Log::critical('Suppression de compte : le nom reste dans des notifications, nouvel essai la nuit prochaine', [
                'user_id' => $user->id,
                'error' => $e::class,
            ]);
        }
    }

    private function anonymizeFace(Face $face, ?User $user): void
    {
        $this->names->replaceWhereOnlyTheMissionIsKnown($face);

        $face->forceFill([
            // Affiché « prénom nom » partout : Utilisateur supprimé.
            'prenom' => 'Utilisateur',
            'nom' => 'supprimé',
            'username' => 'deleted_'.($user !== null ? $user->id : "profil{$face->id}").'_'.Str::random(6),
            'bio' => null,
            'whatsapp_number' => null,
            'ville' => null,
            'sexe' => null,
            'date_naissance' => null,
            'nationalite' => null,
            'pays' => null,
            'taille' => null,
            'poids' => null,
            'taille_tshirt' => null,
            'taille_veste' => null,
            'taille_pantalon' => null,
            'pointure' => null,
            'langues' => null,
            'categories' => [],
            'niches' => [],
            'tarif_horaire' => null,
            'tarif_journalier' => null,
            'is_available' => false,
            // Exclusivité Élite : la place est rendue tout de suite, pour une autre Face.
            'is_exclusive' => false,
            'anonymized_at' => now(),
        ])->save();

        $face->experiences()->delete();

        // Free-text motivation written by the Face on each candidature.
        Candidature::query()->where('face_id', $face->id)->update(['message_motivation' => null]);
    }

    private function anonymizeProducer(Producer $producer): void
    {
        $producer->forceFill([
            'agency_name' => $producer->agency_name ? 'Compte supprimé' : null,
            'first_name' => $producer->first_name ? 'Utilisateur' : null,
            'last_name' => $producer->last_name ? 'supprimé' : null,
            'bio' => null,
            'whatsapp_number' => null,
            'anonymized_at' => now(),
        ])->save();

        // The model's `updating` hook regenerates the slug from the (now
        // anonymized) name: overwrite it afterwards with a neutral one.
        Producer::query()->whereKey($producer->id)->update(['slug' => 'deleted-'.$producer->id]);

        // Open missions of a deleted Producer must stop collecting candidatures.
        // The guard already refused every case where money is engaged.
        $open = $producer->missions()->where(fn ($q) => $q
            ->whereIn('status', [MissionStatus::Published->value, MissionStatus::Draft->value])
            ->orWhere(fn ($ugc) => $ugc->where('status', MissionStatus::PendingPayment->value)->where('type_mission', MissionType::Ugc->value)));
        foreach ($open->get() as $mission) {
            /** @var Mission $mission */
            if ($mission->status !== MissionStatus::Published) {
                $mission->update(['status' => MissionStatus::Closed]);

                continue;
            }

            try {
                $this->missions->closeMission($mission);
            } catch (ValidationException) {
                // Attendance / payment in flight: not a case of "no money engaged".
            }
        }
    }

    private function anonymizeUser(User $user): void
    {
        // Dispute messages are personal data of their author: the row, the decision and
        // the money stay, only the text goes. An open dispute does not block the person.
        UgcDisputeErasure::messagesWrittenBy($user);

        // Messages authored by the user. Rows are kept so the counterpart's
        // thread stays coherent; only the content is replaced.
        BookingMessage::query()
            ->where('sender_id', $user->id)
            ->update(self::DELETED_MESSAGE_ATTRIBUTES);
        Message::query()
            ->where('sender_id', $user->id)
            ->where('sender_type', User::class)
            ->update(self::DELETED_MESSAGE_ATTRIBUTES);

        // Withdrawal rows stay (accounting); the payout phone number is masked.
        // Both columns are NOT NULL, hence neutral values rather than null.
        WithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->update(['phone_number' => '[supprimé]', 'phone_country' => '--']);

        // The payout phone is also embedded in the wallet movement label
        // (« Retrait vers {mode} — {phone} »): neutralize it, keep amounts/dates/types.
        WalletTransaction::query()
            ->where('user_id', $user->id)
            ->where('description', 'like', 'Retrait%')
            ->update(['description' => 'Retrait — numéro supprimé']);

        // Le journal des envois reste ; le numéro part, aussi dans l'identifiant de Meta et dans ses textes d'erreur.
        WhatsappMessage::query()
            ->where('user_id', $user->id)
            ->update(['to' => WhatsappMessage::ERASED_NUMBER, 'wamid' => null, 'error_message' => null]);

        // Codes de signature jamais utilisés. Un code utilisé a signé un contrat : il reste avec lui.
        SignatureChallenge::query()->where('user_id', $user->id)->whereNull('consumed_at')->delete();

        // Liens de réinitialisation, rangés par adresse : à faire avant de la remplacer.
        DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
            ->where('email', $user->email)
            ->delete();

        $this->deleteNotifications($user);

        // Anonymize the user record
        $user->update([
            'email' => User::anonymizedEmailFor($user->id),
            'password' => Hash::make(Str::random(40)),
            'pending_email' => null,
            'consent_ip' => null,
            'is_active' => false,
        ]);

        // Unlink the Google identity and the WhatsApp opt-in. The rewritten email already makes the
        // email-matching branch miss this row, but google_id is matched FIRST:
        // without this, re-signing in with the same Google account would land
        // straight back on the deleted row. forceFill because google_id is
        // deliberately not mass assignable.
        $user->forceFill([
            'google_id' => null,
            'google_linked_at' => null,
            'remember_token' => null,
            'whatsapp_opt_in_at' => null,
            'whatsapp_opt_in_number' => null,
        ])->save();

        // Revoke all tokens
        $user->tokens()->delete();
        $this->closeWebSessions($user);

        // A deleted account must stop receiving web push on its devices.
        $user->pushSubscriptions()->delete();
    }

    /** Plus personne ne les lit, et elles nomment d'autres personnes. */
    private function deleteNotifications(User $user): void
    {
        Notification::query()->where('user_id', $user->id)->delete();
    }

    /**
     * `sessions.user_id` porte aussi les ids d'admin, sans dire lequel : un id partagé avec un admin
     * est laissé, pour ne pas fermer la session de celui-ci. Ces lignes ne connectent personne, l'API
     * n'accepte que les jetons (EnsureApiBearerToken).
     */
    private function closeWebSessions(User $user): void
    {
        if (Admin::query()->whereKey($user->id)->exists()) {
            return;
        }

        DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
    }

    /**
     * Les fichiers partent avant la ligne ou la colonne qui les désigne : un échec garde le repère, et
     * la reprise les retrouve. Les services effacent sans regarder si le disque a accepté.
     *
     * @return list<string>
     */
    private function deleteFiles(Face|Producer $profile): array
    {
        $failures = [];
        $delete = function (string $label, array $paths, \Closure $forget) use ($profile, &$failures): void {
            try {
                $this->deleteFromDisk($paths);
                $forget();
            } catch (\Throwable $e) {
                $failures[] = $label;
                Log::warning('Suppression de compte : un fichier n\'a pas pu être effacé', [
                    'fichier' => $label,
                    'type' => $profile::class,
                    'id' => $profile->id,
                    'error' => $e->getMessage(),
                ]);
            }
        };

        $images = app(ImageVariantGenerator::class);

        if ($profile instanceof Producer) {
            $delete('photo de profil producer', $images->candidateFiles($profile), fn () => app(ProducerProfilePhotoService::class)->deleteProfilePhoto($profile));
            $delete('logo d\'agence', AgencyLogoService::files($profile), fn () => app(AgencyLogoService::class)->deleteLogo($profile));

            return $failures;
        }

        $delete('photo de profil', $images->candidateFiles($profile), fn () => app(ProfilePhotoService::class)->deleteProfilePhoto($profile));
        $delete('vidéo de présentation', PresentationVideoService::files($profile), fn () => app(PresentationVideoService::class)->deletePresentationVideo($profile));

        foreach ($profile->videos as $video) {
            /** @var FaceVideo $video */
            $delete('vidéo de portfolio', $video->files(), fn () => app(FaceVideoService::class)->deleteVideo($video));
        }

        foreach ($profile->photos as $photo) {
            /** @var FacePhoto $photo */
            $delete('photo d\'album', $images->candidateFiles($photo), fn () => app(PhotoAlbumService::class)->deletePhoto($photo));
        }

        return $failures;
    }

    /**
     * Le disque « public » ne lève pas d'exception : un refus se lit dans le retour.
     *
     * @param  list<string>  $paths
     */
    private function deleteFromDisk(array $paths): void
    {
        $disk = Storage::disk('public');
        $refused = array_filter($paths, fn (string $path): bool => $disk->exists($path) && ! $disk->delete($path));

        if ($refused !== []) {
            throw new \RuntimeException('Le disque a refusé : '.implode(', ', $refused));
        }
    }
}
