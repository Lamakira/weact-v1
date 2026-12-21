<?php

use App\Console\Commands\AutoCompleteBookingsCommand;
use App\Console\Commands\AutoReleaseMissionFundsCommand;
use App\Console\Commands\AutoValidateMissionAttendanceCommand;
use App\Console\Commands\CheckFaceListingRanksFreshnessCommand;
use App\Console\Commands\CompleteFinishedUgcMissionsCommand;
use App\Console\Commands\EnforceUgcSuspensionsCommand;
use App\Console\Commands\ExpireFaceSubscriptionsCommand;
use App\Console\Commands\ExpireHeldUgcRequestsCommand;
use App\Console\Commands\ExpireUnacceptedBookingsCommand;
use App\Console\Commands\ExpireUnacceptedUgcDealsCommand;
use App\Console\Commands\ExpireUnansweredCandidaturesCommand;
use App\Console\Commands\ExpireUnconfirmedFacesCommand;
use App\Console\Commands\ExpireUnpaidBookingsCommand;
use App\Console\Commands\ExpireUnpaidMissionSelectionsCommand;
use App\Console\Commands\ExpireUnpaidUgcBookingsCommand;
use App\Console\Commands\ExpireUnreconfirmedUgcCandidaturesCommand;
use App\Console\Commands\FailStalePendingFaceSubscriptionsCommand;
use App\Console\Commands\FinishAccountDeletionsCommand;
use App\Console\Commands\ProcessDateChangesCommand;
use App\Console\Commands\ProcessUgcDeadlinesCommand;
use App\Console\Commands\PrunePublicResponseCacheCommand;
use App\Console\Commands\PurgeExpiredCacheCommand;
use App\Console\Commands\PurgeExpiredMediaCommand;
use App\Console\Commands\RebuildFaceListingRanksCommand;
use App\Console\Commands\ReconcileWalletCommand;
use App\Console\Commands\RefundFreedPlacesCommand;
use App\Console\Commands\ReleaseLostFaceExclusivitiesCommand;
use App\Console\Commands\RemindBookingPaymentCommand;
use App\Console\Commands\RemindCandidatureResponseCommand;
use App\Console\Commands\RemindFaceBookingResponseCommand;
use App\Console\Commands\RemindFaceSubscriptionRenewalsCommand;
use App\Console\Commands\RemindMailOutageCommand;
use App\Console\Commands\RemindPendingBookingConfirmationCommand;
use App\Console\Commands\RemindShootingDayCommand;
use App\Console\Commands\RemindUnconfirmedFacesCommand;
use App\Console\Commands\RemindUnpaidMissionSelectionsCommand;
use App\Console\Commands\RemindUnreadMessagesCommand;
use App\Console\Commands\RotateFaceListingRanksCommand;
use App\Console\Commands\SendCandidatureDigestCommand;
use App\Console\Commands\SettleBookingDisputesCommand;
use App\Console\Commands\SettleDisputedMissionAttendanceCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Register scheduled commands
// Messagerie : e-mail quand un message reste non lu plus d'1 h, ou 15 min si le tournage est proche (au plus 1 e-mail / fil / destinataire / 24 h).
app(Schedule::class)->command(RemindUnreadMessagesCommand::class)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
app(Schedule::class)->command(AutoCompleteBookingsCommand::class)->hourly();
app(Schedule::class)->command(SettleBookingDisputesCommand::class)->hourly()->withoutOverlapping();
app(Schedule::class)->command(RemindPendingBookingConfirmationCommand::class)->hourly()->withoutOverlapping();
app(Schedule::class)->command(ExpireUnacceptedBookingsCommand::class)->hourly();
// Lot B10 : relance de la Face quand il lui reste 24 h pour répondre à une demande cash.
app(Schedule::class)->command(RemindFaceBookingResponseCommand::class)->hourly()->withoutOverlapping();
// Lot B10 : demandes UGC dont la commission n'est pas réglée 48 h après leur création.
app(Schedule::class)->command(ExpireUnpaidUgcBookingsCommand::class)->hourly()->withoutOverlapping();
// Demandes UGC retenues par la vérification de prix : période finie, date limite passée, refus resté 14 jours.
app(Schedule::class)->command(ExpireHeldUgcRequestsCommand::class)->hourly()->withoutOverlapping();
app(Schedule::class)->command(ExpireUnpaidBookingsCommand::class)->hourly();
app(Schedule::class)->command(ExpireUnacceptedUgcDealsCommand::class)->hourly();
// Lot B1 — expire les sélections de mission impayées après 24 h (relance entre 12 h et 20 h).
app(Schedule::class)->command(RemindUnpaidMissionSelectionsCommand::class)->hourly()->withoutOverlapping();
app(Schedule::class)->command(ExpireUnpaidMissionSelectionsCommand::class)->hourly()->withoutOverlapping();
// Lot B3 — relance puis expire (place libérée + Producteur remboursé) les Faces sélectionnées qui
// n'ont pas confirmé sous 48 h (ou avant le jour de tournage).
app(Schedule::class)->command(RemindUnconfirmedFacesCommand::class)->hourly()->withoutOverlapping();
app(Schedule::class)->command(ExpireUnconfirmedFacesCommand::class)->hourly()->withoutOverlapping();
// ugc-9-1 (D-9.1.g) — dénoue les candidatures UGC acceptées jamais reconfirmées après
// 48h (refund escrow hybride au Producteur, libère le slot, réouvre la mission).
app(Schedule::class)->command(ExpireUnreconfirmedUgcCandidaturesCommand::class)->hourly();
// Lot B8 : fin des missions UGC (et rattrapage des candidatures produit seul livrées).
app(Schedule::class)->command(CompleteFinishedUgcMissionsCommand::class)->hourly()->withoutOverlapping();
// Lot B6 (D3) : réponse du Producer aux candidatures sous 72 h après leur clôture.
app(Schedule::class)->command(RemindCandidatureResponseCommand::class)->hourly()->withoutOverlapping();
app(Schedule::class)->command(ExpireUnansweredCandidaturesCommand::class)->hourly()->withoutOverlapping();
// Lot D5 : e-mail groupé au Producer pour les nouvelles candidatures, au plus un par mission et par heure.
app(Schedule::class)->command(SendCandidatureDigestCommand::class)->hourly()->withoutOverlapping();
// Lot B4 (D1) : place libérée sans remplaçante au début du jour de tournage -> remboursée.
app(Schedule::class)->command(RefundFreedPlacesCommand::class)->hourly()->withoutOverlapping();
// 4.5 — relance d'escalade des deadlines d'upload Face (~15 min, NFR3/AR3).
// Idempotente par shipments.last_notified_threshold ; withoutOverlapping en
// défense supplémentaire (D-4.5.d).
app(Schedule::class)->command(ProcessUgcDeadlinesCommand::class)->everyFifteenMinutes()->withoutOverlapping();
// Suspension UGC : levée automatique à J+suspension_days et retrait des candidatures en attente.
app(Schedule::class)->command(EnforceUgcSuspensionsCommand::class)->hourly()->withoutOverlapping()->onOneServer();
app(Schedule::class)->command(RemindBookingPaymentCommand::class)->hourly()->withoutOverlapping();
// Changements de date en attente (missions payées, bookings) : relance à mi-parcours puis expiration.
// Idempotente (reminder_sent_at, statut sous verrou).
app(Schedule::class)->command(ProcessDateChangesCommand::class)->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
app(Schedule::class)->command(ReconcileWalletCommand::class)->daily();
app(Schedule::class)->command(AutoReleaseMissionFundsCommand::class)->daily();
app(Schedule::class)->command(AutoValidateMissionAttendanceCommand::class)->hourly();
app(Schedule::class)->command(SettleDisputedMissionAttendanceCommand::class)->hourly();
app(Schedule::class)->command(RemindShootingDayCommand::class)->dailyAt('08:00')->withoutOverlapping();
// Rattrapage du soir : un booking payé après 08:00 pour un tournage demain est rappelé (claims ⇒ aucun doublon).
app(Schedule::class)->command(RemindShootingDayCommand::class)->dailyAt('18:00')->withoutOverlapping();
app(Schedule::class)->command(ExpireFaceSubscriptionsCommand::class)->hourly();
app(Schedule::class)->command(FailStalePendingFaceSubscriptionsCommand::class)->hourly();
app(Schedule::class)->command(RemindFaceSubscriptionRenewalsCommand::class)->hourly();
// Exclusivité Élite perdue (expiration, annulation, passage en Pro, correction) : drapeau retiré + alerte admin « place libre ».
// Après les tâches d'expiration ci-dessus. Idempotente (écriture conditionnelle ⇒ aucun e-mail en double).
app(Schedule::class)->command(ReleaseLostFaceExclusivitiesCommand::class)->hourly()->withoutOverlapping()->onOneServer();
// Panne d'envoi d'e-mails confirmée : rappel web push aux admins toutes les 24 h tant qu'elle dure.
app(Schedule::class)->command(RemindMailOutageCommand::class)->hourly()->withoutOverlapping();
// Suppressions de compte restées en chemin (arrêt du serveur, fichier refusé par le disque, envoi simultané).
app(Schedule::class)->command(FinishAccountDeletionsCommand::class)
    ->dailyAt('04:30')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();
