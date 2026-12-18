<?php

namespace Tests\Unit;

use App\Http\Controllers\Operacion\Comprobantes\ComprobanteUpdateController;
use App\Models\Comprobante;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ComprobanteUpdateControllerTest extends TestCase
{
    public function test_direct_invoice_without_arca_authorization_can_be_edited(): void
    {
        $comprobante = new Comprobante([
            'tipo' => 'factura_interna',
            'estado' => 'emitida',
            'requiere_autorizacion_arca' => true,
            'detalle_facturacion' => ['carga_directa' => true],
        ]);

        $this->assertTrue($this->directInvoiceIsEditable($comprobante));
    }

    public function test_direct_invoice_with_cae_or_approved_result_cannot_be_edited(): void
    {
        $withCae = new Comprobante([
            'tipo' => 'factura_interna',
            'estado' => 'emitida',
            'requiere_autorizacion_arca' => true,
            'arca_cae' => '123456789',
            'detalle_facturacion' => ['carga_directa' => true],
        ]);
        $approved = new Comprobante([
            'tipo' => 'factura_interna',
            'estado' => 'emitida',
            'requiere_autorizacion_arca' => true,
            'arca_resultado' => 'A',
            'detalle_facturacion' => ['carga_directa' => true],
        ]);

        $this->assertFalse($this->directInvoiceIsEditable($withCae));
        $this->assertFalse($this->directInvoiceIsEditable($approved));
    }

    private function directInvoiceIsEditable(Comprobante $comprobante): bool
    {
        $controller = new ComprobanteUpdateController;
        $method = new ReflectionMethod($controller, 'esCargaDirectaPendiente');
        $method->setAccessible(true);

        return $method->invoke($controller, $comprobante);
    }
}
