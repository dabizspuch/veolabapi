<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veolab Web: enlace de cada pedido de la tienda. El comprador no tiene cuenta: con el token de
 * su pedido (secreto, solo lo tiene él) vuelve a la tienda a dar los datos de sus muestras.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tienda_pedidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->string('pedido', 50);
            $table->string('solicitud_delegacion', 10);
            $table->string('solicitud_serie', 10);
            $table->unsignedInteger('solicitud_codigo');
            $table->timestamps();
            $table->unique(['user_id', 'solicitud_delegacion', 'solicitud_serie', 'solicitud_codigo'], 'tienda_pedidos_solicitud');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tienda_pedidos');
    }
};
