<?php

namespace App\Services\Arca;

use RuntimeException;

class ArcaReceptorDocumentResolver
{
    private const CONDICIONES_IVA_RECEPTOR_VALIDAS = [1, 4, 5, 6, 7, 8, 9, 10, 13, 15, 16];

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

    public function condicionIvaReceptorId(?int $codigoAfip, ?string $condicionIva): int
    {
        if ($codigoAfip !== null && in_array($codigoAfip, self::CONDICIONES_IVA_RECEPTOR_VALIDAS, true)) {
            return $codigoAfip;
        }

        $condicion = $this->tipoComprobanteResolver->normalizarCondicionIva($condicionIva);
        $codigo = match (true) {
            $condicion === 'ri', str_starts_with($condicion, 'responsable inscripto') => 1,
            in_array($condicion, ['exento', 'sujeto exento'], true) => 4,
            $condicion === 'consumidor_final' => 5,
            in_array($condicion, ['monotributo', 'monotributista'], true) => 6,
            str_contains($condicion, 'no categorizado') => 7,
            str_contains($condicion, 'proveedor del exterior') => 8,
            str_contains($condicion, 'cliente del exterior') => 9,
            str_contains($condicion, 'liberado') => 10,
            str_contains($condicion, 'monotributista social') => 13,
            str_contains($condicion, 'no alcanzado') => 15,
            str_contains($condicion, 'trabajador independiente promovido') => 16,
            default => null,
        };

        if ($codigo !== null) {
            return $codigo;
        }

        throw new RuntimeException('Falta una condición frente al IVA del receptor válida para informar a ARCA.');
    }
}
