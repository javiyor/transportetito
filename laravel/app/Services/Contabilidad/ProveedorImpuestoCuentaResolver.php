<?php

namespace App\Services\Contabilidad;

use App\Models\CuentaContable;
use App\Models\Empresa;
use Illuminate\Support\Str;
use RuntimeException;

class ProveedorImpuestoCuentaResolver
{
    public const PERCEPCIONES = [
        'iva' => 'Percepción de IVA',
        'ganancias' => 'Percepción de Ganancias',
        'iibb' => 'Percepción de Ingresos Brutos',
        'suss' => 'Percepción de SUSS',
        'municipal' => 'Percepción municipal',
        'aduana' => 'Percepción aduanera',
        'internos' => 'Impuestos internos',
    ];

    public const RETENCIONES = [
        'iva' => 'Retención de IVA',
        'ganancias' => 'Retención de Ganancias',
        'iibb' => 'Retención de Ingresos Brutos',
        'suss' => 'Retención de SUSS',
        'municipal' => 'Retención municipal',
    ];

    public function normalizarConcepto(string $concepto): ?string
    {
        $conceptoNormalizado = Str::lower(Str::ascii(trim($concepto)));
        $conceptoNormalizado = trim(preg_replace('/[^a-z0-9]+/', ' ', $conceptoNormalizado) ?? '');

        return match (true) {
            str_contains($conceptoNormalizado, 'iva') => 'iva',
            str_contains($conceptoNormalizado, 'ganancia') => 'ganancias',
            str_contains($conceptoNormalizado, 'iibb'), str_contains($conceptoNormalizado, 'ingresos brutos') => 'iibb',
            str_contains($conceptoNormalizado, 'suss') => 'suss',
            str_contains($conceptoNormalizado, 'municipal') => 'municipal',
            str_contains($conceptoNormalizado, 'aduan') => 'aduana',
            str_contains($conceptoNormalizado, 'interno') => 'internos',
            default => null,
        };
    }

    public function resolverPercepcion(Empresa $empresa, string $concepto): CuentaContable
    {
        $clave = $this->normalizarConcepto($concepto);
        if (! $clave || ! array_key_exists($clave, self::PERCEPCIONES)) {
            throw new RuntimeException("Percepción de compra '{$concepto}' sin concepto contable reconocido.");
        }

        return $this->resolverCuenta($empresa, 'percepciones.'.$clave, self::PERCEPCIONES[$clave], 'activo', 'deudor');
    }

    public function resolverRetencionProveedor(Empresa $empresa, string $concepto): CuentaContable
    {
        $clave = $this->normalizarConcepto($concepto);
        if (! $clave || ! array_key_exists($clave, self::RETENCIONES)) {
            throw new RuntimeException("Retención practicada '{$concepto}' sin concepto contable reconocido.");
        }

        return $this->resolverCuenta($empresa, 'retenciones_proveedor.'.$clave, self::RETENCIONES[$clave], 'pasivo', 'acreedor');
    }

    private function resolverCuenta(Empresa $empresa, string $clave, string $concepto, string $tipo, string $naturaleza): CuentaContable
    {
        $cuenta = $empresa->getCuentaContable($clave);
        if (! $cuenta) {
            throw new RuntimeException("No está configurada la cuenta para {$concepto} (clave {$clave}, empresa {$empresa->id}).");
        }

        if ((int) $cuenta->empresa_id !== (int) $empresa->id
            || ! $cuenta->activo
            || ! $cuenta->contabilizable
            || $cuenta->tipo !== $tipo
            || $cuenta->naturaleza !== $naturaleza) {
            throw new RuntimeException("La cuenta configurada para {$concepto} debe pertenecer a la empresa, estar activa y ser contabilizable como {$naturaleza} de {$tipo}.");
        }

        return $cuenta;
    }
}
