<?php

namespace App\Mail;

use App\Models\PermitRenewalEmail;
use App\Models\RenewalDocument;
use App\Support\NotifyContractorEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells a PLKS renewal's contractor that its passports are ready, as staff wrote it (Renewals\NotifyEmail), with the
 * files. It comes from SKIM's address (MAIL_FROM_ADDRESS); a reply goes to whoever sent it.
 */
class PassportsReady extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public PermitRenewalEmail $email) {}

    public function envelope(): Envelope
    {
        $sender = $this->email->sender;

        return new Envelope(subject: $this->email->subject, replyTo: $sender ? [new Address($sender->email, $sender->name)] : []);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.passports-ready', text: 'mail.passports-ready-text', with: ['blocks' => $this->blocks()]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        $documents = RenewalDocument::whereIn('id', array_filter(array_column($this->email->attachments, 'document_id')))->get()->keyBy('id');

        return array_map(fn (array $file) => ($file['document_id']
            ? Attachment::fromStorage($documents[$file['document_id']]->path)
            : Attachment::fromPath(resource_path(NotifyContractorEmail::PAYMENT_FORM)))->as($file['name']), $this->email->attachments);
    }

    /**
     * The message, its lines grouped: those with a tab (a list's name and passport no.) as a table's rows, the rest as
     * they are.
     *
     * @return list<array{table: bool, lines: list<string>}>
     */
    private function blocks(): array
    {
        $blocks = [];
        foreach (explode("\n", $this->email->message) as $line) {
            $table = str_contains($line, "\t");
            if ($blocks === [] || end($blocks)['table'] !== $table) {
                $blocks[] = ['table' => $table, 'lines' => []];
            }
            $blocks[array_key_last($blocks)]['lines'][] = $line;
        }

        return $blocks;
    }
}
