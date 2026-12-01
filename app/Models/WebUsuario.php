<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Cuenta de Veolab Web: una persona con email y contraseña propios, ligada a
 * un usuario de Veolab (ACCUSU) de un laboratorio. Entra con sesión por
 * cookie (guard web_usuario) y solo usa las rutas /api/web.
 */
class WebUsuario extends Authenticatable
{
    protected $table = 'web_usuarios';

    protected $fillable = [
        'email',
        'password',
        'laboratorio_id',
        'usuario_delegacion',
        'usuario_codigo',
        'activo',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password'      => 'hashed',
            'activo'        => 'boolean',
            'ultimo_acceso' => 'datetime',
        ];
    }

    /** El email se guarda siempre en minúsculas: es único en todo el servidor. */
    public function setEmailAttribute(string $value): void
    {
        $this->attributes['email'] = mb_strtolower(trim($value));
    }

    public function laboratorio(): BelongsTo
    {
        return $this->belongsTo(User::class, 'laboratorio_id');
    }

    public function enlaces(): HasMany
    {
        return $this->hasMany(WebEnlace::class, 'web_usuario_id');
    }
}
