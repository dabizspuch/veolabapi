<?php

namespace App\Console\Commands;

use App\Models\WebAviso;
use App\Models\WebUsuario;
use App\Support\ServerError;
use App\Support\VeolabWebAvisos;
use App\Support\VeolabWebFacturas;
use App\Support\VeolabWebInformes;
use App\Support\VeolabWebMensajes;
use App\Support\VeolabWebPresupuestos;
use App\Support\VeolabWebSolicitudes;
use App\Support\VeolabWebUser;
use Illuminate\Console\Command;

/**
 * Avisos de Veolab Web (ver VeolabWebAvisos). Programada cada 15 minutos: busca los informes
 * nuevos de cada cuenta de cliente, envía las notificaciones push y los emails «inmediato». Con
 * --resumen (cada mañana) envía en cambio los emails de quien eligió el resumen diario.
 */
class WebAvisos extends Command
{
    protected $signature = 'veolab:web-avisos {--resumen : Envía el resumen diario por email en vez de los avisos inmediatos}';

    protected $description = 'Busca informes nuevos, decisiones sobre solicitudes, presupuestos, facturas y mensajes del laboratorio de los clientes de Veolab Web y avisa por email y push';

    public function handle(): int
    {
        $resumen = (bool) $this->option('resumen');
        $avisos = $correos = $push = 0;

        // Solo cuentas de clientes que ya han entrado alguna vez: las demás aún no usan la web
        $cuentas = WebUsuario::with('laboratorio')->where('activo', true)->whereNotNull('ultimo_acceso')
            ->orderBy('laboratorio_id')->orderBy('id')->get();
        foreach ($cuentas as $cuenta) {
            try {
                $usuario = VeolabWebUser::comprobar($cuenta);   // conecta 'dynamic' a su laboratorio
                if (! $usuario || (int) $usuario->USUNTIP !== 1) {
                    continue;
                }
                // Informes, Solicitudes, Mensajes, Presupuestos o Facturas: sin ninguno no hay nada que avisar
                $ctx = VeolabWebInformes::contexto($usuario);
                if ($ctx === null && VeolabWebSolicitudes::contexto($usuario) === null && VeolabWebMensajes::contexto($usuario) === null
                    && VeolabWebPresupuestos::contexto($usuario) === null && VeolabWebFacturas::contexto($usuario) === null) {
                    continue;
                }
                $avisos += VeolabWebAvisos::revisar($cuenta, $ctx, $usuario);
                if (! $resumen) {
                    $push += VeolabWebAvisos::enviarPush($cuenta);
                }
                $correos += (int) VeolabWebAvisos::enviarEmail($cuenta, $resumen ? 'diario' : 'inmediato');
            } catch (\Throwable $e) {
                // Un laboratorio o una cuenta con problemas no detiene a los demás
                ServerError::log("web avisos {$cuenta->id}", $e);
            }
        }

        if ($resumen) {
            WebAviso::where('created_at', '<', now()->subDays(90))->delete();
        }
        $this->line("Avisos nuevos: {$avisos}; emails: {$correos}; push: {$push}");

        return self::SUCCESS;
    }
}
