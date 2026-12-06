<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fichas del inicio que ha elegido cada cuenta de Veolab Web ({fichas, conocidas}); null, las de
 * por defecto. Es una preferencia solo de la web: no va en las tablas de Veolab.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_usuarios', function (Blueprint $table) {
            $table->json('inicio')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('web_usuarios', function (Blueprint $table) {
            $table->dropColumn('inicio');
        });
    }
};
