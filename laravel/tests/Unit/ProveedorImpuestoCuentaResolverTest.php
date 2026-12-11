<?php

namespace Tests\Unit;

use App\Services\Contabilidad\ProveedorImpuestoCuentaResolver;
use PHPUnit\Framework\TestCase;

class ProveedorImpuestoCuentaResolverTest extends TestCase
{
    public function test_normalizes_tax_concepts_for_account_mapping(): void
    {
        $resolver = new ProveedorImpuestoCuentaResolver;

        $this->assertSame('iva', $resolver->normalizarConcepto('Percepción de IVA'));
        $this->assertSame('ganancias', $resolver->normalizarConcepto('Retención de Ganancias'));
        $this->assertSame('iibb', $resolver->normalizarConcepto('Ingresos Brutos'));
        $this->assertSame('aduana', $resolver->normalizarConcepto('Percepción aduanera'));
        $this->assertNull($resolver->normalizarConcepto('Impuesto sin clasificar'));
    }
}
