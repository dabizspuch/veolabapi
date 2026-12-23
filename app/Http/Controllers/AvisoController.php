<?php

namespace App\Http\Controllers;

use App\Support\ServerError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Avisos emergentes pendientes de los usuarios (ACCAVI): lo que Veolab
 * muestra en la ventana de avisos y borra al mostrarlo. Tipo N notificación
 * (ACCNOT), M mensaje (MENMEN), A agenda (cita; su fecha puede ser futura).
 *
 *  - GET /avisos?usuario_delegacion=&usuario_codigo=[&fecha[lte]=...]: cada
 *    aviso lleva el resumen de lo avisado (tipo y texto de la notificación,
 *    texto y remitente del mensaje, asunto de la cita).
 *  - DELETE /avisos?delegacion=&codigo=: aviso visto.
 *  - POST /avisos/vistos {usuario_*[, tipo]}: todos los avisos ya vencidos
 *    (fecha hasta ahora) del usuario, como el temporizador de Veolab.
 */
class AvisoController extends BaseController
{
    protected string $table = 'ACCAVI';
    protected array $keys = [
        'delegacion' => 'DEL3COD',
        'codigo'     => 'AVI1COD',
    ];

    protected array $foreignKeys = [
        'usuario'      => 'string',
        'notificacion' => 'int',
        'mensaje'      => 'int',
    ];

    protected array $mapping = [
        'delegacion'               => 'DEL3COD',
        'codigo'                   => 'AVI1COD',
        'fecha'                    => 'AVITFEC',
        'tipo'                     => 'AVICTIP',
        'usuario_delegacion'       => 'USU2DEL',
        'usuario_codigo'           => 'USU2COD',
        'notificacion_delegacion'  => 'NOT2DEL',
        'notificacion_codigo'      => 'NOT2COD',
        'mensaje_delegacion'       => 'MEN2DEL',
        'mensaje_codigo'           => 'MEN2COD',
        'agenda_delegacion'        => 'AGE2DEL',
        'agenda_usuario'           => 'AGE2USU',
        'agenda_codigo'            => 'AGE2COD',
        'agenda_fecha'             => 'AGE2FEC',
    ];

    protected function appendRelatedData(array $rows): array
    {
        // Las tres tablas se leen una vez con las claves de la página, no una consulta por aviso
        $wanted = ['N' => [], 'M' => [], 'A' => []];
        foreach ($rows as $row) {
            if ($row['tipo'] === 'N' && $row['notificacion_codigo'] !== null) {
                $wanted['N'][] = [$row['notificacion_delegacion'] ?? '', $row['notificacion_codigo']];
            } elseif ($row['tipo'] === 'M' && $row['mensaje_codigo'] !== null) {
                $wanted['M'][] = [$row['mensaje_delegacion'] ?? '', $row['mensaje_codigo']];
            } elseif ($row['tipo'] === 'A' && (int) $row['agenda_codigo'] !== 0) {
                $wanted['A'][] = [$row['agenda_delegacion'] ?? '', $row['agenda_usuario'] ?? '', $row['agenda_codigo']];
            }
        }
        $notifications = $this->relatedRows('ACCNOT', ['DEL3COD', 'NOT1COD'], ['NOTCTIP', 'NOTCAVI'], $wanted['N']);
        $messages = $this->relatedRows('MENMEN', ['DEL3COD', 'MEN1COD'], ['MENCDES', 'USO2DEL', 'USO2COD'], $wanted['M']);
        $events = $this->relatedRows('AGEAGE', ['USU3DEL', 'USU3COD', 'AGE1COD'], ['AGECASU', 'AGECUBI'], $wanted['A']);

        foreach ($rows as &$row) {
            $row['resumen'] = null;
            if ($row['tipo'] === 'N' && $row['notificacion_codigo'] !== null) {
                $n = $notifications[self::relatedKey([$row['notificacion_delegacion'] ?? '', $row['notificacion_codigo']])] ?? null;
                $row['resumen'] = $n ? [
                    'tipo'             => $n->NOTCTIP,
                    'tipo_descripcion' => NotificacionController::TYPES[$n->NOTCTIP] ?? null,
                    'texto'            => $n->NOTCAVI,
                ] : null;
            } elseif ($row['tipo'] === 'M' && $row['mensaje_codigo'] !== null) {
                $m = $messages[self::relatedKey([$row['mensaje_delegacion'] ?? '', $row['mensaje_codigo']])] ?? null;
                $row['resumen'] = $m ? [
                    'texto'             => $m->MENCDES,
                    'origen_delegacion' => $m->USO2DEL,
                    'origen_codigo'     => $m->USO2COD,
                ] : null;
            } elseif ($row['tipo'] === 'A' && (int) $row['agenda_codigo'] !== 0) {
                $a = $events[self::relatedKey([$row['agenda_delegacion'] ?? '', $row['agenda_usuario'] ?? '', $row['agenda_codigo']])] ?? null;
                $row['resumen'] = $a ? ['asunto' => $a->AGECASU, 'ubicacion' => $a->AGECUBI] : null;
            }
        }

        unset($row);

        return $rows;
    }

