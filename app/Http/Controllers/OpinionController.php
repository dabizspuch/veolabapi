<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Concerns\ChecksVeolabReferences;
use Illuminate\Support\Facades\DB;

/**
 * Opiniones e interpretaciones (LABOEI): textos para los informes. La
 * automática (`automatica`) se propone al crear informes: C con normativa,
 * S sin normativa, M por la marca de los resultados, I sin marcas. Si cumplen
 * varias, se propone la primera según `orden` (desde Veolab 3.2).
 */
class OpinionController extends BaseController
{
    use ChecksVeolabReferences;

    protected string $table = 'LABOEI';
    protected ?string $auditDescription = 'OEICVAL';
    protected array $keys = [
        'delegacion' => 'DEL3COD',
        'codigo'     => 'OEI1COD',
    ];
    protected array $searchFields = ['OEICVAL'];

    protected bool $generatesCode = true;

    protected array $mapping = [
        'delegacion'       => 'DEL3COD',
        'codigo'           => 'OEI1COD',
        'texto'            => 'OEICVAL',
        'automatica'       => 'OEICAUT',
        'marca_delegacion' => 'MAR2DEL',
        'marca_codigo'     => 'MAR2COD',
        'orden'            => 'OEINORD',
    ];

    protected array $since = ['orden' => '3.2'];

    protected array $foreignKeys = ['marca' => 'int'];

    protected function rules(): array
    {
        return [
            'delegacion'       => 'nullable|string|max:10',
            'codigo'           => 'nullable|integer|min:1',
            'texto'            => 'nullable|string',
            'automatica'       => 'nullable|string|in:C,S,M,I',
            'marca_delegacion' => 'nullable|string|max:10',
            'marca_codigo'     => 'nullable|integer',
            'orden'            => 'nullable|integer|min:1',
        ];
    }

    protected function validateRelationships(array $data): void
    {
        $this->checkReferences($data);
    }

    protected function validateAdditionalCriteria(array $data, array $keys = []): array
    {
        // Sin automática se guarda '' (como la ficha).
        if (array_key_exists('automatica', $data) || ! $keys) {
            $data['automatica'] = (string) ($data['automatica'] ?? '');
        }

        // La ficha pasa a "por marca" al elegir una marca.
        if (! empty($data['marca_codigo']) && ($data['automatica'] ?? null) === '') {
            $data['automatica'] = 'M';
        }
        if (($data['automatica'] ?? null) === 'M' && ! $keys && empty($data['marca_codigo'])) {
            throw new BusinessRuleException('La opinión automática por marca requiere indicar la marca');
        }

        // La nueva va detrás de las demás de su delegación, como en Veolab.
        if ($this->supports('orden')) {
            if (! $keys) {
                $data['orden'] ??= (int) DB::connection('dynamic')->table('LABOEI')
                    ->where('DEL3COD', (string) ($data['delegacion'] ?? ''))->max('OEINORD') + 1;
            } elseif (array_key_exists('orden', $data) && $data['orden'] === null) {
                unset($data['orden']);
            }
        }

        return $data;
    }
}
