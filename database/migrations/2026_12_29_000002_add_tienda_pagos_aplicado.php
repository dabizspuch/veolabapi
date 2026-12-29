<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tienda de Veolab Web: que ningún cobro se pierda ni se aplique dos veces.
 *
 * - tienda_pagos.comercio, terminal, clave (cifrada) y real: el TPV con el que empezó cada pago. Si el laboratorio
 *   lo cambia mientras alguien paga, el aviso del banco se sigue reconociendo.
 * - tienda_pagos.huella: el uuid del pedido. Su número puede repetirse si se restaura una copia de la base.
 * - tienda_pagos.aplicado_en: cuándo quedó el cobro en la base del laboratorio. Cobrado y sin aplicar, se reintenta.
 * - tienda_pagos.incidencia: cobro que hay que devolver o revisar (VeolabTiendaPago).
 * - tienda_identificadores: los que tuvo cada tienda, para que sus enlaces sigan funcionando si cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tienda_pagos', function (Blueprint $table) {
            $table->string('huella', 36)->nullable()->after('pedido');
            $table->string('comercio', 15)->nullable()->after('importe');
            $table->string('terminal', 3)->nullable()->after('comercio');
            $table->text('clave')->nullable()->after('terminal');
            $table->boolean('real')->nullable()->after('clave');
            $table->string('incidencia', 20)->nullable()->after('estado');
            $table->dateTime('aplicado_en')->nullable()->after('pagado_en');
            $table->index(['estado', 'aplicado_en']);
        });
        // Los cobros anteriores se aplicaron en el momento
        DB::table('tienda_pagos')->where('estado', 'C')->update(['aplicado_en' => DB::raw('pagado_en')]);

        Schema::create('tienda_identificadores', function (Blueprint $table) {
            $table->string('identificador', 50)->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tienda_identificadores');
        Schema::table('tienda_pagos', function (Blueprint $table) {
            $table->dropIndex(['estado', 'aplicado_en']);
            $table->dropColumn(['huella', 'comercio', 'terminal', 'clave', 'real', 'incidencia', 'aplicado_en']);
        });
    }
};