    /**
     * Filas de $table con las claves pedidas, indexadas por relatedKey(). La última columna de
     * la clave es el código; las anteriores (delegación, usuario) agrupan los códigos en un IN.
     */
    private function relatedRows(string $table, array $keyColumns, array $columns, array $keys): array
    {
        if (! $keys) {
            return [];
        }
        $codeColumn = array_pop($keyColumns);
        $groups = [];
        foreach ($keys as $key) {
            $code = array_pop($key);
            $groups[self::relatedKey($key)] ??= ['prefix' => $key, 'codes' => []];
            $groups[self::relatedKey($key)]['codes'][] = $code;
        }
        $query = DB::connection('dynamic')->table($table)->where(function ($outer) use ($groups, $keyColumns, $codeColumn) {
            foreach ($groups as $group) {
                $outer->orWhere(function ($inner) use ($group, $keyColumns, $codeColumn) {
                    foreach ($keyColumns as $i => $column) {
                        $inner->where($column, $group['prefix'][$i]);
                    }
                    $inner->whereIn($codeColumn, array_values(array_unique($group['codes'])));
                });
            }
        });
        $found = [];
        foreach ($query->get(array_merge($keyColumns, [$codeColumn], $columns)) as $record) {
            $key = [];
            foreach (array_merge($keyColumns, [$codeColumn]) as $column) {
                $key[] = $record->{$column};
            }
            $found[self::relatedKey($key)] = $record;
        }

        return $found;
    }

    /** Clave de una fila relacionada; sin distinguir mayúsculas, como compara la base de datos. */
    private static function relatedKey(array $parts): string
    {
        return mb_strtolower(implode("\x1f", array_map(fn ($part) => trim((string) $part), $parts)));
    }

    /** Ver un aviso no se audita en Veolab. */
    protected function auditDeleted(array $before, array $keyParams): void {}

    /** Marca como vistos los avisos vencidos del usuario (opcionalmente de un tipo). */
    public function markSeen(Request $request)
    {
        $body = json_decode($request->getContent(), true) ?? [];
        $validator = Validator::make($body, [
            'usuario_delegacion' => 'nullable|string|max:10',
            'usuario_codigo'     => 'required|string|max:15',
            'tipo'               => 'nullable|string|in:N,M,A',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        try {
            $db = DB::connection('dynamic');
            $now = (string) $db->selectOne('SELECT NOW() AS n')->n;
            $query = $db->table('ACCAVI')
                ->where('USU2DEL', (string) ($body['usuario_delegacion'] ?? ''))->where('USU2COD', $body['usuario_codigo'])
                ->where(fn ($q) => $q->whereNull('AVITFEC')->orWhere('AVITFEC', '<=', $now));
            if (! empty($body['tipo'])) {
                $query->where('AVICTIP', $body['tipo']);
            }
            $count = $query->delete();

            return response()->json(['message' => 'Avisos marcados como vistos', 'data' => ['avisos_borrados' => $count]]);
        } catch (\Throwable $e) {
            return ServerError::response('v2 avisos vistos', $e, 'Error al marcar los avisos');
        }
    }
}
