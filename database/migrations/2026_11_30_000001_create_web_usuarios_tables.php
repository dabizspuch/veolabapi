<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veolab Web: acceso por usuario (no por laboratorio).
 *
 * - users.web_activa: el laboratorio tiene contratado Veolab Web.
 * - web_usuarios: una cuenta por usuario de Veolab (ACCUSU), con email único
 *   en todo el servidor y contraseña propia de la web.
 * - web_enlaces: enlaces de acceso por email; se guarda el hash del token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('web_activa')->default(false)->after('password');
        });

        Schema::create('web_usuarios', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->foreignId('laboratorio_id')->constrained('users')->restrictOnDelete();
            $table->string('usuario_delegacion', 10)->default('');
            $table->string('usuario_codigo', 25);
            $table->boolean('activo')->default(true);
            $table->timestamp('ultimo_acceso')->nullable();
            $table->rememberToken();
            $table->timestamps();

            $table->unique(['laboratorio_id', 'usuario_delegacion', 'usuario_codigo'], 'web_usuarios_usuario_unique');
        });

        Schema::create('web_enlaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('web_usuario_id')->constrained('web_usuarios')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->boolean('recordar')->default(false);
            $table->timestamp('caduca');
            $table->timestamp('usado')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_enlaces');
        Schema::dropIfExists('web_usuarios');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('web_activa');
        });
    }
};
