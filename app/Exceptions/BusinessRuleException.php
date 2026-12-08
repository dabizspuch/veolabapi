<?php

namespace App\Exceptions;

/**
 * Excepción para reglas de negocio (relación inexistente, código duplicado, etc.).
 * Se traduce a una respuesta HTTP 422, no a un 500.
 *
 * El mensaje va en español. Opcionalmente lleva un código estable ($clave) y los datos que
 * aparecen en el mensaje, para que un cliente (Veolab Web) lo muestre en su idioma.
 */
class BusinessRuleException extends \Exception
{
    public function __construct(string $message = '', public readonly ?string $clave = null, public readonly array $datos = [])
    {
        parent::__construct($message);
    }

    /** Cuerpo JSON del error: {message} y, si los hay, {codigo, datos}. */
    public function cuerpo(): array
    {
        return ['message' => $this->getMessage()]
            + ($this->clave !== null ? ['codigo' => $this->clave, 'datos' => (object) $this->datos] : []);
    }
}
