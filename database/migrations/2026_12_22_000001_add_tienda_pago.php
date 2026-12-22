<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veolab Web: pago con tarjeta en la tienda, por el TPV virtual (Redsys) del banco de cada
 * laboratorio (veolab:web-tienda-pago). El dinero va directo a su cuenta.
 *
 * - users.tienda_redsys_*: comercio, terminal, clave de firma (cifrada) y si es el entorno real.
 * - tienda_pagos: cada intento de pago de un pedido, con su número de operación en Redsys
 *   (orden), el token con el que el comprador vuelve a la tienda y cómo acabó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('tienda_redsys_comercio', 15)->nullable()->after('tienda_delegacion');
            $table->string('tienda_redsys_terminal', 3)->nullable()->after('tienda_redsys_comercio');
            $table->text('tienda_redsys_clave')->nullable()->after('tienda_redsys_terminal');
            $table->boolean('tienda_redsys_real')->default(false)->after('tienda_redsys_clave');
        });
        Schema::create('tienda_pagos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->string('orden', 12)->nullable()->unique();
            $table->string('pedido', 50);
            $table->string('solicitud_delegacion', 10);
            $table->string('solicitud_serie', 10);
            $table->unsignedInteger('solicitud_codigo');
            $table->decimal('importe', 12, 2);
            // P: pendiente, C: cobrado, D: denegado
            $table->char('estado', 1)->default('P');
            $table->string('respuesta', 10)->nullable();
            $table->string('autorizacion', 20)->nullable();
            $table->dateTime('pagado_en')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'pedido']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tienda_pagos');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['tienda_redsys_comercio', 'tienda_redsys_terminal', 'tienda_redsys_clave', 'tienda_redsys_real']);
        });
    }
};
