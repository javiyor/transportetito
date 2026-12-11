<?php

namespace Tests\Unit;

use App\Models\Comprobante;
use App\Services\Facturacion\NotaFiscalImportes;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class NotaFiscalImportesTest extends TestCase
{
    public function test_calculates_iva_included_in_a_standalone_note_total(): void
    {
        $importes = (new NotaFiscalImportes)->desdeTotal(1210, 21);

        $this->assertSame(1000.0, $importes['subtotal']);
        $this->assertSame(210.0, $importes['iva']);
        $this->assertSame(1210.0, $importes['subtotal'] + $importes['iva']);
    }

    public function test_calculates_note_tax_proportionally_and_keeps_amounts_balanced(): void
    {
        $origen = new Comprobante([
            'total' => 121,
            'subtotal' => 100,
            'iva_total' => 21,
            'tributos_total' => 0,
            'detalle_facturacion' => [
                'calculo' => [
                    'total' => 121,
                    'subtotal_gravado' => 100,
                    'iva' => 21,
                    'tributos_total' => 0,
                    'parametros' => ['iva_pct' => 0.21],
                ],
            ],
        ]);

        $importes = (new NotaFiscalImportes)->desdeComprobanteOrigen($origen, 60.50);

        $this->assertSame(50.0, $importes['subtotal']);
        $this->assertSame(10.5, $importes['iva']);
        $this->assertSame(0.0, $importes['tributos']);
        $this->assertSame(60.5, $importes['subtotal'] + $importes['iva'] + $importes['tributos']);
        $this->assertSame(21.0, $importes['iva_pct']);
    }

    public function test_requires_a_nonzero_origin_and_note_total(): void
    {
        $this->expectException(RuntimeException::class);

        (new NotaFiscalImportes)->desdeComprobanteOrigen(new Comprobante(['total' => 0]), 20);
    }
}
