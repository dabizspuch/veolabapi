<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Correo con el enlace de acceso a Veolab Web (un solo uso, caducidad corta). */
class WebEnlaceMail extends Mailable
{
    use Queueable;

    public function __construct(private readonly string $token)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Tu enlace para entrar en Veolab Web');
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.web-enlace',
            with: [
                'url'     => rtrim((string) config('veolab.web.url'), '/').'/acceso/enlace?token='.urlencode($this->token),
                'minutos' => (int) config('veolab.web.enlace_minutos'),
            ],
        );
    }
}
