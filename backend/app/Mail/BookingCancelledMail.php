<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\BookingCancellationReason;
use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BookingCancelledMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Booking $booking,
        public readonly string $cancelledBy,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Votre demande de booking a été annulée',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.booking-cancelled',
            with: [
                'booking' => $this->booking,
                'cancellerName' => $this->cancellerName(),
                'reasonLabel' => $this->reasonLabel(),
                'cancelledByFace' => $this->cancelledBy === 'face',
                'accountDeleted' => $this->booking->cancellation_reason === Booking::ACCOUNT_DELETED_REASON,
                'cancelledAt' => $this->cancelledAt(),
                'contestDeadline' => $this->contestDeadline(),
            ],
        );
    }

    /**
     * Annulation tardive du Producteur (fonds retenus 72 h) : échéance de contestation de la Face, en fuseau métier.
     */
    private function contestDeadline(): ?string
    {
        if ($this->cancelledBy !== 'producer'
            || $this->booking->settlement_due_at === null
            || $this->booking->dispute_resolved_at !== null) {
            return null;
        }

        return Booking::formatForBusiness($this->booking->settlement_due_at);
    }

    private function cancellerName(): string
    {
        if ($this->cancelledBy === 'face') {
            return (string) data_get($this->booking, 'face.userable.display_name', 'La Face');
        }

        return (string) data_get($this->booking, 'producer.userable.display_name', 'Le Producteur');
    }

    private function reasonLabel(): string
    {
        $reason = $this->booking->cancellation_reason;
        $customReason = trim((string) ($this->booking->custom_cancellation_reason ?? ''));

        if (! $reason) {
            return 'Non spécifiée';
        }

        if ($reason === 'price_disagreement') {
            return 'Désaccord sur le prix';
        }

        $enum = BookingCancellationReason::tryFrom($reason);

        $label = $enum?->label() ?? $reason;

        if ($reason === BookingCancellationReason::Other->value && $customReason !== '') {
            return "{$label} : {$customReason}";
        }

        return $label;
    }

    private function cancelledAt(): string
    {
        return $this->booking->updated_at?->format('d/m/Y H:i') ?? 'Inconnue';
    }
}
