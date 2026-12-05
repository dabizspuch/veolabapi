<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veolab Web: avisos (campana, email y notificaciones push).
 *
 * - users.web_avisos_email: el laboratorio deja que Veolab Web avise por email (algunos ya
 *   envían el PDF desde Veolab y no quieren un segundo correo).
 * - web_usuarios.avisos_email: preferencia de la persona (no, inmediato o resumen diario).
 * - web_usuarios.avisos_iniciados: cuándo se tomó la foto inicial de sus informes; lo que ya
 *   tenía entonces queda en la campana como leído y no se avisa.
 * - web_avisos: un aviso por usuario y cosa avisada (un informe), con su estado de lectura y de
 *   envío por email y push. Es de la API: nunca se escribe en las tablas de Veolab.
 * - web_push: suscripciones push de cada dispositivo del usuario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('web_avisos_email')->default(true)->after('password');
        });

        Schema::table('web_usuarios', function (Blueprint $table) {
            $table->string('avisos_email', 10)->default('inmediato')->after('activo');
            $table->timestamp('avisos_iniciados')->nullable()->after('avisos_email');
        });

        Schema::create('web_avisos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('web_usuario_id')->constrained('web_usuarios')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->string('clave', 100);
            $table->string('operacion', 100)->nullable();
            $table->json('datos')->nullable();
            $table->timestamp('leido')->nullable();
            $table->timestamp('email_enviado')->nullable();
            $table->timestamp('push_enviado')->nullable();
            $table->timestamps();

            $table->unique(['web_usuario_id', 'tipo', 'clave']);
            $table->index(['web_usuario_id', 'created_at']);
        });

        Schema::create('web_push', function (Blueprint $table) {
            $table->id();
            $table->foreignId('web_usuario_id')->constrained('web_usuarios')->cascadeOnDelete();
            $table->string('endpoint', 500);
            $table->char('endpoint_hash', 64)->unique();
            $table->string('p256dh', 200);
            $table->string('auth', 100);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push');
        Schema::dropIfExists('web_avisos');
        Schema::table('web_usuarios', function (Blueprint $table) {
            $table->dropColumn(['avisos_email', 'avisos_iniciados']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('web_avisos_email');
        });
    }
};
