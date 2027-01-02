<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebUsuario;
use App\Support\VeolabAudit;
use App\Support\VeolabConnections;
use App\Support\VeolabServicioWeb;
use App\Support\VeolabTenant;
use App\Support\VeolabWebUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laboratorio de pruebas de Veolab Web: base central y base del laboratorio
 * en SQLite en memoria, con las tablas de Veolab mínimas (ACCMOD, ACCUSU,
 * ACCDEL, ACCPYF...), un usuario cliente (cliente1, perfil 5) y uno interno
 * (tecnico1). Los tests llaman a prepararLaboratorioWeb() en setUp() y a
 * cerrarLaboratorioWeb() en tearDown().
 */
trait LaboratorioWeb
{
    private const ORIGEN = 'http://localhost:5173';

    private User $laboratorio;

    /** Servicio Veolab Web contratado (lo que respondería spuch.com). */
    private bool $contratado = true;

    /** Tienda online contratada, además de Veolab Web. */
    private bool $tiendaContratada = true;

    /** Registro de cambios con ese nivel de auditoría, también con la sesión de la API (usa NOW() y los textos Sí y No). */
    protected function conAuditoria(int $nivel): void
    {
        $db = DB::connection('dynamic');
        $db->getPdo()->sqliteCreateFunction('NOW', fn () => now()->format('Y-m-d H:i:s'));
        if (! Schema::connection('dynamic')->hasTable('IDICAD')) {
            Schema::connection('dynamic')->create('IDICAD', function (Blueprint $t) {
                $t->integer('IDI3COD');
                $t->string('CAD1COD');
                $t->string('CADCDES')->nullable();
            });
        }
        if (! Schema::connection('dynamic')->hasTable('ACCCFC')) {
            Schema::connection('dynamic')->create('ACCCFC', fn (Blueprint $t) => $t->string('CFCCNOM'));
        }
        $db->table('ACCPAR')->update(['PARNAUN' => $nivel]);
        VeolabAudit::reset();
    }

