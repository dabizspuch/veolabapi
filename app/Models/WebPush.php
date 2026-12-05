<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Suscripción a notificaciones push de un dispositivo (navegador) de una cuenta de Veolab Web. */
class WebPush extends Model
{
    protected $table = 'web_push';

    protected $fillable = ['web_usuario_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(WebUsuario::class, 'web_usuario_id');
    }

    public static function hash(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }
}
