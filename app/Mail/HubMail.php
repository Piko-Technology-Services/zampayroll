<?php

namespace App\Mail;

use App\Services\Hub\HubMessage;
use App\Services\Hub\Recipient;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** Partner hub emails: new training, new events, registration, reminders, cancellations. */
class HubMail extends Mailable
{
    use Queueable;

    public function __construct(public HubMessage $hubMessage, public Recipient $recipient)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->hubMessage->subject);
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->recipient->unsubscribeUrl
            ? ['List-Unsubscribe' => '<' . $this->recipient->unsubscribeUrl . '>']
            : []);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.hub', with: ['msg' => $this->hubMessage, 'to' => $this->recipient]);
    }

    public function attachments(): array
    {
        return array_map(fn ($a) => Attachment::fromData(fn () => $a['data'], $a['name'])->withMime($a['mime']), $this->hubMessage->attachments);
    }
}
