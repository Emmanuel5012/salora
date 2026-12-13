<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The one-time code for an invitation or a password reset. It carries no patient information. */
class PasswordSetupMail extends Mailable
{
    public function __construct(public readonly string $name, public readonly string $code, public readonly string $purpose, public readonly int $validMinutes, public readonly ?string $organization = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->purpose === 'invite' ? 'Your Salora invitation' : 'Your Salora password reset code');
    }

    public function content(): Content
    {
        return new Content(text: 'emails.password-setup');
    }
}
