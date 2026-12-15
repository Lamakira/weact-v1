<?php

declare(strict_types=1);

namespace App\Mail;

use App\ValueObjects\UgcDisputeNotice;
use Illuminate\Mail\Mailables\Content;

/**
 * Litige UGC ouvert, retiré ou tranché, pour l'une des deux parties du deal. Ne reçoit que des
 * textes : le message du litige ne peut pas s'y retrouver, ni dans la file d'envoi.
 */
final class UgcDisputeMail extends BaseMail
{
    public function __construct(public readonly UgcDisputeNotice $notice) {}

    protected function subjectLine(): string
    {
        return $this->notice->subject;
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ugc-dispute',
            with: [
                'heading' => $this->notice->subject,
                'recipientName' => $this->notice->recipientName,
                'text' => $this->notice->text,
                'reasonTitle' => $this->notice->reasonTitle,
                'reason' => $this->notice->reason,
                'disputeUrl' => rtrim((string) config('app.frontend_url'), '/').$this->notice->url,
            ],
        );
    }
}
