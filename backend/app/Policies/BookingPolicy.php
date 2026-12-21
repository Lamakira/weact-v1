<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\BookingStatus;
use App\Enums\DateChangeStatus;
use App\Models\Booking;
use App\Models\BookingRating;
use App\Models\DateChangeRequest;
use App\Models\Producer;
use App\Models\User;
use App\Services\DateChange\BookingDateChangeService;

class BookingPolicy
{
    /**
     * Determine if the user can list their own bookings.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine if the user can create a booking.
     */
    public function create(User $user): bool
    {
        return $user->userable_type === Producer::class;
    }

    /**
     * Determine if the user can view the booking.
     * Both the Producer (creator) and the Face (target) can view.
     */
    public function view(User $user, Booking $booking): bool
    {
        return $user->id === $booking->producer_id
            || ($user->id === $booking->face_id && ! $booking->isHeldForPriceReview());
    }

    /**
     * Determine if the user can accept the booking.
     * Only the Face can accept. Cash: from pending. UGC: only once the
     * commission is settled (2.4, bloqueur #12 — FR6 étape 2).
     */
    public function accept(User $user, Booking $booking): bool
    {
        if ($user->id !== $booking->face_id) {
            return false;
        }

        if ($booking->type_contenu === 'UGC') {
            // Defense-in-depth (2.5, AC8a) : un deal dont la commission a été
            // remboursée (refund ops sans demande locale, statut resté
            // commission_paid) n'est plus acceptable.
            return $booking->status === BookingStatus::CommissionPaid
                && $booking->commission_refunded_at === null;
        }

        // Lot B10 : passé l'échéance de réponse, la demande n'est plus acceptable même si le
        // cron d'expiration n'est pas encore passé.
        return $booking->status === BookingStatus::Pending && ! $booking->faceResponseWindowElapsed();
    }

    /**
     * Determine if the user can refuse the booking.
     * Only the Face can refuse. Cash: from pending. UGC: before payment
     * (évite un paiement pour rien) et après (refund = story 2.5).
     */
    public function refuse(User $user, Booking $booking): bool
    {
        if ($user->id !== $booking->face_id) {
            return false;
        }

        if ($booking->type_contenu === 'UGC') {
            // Demande retenue par la vérification de prix (#316) : la Face ne l'a pas reçue.
            return in_array($booking->status, [BookingStatus::Pending, BookingStatus::CommissionPaid], true)
                && ! $booking->isHeldForPriceReview();
        }

        return $booking->status === BookingStatus::Pending;
    }

    /**
     * Determine if the user can cancel the booking.
     * Only the Producer can cancel, and only when status is pending, accepted, or paid.
     */
    public function cancel(User $user, Booking $booking): bool
    {
        // D-5.0.b : pas d'annulation volontaire d'un booking UGC post-paiement
        // (escrow net Face séquestré dès CommissionPaid — RH.2). Sortie = clôture
        // (RH.3) ou suspension (5.1). Le UGC Pending (pré-paiement, sans escrow)
        // reste annulable par le Producteur.
        if ($booking->type_contenu === 'UGC'
            && in_array($booking->status, [BookingStatus::CommissionPaid, BookingStatus::Accepted], true)) {
            return false;
        }

        $cancellableStatuses = [
            BookingStatus::Pending,
            BookingStatus::Accepted,
            BookingStatus::Paid,
        ];

        return $user->id === $booking->producer_id
            && in_array($booking->status, $cancellableStatuses, true);
    }

    /**
     * Determine if the Face can cancel the booking.
     * Face can cancel only accepted or paid bookings, until 24 h before the shoot day.
     */
    public function cancelByFace(User $user, Booking $booking): bool
    {
        // D-5.0.b : la Face n'a aucune annulation volontaire d'un deal UGC accepté
        // (pré-acceptation = `refuse`, AC7). Le seul statut UGC atteignable ici est
        // Accepted ; on bloque tout UGC pour clarté d'intention.
        if ($booking->type_contenu === 'UGC') {
            return false;
        }

        $cancellableStatuses = [
            BookingStatus::Accepted,
            BookingStatus::Paid,
        ];

        return $user->id === $booking->face_id
            && in_array($booking->status, $cancellableStatuses, true)
            && $booking->faceCancellationWindowOpen();
    }

    /**
     * Determine if the user can pay for the booking.
     * Only the Producer can pay, and only when status is accepted.
     */
    public function pay(User $user, Booking $booking): bool
    {
        return $user->id === $booking->producer_id
            && $booking->status === BookingStatus::Accepted
            && $booking->type_contenu !== 'UGC'
            // Lot B11 : jusqu'à exactement accepted_at + 24 h, sans attendre le cron d'expiration.
            && $booking->isPaymentWindowOpen();
    }

    /**
     * Determine if the user can pay the WeAct commission of a UGC booking.
     * Only the owning Producer, on a pending UGC booking (dedicated UGC path).
     */
    public function payCommission(User $user, Booking $booking): bool
    {
        return $user->id === $booking->producer_id
            && $booking->type_contenu === 'UGC'
            && $booking->status === BookingStatus::Pending;
    }

    /**
     * Determine if the user can report a Face no-show.
     * Only the Producer can report, when status is paid or confirmed by the Face
     * (a Face confirming on the shoot day must not shield an absence). Never UGC.
     */
    public function reportNoShow(User $user, Booking $booking): bool
    {
        return $user->id === $booking->producer_id
            && in_array($booking->status, [BookingStatus::Paid, BookingStatus::ConfirmedByFace], true)
            && $booking->type_contenu !== 'UGC';
    }

