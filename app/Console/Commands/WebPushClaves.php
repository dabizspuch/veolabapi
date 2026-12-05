<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/**
 * Crea las claves VAPID de las notificaciones push de Veolab Web y las escribe en el .env (sin
 * mostrar la privada). Si ya existen no las cambia: con otras claves, todas las suscripciones de
 * los dispositivos dejarían de valer.
 */
class WebPushClaves extends Command
{
    protected $signature = 'veolab:web-push-claves';

    protected $description = 'Crea en el .env las claves VAPID de las notificaciones push de Veolab Web';

    public function handle(): int
    {
        $env = base_path('.env');
        $contenido = is_file($env) ? (string) file_get_contents($env) : '';
        if (preg_match('/^VEOLAB_PUSH_PRIVADA=\S+/m', $contenido)) {
            $this->warn('Ya hay claves VAPID en el .env; no se cambian (las suscripciones dejarían de valer).');

            return self::SUCCESS;
        }

        $claves = VAPID::createVapidKeys();
        $lineas = "\nVEOLAB_PUSH_PUBLICA={$claves['publicKey']}\nVEOLAB_PUSH_PRIVADA={$claves['privateKey']}\n";
        file_put_contents($env, rtrim($contenido, "\n")."\n".$lineas);

        $this->info('Claves VAPID añadidas al .env. Si la configuración está cacheada, ejecuta «php artisan config:cache».');

        return self::SUCCESS;
    }
}
