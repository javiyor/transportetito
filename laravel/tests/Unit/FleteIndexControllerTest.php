<?php

namespace Tests\Unit;

use App\Http\Controllers\Operacion\FleteIndexController;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class FleteIndexControllerTest extends TestCase
{
    public function test_groups_pedido_rows_under_one_comprobante(): void
    {
        $controller = new FleteIndexController;
        $method = new ReflectionMethod($controller, 'agruparFletes');
        $method->setAccessible(true);

        $group = $method->invoke($controller, collect([
            [
                'id' => 115,
                'comprobante_id' => 115,
                'pedido_ids' => [86],
                'remitente' => 'Hurt S. A.',
                'destinatario' => 'Kingtec SRL',
                'destino' => 'Santa Fe',
                'bultos' => 1,
                'palets' => 0,
                'valor_facturado' => 308429.0,
                'estado' => 'entregado',
                'fecha_entrega' => '2026-12-11',
            ],
            [
                'id' => 115,
                'comprobante_id' => 115,
                'pedido_ids' => [87],
                'remitente' => 'Hurt S. A.',
                'destinatario' => 'Kingtec SRL',
                'destino' => 'Santa Fe',
                'bultos' => 1,
                'palets' => 2,
                'valor_facturado' => 308429.0,
                'estado' => 'entregado',
                'fecha_entrega' => '2026-12-11',
            ],
        ]));

        $this->assertSame(115, $group['id']);
        $this->assertSame([86, 87], $group['pedido_ids']);
        $this->assertSame(2, $group['bultos']);
        $this->assertSame(2, $group['palets']);
        $this->assertSame('entregado', $group['estado']);
    }
}
