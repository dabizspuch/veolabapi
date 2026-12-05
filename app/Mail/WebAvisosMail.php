<?php

namespace App\Mail;

use App\Support\VeolabWebAvisos;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Aviso de informes nuevos en Veolab Web: solo los códigos y el enlace a cada uno (nunca el
 * PDF ni resultados; para verlos hay que entrar con la cuenta).
 */
class WebAvisosMail extends Mailable
{
    use Queueable;

    /** @param array<int, array{informe: string, analisis: string, descripcion: ?string, url: string}> $lista */
    public function __construct(public readonly array $lista)
    {
    }

    public function envelope(): Envelope
    {
        $total = count($this->lista);

        return new Envelope(subject: $total === 1
            ? 'Nuevo informe en Veolab Web: '.$this->lista[0]['informe']
            : "{$total} informes nuevos en Veolab Web");
    }

    public function content(): Content
    {
        $web = rtrim((string) config('veolab.web.url'), '/');

        return new Content(
            text: 'emails.web-avisos',
            with: [
                'total'    => count($this->lista),
                // Texto plano: los valores van tal cual, sin escapar como HTML
                'informes' => array_map(fn ($i) => [
                    'linea' => implode(' · ', array_filter(['Informe '.$i['informe'], 'Análisis '.$i['analisis'], $i['descripcion']])),
                    'url'   => $i['url'],
                ], array_slice($this->lista, 0, VeolabWebAvisos::EN_CORREO)),
                'resto'    => max(0, count($this->lista) - VeolabWebAvisos::EN_CORREO),
                'nuevos'   => $web.'/informes?nuevos=1',
                'cuenta'   => $web.'/cuenta',
            ],
        );
    }
}
