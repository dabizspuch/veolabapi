<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksVeolabReferences;
use App\Support\VeolabVersion;

/**
 * Motivos de anulación (LABMOT, desde Veolab 3): valores predefinidos que se
 * eligen al anular una fecha de planificación (toma no realizada). Como los
 * lugares, se copian como texto (LABFEP.FEPCMOT), así que se pueden borrar
 * sin comprobar su uso. En bases anteriores el recurso responde 422.
 */
class MotivoAnulacionController extends BaseController
{
    use ChecksVeolabReferences;

    protected string $table = 'LABMOT';
    protected ?string $sinceVersion = VeolabVersion::V3;
    protected ?string $auditDescription = 'MOTCVAL';
    protected array $keys = [
        'delegacion' => 'DEL3COD',
        'codigo'     => 'MOT1COD',
    ];
    protected array $searchFields = ['MOTCVAL'];

    protected bool $generatesCode = true;

    protected array $mapping = [
        'delegacion' => 'DEL3COD',
        'codigo'     => 'MOT1COD',
        'nombre'     => 'MOTCVAL',
    ];

    protected function rules(): array
    {
        return [
            'delegacion' => 'nullable|string|max:10',
            'codigo'     => 'nullable|integer|min:1',
            'nombre'     => 'nullable|string|max:100',
        ];
    }

    protected function validateRelationships(array $data): void
    {
        $this->checkReferences($data);
    }
}
