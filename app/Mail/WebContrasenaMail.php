<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso de que se ha cambiado la contraseña de Veolab Web, por si no ha sido la propia persona. */
class WebContrasenaMail extends Mailable
{
    use Queueable;

    public function __construct(private readonly bool $primera)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->primera
            ? 'Has puesto una contraseña en Veolab Web'
            : 'Se ha cambiado tu contraseña de Veolab Web');
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.web-contrasena',
            with: [
                'primera' => $this->primera,
                'momento' => now()->timezone(config('app.timezone'))->format('d/m/Y H:i'),
                'url'     => rtrim((string) config('veolab.web.url'), '/').'/acceso',
            ],
        );
    }
}
