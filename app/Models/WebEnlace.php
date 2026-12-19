<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Enlace de acceso a Veolab Web enviado por email: un solo uso y caducidad
 * corta. Solo se guarda el SHA-256 del token; el token va únicamente en el
 * enlace del correo.
 */
class WebEnlace extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'web_enlaces';

    protected $fillable = ['web_usuario_id', 'token_hash', 'recordar', 'caduca'];

    protected function casts(): array
    {
        return [
            'recordar' => 'boolean',
            'caduca'   => 'datetime',
            'usado'    => 'datetime',
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(WebUsuario::class, 'web_usuario_id');
    }

    /**
     * Crea un enlace y devuelve el token en claro (no se guarda). Solo vale el
     * último: los que la cuenta tuviera sin usar dejan de valer.
     */
    public static function crear(WebUsuario $usuario, bool $recordar, int $minutos): string
    {
        static::anularPendientes($usuario);
        $token = Str::random(64);
        static::create([
            'web_usuario_id' => $usuario->id,
            'token_hash'     => hash('sha256', $token),
            'recordar'       => $recordar,
            'caduca'         => now()->addMinutes($minutos),
        ]);

        return $token;
    }

    /** Borra los enlaces sin usar de la cuenta (otro enlace nuevo, cambio de contraseña o de email). */
    public static function anularPendientes(WebUsuario $usuario): void
    {
        static::where('web_usuario_id', $usuario->id)->whereNull('usado')->delete();
    }

    /**
     * Gasta el enlace si es válido: existe, no ha caducado y no se ha usado.
     * La marca de uso es atómica, así que dos peticiones con el mismo enlace
     * no pueden entrar las dos.
     */
    public static function gastar(string $token): ?self
    {
        $enlace = static::where('token_hash', hash('sha256', $token))->first();
        if (! $enlace || $enlace->usado !== null || $enlace->caduca->isPast()) {
            return null;
        }
        $marcado = static::whereKey($enlace->id)->whereNull('usado')->update(['usado' => now()]);

        return $marcado === 1 ? $enlace : null;
    }
}
