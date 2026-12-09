<?php

namespace App\Mail;

use App\Models\Contractor;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Reminds a contractor to renew their CLAB membership (renewal itself happens outside SKIM). */
class MembershipRenewalReminder extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Contractor $contractor) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::subjectFor($this->contractor));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.membership-renewal', with: [
            'contractor' => $this->contractor,
            'terms' => Contractor::MEMBERSHIP_TERMS,
        ]);
    }

    public static function subjectFor(Contractor $contractor): string
    {
        $expiry = $contractor->membership_expires_at;

        return $expiry && $expiry->isPast()
            ? 'Your CLAB membership has expired: please renew'
            : 'Your CLAB membership expires on '.$expiry?->format('d M Y').': please renew';
    }
}