    protected function prepararLaboratorioWeb(): void
    {
        config([
            'sanctum.stateful' => ['localhost:5173'],
            'database.connections.dynamic' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        VeolabTenant::$conector = fn (string $bd) => null;
        VeolabConnections::reiniciar();
        VeolabWebUser::reiniciar();
        VeolabAudit::reset();
        VeolabConnections::$licencias = fn (string $bd) => 2;
        VeolabServicioWeb::$comprobador = fn (string $bd, string $servicio) => $this->contratado
            && ($servicio !== VeolabServicioWeb::TIENDA || $this->tiendaContratada);
        $this->crearBaseLaboratorio();

        $this->laboratorio = User::forceCreate([
            'name' => 'pruebas', 'email' => 'pruebas@spuch.com', 'password' => 'secreta-del-token',
        ]);
        WebUsuario::create([
            'email' => 'Cliente@Ejemplo.com', 'password' => 'clave-correcta-1', 'laboratorio_id' => $this->laboratorio->id,
            'usuario_delegacion' => '', 'usuario_codigo' => 'cliente1',
        ]);
        WebUsuario::create([
            'email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1', 'laboratorio_id' => $this->laboratorio->id,
            'usuario_delegacion' => '', 'usuario_codigo' => 'tecnico1',
        ]);
        // Las cuentas de prueba ya aceptaron las condiciones de uso vigentes
        WebUsuario::query()->update([
            'condiciones_version' => config('veolab.web.condiciones_version'), 'condiciones_aceptadas' => now(),
        ]);
    }

    protected function cerrarLaboratorioWeb(): void
    {
        VeolabTenant::$conector = null;
        VeolabConnections::$licencias = null;
        VeolabServicioWeb::$comprobador = null;
        VeolabConnections::reiniciar();
        Carbon::setTestNow();
    }

    protected function crearBaseLaboratorio(): void
    {
        $esquema = Schema::connection('dynamic');
        $esquema->create('ACCMOD', function (Blueprint $t) {
            $t->string('MOD1COD');
            $t->string('MODBACT')->nullable();
        });
        // Módulos de cada funcionalidad (vacía: ninguna depende de un módulo salvo que el test la llene)
        $esquema->create('ACCMYF', function (Blueprint $t) {
            $t->string('MOD3COD');
            $t->string('FUN3COD');
        });
        $esquema->create('ACCDEL', function (Blueprint $t) {
            $t->string('DEL1COD');
            $t->string('DELCNOM')->nullable();
        });
        $esquema->create('ACCUSU', function (Blueprint $t) {
            foreach (['DEL3COD', 'USU1COD', 'USUCNOM', 'USUCEMA', 'USUBBAJ', 'PER2DEL', 'EMP2DEL', 'CLI2DEL', 'CLI2COD'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['USUNTIP', 'USUNIDI', 'PER2COD', 'EMP2COD'] as $c) {
                $t->integer($c)->nullable();
            }
        });
        $esquema->create('ACCPAR', function (Blueprint $t) {
            $t->integer('PAR1COD');
            $t->integer('PARNAUN')->default(0);
            $t->string('PARBAUL')->default('F');
            $t->string('PARCEMP')->nullable();
        });
        // Registro de cambios (Auditoría del sistema)
        $esquema->create('ACCSES', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->integer('SES1COD');
            $t->dateTime('SESTINI')->nullable();
            $t->dateTime('SESTFIN')->nullable();
            foreach (['SESBERR', 'SESBWIN', 'SESBCON', 'SESCOBS', 'USU2COD'] as $c) {
                $t->string($c)->nullable();
            }
        });
        $esquema->create('ACCAUD', function (Blueprint $t) {
            $t->increments('AUD1COD');
            $t->dateTime('AUDTFEC')->nullable();
            foreach (['AUDCTIP', 'AUDCTAB', 'AUDCFIL', 'AUDCCAM', 'AUDCVAM', 'AUDCVAA', 'AUDCHAS', 'DEL2COD'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('SES2COD')->nullable();
        });
        $esquema->create('ACCCLT', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->string('CLTCTAB');
            $t->string('CLTCSER');
            $t->integer('CLTNVAL');
        });
        $esquema->create('ACCCNX', function (Blueprint $t) {
            $t->integer('CNX1COD');
            foreach (['USU2DEL', 'USU2COD', 'CNXCORI', 'CNXCEQU', 'CNXCTOK'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('CNXTINI')->nullable();
            $t->dateTime('CNXTACT')->nullable();
            $t->integer('SES2COD')->nullable();
        });
        $esquema->create('ACCPYF', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->integer('PER3COD');
            $t->string('FUN3COD');
            $t->integer('PYFNACC');
        });

        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'WEB', 'MODBACT' => 'T']);
        $db->table('ACCPAR')->insert(['PAR1COD' => 1, 'PARCEMP' => ' Laboratorio Registrado, S.A. ']);
        $db->table('ACCDEL')->insert(['DEL1COD' => '', 'DELCNOM' => 'Central']);
        $db->table('ACCUSU')->insert([
            'DEL3COD' => '', 'USU1COD' => 'cliente1', 'USUCNOM' => 'Cliente Uno', 'USUNTIP' => 1, 'USUBBAJ' => 'F',
            'PER2DEL' => '', 'PER2COD' => 5, 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
        ]);
        foreach (['tecnico1', 'otro1', 'otro2'] as $codigo) {
            $db->table('ACCUSU')->insert([
                'DEL3COD' => '', 'USU1COD' => $codigo, 'USUCNOM' => ucfirst($codigo), 'USUNTIP' => 0, 'USUBBAJ' => 'F',
                'PER2DEL' => '', 'PER2COD' => 5,
            ]);
        }
        $db->table('ACCPYF')->insert([
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_INF', 'PYFNACC' => 1 | 4],
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_SOL', 'PYFNACC' => 3 | 4],
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_MUE', 'PYFNACC' => 0],
        ]);
    }

    protected function web(): static
    {
        return $this->withHeaders(['Origin' => self::ORIGEN, 'Referer' => self::ORIGEN.'/acceso']);
    }

    protected function entrar(string $password = 'clave-correcta-1')
    {
        return $this->web()->postJson('/api/web/login', ['email' => 'cliente@ejemplo.com', 'password' => $password]);
    }
}
