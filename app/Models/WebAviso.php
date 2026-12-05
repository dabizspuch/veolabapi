<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aviso de Veolab Web para una cuenta: hoy, un informe nuevo (tipo «informe», clave = id del
 * informe en la web). Alimenta la campana y lo que se envía por email y push.
 */
class WebAviso extends Model
{
    protected $table = 'web_avisos';

    protected $fillable = ['web_usuario_id', 'tipo', 'clave', 'operacion', 'datos', 'leido', 'email_enviado', 'push_enviado'];

    protected function casts(): array
    {
        return [
            'datos'         => 'array',
            'leido'         => 'datetime',
            'email_enviado' => 'datetime',
            'push_enviado'  => 'datetime',
        ];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(WebUsuario::class, 'web_usuario_id');
    }
}
