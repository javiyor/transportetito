<?php

namespace Tests\Unit;

use App\Services\Arca\ArcaReceptorDocumentResolver;
use App\Services\Arca\ArcaTipoComprobanteResolver;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ArcaReceptorDocumentResolverTest extends TestCase
{
    private function resolver(): ArcaReceptorDocumentResolver
    {
        return new ArcaReceptorDocumentResolver(new ArcaTipoComprobanteResolver);
    }

    public function test_consumer_final_requires_a_dni_when_no_cuit_is_present(): void
    {
        $this->expectException(RuntimeException::class);

        $this->resolver()->resolve('Consumidor Final', null);
    }

    public function test_consumer_final_with_dni_uses_dni_document_type(): void
    {
        $this->assertSame([96, 12345678], $this->resolver()->resolve('Consumidor Final', '12.345.678'));
    }

    public function test_consumer_final_with_cuit_keeps_cuit_document_type(): void
    {
        $this->assertSame([80, 20123456789], $this->resolver()->resolve('Consumidor Final', '20-12345678-9'));
    }

    public function test_non_consumer_final_requires_a_cuit(): void
    {
        $this->expectException(RuntimeException::class);

        $this->resolver()->resolve('Responsable Inscripto', '12345678');
    }

    public function test_it_resolves_the_recipient_vat_condition_for_wsfe(): void
    {
        $this->assertSame(5, $this->resolver()->condicionIvaReceptorId(5, 'Consumidor Final'));
        $this->assertSame(1, $this->resolver()->condicionIvaReceptorId(11, 'IVA Responsable Inscripto (Agente de Percepción)'));
    }
}
