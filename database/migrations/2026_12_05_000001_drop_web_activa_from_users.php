<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veolab Web ya no se activa a mano por laboratorio (users.web_activa): manda
 * el servicio contratado en la aplicación de licencias de SPUCH (VeolabServicioWeb).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('web_activa');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('web_activa')->default(false)->after('password');
        });
    }
};
