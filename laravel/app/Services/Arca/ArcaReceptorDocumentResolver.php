<?php

namespace App\Services\Arca;

use RuntimeException;

class ArcaReceptorDocumentResolver
{
    public function __construct(private ArcaTipoComprobanteResolver $tipoComprobanteResolver) {}

    /** @return array{0:int,1:int} */
    public function resolve(?string $condicionIva, ?string $documento): array
    {
        $digits = preg_replace('/\D+/', '', (string) $documento) ?? '';
        if (strlen($digits) === 11) {
            return [80, (int) $digits];
        }

        if ($this->tipoComprobanteResolver->normalizarCondicionIva($condicionIva) === 'consumidor_final') {
            if ($digits === '') {
                return [99, 0];
            }
            if (in_array(strlen($digits), [7, 8], true)) {
                return [96, (int) $digits];
            }
        }

        throw new RuntimeException('El cliente no tiene una identificación válida para ARCA. Para consumidor final, cargá un DNI de 7 u 8 dígitos o dejá el campo vacío.');
    }

    public function aceptaDniOVacio(?string $condicionIva, ?string $documento): bool
    {
        if ($this->tipoComprobanteResolver->normalizarCondicionIva($condicionIva) !== 'consumidor_final') {
            return false;
        }

        $digits = preg_replace('/\D+/', '', (string) $documento) ?? '';

        return $digits === '' || in_array(strlen($digits), [7, 8], true);
    }
}
