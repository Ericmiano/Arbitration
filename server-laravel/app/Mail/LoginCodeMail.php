<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The one-time code a staff member enters after their password (see AuthController::login). */
class LoginCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'AAK Arbitration Register - your sign-in code');
    }

    public function content(): Content
    {
        return new Content(text: 'emails.login-code', with: ['code' => $this->code]);
    }
}
