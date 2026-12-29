<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Correo al comprador de la tienda online con el resumen de su pedido, cómo pagarlo y el enlace
 * para volver a él. Lo prepara VeolabTiendaCorreo. Nada de lo que escribe el comprador (nombre,
 * observaciones) va en el correo: cualquiera puede poner el email de otra persona.
 */
class TiendaPedidoMail extends Mailable
{
    use Queueable;

    /** @param array<string, mixed> $datos Los de la vista, más laboratorio, email_laboratorio, pedido y pagado */
    public function __construct(public readonly array $datos, string $idioma)
    {
        $this->locale($idioma);
    }

    public function envelope(): Envelope
    {
        $laboratorio = $this->datos['laboratorio'];
        $email = $this->datos['email_laboratorio'];

        return new Envelope(
            // Sale de la dirección de Veolab Web, con el nombre del laboratorio; al responder, le llega a él
            from: new Address((string) config('mail.from.address'), $laboratorio),
            replyTo: $email === null ? [] : [new Address($email, $laboratorio)],
            subject: __('tienda.'.($this->datos['pagado'] ? 'asunto_pagado' : 'asunto_recibido'),
                ['pedido' => $this->datos['pedido'], 'laboratorio' => $laboratorio]),
        );
    }

    public function content(): Content
    {
        return new Content(text: 'emails.tienda-pedido', with: $this->datos);
    }
}
