<?php

namespace App\Actions\Access;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SignInLinkMail extends Mailable
{
    public function __construct(
        public string $url,
        public ?string $projectName = null,
        public ?string $inviterName = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->projectName === null
                ? 'Your sign-in link for Project Me'
                : 'You are invited to '.$this->projectName,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.sign-in-link',
            text: 'mail.sign-in-link-text',
        );
    }
}