    /**
     * Determine if the Face can contest a no-show report / late Producer cancellation.
     * Only while a settlement is pending (legacy rows have no settlement_due_at) and not yet contested.
     */
    public function contest(User $user, Booking $booking): bool
    {
        return $user->id === $booking->face_id
            && in_array($booking->status, [BookingStatus::NoShow, BookingStatus::CancelledByProducer], true)
            && $booking->settlement_due_at !== null
            && $booking->disputed_at === null
            && $booking->dispute_resolved_at === null;
    }

    /**
     * Determine if the user can confirm the booking completion.
     * Either the Face or the Producer can confirm when in a confirmable status.
     */
    public function confirm(User $user, Booking $booking): bool
    {
        $isParty = $user->id === $booking->face_id || $user->id === $booking->producer_id;

        $confirmableStatuses = [
            BookingStatus::Paid,
            BookingStatus::ConfirmedByFace,
            BookingStatus::ConfirmedByProducer,
        ];

        return $isParty && in_array($booking->status, $confirmableStatuses, true);
    }

    /**
     * Determine if the user can rate the booking counterparty.
     * User must be booking party, booking must be completed, and user has not rated yet.
     */
    public function rate(User $user, Booking $booking): bool
    {
        $isParty = $user->id === $booking->face_id || $user->id === $booking->producer_id;

        if (! $isParty) {
            return false;
        }

        if ($booking->status !== BookingStatus::Completed) {
            return false;
        }

        return ! BookingRating::query()
            ->where('booking_id', $booking->id)
            ->where('rater_id', $user->id)
            ->exists();
    }

    /**
     * Determine if the user can view booking chat messages.
     * Both parties can read messages when booking is paid or beyond.
     * Completed bookings still allow reading history.
     */
    public function viewMessages(User $user, Booking $booking): bool
    {
        $isParty = $user->id === $booking->face_id || $user->id === $booking->producer_id;

        return $isParty && in_array(
            $booking->status,
            self::chatReadableStatuses($booking->type_contenu === 'UGC'),
            true,
        );
    }

    /**
     * Statuts pour lesquels le chat d'un booking est lisible (source unique, partagée avec
     * Booking::scopeChatReadableBy pour la liste « Messages » et les compteurs de non-lus).
     *
     * UGC (3.1) : le chat ouvre à l'acceptation — coordination de l'adresse de livraison
     * avant/pendant l'expédition (ferme le defer 2.4). Lecture d'historique conservée après
     * clôture (parité cash).
     *
     * @return list<BookingStatus>
     */
    public static function chatReadableStatuses(bool $ugc): array
    {
        if ($ugc) {
            return [BookingStatus::Accepted, BookingStatus::Completed];
        }

        return [
            BookingStatus::Paid,
            BookingStatus::ConfirmedByFace,
            BookingStatus::ConfirmedByProducer,
            BookingStatus::Completed,
        ];
    }

    /**
     * Determine if the user can send a booking chat message.
     * Both parties can send messages only while the booking is active (not completed/cancelled).
     */
    public function sendMessage(User $user, Booking $booking): bool
    {
        $isParty = $user->id === $booking->face_id || $user->id === $booking->producer_id;

        // UGC (3.1) : envoi possible pendant tout le tunnel (le booking reste
        // Accepted jusqu'à la clôture épic 4 — D-3.1.c).
        if ($booking->type_contenu === 'UGC') {
            return $isParty && $booking->status === BookingStatus::Accepted;
        }

        $chatActiveStatuses = [
            BookingStatus::Paid,
            BookingStatus::ConfirmedByFace,
            BookingStatus::ConfirmedByProducer,
        ];

        return $isParty && in_array($booking->status, $chatActiveStatuses, true);
    }

    /**
     * Proposer un nouveau jour de tournage : l'une des deux parties, booking cash accepté ou payé
     * et daté (UGC et demandes en attente hors périmètre). Préavis et quota : 422 du service.
     */
    public function proposeDateChange(User $user, Booking $booking): bool
    {
        return $this->isParty($user, $booking) && BookingDateChangeService::isEligible($booking);
    }

    /**
     * Répondre à une proposition de date : l'autre partie que l'auteur, tant qu'une proposition est en attente.
     */
    public function respondDateChange(User $user, Booking $booking): bool
    {
        $pending = $this->pendingDateChange($booking);

        return $pending !== null
            && $this->isParty($user, $booking)
            && $pending->requested_by_user_id !== $user->id;
    }

    /**
     * Retirer sa proposition de date : l'auteur seul, tant qu'elle est en attente.
     */
    public function withdrawDateChange(User $user, Booking $booking): bool
    {
        $pending = $this->pendingDateChange($booking);

        return $pending !== null
            && $this->isParty($user, $booking)
            && $pending->requested_by_user_id === $user->id;
    }

    private function isParty(User $user, Booking $booking): bool
    {
        return $user->id === $booking->producer_id || $user->id === $booking->face_id;
    }

    private function pendingDateChange(Booking $booking): ?DateChangeRequest
    {
        return $booking->dateChangeRequests()
            ->where('status', DateChangeStatus::Pending->value)
            ->latest('id')
            ->first();
    }
}
