<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veolab Web: de qué laboratorio son los QR de verificación de informes (/v/{verificacion}/{código}).
 * Es al azar, para no publicar el nombre de su base, y no debe cambiar nunca: va impreso en los informes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('verificacion', 12)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['verificacion']);
            $table->dropColumn('verificacion');
        });
    }
};
