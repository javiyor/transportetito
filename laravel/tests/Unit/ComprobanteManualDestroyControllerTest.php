<?php

namespace Tests\Unit;

use App\Http\Controllers\Operacion\Comprobantes\ComprobanteManualDestroyController;
use App\Models\Comprobante;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ComprobanteManualDestroyControllerTest extends TestCase
{
    public function test_unauthed_direct_invoice_can_be_deleted(): void
    {
        $comprobante = new Comprobante([
            'tipo' => 'factura_interna',
            'estado' => 'emitida',
            'requiere_autorizacion_arca' => true,
            'detalle_facturacion' => ['carga_directa' => true],
        ]);

        $this->assertTrue($this->canDelete($comprobante));
    }

    public function test_authorized_or_not_pending_direct_invoices_cannot_be_deleted_from_this_action(): void
    {
        $authorized = new Comprobante([
            'tipo' => 'factura_interna',
            'estado' => 'emitida',
            'requiere_autorizacion_arca' => true,
            'arca_cae' => '123456789',
            'detalle_facturacion' => ['carga_directa' => true],
        ]);
        $notPendingArca = new Comprobante([
            'tipo' => 'factura_interna',
            'estado' => 'emitida',
            'requiere_autorizacion_arca' => false,
            'detalle_facturacion' => ['carga_directa' => true],
        ]);

        $this->assertFalse($this->canDelete($authorized));
        $this->assertFalse($this->canDelete($notPendingArca));
    }

    public function test_pending_credit_notes_remain_on_their_dedicated_delete_flow(): void
    {
        $nota = new Comprobante([
            'tipo' => 'nota_credito_manual',
            'detalle_facturacion' => ['manual' => true],
        ]);

        $this->assertFalse($this->canDelete($nota));
    }

    private function canDelete(Comprobante $comprobante): bool
    {
        $controller = new ComprobanteManualDestroyController;
        $method = new ReflectionMethod($controller, 'esEliminableSinAutorizacionArca');
        $method->setAccessible(true);

        return $method->invoke($controller, $comprobante);
    }
}
