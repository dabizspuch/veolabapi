<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veolab Web: tienda online del laboratorio (veolab:web-tienda).
 *
 * - users.tienda: identificador público de la URL (veolab.es/tienda/<identificador>).
 * - users.tienda_activa: si la tienda acepta visitas y pedidos.
 * - users.tienda_cliente_*: cliente de Veolab de la tienda (genérico): su tarifa da los precios y
 *   recibe los pedidos de quien no se identifica como cliente.
 * - users.tienda_delegacion: delegación de los pedidos y del catálogo (vacía: la común).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('tienda', 50)->nullable()->unique()->after('web_privacidad_url');
            $table->boolean('tienda_activa')->default(false)->after('tienda');
            $table->string('tienda_cliente_delegacion', 10)->nullable()->after('tienda_activa');
            $table->string('tienda_cliente_codigo', 15)->nullable()->after('tienda_cliente_delegacion');
            $table->string('tienda_delegacion', 10)->nullable()->after('tienda_cliente_codigo');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['tienda']);
            $table->dropColumn(['tienda', 'tienda_activa', 'tienda_cliente_delegacion', 'tienda_cliente_codigo', 'tienda_delegacion']);
        });
    }
};
