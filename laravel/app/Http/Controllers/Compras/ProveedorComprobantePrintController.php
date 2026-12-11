<?php

namespace App\Http\Controllers\Compras;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\OrdenPago;
use App\Models\ProveedorComprobante;
use Illuminate\Http\Request;

class ProveedorComprobantePrintController extends Controller
{
    public function __invoke(Request $request, ProveedorComprobante $comprobante)
    {
        $empresaId = (int) ($request->user()->current_empresa_id ?: 0);
        abort_unless((int) $comprobante->empresa_id === $empresaId, 404);

        $comprobante->load('cuenta.tercero:id,cuit,razon_social');

        $ordenesPago = OrdenPago::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', 'emitida')
            ->orderByDesc('fecha')
            ->get();
        $ordenesPago = $ordenesPago->filter(fn (OrdenPago $orden) => collect($orden->detalle['aplicaciones'] ?? [])
            ->contains(fn (array $aplicacion) => (int) ($aplicacion['proveedor_comprobante_id'] ?? 0) === (int) $comprobante->id))
            ->map(function (OrdenPago $orden) use ($comprobante) {
                $orden->setAttribute('importe_aplicado', round((float) collect($orden->detalle['aplicaciones'] ?? [])
                    ->where('proveedor_comprobante_id', (int) $comprobante->id)
                    ->sum('importe'), 2));

                return $orden;
            })
            ->values();
        $pagado = round((float) $ordenesPago->sum(fn (OrdenPago $orden) => collect($orden->detalle['aplicaciones'] ?? [])
            ->where('proveedor_comprobante_id', (int) $comprobante->id)
            ->sum('importe')), 2);

        return response()->view('compras.proveedores.comprobantes.print', [
            'comprobante' => $comprobante,
            'ordenesPago' => $ordenesPago,
            'empresa' => Empresa::query()->find($empresaId),
            'pagado' => $pagado,
            'saldo' => round((float) $comprobante->total - $pagado, 2),
        ]);
    }
}