app(Schedule::class)->command(PurgeExpiredMediaCommand::class)
    ->dailyAt('03:00')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

// Le cache `database` ne purge jamais ses lignes expirées : nettoyage quotidien (no-op hors store database).
app(Schedule::class)->command(PurgeExpiredCacheCommand::class)
    ->dailyAt('04:00')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

// Le cache de réponses publiques (store file) ne supprime jamais ses fichiers expirés : la clé inclut la query string.
app(Schedule::class)->command(PrunePublicResponseCacheCommand::class)
    ->everyTenMinutes()
    ->withoutOverlapping();

// Rotation du listing public : reconstruit chaque nuit le classement matérialisé
// (quotas de palier via WRR lissé + équité LRU page 1) en une génération
// atomique. Passe APRÈS les crons horaires d'expiration d'abonnements pour
// classer chaque Face sur son palier à jour.
app(Schedule::class)->command(RebuildFaceListingRanksCommand::class)
    ->dailyAt('03:15')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

// Carrousel du listing public : toutes les 5 minutes, décale chaque file de
// palier de la génération nocturne du nombre de places que ce palier possède
// en page 1, ré-entrelace et écrit une génération de tick. Ne relit ni les
// Faces ni les abonnements — l'équité reste entièrement dans le rebuild
// nocturne. Même discipline que lui : withoutOverlapping() + onOneServer().
// Désactivable sans redéploiement via face_listing_rotation.tick_minutes = 0.
app(Schedule::class)->command(RotateFaceListingRanksCommand::class)
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Watchdog du classement : le mode dégradé (génération précédente servie) est
// invisible pour les visiteurs, donc un rebuild qui ne tourne plus doit être
// détecté de l'extérieur — Log::critical répété chaque heure tant que le
// classement date de plus de 48 h (= 2 nuits ratées).
app(Schedule::class)->command(CheckFaceListingRanksFreshnessCommand::class)->hourly();

// Sanctum token hygiene: drop tokens expired (created_at + sanctum.expiration) for
// more than 24h, so abandoned/non-expiring sessions don't accumulate forever.
app(Schedule::class)->command('sanctum:prune-expired', ['--hours' => 24])
    ->dailyAt('03:30')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();

// Database cache hygiene: with the `database` store an expired row is only deleted
// when that very key is read, so single-use entries that are never read again
// (abandoned `oauth:state:*`, `:spent` markers) accumulate. No-op on any other store.
app(Schedule::class)->call(function (): void {
    if (config('cache.default') !== 'database') {
        return;
    }

    DB::connection(config('cache.stores.database.connection'))
        ->table((string) config('cache.stores.database.table'))
        ->where('expiration', '<=', now()->getTimestamp())
        ->delete();
})
    ->name('cache:prune-expired-database-rows')
    ->dailyAt('03:45')
    ->timezone('UTC')
    ->withoutOverlapping()
    ->onOneServer();
