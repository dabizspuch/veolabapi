<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veolab Web: información legal.
 *
 * - users.web_privacidad_url: dirección de la política de privacidad del laboratorio, que es el
 *   responsable del tratamiento; la web la enlaza junto a sus datos (veolab:web-privacidad).
 * - web_usuarios.condiciones_*: prueba de que la persona aceptó las condiciones de uso (versión,
 *   momento e IP). Sin aceptar la versión vigente no puede usar la web.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('web_privacidad_url', 500)->nullable()->after('web_avisos_email');
        });

        Schema::table('web_usuarios', function (Blueprint $table) {
            $table->string('condiciones_version', 20)->nullable()->after('activo');
            $table->timestamp('condiciones_aceptadas')->nullable()->after('condiciones_version');
            $table->string('condiciones_ip', 45)->nullable()->after('condiciones_aceptadas');
        });
    }

    public function down(): void
    {
        Schema::table('web_usuarios', function (Blueprint $table) {
            $table->dropColumn(['condiciones_version', 'condiciones_aceptadas', 'condiciones_ip']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('web_privacidad_url');
        });
    }
};
